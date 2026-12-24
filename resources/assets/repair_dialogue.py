"""Make a local MP4 preview from a quality:archive JSON report. No provider calls.

python resources/assets/repair_dialogue.py take.mp4 report.json preview.mp4 --model-dir LOCAL_WHISPER --language en
For timing corrections supply --retime and --bed with the synchronized non-dialogue mix (PCM16 WAV).
"""

import argparse
import hashlib
import json
import os
import runpy
import tempfile
import wave
from fractions import Fraction
from pathlib import Path

import av
import numpy as np
from faster_whisper import WhisperModel

from inspect_performance import delivery, digest, open_video, soundtrack

asr = runpy.run_path(str(Path(__file__).with_name("transcribe-take.py")))


def decode(path):
    with open_video(path) as source:
        if len(source.streams) != 2 or len(source.streams.audio) != 1 or len(source.streams.video) != 1:
            raise ValueError("Expected one audio and one video track")
        audio, video = source.streams.audio[0], source.streams.video[0]
        rate = audio.codec_context.rate
        if (audio.start_time != 0 or video.start_time != 0 or rate not in (44100, 48000)
                or audio.codec_context.layout.name not in ("mono", "stereo") or not audio.duration):
            raise ValueError("Unsupported track layout or clock")
        size = round(audio.duration * audio.time_base * rate)
        if not 0 < size <= 120 * rate:
            raise ValueError("Expected a short take")
        pcm = np.empty((audio.codec_context.channels, size), dtype=np.float32)
        position = 0
        for frame in source.decode(audio=0):
            if (frame.format.name != "fltp" or frame.sample_rate != rate or frame.pts is None
                    or round(frame.pts * frame.time_base * rate) != position or position >= size):
                raise ValueError("Unsupported or discontinuous audio")
            count = min(frame.samples, size - position)
            pcm[:, position:position + count] = frame.to_ndarray()[:, :count]
            position += count
        if position != size or not np.isfinite(pcm).all():
            raise ValueError("Incomplete audio")
        return pcm, rate


def read_bed(path, shape, rate):
    with wave.open(str(path), "rb") as wav:
        if (wav.getnchannels(), wav.getnframes(), wav.getframerate(), wav.getsampwidth()) != (*shape, rate, 2):
            raise ValueError("Background must match source channels, length and sample rate")
        return np.frombuffer(wav.readframes(shape[1]), "<i2").reshape(-1, shape[0]).T / np.float32(32768)


