"""Local mouth motion and transient picture checks. Takes the JSONL from quality:archive."""

import argparse
import json
import math
from pathlib import Path

import numpy as np

from inspect_performance import delivery, digest, open_video, soundtrack

FACE_MODEL = "64184e229b263107bc2b804c6625db1341ff2bb731874b0bcc2fe6544e0bc9ff"


def detector(model):
    import mediapipe as mp

    if digest(model) != FACE_MODEL:
        raise ValueError("Expected Face Landmarker float16 v1")
    vision = mp.tasks.vision
    return vision.FaceLandmarker.create_from_options(vision.FaceLandmarkerOptions(
        base_options=mp.tasks.BaseOptions(model_asset_path=str(model)), num_faces=5,
        min_face_detection_confidence=.2, min_face_presence_confidence=.3))


def mouths(engine, frame):
    import mediapipe as mp

    # A square crop retains detail on portrait footage. Fall back to the full shot.
    rgb = frame.to_ndarray(format="rgb24")
    h, w = rgb.shape[:2]
    for view in ([rgb[:w], rgb] if h > w * 1.3 else [rgb]):
        image = mp.Image(image_format=mp.ImageFormat.SRGB, data=view)
        found = []
        for face in engine.detect(image).face_landmarks:
            def point(index):
                return np.array([face[index].x * w, face[index].y * len(view)])
            scale = np.linalg.norm(point(10) - point(152))
            x, y = (point(13) + point(14)) / 2
            if scale >= 50 and 0 < x < w and 0 < y < len(view):
                found.append((float(x), float(y), float(scale), float(np.linalg.norm(point(13)-point(14))/scale)))
        if found:
            return found
    return []


def track_samples(samples, cuts):
    tracks = []
    for ms, faces in samples:
        used = set()
        for x, y, size, gap in faces:
            candidates = []
            for i, track in enumerate(tracks):
                last, px, py, scale, _ = track[-1]
                if i in used or ms-last > 350 or any(last < cut <= ms for cut in cuts):
                    continue
                distance = math.hypot(x-px, y-py) / scale
                if distance < .24 and .7 < size/scale < 1.4:
                    candidates.append((distance, i))
            if candidates:
                index = min(candidates)[1]
            else:
                index = len(tracks)
                tracks.append([])
            tracks[index].append((ms, x, y, size, gap))
            used.add(index)
    return tracks


def assess(samples, cuts, speech):
    tracks = track_samples(samples, cuts)
    lines, pauses = [], []
    for segment in speech:
        start, end = segment["start_ms"], segment["end_ms"]
        visible, moving = [], []
        for i, track in enumerate(tracks):
            values = [gap for ms, _, _, _, gap in track if start <= ms < end]
            if len(values) >= max(3, (end-start) / 200):
                visible.append(i)
                if np.ptp(values) >= .035:
                    moving.append(i)
        status = "inconclusive"
        if len(moving) > 1:
            status = "multiple_moving_mouths"
        elif moving:
            status = "motion_during_voice"
        elif visible:
            status = "check_static_mouth"
        lines.append({"start_ms": start, "end_ms": end, "status": status, "moving_tracks": moving,
                      "visible_tracks": visible})
    for i, track in enumerate(tracks):
        for j, (ms, x, y, _, gap) in enumerate(track):
            if gap < .04 or any(s["start_ms"]-180 <= ms <= s["end_ms"]+180 for s in speech):
                continue
            nearby = [v for v in track[max(0, j-5):j+6] if abs(v[0]-ms) <= 550]
            if sum(v[4] >= .035 for v in nearby) < 2 or min(v[4] for v in nearby) > gap-.025:
                continue
            if pauses and pauses[-1]["track"] == i and ms - pauses[-1]["end_ms"] <= 400:
                pauses[-1]["end_ms"] = ms
            else:
                pauses.append({"track": i, "start_ms": ms, "end_ms": ms, "mouth_px": [round(x), round(y)]})
    return lines, pauses


def blink(left, current, right):
    # A single bad frame must depart from both neighbors, which must agree.
    if np.mean(np.abs(current-left)) < 35 or np.mean(np.abs(current-right)) < 35:
        return False
    return bool(np.mean(np.abs(left-right)) < 5 and np.std(current) < 4
                and (np.mean(current) < 12 or np.mean(current) > 243))


def inspect(path, engine):
    samples, cuts, flashes = [], [], []
    previous = older = None
    last_sample = -1000
    with open_video(path) as source:
        stream = source.streams.video[0]
        if stream.start_time != 0 or not stream.duration or stream.duration * stream.time_base > 600:
            raise ValueError("Expected zero-based short video")
        for index, frame in enumerate(source.decode(video=0)):
            ms = round(frame.time * 1000)
            gray = frame.reformat(width=96, height=96, format="gray").to_ndarray().astype(np.int16)
            if previous is not None and np.mean(np.abs(gray-previous)) > 28:
                cuts.append(ms)
                if older is not None and blink(older, previous, gray):
                    flashes.append({"frame": index-1, "time_ms": last_ms})
            if ms - last_sample >= 100:
                samples.append((ms, mouths(engine, frame)))
                last_sample = ms
            older, previous, last_ms = previous, gray, ms
    audio = soundtrack(path, 0)
    voice = delivery(audio)
    lines, pauses = assess(samples, cuts, voice["segments"])
    return {"audio": voice["status"], "speech": lines, "mouth_without_voice": pauses if audio is not None else [],
            "sample_count": len(samples), "face_samples": sum(bool(faces) for _, faces in samples),
            "flash_candidates": flashes, "cuts_ms": cuts}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("manifest", type=Path)
    parser.add_argument("--root", type=Path, required=True)
    parser.add_argument("--model", type=Path, required=True)
    args = parser.parse_args()
    root = args.root.resolve(strict=True)
    with detector(args.model) as engine, args.manifest.open() as manifest:
        for line in manifest:
            item = json.loads(line)
            path = (root / item["file"]).resolve()
            row = {"file": str(path), "media_sha256": item["media_sha256"]}
            try:
                if not path.is_relative_to(root) or not path.is_file() or digest(path) != item["media_sha256"]:
                    raise ValueError("Missing, foreign or stale file")
                row.update(inspect(path, engine))
            except (OSError, ValueError) as error:
                row["error"] = str(error)
            print(json.dumps(row, ensure_ascii=False), flush=True)


if __name__ == "__main__":
    main()
