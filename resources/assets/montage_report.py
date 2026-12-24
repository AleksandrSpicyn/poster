"""Finish an offline montage run with editorial comparison and non-mutating timing proposals."""

import argparse
import csv
import json
import os
import tempfile
from collections import Counter
from pathlib import Path

from faster_whisper import WhisperModel

from accept_dialogue import assess
from inspect_performance import digest, local
from natural_montage import prepare, validate_cues
from measure_art import archive, records
from retime_dialogue import checked_words, stretch
from review_art import review_archive
from review_dialogue import review


def proposal(row, lines):
    """Keep direction and dialogue unchanged. The alternate clock is never an approval."""
    if not lines or len(lines) != len(row["speech_ms"]) or len(row["before"]) != len(lines):
        raise ValueError("No one-to-one dialogue mapping")
    previous = 0
    planned = []
    for line, span, (start, end) in zip(lines, row["before"], row["speech_ms"], strict=True):
        if (not previous <= start < end <= row["timeline_ms"][-1][1]
                or end - start != span["end_ms"] - span["start_ms"]):
            raise ValueError("Invalid performance clock")
        planned.append(dict(line, start_ms=start, end_ms=end))
        previous = end
    return {"status": "proposal", "source_sha256": row["source_sha256"], "script_sha256": row["script_sha256"],
            "media_sha256": row["media_sha256"], "duration_ms": row["timeline_ms"][-1][1],
            "dialogue": planned, "script_dialogue": lines,
            "remaining_checks": row["timing_acceptance"].get("reason")}


def inspect_proposal(path, row, alternate, model):
    """Retest against the alternate times only. Keep the original verdict intact."""
    lines = alternate["dialogue"]
    if not prepare(lines, row["source_review"]) or row["source_review"]["unconfirmed_edge"]:
        return {"status": "review", "reason": "Resolve source words first"}
    with tempfile.TemporaryDirectory(dir=path.parent) as tmp:
        copy = Path(tmp) / "cut.mp4"
        os.link(path, copy)
        if digest(copy) != row["media_sha256"]:
            raise ValueError("Changed preview")
        post = review(copy, model, row["language"], lines, row["before"])
        try:
            words = checked_words(lines, post)
        except ValueError as error:
            return {"status": "review", "reason": str(error)}
        evidence = dict(media_sha256=row["media_sha256"], words=words, gaps_rechecked=True)
        decision = assess(copy, row["timeline_ms"], post, model, row["language"], stretch, lines, evidence)
        if digest(path) != row["media_sha256"]:
            raise ValueError("Changed preview during check")
        return {"status": "verified" if decision["status"] == "accepted" else "review",
                "reason": decision.get("reason"), "evidence": decision}


def summary(row, original, cut):
    if row["source_sha256"] != original["media_sha256"]:
        raise ValueError("Original review mismatch")
    entry = {"file": row["file"], "series": row["series"], "source_sha256": row["source_sha256"],
             "status": row["status"], "original": original["verdict"], "reason": row.get("reason"),
             "original_flags": sorted({i["reason"] for i in original["issues"]})}
    if row["status"] != "preview":
        return entry
    if not cut or row["media_sha256"] != cut["media_sha256"]:
        raise ValueError("Missing cut review")
    if not row["speech_correlation"] or len(row["speech_correlation"]) != len(row["before"]):
        raise ValueError("Missing speech verification")
    validate_cues(cut["sound_cues"])
    if (len(row["source_cues"]) != len(cut["sound_cues"])
            or any(c["status"] != "aligned" for c in cut["sound_cues"])):
        raise ValueError("Incomplete cue verification")
    return dict(entry, cut=cut["verdict"], media_sha256=row["media_sha256"],
                frames=row["verified_frames"], duration_ms=row["timeline_ms"][-1][1],
                timing=row["timing_acceptance"]["status"], reason=row["timing_acceptance"].get("reason"),
                speech_rate=1, min_correlation=min(row["speech_correlation"]),
                cue_offsets_before_ms=[s["delta_ms"] for s in row["source_cues"]],
                cue_offsets_after_ms=[s["delta_ms"] for s in cut["sound_cues"]],
                preserved_beats=row["preserved_beats"], cut_flags=sorted({i["reason"] for i in cut["issues"]}))