def evidence(path, model, language):
    samples = soundtrack(path, 0)
    spans = delivery(samples)["segments"]
    decoded, info = model.transcribe(samples, language=language, beam_size=5, word_timestamps=True,
                                     condition_on_previous_text=False)
    words = asr["recognized_words"](decoded, 0, len(samples) // 16)
    words += asr["recheck_gaps"](model, samples, info.language, words)
    words.sort(key=lambda w: w["start_ms"])
    for span in spans:
        span["words"] = [w for w in words if w["end_ms"] > span["start_ms"] and w["start_ms"] < span["end_ms"]]
    return spans, words


def token(word):
    return asr["word_key"](word["text"])


def match(spans, start, end):
    hits = [i for i, s in enumerate(spans) if s["start_ms"] < end and s["end_ms"] > start]
    if len(hits) != 1:
        raise ValueError("Speech is missing or not isolated")
    i = hits[0]
    s = spans[i]
    if not s["words"] or max(abs(s["start_ms"] - start), abs(s["end_ms"] - end)) > 450:
        raise ValueError("Uncertain speech boundaries")
    return i


def edits(report, spans, retime):
    inspection = report["inspection"]
    if inspection["media_sha256"] != report["media_sha256"]:
        raise ValueError("Inspection belongs to another take")
    if not inspection["speech_evidence"]["gaps_rechecked"]:
        raise ValueError("Recheck gaps first")
    operations = {}
    for item in report["quality"]["repair_suggestions"]:
        repeat = item["method"] == "replace_audio" and item["reason"] == "repeated_word"
        if not repeat and not (retime and item["method"] == "retime_dialogue"):
            continue
        start, end = item["start_ms"], item["end_ms"]
        i = match(spans, start, end)
        if i in operations:
            raise ValueError("Conflicting edits")
        span = spans[i]
        if repeat:
            duplicate = inspection["dialogue_repetitions"][item["repetition_index"]]
            key = asr["word_key"](duplicate["word"])
            if (not key or (start, end) != (duplicate["start_ms"], duplicate["end_ms"])
                    or duplicate["probability"] < .75 or end - start > 1000
                    or not i or not spans[i-1]["words"] or token(spans[i-1]["words"][-1]) != key
                    or [token(w) for w in span["words"]] != [key] or span["words"][0]["probability"] < .75
                    or start - span["start_ms"] > 120 or span["end_ms"] - end > 120):
                raise ValueError("Duplicate not independently confirmed")
            operations[i] = None
        else:
            line = next((s for s in inspection["dialogue_timing"] if s["line"] == item["line"]), None)
            target = item["target_start_ms"]
            if (not line or line["status"] != "outside_window"
                    or (start, end, target, item["target_end_ms"]) !=
                    (line["observed_start_ms"], line["observed_end_ms"], line["planned_start_ms"], line["planned_end_ms"])
                    or target + span["end_ms"] - span["start_ms"] > item["target_end_ms"]):
                raise ValueError("Timing cannot be corrected without changing the performance")
            operations[i] = target
    if not operations:
        raise ValueError("No isolated duplicate. Timing edits require a synchronized background")
    starts = [operations.get(i, s["start_ms"]) for i, s in enumerate(spans) if operations.get(i, True) is not None]
    if starts != sorted(starts):
        raise ValueError("Edit would reorder speakers")
    return operations


def room_tone(pcm, rate, spans, count):
    # Join two halves of a quiet pause with an overlap, never sample a speech region.
    fade = rate // 25
    length = (count + fade + 1) // 2
    for end in range(pcm.shape[1], length, -rate // 100):
        start = end - length
        if any(start < (s["end_ms"] + 200) * rate / 1000 and end > (s["start_ms"] - 200) * rate / 1000
               for s in spans):
            continue
        part = pcm[:, start:end]
        if np.max(np.abs(part)) < .003:
            weight = np.linspace(0, 1, fade, dtype=np.float32)
            overlap = part[:, -fade:] * (1-weight) + part[:, :fade] * weight
            return np.concatenate((part[:, :-fade], overlap, part[:, fade:]), axis=1)[:, :count]
    raise ValueError("No quiet background. Supply a synchronized bed")


def render(pcm, rate, spans, operations, bed):
    result = pcm.copy()
    fade = rate // 25
    active = np.zeros(pcm.shape[1], dtype=bool)
    occupied = active.copy()
    moves = []
    for i, span in enumerate(spans):
        left = round((span["start_ms"] - 50) * rate / 1000)
        right = round((span["end_ms"] + 120) * rate / 1000)
        if i not in operations:
            occupied[max(0, left):right] = True
            if active[max(0, left):right].any():
                raise ValueError("Adjacent speech")
            continue
        if left < 0 or right > pcm.shape[1] or active[left:right].any() or occupied[left:right].any():
            raise ValueError("Unsafe speech boundaries")
        active[left:right] = True
        original = pcm[:, left:right]
        if bed is None:
            if operations[i] is not None or np.max(np.abs(original[:, :fade])) > .01 or np.max(np.abs(original[:, -fade:])) > .02:
                raise ValueError("Background not quiet enough")
            background = room_tone(pcm, rate, spans, right-left)
        else:
            background = bed[:, left:right]
        voice = original - background
        ramp = np.linspace(0, 1, fade, dtype=np.float32)
        voice[:, :fade] *= ramp
        voice[:, -fade:] *= ramp[::-1]
        result[:, left:right] -= voice
        if operations[i] is not None:
            moves.append((round((operations[i]-50)*rate/1000), voice))
    if bed is not None:
        for span in spans:
            active[max(0, round((span["start_ms"] - 50)*rate/1000)):round((span["end_ms"]+120)*rate/1000)] = True
        if active.all() or np.max(np.abs(pcm[:, ~active] - bed[:, ~active])) > .025:
            raise ValueError("Background does not match pauses")
    for left, voice in moves:
        right = left + voice.shape[1]
        if left < 0 or right > pcm.shape[1] or occupied[left:right].any():
            raise ValueError("Destination crosses speech or media boundary")
        occupied[left:right] = True
        result[:, left:right] += voice
        if np.max(np.abs(result[:, left:right])) > 1:
            raise ValueError("Mix would clip")
    return result


def video_digest(path):
    signature = hashlib.sha256()
    with open_video(path) as source:
        for packet in source.demux(video=0):
            if packet.size:
                signature.update(str((packet.pts, packet.dts, packet.duration, packet.time_base)).encode())
                signature.update(bytes(packet))
    return signature.digest()


def mux(path, output, pcm, rate):
    with open_video(path) as source, av.open(str(output), "w", format="mp4") as dest:
        video = dest.add_stream_from_template(source.streams.video[0])
        audio = dest.add_stream("aac", rate=rate)
        audio.codec_context.layout = {1: "mono", 2: "stereo"}[len(pcm)]
        audio.codec_context.bit_rate = 192000
        for packet in source.demux(video=0):
            if packet.size:
                packet.stream = video
                dest.mux(packet)
        for offset in range(0, pcm.shape[1], 1024):
            frame = av.AudioFrame.from_ndarray(np.ascontiguousarray(pcm[:, offset:offset+1024]),
                                               format="fltp", layout=audio.codec_context.layout.name)
            frame.sample_rate, frame.time_base, frame.pts = rate, Fraction(1, rate), offset
            dest.mux(audio.encode(frame))
        dest.mux(audio.encode(None))


def verify(before, after, operations, words, decoded):
    expected = [w for w in words if not any(w in before[i]["words"] for i, t in operations.items() if t is None)]
    if [token(w) for w in expected] != [token(w) for w in decoded]:
        raise ValueError("Recognized words changed beyond requested edit")
    targets = [operations.get(i, s["start_ms"]) for i, s in enumerate(before) if operations.get(i, True) is not None]
    if len(targets) != len(after) or any(abs(t - s["start_ms"]) > 100 for t, s in zip(targets, after)):
        raise ValueError("Unexpected speech after edit")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("source", "report", "output"):
        parser.add_argument(name, type=Path)
    parser.add_argument("--model-dir", type=Path, required=True)
    parser.add_argument("--language")
    parser.add_argument("--bed", type=Path)
    parser.add_argument("--retime", action="store_true")
    args = parser.parse_args()
    if args.retime and not args.bed:
        parser.error("--retime requires --bed")
    report = json.loads(args.report.read_text())
    if digest(args.source) != report["media_sha256"] or args.output.exists() or args.output.suffix != ".mp4":
        raise ValueError("Expected matching source and unused MP4 destination")
    pcm, rate = decode(args.source)
    bed = read_bed(args.bed, pcm.shape, rate) if args.bed else None
    model = WhisperModel(str(args.model_dir.resolve(strict=True)), device="cpu", compute_type="int8",
                         cpu_threads=4, local_files_only=True)
    spans, words = evidence(args.source, model, args.language)
    operations = edits(report, spans, args.retime)
    result = render(pcm, rate, spans, operations, bed)
    with tempfile.TemporaryDirectory(dir=args.output.parent) as temp:
        preview = Path(temp) / "preview.mp4"
        mux(args.source, preview, result, rate)
        check, sample_rate = decode(preview)
        if sample_rate != rate or check.shape != pcm.shape or digest(args.source) != report["media_sha256"]:
            raise ValueError("Source or duration changed")
        if video_digest(args.source) != video_digest(preview):
            raise ValueError("Video packets or clock changed")
        after, decoded = evidence(preview, model, args.language)
        verify(spans, after, operations, words, decoded)
        os.link(preview, args.output)
    print(json.dumps({"status": "preview", "source_sha256": report["media_sha256"], "media_sha256": digest(args.output),
                      "edits": [{"start_ms": spans[i]["start_ms"], "end_ms": spans[i]["end_ms"],
                                 "target_ms": target} for i, target in operations.items()],
                      "transcript": {"words": decoded, "media_sha256": digest(args.output), "gaps_rechecked": True},
                      "lip_sync_checked": False}, ensure_ascii=False))


if __name__ == "__main__":
    main()
