"""Read-only editorial selection across shots. No provider, publishing or database calls."""

import argparse
import csv
import json
from pathlib import Path
from statistics import median

import numpy as np

from inspect_performance import digest, local, soundtrack
from measure_art import records
from repair_dialogue import token
from retime_archive import resolve_script


def benchmark(episodes, samples):
    # Weight each series equally by taking the median of its own quantiles.
    groups = {}
    for row in episodes:
        group = groups.setdefault(row["series"], {})
        for key in ("integrated_lufs", "lra_lu", "median_gap_s"):
            if row[key]:
                group.setdefault(key, []).append(float(row[key]))
    seen = set()
    for sample in samples:
        series = Path(sample["reference"]).parts[0]
        if sample["media_sha256"] in seen:
            raise ValueError("Duplicate benchmark media")
        seen.add(sample["media_sha256"])
        group = groups[series]
        group.setdefault("face_ratio", []).append(sample["face_ratio"])
        for source, keys in (("picture", ("movement", "contrast", "detail")),
                             ("speech", ("span_st", "dynamics_db"))):
            for key in keys:
                group.setdefault(key, []).extend(s[key] for s in sample[source] if s.get(key) is not None)
    if not groups or not seen:
        raise ValueError("No benchmark evidence")
    result = {}
    for key in ("movement", "contrast", "detail", "face_ratio", "span_st", "dynamics_db",
                "integrated_lufs", "lra_lu", "median_gap_s"):
        values = [g[key] for g in groups.values() if g.get(key)]
        if not values or any(not np.isfinite(v).all() for v in values):
            raise ValueError("Insufficient reference data for " + key)
        result[key] = np.median([np.percentile(v, [10, 50, 90]) for v in values], axis=0).round(3).tolist()
    return result


def compare(row, speech, ranges):
    data = {}
    for key, (low, center, high) in ranges.items():
        if key in ("movement", "contrast", "detail"):
            values = [w[key] for w in row["picture"]]
        elif key == "face_ratio":
            values = [row["face_ratio"]]
        elif key in ("span_st", "dynamics_db"):
            values = [s[key] for s in speech if s.get(key) is not None and s.get("words")]
        else:
            values = [row["metrics"].get(key)]
        if values and None not in values:
            value = round(median(values), 3)
            data[key] = {"value": value, "reference": [low, center, high],
                         "band": "low" if value < low else "high" if value > high else "typical"}
    return data


def diagnosis(lines, timing):
    """Collect all causes even when the editor stopped at the first one."""
    if timing["status"] != "blocked":
        return []
    source = timing["source_review"]
    spans = source["segments"]
    issues = []
    for i, span in enumerate(spans):
        words = list(map(token, span["words"]))
        interval = [span["start_ms"], span["end_ms"]]
        if len(lines) != len(spans):
            if i and words and words == list(map(token, spans[i-1]["words"]))[-len(words):]:
                issues.append({"reason": "repeated_tail", "ms": interval, "words": words,
                               "action": "check_splice_and_reaction"})
            continue
        line = lines[i]
        if "".join(words) != token(line):
            mixed = "".join(map(token, source["full_mix_words"]))
            agrees = mixed == "".join(map(token, lines))
            issues.append({"reason": "recognition_conflict" if agrees else "script_mismatch",
                           "ms": interval, "expected": line["text"], "heard": words,
                           "action": "check_word_in_context"})
        duration = line["end_ms"] - line["start_ms"]
        if duration > 0:
            speed = (interval[1] - interval[0]) / duration
            if not .7 <= speed <= 1.3:
                issues.append({"reason": "unsafe_tempo", "ms": interval, "speed": round(speed, 3),
                               "target_ms": duration, "action": "preserve_line_adjust_surrounding_pause"})
    for stage in ("source_review", "cut_review"):
        if stage in timing:
            review = timing[stage]
            if len(review["full_mix_words"]) != sum(len(s["words"]) for s in review["segments"]):
                issues.append({"reason": "word_count_conflict", "stage": stage,
                               "full": review["full_mix_words"], "action": "inspect_breath_and_line_onset"})
    return issues or [{"reason": timing["reason"], "action": "inspect_source"}]


