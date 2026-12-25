"""Finish an offline montage run with editorial comparison and non-mutating timing proposals."""

import argparse
import csv
import json
import os
import subprocess
import tempfile
from collections import Counter
from pathlib import Path

from archive_benchmark import benchmark
from accept_dialogue import assess, inspect_words, verify_inspection
from editorial_evidence import build as build_sheets
from export_archive_section import export_section
from inspect_ctc import AcousticReader, compare_lines, confirmed_words
from inspect_performance import digest, local
from natural_montage import prepare, validate_cues
from measure_art import archive, records
from repair_dialogue import token
from retime_archive import recognizers
from retime_dialogue import checked_words, script_lines, stretch
from review_art import review_archive
from review_dialogue import review
from select_archive_edit import decide, sections
from speech_excerpts import clips, differences, windows, write_index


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


def confirm_independent(path, row, alternate, source, cut):
    lines = alternate["dialogue"]
    confirmed_words(lines, row["source_review"], source)
    words = confirmed_words(lines, row["cut_review"], cut)
    if digest(path) != cut["media_sha256"] or cut["media_sha256"] != row["media_sha256"]:
        raise ValueError("Changed preview")
    with tempfile.TemporaryDirectory(dir=path.parent) as tmp:
        copy = Path(tmp) / "cut.mp4"
        os.link(path, copy)
        transcript = dict(media_sha256=cut["media_sha256"], gaps_rechecked=True)
        result = inspect_words(copy, lines, transcript, words)
        verify_inspection(result, cut["media_sha256"], lines)
        if digest(copy) != cut["media_sha256"]:
            raise ValueError("Changed independently inspected preview")
        return dict(status="verified", method="independent_acoustics", reason=None,
                    evidence=dict(words=words, inspection=result["inspection"]))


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


def recognition_report(entries, folder):
    columns = ["series", "file", "variant", "media_sha256", "pcm_sha256", "status", "line", "expected",
               "whisper", "independent", "start_delta_ms", "end_delta_ms", "timing", "reason"]
    counts = Counter()
    recordings = set()
    with (folder / "speech.csv").open("x", newline="", encoding="utf-8-sig") as stream:
        writer = csv.writer(stream, delimiter=";")
        writer.writerow(columns)
        for entry in entries:
            for variant in ("source", "cut"):
                measured = entry.get("independent_" + variant)
                if not measured:
                    continue
                pcm = measured.get("pcm_sha256")
                if pcm:
                    recordings.add((entry["series"], pcm))
                lines = entry.get(variant + "_lines")
                if not lines:
                    status = measured["status"]
                    if status == "measured":
                        if measured["full"] is None:
                            status = "partial_recording"
                        elif measured["full"]:
                            whisper = entry.get("unplanned_whisper", [])
                            corroborated = (list(map(token, whisper)) == list(map(token, measured["full"]))
                                            and all(w["confidence"] >= .8 for w in measured["full"])
                                            and all(w["probability"] >= .75 for w in whisper))
                            status = "unplanned_words_agree" if corroborated else "unconfirmed_unplanned_words"
                        else:
                            status = "no_words"
                    if entry.get("dialogue_mode") == "nonverbal":
                        status = {"unplanned_words_agree": "unexpected_words_agree",
                                  "unconfirmed_unplanned_words": "check_nonverbal_mix",
                                  "no_words": "no_words_as_planned"}.get(status, status)
                    lines = [dict(status=status, independent=measured.get("full") or [],
                                  whisper=entry.get("unplanned_whisper", []))]
                for line in lines:
                    counts[line["status"]] += 1
                    offsets = line.get("edge_delta_ms", [None, None])
                    decision = entry.get("proposal", {}).get("inspection", {}) if variant == "cut" else {}
                    cells = [entry["series"], entry["file"], variant, measured.get("media_sha256"), pcm,
                             line["status"], line.get("line"), " ".join(line.get("expected", [])),
                             " ".join(w["text"] for w in line.get("whisper", [])),
                             " ".join(w["text"] for w in line.get("independent", [])), *offsets,
                             decision.get("status"), decision.get("independent_reason") or decision.get("reason")]
                    writer.writerow(["'" + v if isinstance(v, str) and v.lstrip().startswith(("=", "+", "-", "@"))
                                     else v for v in cells])
    return dict(unique_series_recordings=len(recordings), rows=counts)


