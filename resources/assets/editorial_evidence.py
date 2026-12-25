"""Build frame-accurate local review sheets and a repair queue from an editorial archive."""
import argparse
import csv
import json
import tempfile
from bisect import bisect_right
from collections import Counter, defaultdict
from pathlib import Path

import cv2
import numpy as np

from inspect_performance import digest, local, open_video
from measure_art import records


def targets(duration, review, beats):
    moments = defaultdict(set)

    def mark(ms, label):
        if type(ms) is int and 0 <= ms < duration:
            moments[ms].add(label)

    for index in range(6):
        mark(round((duration-1)*index/5), "overview")
    for ms in review["cuts_ms"]:
        mark(ms-100, "before cut")
        mark(ms, "cut")
        mark(ms+100, "after cut")
    for i, line in enumerate(review["speech"], 1):
        for key in ("start_ms", "end_ms"):
            mark(line[key], f"line {i}")
    for area, findings in review.get("observations", {}).items():
        for finding in findings if isinstance(findings, list) else [findings]:
            if isinstance(finding, dict):
                mark(finding.get("ms"), area)
                if finding.get("required"):
                    mark(finding.get("end_ms"), area)
    for cue in review["sound_cues"]:
        mark(cue["ms"], "cue")
        for ms in cue.get("candidates_ms", []):
            mark(ms, "sound")
    for beat in beats:
        for ms in beat:
            mark(ms, "action")
    return moments


def collect(path, review, beats):
    with open_video(path) as media:
        stream = media.streams.video[0]
        if stream.start_time != 0 or not stream.duration:
            raise ValueError("Missing zero-based video clock")
        duration = round(float(stream.duration*stream.time_base)*1000)
        wanted = targets(duration, review, beats)
        times = sorted(wanted)
        index = 0
        previous = None
        selected = []

        def keep(frame, pts, stop):
            nonlocal index
            if stop > index:
                requests = times[index:stop]
                scale = min(180/frame.width, 210/frame.height)
                tile = frame.reformat(width=max(1, round(frame.width*scale)), height=max(1, round(frame.height*scale)),
                                      format="bgr24").to_ndarray()
                labels = sorted({label for request in requests for label in wanted[request]})
                selected.append((dict(ms=pts, targets_ms=requests, labels=labels), tile))
                index = stop

        last = None
        for frame in media.decode(video=0):
            if frame.pts is None:
                raise ValueError("Frame without a clock")
            pts = round(float(frame.pts * stream.time_base)*1000)
            if previous is None and pts != 0:
                raise ValueError("First displayed frame is not at the archive clock origin")
            if previous is not None:
                if pts <= last:
                    raise ValueError("Non-monotonic picture clock")
                keep(previous, last, bisect_right(times, pts-1))
            previous, last = frame, pts
        if previous is None:
            raise ValueError("Empty picture")
        keep(previous, last, len(times))
    return selected


