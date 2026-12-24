"""Collect local picture, cast, delivery and continuity evidence for archive review."""
import argparse
import json
import os
import subprocess
from pathlib import Path

import cv2 as cv
import numpy as np

import inspect_continuity
import inspect_motion
from inspect_performance import (Appearance, appearances, batches, delivery, digest, local,
                                 open_video, soundtrack, speech_support, stability)
from repair_region import find_regions


def picture(path):
    """Compare equal two-second windows, not the cut rate of a shot to a full episode."""
    previous = None
    rows = []
    with open_video(path) as source:
        next_ms = 0
        for frame in source.decode(video=0):
            ms = round(frame.time * 1000)
            if ms < next_ms:
                continue
            next_ms = (ms // 250 + 1) * 250
            pixels = frame.reformat(width=144, height=256, format="gray").to_ndarray()
            delta = float(cv.absdiff(previous, pixels).mean()) if previous is not None else None
            rows.append((ms, delta, float(pixels.std()), float(cv.Laplacian(pixels, cv.CV_32F).var())))
            previous = pixels
    windows = []
    for i in range(0, len(rows), 8):
        sample = rows[i:i+8]
        changes = [row[1] for row in sample if row[1] is not None]
        if len(changes) < 3:
            continue
        windows.append({"ms": sample[0][0], "movement": round(float(np.median(changes)), 3),
                        "contrast": round(float(np.median([row[2] for row in sample])), 3),
                        "detail": round(float(np.median([row[3] for row in sample])), 3)})
    return windows


def records(file):
    with file.open() as stream:
        for line in stream:
            yield json.loads(line)


def references(root, manifest):
    for entry in records(manifest):
        path = local(root, entry["file"])
        if digest(path) != entry["media_sha256"]:
            raise ValueError("Stale benchmark")
        yield {"reference": str(path.relative_to(root)), "media_sha256": entry["media_sha256"],
               "picture": picture(path), "face_ratio": entry["face_samples"] / entry["sample_count"],
               "speech": delivery(soundtrack(path, 0))["segments"]}


def metrics(path):
    result = subprocess.run(["php", "artisan", "quality:archive", "--no-interaction", str(path.resolve())],
                            cwd=Path(__file__).resolve().parents[2], env=dict(os.environ, CACHE_STORE="array"),
                            capture_output=True, check=True, timeout=180)
    row = json.loads(result.stdout)
    if row["media_sha256"] != digest(path):
        raise ValueError("Wrong inspection")
    return row["metrics"]


def variant_words(report, original):
    if original:
        return report["source_review"].get("full_mix_words", [])
    transcript = report.get("transcript", {})
    if not report.get("media_sha256") or transcript.get("media_sha256") != report["media_sha256"]:
        raise ValueError("Wrong dialogue clock")
    return transcript["words"]


def fresh(path, profile, bank, appearance, engine, words):
    refs = profile["references"]
    origin, samples = appearances(path, appearance, refs, bank, 500)
    voice = delivery(soundtrack(path, origin))
    for segment in voice["segments"]:
        speech_support(segment, words)
    row = {"references": refs, "samples": samples, "delivery": voice}
    activity = inspect_continuity.inspect(path, row, engine)
    activity["deformations"] = list(find_regions(path, deformation=True))
    return stability(samples, refs), activity, inspect_motion.inspect(path, engine), metrics(path)


def archive(args):
    root = args.root.resolve(strict=True)
    profiles = json.loads(args.cast.read_text())
    cache = args.cache
    reports = {k: {r["media_sha256"]: r for r in records(cache / (k + ".jsonl"))}
               for k in ("performance", "release-continuity", "motion", "checks")} if cache else {}
    timing = {r["file"]: r for r in records(args.timing / "results.jsonl")}
    appearance = Appearance(args.appearance)
    with inspect_motion.detector(args.landmarks) as engine:
        for folder, profile, files in batches(root, profiles, []):
            bank = None
            for relative in files:
                source = local(folder, relative)
                key = str(source.relative_to(root))
                report = timing.pop(key)
                if report["series"] != profile["series"] or report["source_sha256"] != digest(source):
                    raise ValueError("Foreign timing report")
                variants = [(source, report["source_sha256"])]
                if report["status"] == "preview":
                    variants.append((local(args.timing.resolve(), key), report["media_sha256"]))
                for path, sha in variants:
                    if digest(path) != sha:
                        raise ValueError("Stale media")
                    if path == source and reports and all(sha in rows for rows in reports.values()):
                        prior = reports["performance"][sha]
                        if (prior["series"] != profile["series"]
                                or inspect_continuity.validated(root, {prior["series"]: profile}, prior) != path):
                            raise ValueError("Foreign cast")
                        cast = prior["characters"]
                        continuity = reports["release-continuity"][sha]
                        if continuity["file"] != prior["file"] or continuity["series"] != prior["series"]:
                            raise ValueError("Foreign continuity")
                        motion = reports["motion"][sha]
                        measured = reports["checks"][sha]["metrics"]
                    else:
                        if bank is None:
                            bank = np.concatenate([appearance.reference(folder, ref) for ref in profile["references"]])
                        cast, continuity, motion, measured = fresh(
                            path, profile, bank, appearance, engine, variant_words(report, path == source))
                    windows = picture(path)
                    if digest(path) != sha:
                        raise ValueError("Media changed during measurement")
                    yield {"file": key, "series": profile["series"], "media_sha256": sha,
                           "variant": "original" if path == source else "cut", "picture": windows,
                           "cast": cast, "continuity": continuity, "metrics": measured,
                           "flash_candidates": motion["flash_candidates"],
                           "face_ratio": motion["face_samples"] / motion["sample_count"]}
    if timing:
        raise ValueError("Timing entries outside archive")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("root", type=Path)
    parser.add_argument("--references", type=Path)
    for key in ("cast", "timing", "appearance", "landmarks", "cache"):
        parser.add_argument("--" + key, type=Path)
    args = parser.parse_args()
    if not args.references and not all((args.cast, args.timing, args.appearance, args.landmarks)):
        parser.error("Archive mode requires --cast --timing --appearance --landmarks")
    rows = references(args.root.resolve(), args.references) if args.references else archive(args)
    for row in rows:
        print(json.dumps(row, ensure_ascii=False), flush=True)


if __name__ == "__main__":
    main()