def record_disagreements(entry, variant, path, lines, review, measured, folder):
    if measured["status"] != "measured":
        return
    events = differences(lines, {"whisper": review.get("full_mix_words"), "ctc": measured["full"]})
    if len(lines) == len(review["segments"]) == len(measured["regions"]):
        for i, (line, segment, region) in enumerate(zip(lines, review["segments"], measured["regions"]), 1):
            readings = {"whisper_region": segment["words"], "ctc_region": region}
            for engine, reading in readings.items():
                if reading:
                    events.extend(differences([line], {engine: reading}, i))
                else:
                    events.append(dict(engine=engine, kind="missing_reading", expected=line["text"], heard="",
                                       start_ms=segment["start_ms"], end_ms=segment["end_ms"], lines=[i]))
    spans = windows(events)
    if folder and spans:
        clips(path, measured["media_sha256"], spans, folder)
    entry[variant + "_disagreements"] = spans


def export(args, reviews, folder):
    by_key = {(row["file"], row["variant"]): row for row in reviews}
    if len(by_key) != len(reviews):
        raise ValueError("Duplicate review")
    casts = {p["series"]: (args.root / p.get("root", ".")).resolve(strict=True) for p in json.loads(args.cast.read_text())}
    entries = []
    sections_dir = folder/"sections" if args.export_sections else None
    if sections_dir:
        sections_dir.mkdir()
    excerpts = folder / "excerpts" if args.excerpts else None
    if excerpts:
        excerpts.mkdir()
    rows = list(records(args.timing/"results.jsonl"))
    languages = {r["language"] for r in rows if r["status"] == "preview"}
    models = recognizers(args.model_dir, args.language_models, languages) if args.model_dir else {}
    reader = AcousticReader(args.speech_model) if args.speech_model else None
    for row in rows:
        key = row["file"]
        source_review = by_key.pop((key, "original"))
        cut_review = by_key.pop((key, "cut"), None)
        item = summary(row, source_review, cut_review)
        if row.get("series_dialogue_policy"):
            item["dialogue_mode"] = row["series_dialogue_policy"]["mode"]
            item["direction_scope"] = "series"
        if reader:
            original = reader.inspect(local(args.root.resolve(), key), row["source_sha256"],
                                      row["source_review"]["segments"], row["language"])
            item["independent_source"] = original
            if not row.get("binding"):
                item["unplanned_whisper"] = row["source_review"].get("full_mix_words", [])
        if row.get("binding"):
            binding = row["binding"]
            script = local(casts[row["series"]], binding["script"])
            if digest(script) != row["script_sha256"]:
                raise ValueError("Changed script")
            lines = script_lines(script, binding, binding.get("selector", []))
            if binding.get("dialogue_mode") == "nonverbal":
                item["dialogue_mode"] = "nonverbal"
                item["unplanned_whisper"] = row["source_review"].get("full_mix_words", [])
            if reader:
                record_disagreements(item, "source", local(args.root.resolve(), key), lines,
                                     row["source_review"], original, excerpts)
                item["source_lines"] = compare_lines(lines, row["source_review"], original)
        if row["status"] == "preview":
            path = local(args.timing.resolve(), key)
            item["proposal"] = proposal(row, lines)
            if reader:
                cut = reader.inspect(path, row["media_sha256"], row["after"], row["language"])
                item["independent_cut"] = cut
                record_disagreements(item, "cut", path, lines, row["cut_review"], cut, excerpts)
                item["cut_lines"] = compare_lines(lines, row["cut_review"], cut)
            if row["language"] in models:
                model = models[row["language"]]
                inspection = inspect_proposal(local(args.timing.resolve(), key), row, item["proposal"], model)
                if reader and inspection.get("reason") == "Speech and recognition clocks diverge":
                    try:
                        independent = confirm_independent(path, row, item["proposal"], original, cut)
                        independent["initial_check"] = inspection
                        inspection = independent
                    except (ValueError, subprocess.SubprocessError, OSError) as error:
                        inspection["independent_reason"] = str(error)
                item["proposal"]["inspection"] = inspection
                item["alternate_timing"] = inspection["status"]
                item["alternate_reason"] = inspection["reason"]
        item["selection"] = decide(item, source_review, cut_review)
        for variant, review in [("original", source_review), ("cut", cut_review)]:
            if review and review.get("duration_ms"):
                beats = [beat["cut_ms"] if variant == "cut" else [beat["start_ms"], beat["end_ms"]]
                         for beat in row.get("preserved_beats", [])]
                parts = sections(review, review["duration_ms"], beats)
                if parts and sections_dir and row["status"] != "blocked":
                    root = args.timing if variant == "cut" else args.root
                    for part in parts:
                        if not part["crosses"] and part["contains"]:
                            path = local(root.resolve(), key)
                            try:
                                part["export"] = export_section(path, review["media_sha256"], part, sections_dir)
                            except (ValueError, subprocess.SubprocessError) as error:
                                if digest(path) != review["media_sha256"]:
                                    raise ValueError("Section source changed") from error
                                part["export_error"] = str(error)
                if parts:
                    item.setdefault("fragments", {})[variant] = parts
        entries.append(item)
    if by_key:
        raise ValueError("Unexpected review")
    for entry in entries:
        if "proposal" in entry:
            entry["resolved"] = sorted(set(entry["original_flags"]) - set(entry["cut_flags"]))
            entry["new_flags"] = sorted(set(entry["cut_flags"]) - set(entry["original_flags"]))
    overview = {"sources": len(entries), "outcomes": Counter(r["status"] for r in entries),
                "next_actions": Counter(r["selection"]["next"] for r in entries),
                "cut_decisions": Counter(r["cut"] for r in entries if "cut" in r),
                "alternate_timing": Counter(r["alternate_timing"] for r in entries if "alternate_timing" in r),
                "independent_source_status": Counter(r["independent_source"]["status"] for r in entries if "independent_source" in r),
                "independent_cut_lines": Counter(line["status"] for r in entries for line in r.get("cut_lines", [])),
                "verified_frames": sum(r.get("frames", 0) for r in entries),
                "verified_lines": sum(len(r["proposal"]["dialogue"]) for r in entries if "proposal" in r),
                "by_series": {name: Counter(r["status"] for r in entries if r["series"] == name) for name in casts},
                "cut_flags": Counter(flag for r in entries for flag in r.get("cut_flags", [])),
                "aligned_cues": sum(len(r.get("cue_offsets_after_ms", [])) for r in entries)}
    if reader:
        write_index(entries, folder)
        overview["recognition"] = recognition_report(entries, folder)
    (folder / "summary.json").write_text(json.dumps(overview, indent=2))
    with (folder/"selection.csv").open("x", encoding="utf-8-sig", newline="") as stream:
        writer = csv.writer(stream, delimiter=";")
        writer.writerow(["file", "series", "variant", "media_sha256", "next", "actions", "defects", "fragment_ranges_ms"])
        for entry in entries:
            decision = entry["selection"]
            values = [entry["file"], entry["series"], decision["variant"], decision["media_sha256"], decision["next"],
                      ",".join(decision["actions"]), ",".join(i["reason"] for i in decision["defects"]),
                      json.dumps(entry.get("fragments", {}), ensure_ascii=False)]
            writer.writerow(["'" + v if v.lstrip().startswith(("=", "+", "-", "@")) else v for v in values])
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
    target = getattr(args, "output", None) or args.timing / "editorial"
    if target.resolve().is_relative_to(args.root.resolve()):
        raise ValueError("Keep editorial output outside the source archive")
    if target.exists():
        raise ValueError("Editorial results already exist")
    with tempfile.TemporaryDirectory(dir=target.parent) as tmp:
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
        reference = benchmark(args.timing, folder, args.benchmark_size, args.benchmark_baseline)
        (folder/"benchmark.json").write_text(json.dumps(reference,ensure_ascii=False,indent=2))
        overview["benchmark"] = reference["coverage"]
        if args.frame_sheets:
            overview["frame_sheets"] = build_sheets(args.root, args.timing, folder, args.cast, folder/"picture")
        (folder/"summary.json").write_text(json.dumps(overview, indent=2))
        folder.rename(target)
    return overview