def export(args, reviews, folder):
    by_key = {(row["file"], row["variant"]): row for row in reviews}
    if len(by_key) != len(reviews):
        raise ValueError("Duplicate review")
    casts = {p["series"]: (args.root / p.get("root", ".")).resolve(strict=True) for p in json.loads(args.cast.read_text())}
    entries = []
    model = WhisperModel(str(args.model_dir), device="cpu", compute_type="int8", cpu_threads=4,
                         local_files_only=True) if args.model_dir else None
    for row in records(args.timing / "results.jsonl"):
        key = row["file"]
        item = summary(row, by_key.pop((key, "original")), by_key.pop((key, "cut"), None))
        if row["status"] == "preview":
            binding = row["binding"]
            script = local(casts[row["series"]], binding["script"])
            if digest(script) != row["script_sha256"]:
                raise ValueError("Changed script")
            plan = json.loads(script.read_text())
            for part in binding.get("selector", []):
                plan = plan[part]
            item["proposal"] = proposal(row, plan["dialogue"])
            if model:
                inspection = inspect_proposal(local(args.timing.resolve(), key), row, item["proposal"], model)
                item["proposal"]["inspection"] = inspection
                item["alternate_timing"] = inspection["status"]
                item["alternate_reason"] = inspection["reason"]
        entries.append(item)
    if by_key:
        raise ValueError("Unexpected review")
    for entry in entries:
        if "proposal" in entry:
            entry["resolved"] = sorted(set(entry["original_flags"]) - set(entry["cut_flags"]))
            entry["new_flags"] = sorted(set(entry["cut_flags"]) - set(entry["original_flags"]))
    overview = {"sources": len(entries), "outcomes": Counter(r["status"] for r in entries),
                "cut_decisions": Counter(r["cut"] for r in entries if "cut" in r),
                "alternate_timing": Counter(r["alternate_timing"] for r in entries if "alternate_timing" in r),
                "verified_frames": sum(r.get("frames", 0) for r in entries),
                "verified_lines": sum(len(r["proposal"]["dialogue"]) for r in entries if "proposal" in r),
                "by_series": {name: Counter(r["status"] for r in entries if r["series"] == name) for name in casts},
                "cut_flags": Counter(flag for r in entries for flag in r.get("cut_flags", [])),
                "aligned_cues": sum(len(r.get("cue_offsets_after_ms", [])) for r in entries)}
    (folder / "summary.json").write_text(json.dumps(overview, indent=2))
    with (folder / "comparison.jsonl").open("x") as stream:
        for item in entries:
            print(json.dumps(item, ensure_ascii=False), file=stream)
    columns = ["series", "file", "status", "original", "cut", "timing", "reason", "duration_ms", "frames",
               "speech_rate", "min_correlation", "cue_offsets_before_ms", "cue_offsets_after_ms", "original_flags", "cut_flags",
               "resolved", "new_flags", "alternate_timing", "alternate_reason"]
    with (folder / "comparison.csv").open("x", encoding="utf-8-sig", newline="") as stream:
        writer = csv.writer(stream, delimiter=";")
        writer.writerow(columns)
        for item in entries:
            cells = [str(item.get(k) or "") for k in columns]
            writer.writerow(["'" + v if v.lstrip().startswith(("=", "+", "-", "@")) else v for v in cells])
    return overview


def finish(args):
    target = args.timing / "editorial"
    if target.exists():
        raise ValueError("Editorial results already exist")
    with tempfile.TemporaryDirectory(dir=args.timing) as tmp:
        folder = Path(tmp) / "editorial"
        folder.mkdir()
        if not args.measurements:
            args.measurements = folder / "measurements.jsonl"
            with args.measurements.open("x") as stream:
                for row in archive(args):
                    print(json.dumps(row, ensure_ascii=False), file=stream, flush=True)
        reviews = review_archive(args)
        with (folder / "reviews.jsonl").open("x") as stream:
            for review in reviews:
                print(json.dumps(review, ensure_ascii=False), file=stream)
        overview = export(args, reviews, folder)
        folder.rename(target)
    return overview


def settings(root, cast, timing, brief, config):
    options = json.loads(config.read_text())
    args = argparse.Namespace(root=root, cast=cast, timing=timing, brief=brief)
    for key in ("appearance", "landmarks", "episodes", "references", "cache", "measurements", "model_dir"):
        value = options.get(key)
        setattr(args, key, (config.parent / value).resolve(strict=True) if value else None)
    if not args.episodes or not args.references or not (args.measurements or (args.appearance and args.landmarks)):
        raise ValueError("Supply benchmarks and either local models or completed measurements")
    return args


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("root", "cast", "timing", "brief", "config"):
        parser.add_argument(name, type=Path)
    print(json.dumps(finish(settings(**vars(parser.parse_args())))))
