"""Local character and delivery evidence for quality:archive. No downloads or provider calls."""

import argparse
import hashlib
import importlib.metadata
import json
import math
import runpy
from pathlib import Path

import av
import numpy as np
import onnxruntime as ort
from faster_whisper import WhisperModel
from faster_whisper.vad import VadOptions, get_speech_timestamps


MODEL_SHA256 = "83141175ec78b4ff9a2bb58a4c7c264ba0054d1c2e122e5a8114b79a8d4179ea"
RATE = 16000
SIDE = 224
GRID = 16
MEAN = np.array([0.485, 0.456, 0.406], dtype=np.float32)
STD = np.array([0.229, 0.224, 0.225], dtype=np.float32)


def digest(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def local(root, relative):
    path = (root / relative).resolve(strict=True)
    if not path.is_relative_to(root) or not path.is_file():
        raise ValueError("File outside series")
    return path


def open_video(path):
    return av.open(str(path), format="mov", options={"protocol_whitelist": "file,pipe"})


def tiles(frame):
    # Keep proportions. Overlap tiles so a face crossing the middle remains visible.
    scale = SIDE / min(frame.width, frame.height)
    w, h = round(frame.width * scale), round(frame.height * scale)
    if max(w, h) > 4 * SIDE:
        raise ValueError("Unsupported aspect ratio")
    pixels = frame.reformat(width=w, height=h, format="rgb24").to_ndarray()
    for shift in np.linspace(0, max(w, h) - SIDE, math.ceil(max(w, h) / SIDE), dtype=int):
        x, y = (shift, 0) if w > h else (0, shift)
        yield pixels[y:y + SIDE, x:x + SIDE], (x, y, w, h)


class Appearance:
    def __init__(self, model):
        if digest(model) != MODEL_SHA256:
            raise ValueError("Expected the pinned DINOv2-small ONNX weights")
        options = ort.SessionOptions()
        options.intra_op_num_threads = 4
        self.session = ort.InferenceSession(str(model), options, providers=["CPUExecutionProvider"])

    def encode(self, tile):
        image = (tile.astype(np.float32) / 255 - MEAN) / STD
        hidden = self.session.run(["last_hidden_state"], {"pixel_values": image.transpose(2, 0, 1)[None]})[0]
        patches = hidden[0, 1:]
        return patches / np.maximum(np.linalg.norm(patches, axis=1, keepdims=True), 1e-8)

    def reference(self, root, item):
        path = local(root, item["image"])
        if path.suffix.lower() not in {".jpg", ".jpeg", ".png", ".webp"} or digest(path) != item["sha256"]:
            raise ValueError("Invalid or changed reference")
        left, top, right, bottom = item["box"]
        if not (0 <= left < right <= 1 and 0 <= top < bottom <= 1):
            raise ValueError("Invalid reference box")
        with av.open(str(path), options={"protocol_whitelist": "file,pipe"}) as source:
            frame = next(source.decode(video=0))
            rgb = frame.to_ndarray(format="rgb24")
        region = rgb[int(top * frame.height):round(bottom * frame.height),
                     int(left * frame.width):round(right * frame.width)]
        if min(region.shape[:2]) < 24:
            raise ValueError("Reference too small")
        crop = av.VideoFrame.from_ndarray(np.ascontiguousarray(region), format="rgb24")
        square = crop.reformat(width=SIDE, height=SIDE, format="rgb24").to_ndarray()
        # Discard border and background. Average neighbouring tokens to reduce texture-only matches.
        grid = self.encode(square).reshape(GRID, GRID, -1)[2:-2, 2:-2]
        groups = grid.reshape(4, 3, 4, 3, -1).mean(axis=(1, 3)).reshape(16, -1)
        return groups / np.maximum(np.linalg.norm(groups, axis=1, keepdims=True), 1e-8)

    def inspect(self, frame, bank, refs):
        matches = {}
        for tile, transform in tiles(frame):
            similarities = self.encode(tile) @ bank.T
            fields = np.stack([support(similarities[:, i:i + 16]) for i in range(0, len(bank), 16)])
            for label, candidate in compete(fields, refs, transform).items():
                if label not in matches or matches[label]["score"] < candidate["score"]:
                    matches[label] = candidate
        return matches


def compete(fields, refs, transform):
    """Compare each candidate with all other characters at the same position."""
    x, y, w, h = transform
    result = {}
    for index, ref in enumerate(refs):
        field = fields[index]
        label = ref["character"]
        i, j = np.unravel_index(field.argmax(), field.shape)
        score = round(float(field[i, j]), 4)
        if label in result and result[label]["score"] >= score:
            continue
        other = [fields[k, i, j] for k, item in enumerate(refs) if item["character"] != label]
        margin = round(score - float(max(other)), 4) if other else None
        center = [round(float((x + (j + 2) * SIDE / GRID) / w), 3),
                  round(float((y + (i + 2) * SIDE / GRID) / h), 3)]
        result[label] = {"reference": index, "score": score, "center": center, "margin": margin}
    return result


def classify(matches, refs):
    # The same patch cannot identify two characters. Leave weak/ambiguous evidence unresolved.
    for label, hit in matches.items():
        competitors = [row["score"] for other, row in matches.items() if other != label
                       and math.dist(row["center"], hit["center"]) < .15]
        minimum = .70 if refs[hit["reference"]]["kind"] == "face" else .60
        if hit["score"] < minimum:
            hit["status"] = "weak"
        elif ((hit["margin"] is not None and hit["margin"] < .03)
              or (competitors and hit["score"] - max(competitors) < .03)):
            hit["status"] = "ambiguous"
        else:
            hit["status"] = "candidate"
    return matches


def stability(samples, refs):
    summaries = []
    for label in dict.fromkeys(ref["character"] for ref in refs):
        hits = [(sample["frame_ms"], sample["matches"][label]) for sample in samples]
        seen = [(t, hit) for t, hit in hits if hit["status"] == "candidate"]
        # Compare only sustained changes within a nearby region. Cuts and occlusion still need review.
        drops = []
        for i in range(2, len(hits) - 1):
            before = hits[i - 2:i]
            after = hits[i:i + 2]
            if not all(row["status"] == "candidate" for _, row in before):
                continue
            if any(math.dist(row["center"], before[-1][1]["center"]) > .16 for _, row in after):
                continue
            delta = min(row["score"] for _, row in before) - max(row["score"] for _, row in after)
            if delta >= .12:
                drops.append({"frame_ms": after[0][0], "drop": round(delta, 4)})
        best = max(seen, key=lambda pair: pair[1]["score"]) if seen else None
        summaries.append({"character": label, "candidate_frames": len(seen),
                          "ambiguous_frames": sum(hit["status"] == "ambiguous" for _, hit in hits),
                          "best_ms": best[0] if best else None,
                          "kind": refs[best[1]["reference"]]["kind"] if best else None,
                          "review": drops})
    return summaries


def support(similarities):
    """Require several spatially neighbouring video patches and distinct parts of the reference."""
    windows = np.lib.stride_tricks.sliding_window_view(
        similarities.reshape(GRID, GRID, 16), (4, 4), axis=(0, 1))
    parts = windows.max(axis=(3, 4))
    pixels = windows.max(axis=2).reshape(GRID - 3, GRID - 3, 16)
    scores = (np.partition(parts, 6, axis=2)[:, :, 6:].mean(axis=2)
              + np.partition(pixels, 10, axis=2)[:, :, 10:].mean(axis=2)) / 2
    return scores


def appearances(path, engine, refs, bank, interval):
    samples = []
    with open_video(path) as source:
        stream = source.streams.video[0]
        stream.thread_count = 2
        origin = None
        target = 0
        for frame in source.decode(stream):
            if frame.pts is None:
                raise ValueError("Video has no playback timestamp")
            if origin is None:
                origin = frame.time
            ms = round((frame.time - origin) * 1000)
            if ms < target:
                continue
            if ms > 600000:
                raise ValueError("Clip longer than ten minutes")
            target = (ms // interval + 1) * interval
            best = classify(engine.inspect(frame, bank, refs), refs)
            samples.append({"frame_ms": ms, "matches": best})
    if not samples:
        raise ValueError("No decoded video")
    return origin, samples


def soundtrack(path, origin):
    with open_video(path) as source:
        if not source.streams.audio:
            return None
        resampler = av.AudioResampler(format="fltp", layout="mono", rate=RATE)
        chunks = []
        position = 0
        for packet in source.demux(audio=0):
            for frame in packet.decode():
                for part in resampler.resample(frame):
                    start = round((part.time - origin) * RATE) if part.pts is not None else position
                    pcm = part.to_ndarray()[0]
                    if start + len(pcm) > RATE * 610:
                        raise ValueError("Audio exceeds archive limits")
                    if start > position:
                        chunks.append(np.zeros(start - position, dtype=np.float32))
                    chunks.append(pcm[max(0, position - start):])
                    position = max(position, start + len(pcm))
        for part in resampler.resample(None):
            chunks.append(part.to_ndarray()[0])
        return np.concatenate(chunks) if chunks else np.empty(0, dtype=np.float32)


def pitch(block):
    """Normalised autocorrelation, first strong local peak in the 65–500 Hz range."""
    signal = block.astype(np.float64) - block.mean()
    energy = np.cumsum(signal * signal)
    if energy[-1] / len(signal) < 1e-6:
        return None
    lag = np.arange(30, 249)
    corr = np.correlate(signal, signal, mode="full")[len(signal) - 1 + lag]
    power = energy[-1 - lag] * (energy[-1] - energy[lag - 1])
    corr /= np.sqrt(np.maximum(power, 1e-12))
    peaks = np.flatnonzero((corr[1:-1] > corr[:-2]) & (corr[1:-1] >= corr[2:])) + 1
    peaks = peaks[(lag[peaks] >= 32) & (lag[peaks] <= 246)]
    if not len(peaks):
        return None
    strong = peaks[corr[peaks] >= max(.60, .90 * corr[peaks].max())]
    if not len(strong):
        return None
    k = strong[0]
    a, b, c = corr[k - 1:k + 2]
    offset = .5 * (a - c) / (a - 2 * b + c)
    return float(RATE / (lag[k] + offset))


def contour(samples, start, end):
    track = []
    for offset in range(start, end - 799, 320):
        window = samples[offset:offset + 800]
        hz = pitch(window)
        if hz:
            track.append([round((offset + 400) / 16), round(hz, 1),
                          round(10 * math.log10(float(np.mean(window ** 2))), 1)])
    result = {"start_ms": round(start / 16), "end_ms": round(end / 16), "voiced": track,
              "direction": None}
    if len(track) < 9 or len(track) * 320 < (end - start) * .2:
        return result
    time, f0, db = np.asarray(track).T
    foreground = db >= np.percentile(db, 90) - 20
    time, f0, db = time[foreground], f0[foreground], db[foreground]
    if len(time) < 9:
        return result
    semitones = 12 * np.log2(f0)
    result.update(median_hz=round(float(np.median(f0)), 1),
                  span_st=round(float(np.ptp(np.percentile(semitones, [10, 90]))), 1),
                  dynamics_db=round(float(np.ptp(np.percentile(db, [10, 90]))), 1))
    # Only compare the last voiced phrase. A speaker change or pitch octave jump is ambiguous.
    boundary = np.flatnonzero((np.diff(time) > 160) | (np.abs(np.diff(semitones)) > 7))
    tail = semitones[boundary[-1] + 1 if len(boundary) else 0:][-20:]
    if len(tail) >= 8 and end / 16 - time[-1] <= 300:
        change = float(np.median(tail[-3:]) - np.median(tail[:3]))
        result.update(end_delta_st=round(change, 1),
                      direction="rising" if change >= 2 else "falling" if change <= -2 else "level")
    return result


def speech_support(segment, words):
    # Never use a musical tone or an impact on its own to assess a spoken line.
    supported = [word for word in words if word["probability"] >= .75
                 and any(c.isalnum() for c in word["text"])
                 and min(word["end_ms"], segment["end_ms"]) - max(word["start_ms"], segment["start_ms"]) >= 60]
    segment["word_count"] = len(supported)
    segment["words"] = supported
    segment["intonation"] = segment["direction"] if supported else None


def delivery(samples, recognizer=None, language=None):
    if samples is None:
        return {"status": "no_audio", "segments": []}
    if len(samples) == 0:
        raise ValueError("Audio stream is empty")
    options = VadOptions(min_speech_duration_ms=180, min_silence_duration_ms=240, speech_pad_ms=50)
    spans = get_speech_timestamps(samples, options)
    segments = [contour(samples, item["start"], item["end"]) for item in spans]
    status = "speech_candidate" if spans else "no_speech_detected"
    if recognizer is not None and spans:
        helpers = runpy.run_path(str(Path(__file__).with_name("transcribe-take.py")))
        decoded, info = recognizer.transcribe(samples, language=language, beam_size=5, word_timestamps=True,
                                              condition_on_previous_text=False)
        words = helpers["recognized_words"](decoded, 0, len(samples) // 16)
        additions = helpers["recheck_gaps"](recognizer, samples, info.language, words)
        evidence = sorted(words + additions, key=lambda word: word["start_ms"])
        for segment in segments:
            speech_support(segment, evidence)
        status = "words_detected" if any(s["word_count"] for s in segments) else "unconfirmed_audio"
    return {"status": status, "segments": segments}


def fingerprint(model_dir, language, interval):
    resources = [Path(__file__), Path(__file__).with_name("transcribe-take.py")]
    if model_dir:
        resources.extend(sorted(p for p in model_dir.iterdir() if p.is_file()))
    inputs = {"files": [(p.name, digest(p)) for p in resources],
              "runtime": {k: importlib.metadata.version(k) for k in ("av", "onnxruntime", "numpy", "faster-whisper")},
              "language": language, "interval_ms": interval, "vision": MODEL_SHA256}
    return hashlib.sha256(json.dumps(inputs, sort_keys=True).encode()).hexdigest()


def cached_reports(path, signature):
    reports = {}
    if path:
        with path.open() as source:
            for line in source:
                row = json.loads(line)
                if row.get("signature") == signature:
                    reports[(row["series"], row["file"], row["media_sha256"])] = row
    return reports


def analyze(root, profile, model, interval, videos, signature, cached, recognizer=None, language=None):
    engine = Appearance(model)
    refs = profile["references"]
    if not refs or any(not item["character"] or item["kind"] not in {"face", "costume", "silhouette"}
                       for item in refs):
        raise ValueError("Expected labelled character references")
    bank = np.concatenate([engine.reference(root, item) for item in refs])
    for video in videos:
        path = local(root, video)
        checksum = digest(path)
        previous = cached.get((profile["series"], str(path.relative_to(root)), checksum))
        if previous and previous["references"] == refs:
            yield previous
            continue
        origin, samples = appearances(path, engine, refs, bank, interval)
        speech = delivery(soundtrack(path, origin), recognizer, language)
        if digest(path) != checksum:
            raise ValueError("Video changed during analysis")
        yield {"signature": signature, "media_sha256": checksum, "file": str(path.relative_to(root)), "series": profile["series"],
               "model_sha256": MODEL_SHA256, "interval_ms": interval, "references": refs,
               "samples": samples, "characters": stability(samples, refs), "delivery": speech}


def batches(root, profiles, videos):
    """Assign every selected file to exactly one isolated series or production variant."""
    selected = {local(root, path) for path in videos} if videos else {
        local(root, path) for path in root.rglob("*") if path.suffix.lower() == ".mp4"}
    if not selected:
        raise ValueError("No videos")
    assigned = set()
    result = []
    for profile in profiles:
        folder = (root / profile.get("root", ".")).resolve(strict=True)
        scope = (folder / profile.get("video_folder", ".")).resolve(strict=True)
        if not folder.is_relative_to(root) or not scope.is_relative_to(folder) or not scope.is_dir():
            raise ValueError("Invalid series folder")
        group = {video for video in selected if video.is_relative_to(scope)}
        if assigned & group:
            raise ValueError("Overlapping series folders")
        assigned.update(group)
        if group:
            result.append((folder, profile, sorted(path.relative_to(folder) for path in group)))
    if assigned != selected:
        raise ValueError("Missing series profile for " + str(min(selected - assigned)))
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--root", type=Path, required=True)
    parser.add_argument("--cast", type=Path, required=True)
    parser.add_argument("--model", type=Path, required=True)
    parser.add_argument("--reuse", type=Path, help="Previous complete JSONL from this archive")
    parser.add_argument("--model-dir", type=Path, help="Optional local faster-whisper model to verify speech")
    parser.add_argument("--language", help="Language code for the local speech model")
    parser.add_argument("--interval", type=int, default=500)
    parser.add_argument("videos", nargs="*", help="Relative to series root, defaults to every MP4")
    args = parser.parse_args()
    if not 100 <= args.interval <= 2000:
        parser.error("Expected 100–2000 ms sampling interval")
    root = args.root.resolve(strict=True)
    profile = json.loads(args.cast.read_text())
    groups = batches(root, profile if isinstance(profile, list) else [profile], args.videos)
    signature = fingerprint(args.model_dir, args.language, args.interval)
    cached = cached_reports(args.reuse, signature)
    recognizer = None
    if args.model_dir:
        recognizer = WhisperModel(str(args.model_dir.resolve(strict=True)), device="cpu", compute_type="int8",
                                  cpu_threads=4, local_files_only=True)
    for folder, cast, videos in groups:
        for report in analyze(folder, cast, args.model, args.interval, videos, signature, cached,
                              recognizer, args.language):
            print(json.dumps(report, ensure_ascii=False, allow_nan=False), flush=True)


if __name__ == "__main__":
    main()