def settings(root, cast, timing, brief, config):
    options = json.loads(config.read_text())
    args = argparse.Namespace(root=root, cast=cast, timing=timing, brief=brief)
    for key in ("appearance", "landmarks", "episodes", "references", "cache", "measurements", "model_dir", "speech_model", "observations", "benchmark_baseline"):
        value = options.get(key)
        setattr(args, key, (config.parent / value).resolve(strict=True) if value else None)
    args.language_models = {lang: (config.parent/path).resolve(strict=True)
                            for lang, path in options.get("language_models", {}).items()}
    args.benchmark_size = options.get("benchmark_size",16)
    if type(args.benchmark_size) is not int or not 1 <= args.benchmark_size <= 100:
        raise ValueError("Invalid benchmark size")
    args.export_sections = options.get("export_sections",False)
    if not isinstance(args.export_sections,bool):
        raise ValueError("export_sections must be a boolean")
    args.frame_sheets = options.get("frame_sheets", False)
    if not isinstance(args.frame_sheets, bool):
        raise ValueError("frame_sheets must be a boolean")
    args.excerpts = options.get("excerpts", False)
    if not isinstance(args.excerpts, bool) or (args.excerpts and not args.speech_model):
        raise ValueError("Excerpt export requires a configured speech_model and a boolean excerpts option")
    if not args.episodes or not args.references or not (args.measurements or (args.appearance and args.landmarks)):
        raise ValueError("Supply benchmarks and either local models or completed measurements")
    return args


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("root", "cast", "timing", "brief", "config"):
        parser.add_argument(name, type=Path)
    parser.add_argument("--output", type=Path, help="New editorial directory for a repeat inspection")
    options = vars(parser.parse_args())
    output = options.pop("output")
    args = settings(**options)
    args.output = output
    print(json.dumps(finish(args)))