def sheets(path, folder, stem, review, beats):
    selected = collect(path, review, beats)
    evidence = []
    for offset in range(0, len(selected), 12):
        rows = selected[offset:offset+12]
        page = np.full((((len(rows)+3)//4)*254, 4*198, 3), 28, dtype=np.uint8)
        name = f"{stem}-{offset//12+1}.jpg"
        for index, (data, tile) in enumerate(rows):
            top, left = index//4*254, index%4*198
            y = top + (212-tile.shape[0])//2
            x = left + (198-tile.shape[1])//2
            page[y:y+tile.shape[0], x:x+tile.shape[1]] = tile
            cv2.putText(page, f"{data['ms']} ms", (left+5,top+228), cv2.FONT_HERSHEY_SIMPLEX,.45,(250,250,250),1)
            cv2.putText(page, ", ".join(data["labels"])[:29], (left+5,top+246),
                        cv2.FONT_HERSHEY_SIMPLEX,.36,(210,210,210),1)
            evidence.append(dict(data, sheet=name, cell=index+1))
        if not cv2.imwrite(str(folder/name), page):
            raise ValueError("Failed to save review sheet")
    return evidence


def route(issue):
    reason = issue["reason"]
    if reason == "missing_shot_plan":
        return "link_script"
    if issue["area"] == "editing" or reason in ("required_action_trimmed", "lost_beat", "unexpected_transition", "unchecked_opening_trim"):
        return "inspect_edit"
    if issue["area"] in ("speech", "sound"):
        return "inspect_sound"
    if issue["area"] in ("action", "continuity", "staging", "identity", "picture", "composition", "anatomy"):
        return "inspect_picture"
    return "review_direction"


def issue_frame(issue, evidence):
    finding = issue.get("evidence")
    if isinstance(finding, dict):
        ms = finding.get("ms", finding.get("start_ms"))
    elif (issue["reason"] in ("unexpected_transition", "sustained_low_contrast", "sustained_low_detail",
                              "sustained_low_movement") and isinstance(finding, list) and finding):
        ms = finding[0]
    else:
        ms = None
    if type(ms) is not int:
        return None, evidence[0]
    return ms, min(evidence, key=lambda f: abs(f["ms"] - ms))


def build(root, timing, editorial, cast, output):
    root = root.resolve(strict=True)
    if output.exists() or output.resolve().is_relative_to(root):
        raise ValueError("Choose a new directory outside the source archive")
    cast_rows = json.loads(cast.read_text())
    profiles = {p["series"]: p for p in cast_rows}
    if len(profiles) != len(cast_rows):
        raise ValueError("Duplicate series")
    results = {r["file"]: r for r in records(timing/"results.jsonl")}
    expected = {(key, "original") for key in results} | {(key, "cut") for key,r in results.items() if r["status"]=="preview"}
    seen = set()
    totals = Counter()
    with tempfile.TemporaryDirectory(dir=output.parent) as tmp:
        folder = Path(tmp)/"review"
        folder.mkdir()
        with (folder/"frames.jsonl").open("x") as frames, (folder/"queue.csv").open("x",encoding="utf-8-sig",newline="") as csvfile:
            writer = csv.writer(csvfile, delimiter=";")
            writer.writerow(["file","series","variant","media_sha256","verdict","action","severity","issue","evidence","issue_ms","frame_ms","sheet","cell"])
            for index, review in enumerate(records(editorial/"reviews.jsonl"), 1):
                key, variant = review["file"], review["variant"]
                if (key, variant) not in expected or (key, variant) in seen:
                    raise ValueError("Unexpected or duplicate review")
                seen.add((key, variant))
                row = results[key]
                profile = profiles[row["series"]]
                source = local(root, key)
                scope = (root/profile.get("root",".")/profile.get("video_folder",".")).resolve(strict=True)
                if not scope.is_relative_to(root) or not source.is_relative_to(scope) or digest(source) != row["source_sha256"]:
                    raise ValueError("Foreign or changed original")
                cut = variant=="cut"
                path = local(timing.resolve(),key) if cut else source
                checksum = row["media_sha256" if cut else "source_sha256"]
                if checksum != review["media_sha256"] or digest(path) != checksum:
                    raise ValueError("Stale editorial evidence")
                beats = [b["cut_ms"] if cut else [b["start_ms"], b["end_ms"]] for b in row.get("preserved_beats", [])]
                evidence = sheets(path, folder, f"{index:03d}-{variant}", review, beats)
                if digest(path) != checksum:
                    raise ValueError("Changed video during review")
                print(json.dumps(dict(file=key, series=row["series"], variant=variant, media_sha256=checksum,
                                      frames=evidence),ensure_ascii=False),file=frames)
                totals["variants"] += 1
                totals["frames"] += len(evidence)
                totals["sheets"] += len({frame["sheet"] for frame in evidence})
                for issue in review["issues"]:
                    ms, frame = issue_frame(issue, evidence)
                    cells = [key, row["series"], variant, checksum, review["verdict"], route(issue), issue["severity"],
                             issue["reason"], json.dumps(issue["evidence"], ensure_ascii=False),
                             str(ms) if ms is not None else "", str(frame["ms"]), frame["sheet"], str(frame["cell"])]
                    writer.writerow(["'"+s if s.lstrip().startswith(("=", "+", "-", "@")) else s for s in cells])
                    totals["issues"] += 1
        if seen != expected:
            raise ValueError("Incomplete archive review")
        (folder/"summary.json").write_text(json.dumps(totals,indent=2))
        folder.rename(output)
    return totals


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("root","timing","editorial","cast","output"):
        parser.add_argument(name,type=Path)
    print(json.dumps(build(**vars(parser.parse_args()))))
