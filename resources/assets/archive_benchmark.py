"""Freeze a balanced archive sample and compare checks on the same original files."""
import argparse
import json
from collections import Counter
from pathlib import Path

from measure_art import records


def observation(row, review):
    binding = row.get("binding", {})
    scene = [binding.get("benchmark_scene") or binding.get("script"), binding.get("selector", [])]
    if not binding:
        scene = [row["source_sha256"]]
    tags = ["bound_script" if binding else "archive_control"]
    if binding.get("dialogue_mode") == "nonverbal":
        tags.append("nonverbal_direction")
    spans = row["source_review"]["segments"]
    if spans:
        tags.append("single_line" if len(spans)==1 else "multiple_regions")
    elif row["status"] == "no_audio":
        tags.append("no_audio")
    else:
        tags.append("no_detected_speech")
    if review["cuts_ms"]:
        tags.append("transition")
    if review["sound_cues"]:
        tags.append("sound_event")
    if row.get("preserved_beats"):
        tags.append("required_action")
    if any(i["reason"] == "blocked_edit" for i in review["issues"]):
        tags.append("blocked_edit")
    return dict(file=row["file"], series=row["series"], source_sha256=row["source_sha256"],
                scene=scene, script_sha256=row.get("script_sha256"), tags=tags)


def sample(candidates, size):
    if not 1 <= size <= 100:
        raise ValueError("Benchmark size outside supported range")
    chosen = []
    series, tags = Counter(), Counter()
    scenes, hashes = set(), set()
    while len(chosen) < size:
        eligible = [r for r in candidates if r["source_sha256"] not in hashes
                    and (r["series"],json.dumps(r["scene"],sort_keys=True)) not in scenes]
        if not eligible:
            break
        selected = min(eligible, key=lambda r: (series[r["series"]], -sum(t not in tags for t in r["tags"]),
                                                "bound_script" not in r["tags"], sum(tags[t] for t in r["tags"]),
                                                r["file"]))
        chosen.append(selected)
        series[selected["series"]] += 1
        tags.update(selected["tags"])
        hashes.add(selected["source_sha256"])
        scenes.add((selected["series"], json.dumps(selected["scene"],sort_keys=True)))
    return chosen


def state(row):
    return dict(original=row["original"], original_flags=sorted(row["original_flags"]),
                edit=row["status"], cut=row.get("cut"), cut_flags=sorted(row.get("cut_flags",[])),
                timing=row.get("alternate_timing"), selection=row.get("selection",{}).get("next"))


def compare(cohort, current):
    result = []
    for saved in cohort:
        key = saved["file"]
        now = current.get(key)
        if not now:
            status = "missing"
        elif now["series"] != saved["series"] or saved["source_sha256"] != now["source_sha256"]:
            status = "different_source"
        elif (now.get("benchmark_script_sha256") != saved["script_sha256"]
              or now["benchmark_scene"] != saved["scene"]):
            status = "different_script"
        else:
            status = "comparable"
        entry = dict(file=key, series=saved["series"], status=status)
        if status == "comparable":
            before, after = saved["baseline"], state(now)
            entry["changes"] = {k: [before[k],v] for k,v in after.items() if before[k] != v}
        result.append(entry)
    return result


def benchmark(timing, editorial, size, previous=None):
    measured = {r["file"]: r for r in records(editorial/"comparison.jsonl")}
    original = {r["file"]: r for r in records(editorial/"reviews.jsonl") if r["variant"]=="original"}
    rows = list(records(timing/"results.jsonl"))
    keys = {r["file"] for r in rows}
    if len(keys) != len(rows) or keys != measured.keys() or keys != original.keys():
        raise ValueError("Incomplete archive evidence")
    options = []
    for row in rows:
        r, review = measured[row["file"]],original[row["file"]]
        if (r["series"] != row["series"] or row["source_sha256"] != r["source_sha256"]
                or review["media_sha256"] != row["source_sha256"]):
            raise ValueError("Foreign benchmark evidence")
        r["benchmark_script_sha256"] = row.get("script_sha256")
        candidate = observation(row,review)
        r["benchmark_scene"] = candidate["scene"]
        options.append(candidate)
    if previous:
        frozen = json.loads(previous.read_text())
        if frozen.get("version") != 1 or not frozen.get("cohort"):
            raise ValueError("Unknown benchmark manifest")
        cohort = frozen["cohort"]
        if len({r["file"] for r in cohort}) != len(cohort):
            raise ValueError("Duplicate frozen benchmark entry")
    else:
        cohort = sample(options,size)
        for entry in cohort:
            entry["baseline"] = state(measured[entry["file"]])
    comparisons = compare(cohort,measured)
    return dict(version=1, cohort=cohort, comparison=comparisons,
                coverage=dict(series=Counter(r["series"] for r in cohort),
                              tags=Counter(t for r in cohort for t in r["tags"]),
                              outcomes=Counter(r["status"] for r in comparisons)))


if __name__ == "__main__":
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument("timing",type=Path)
    parser.add_argument("editorial",type=Path)
    parser.add_argument("--size",type=int,default=16)
    parser.add_argument("--previous",type=Path)
    print(json.dumps(benchmark(**vars(parser.parse_args())),ensure_ascii=False,indent=2))