def check_cue(samples, cue):
    """Locate a distinct sound onset near an observed event, on the same rendered clock."""
    frame, tolerance = cue["ms"], cue["tolerance_ms"]
    if samples is None or not 0 <= frame < len(samples) / 16 or not 0 < tolerance <= 500:
        raise ValueError("Invalid sound cue")
    left = max(0, frame // 10 - 60)
    right = min(len(samples) // 160, frame // 10 + 51)
    blocks = samples[left*160:right*160].reshape(-1, 160)
    db = 10 * np.log10(1e-10 + np.mean(blocks**2, axis=1))
    hits = []
    for i in range(10, len(db)):
        rise = db[i] - np.median(db[i-10:i])
        if rise >= 10 and db[i] >= -40:
            ms = (left + i) * 10
            if not hits or ms - hits[-1] > 100:
                hits.append(ms)
    result = dict(cue, candidates_ms=hits)
    if len(hits) != 1:
        return dict(result, status="unclear")
    delta = hits[0] - frame
    return dict(result, delta_ms=delta, status="aligned" if abs(delta) <= tolerance else "offset")


def evaluate(row, timing, lines, profile, ranges):
    cut = row["variant"] == "cut"
    continuity = row["continuity"]
    metrics = row["metrics"]
    speech = timing["cut_review" if cut else "source_review"]["segments"]
    differences = compare(row, speech, ranges)
    issues = []

    def flag(area, reason, evidence, severity="review"):
        issues.append(dict(area=area, reason=reason, evidence=evidence, severity=severity))

    for cue in row.get("sound_cues", []):
        if cue["status"] != "aligned":
            flag("sound", "event_sound_" + cue["status"], cue,
                 "repair" if cue["status"] == "offset" else "review")
    if not lines:
        flag("direction", "missing_shot_plan", row["file"])
    if timing["status"] == "blocked":
        flag("speech", "blocked_edit", diagnosis(lines, timing), "repair")
    elif cut:
        decision = timing["timing_acceptance"]
        if decision["status"] != "accepted" or decision["inspection"]["media_sha256"] != row["media_sha256"]:
            flag("speech", "timing_not_verified", decision.get("reason"))
        trim = timing["timeline_ms"][0][0]
        if trim and not profile.get("beats"):
            flag("staging", "unchecked_opening_trim", [0, trim])
        for beat in profile.get("beats", []):
            if beat["start_ms"] < trim:
                flag("staging", "required_action_trimmed", beat, "repair")
    elif lines and timing["status"] != "already_aligned":
        flag("speech", "use_retimed_copy" if timing["status"] == "preview" else timing["status"],
             [s["boundaries"] for s in speech])
    if lines and not metrics["has_audio"]:
        flag("sound", "missing_mix", None, "repair")
    if profile.get("continuous") and metrics["changes_ms"]:
        flag("editing", "unexpected_transition", metrics["changes_ms"])
    if metrics["still_intervals"]:
        flag("staging", "check_hold", metrics["still_intervals"])
    for key in ("blank_rectangles", "deformations", "motion_mismatches"):
        if continuity[key]:
            flag("continuity", key, continuity[key])
    if row["flash_candidates"]:
        flag("editing", "flash", row["flash_candidates"])
    cast = {c["character"]: c for c in row["cast"]}
    for character in row["cast"]:
        if character["review"]:
            flag("identity", "appearance_drift", character["review"])
    for index, line in enumerate(lines):
        expected = profile.get("speakers", {}).get(str(line.get("character_id", line.get("speaker"))))
        if not expected:
            flag("identity", "unmapped_speaker", index+1)
        if index+1 not in profile.get("offscreen", []):
            if expected and cast.get(expected, {}).get("candidate_frames", 0) < 2:
                flag("identity", "insufficient_visibility", expected)
            matches = [s for s in continuity["speech"] if index < len(speech)
                       and s["start_ms"] == speech[index]["start_ms"] and s["end_ms"] == speech[index]["end_ms"]]
            if (len(matches) != 1 or matches[0]["status"] != "visual_speaker_candidate"
                    or not expected or matches[0]["character"] != expected):
                flag("articulation", "speaker_not_confirmed", {"line": index+1, "samples": matches})
        if index >= len(speech):
            flag("speech", "missing_delivery", index+1)
            continue
        s = speech[index]
        direction = profile.get("intonation", {}).get(str(index+1))
        if not s.get("words") or not s.get("direction") or (direction and direction != s["direction"]):
            flag("performance", "check_delivery", {"line": index+1, "requested": line.get("delivery"),
                                                  "observed": s.get("direction"), "expected": direction})
    # A style outlier isn't a failure. Retain its location for the editor.
    for key in ("movement", "contrast", "detail"):
        low = ranges[key][0]
        weak = [w["ms"] for w in row["picture"] if w[key] < low]
        if weak and len(weak) == len(row["picture"]):
            flag("picture", "sustained_low_" + key, weak)
    if not speech and lines:
        flag("speech", "no_measured_speech", None)
    if len(speech) != len(lines) and lines:
        flag("speech", "line_count_mismatch", [len(lines), len(speech)])
    if not row["picture"]:
        flag("picture", "too_short_to_compare", None)
    if lines and differences.get("integrated_lufs", {}).get("band") == "low":
        flag("sound", "check_dialogue_in_mix", differences["integrated_lufs"])
    # Semantic evidence is attached to the exact rendered variant, never inherited across an edit.
    observations = profile.get("observations", {}).get(row["media_sha256"], {})
    missing = []
    for area in ("action", "emotion", "anatomy", "continuity", "composition", "sound", "editing"):
        proof = observations.get(area)
        if (not proof or not proof.get("note", "").strip()
                or not 0 <= proof["ms"] < metrics["video_duration_ms"]):
            missing.append(area)
        elif proof.get("verdict") != "pass":
            flag(area, "observed_issue", proof, "repair" if proof.get("verdict") == "fail" else "review")
    if missing and lines:
        flag("direction", "unverified_intent", missing)
    verdict = "repair" if any(i["severity"] == "repair" for i in issues) else "review" if issues else "recommend"
    if not lines and verdict == "review":
        verdict = "missing_context"
    return {"file": row["file"], "variant": row["variant"], "media_sha256": row["media_sha256"],
            "verdict": verdict, "issues": issues, "observations": observations, "benchmark": differences,
            "sound_cues": row.get("sound_cues", []), "speech": continuity["speech"],
            "cast": [c for c in row["cast"] if c["candidate_frames"]], "cuts_ms": metrics["changes_ms"]}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--brief", type=Path)
    for key in ("root", "cast", "timing", "measurements", "episodes", "references"):
        parser.add_argument(key, type=Path)
    args = parser.parse_args()
    root = args.root.resolve(strict=True)
    cast = json.loads(args.cast.read_text())
    profiles = {p["series"]: p for p in cast}
    if len(profiles) != len(cast):
        raise ValueError("Duplicate series")
    folders = {name: (root / p.get("root", ".")).resolve(strict=True) for name, p in profiles.items()}
    briefs = json.loads(args.brief.read_text()) if args.brief else {}
    timing = {r["file"]: r for r in records(args.timing / "results.jsonl")}
    if any(not folder.is_relative_to(root) for folder in folders.values()):
        raise ValueError("Foreign series root")
    expected = {(key, "original") for key in timing} | {
        (key, "cut") for key, t in timing.items() if t["status"] == "preview"}
    with args.episodes.open(encoding="utf-8-sig") as csvfile:
        ranges = benchmark(csv.DictReader(csvfile, delimiter=";"), records(args.references))
    results = []
    for row in records(args.measurements):
        key = row["file"]
        expected.remove((key, row["variant"]))
        t = timing[key]
        folder = folders[t["series"]]
        source = local(root, key)
        scope = (folder / profiles[t["series"]].get("video_folder", ".")).resolve(strict=True)
        if (not scope.is_relative_to(folder) or not source.is_relative_to(scope) or row["series"] != t["series"]
                or digest(source) != t["source_sha256"]):
            raise ValueError("Stale or foreign source")
        cut = row["variant"] == "cut"
        if (row["media_sha256"] != t["media_sha256" if cut else "source_sha256"]
                or (cut and digest(local(args.timing.resolve(), key)) != row["media_sha256"])):
            raise ValueError("Foreign measurements")
        lines = []
        if "binding" in t:
            binding = t["binding"]
            script = resolve_script(folder, folders.values(), binding, t["source_sha256"])
            plan = json.loads(script.read_text())
            for part in binding.get("selector", []):
                plan = plan[part]
            lines = plan["dialogue"]
        brief = briefs.get(key, {})
        if brief and (brief["source_sha256"] != t["source_sha256"] or brief["script_sha256"] != t["script_sha256"]):
            raise ValueError("Stale direction")
        cues = brief.get("sound_cues", {}).get(row["media_sha256"], [])
        if cues:
            path = local(args.timing.resolve(), key) if cut else source
            samples = soundtrack(path, 0)
            row["sound_cues"] = [check_cue(samples, cue) for cue in cues]
            if digest(path) != row["media_sha256"]:
                raise ValueError("Media changed while reading cues")
        results.append(evaluate(row, t, lines, brief, ranges))
    if expected or briefs.keys() - timing.keys():
        raise ValueError("Missing measurements")
    for result in results:
        print(json.dumps(result, ensure_ascii=False))


if __name__ == "__main__":
    main()
