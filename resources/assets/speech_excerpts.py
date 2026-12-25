"""Locate disagreements on a recording and extract short playback copies."""
import csv
import subprocess
from difflib import SequenceMatcher

import numpy as np

from inspect_performance import digest, open_video, soundtrack
from repair_dialogue import token


def differences(lines, readings, first_line=1):
    expected = [(i, w) for i, line in enumerate(lines, first_line) for w in line["text"].split()]
    reference = [token({"text": text}) for _, text in expected]
    events = []
    for engine, words in readings.items():
        if words is None:
            continue
        sequence = [token(w) for w in words]
        for kind, i, j, a, b in SequenceMatcher(None, reference, sequence, autojunk=False).get_opcodes():
            if kind == "equal":
                continue
            repeated = []
            if kind == "insert":
                # Equivalent alignments are common in repeated phrases. Mark the later occurrence
                # and retain both intervals so a reviewer can hear the original and the repeat.
                width = b-a
                while (sequence[a:b] == sequence[b:b+width]
                       and sequence[a:b] == reference[i:i+width]):
                    repeated.append([words[a]["start_ms"], words[b-1]["end_ms"]])
                    a, b, i, j = b, b+width, i+width, j+width
                if a >= width and sequence[a-width:a] == sequence[a:b] and not repeated:
                    repeated.append([words[a-width]["start_ms"], words[a-1]["end_ms"]])
            heard = words[a:b]
            # For a missing word only its surrounding interval is known.
            if heard:
                left, right = heard[0]["start_ms"], heard[-1]["end_ms"]
            elif words:
                left = words[a-1]["end_ms"] if a else words[0]["start_ms"]
                right = max(left, words[a]["start_ms"]) if a < len(words) else left
            else:
                left = right = None
            event = dict(engine=engine, kind=kind, expected=" ".join(w for _, w in expected[i:j]),
                         heard=" ".join(w["text"] for w in heard), start_ms=left, end_ms=right,
                         lines=sorted({line for line, _ in expected[i:j]}), expected_word_range=[i, j])
            if repeated:
                event["earlier_occurrences_ms"] = repeated
            events.append(event)
    return events


def windows(events):
    """Group nearby findings on the same media clock, retaining the participating readings."""
    spans = []
    located = [e for e in events if e["start_ms"] is not None]
    for event in sorted(located, key=lambda e: e["start_ms"]):
        start, end = max(0, event["start_ms"] - 400), event["end_ms"] + 400
        if spans and start <= spans[-1]["end_ms"] and end-spans[-1]["start_ms"] <= 8000:
            spans[-1]["end_ms"] = max(end, spans[-1]["end_ms"])
            spans[-1]["events"].append(event)
        else:
            spans.append(dict(start_ms=start, end_ms=end, events=[event]))
    missing = [e for e in events if e["start_ms"] is None]
    if missing:
        spans.append(dict(start_ms=None, end_ms=None, events=missing))
    return spans


def verify_excerpt(file, source_pcm, start, end):
    with open_video(file) as media:
        if not media.streams.video or next(media.decode(video=0), None) is None:
            raise ValueError("Empty evidence picture")
    audio = soundtrack(file, 0)
    reference = source_pcm[start*16:end*16]
    if audio is None or not len(reference) or abs(len(audio)-len(reference)) > 1600:
        raise ValueError("Incomplete evidence audio")
    size = min(len(audio), len(reference))
    reference, audio = reference[:size], audio[:size]
    amplitude = np.linalg.norm(reference)
    if amplitude < 1e-6:
        if np.linalg.norm(audio) > 1e-5:
            raise ValueError("Unexpected sound in silent excerpt")
        return {"status": "silent", "samples": size}
    score = float(np.dot(reference, audio) / max(1e-12, amplitude*np.linalg.norm(audio)))
    if not np.isfinite(score) or score < .95:
        raise ValueError("Excerpt differs from the specified source interval")
    return {"status": "verified", "correlation": round(score, 5), "samples": size}


def clips(path, sha, spans, folder):
    if digest(path) != sha:
        raise ValueError("Changed excerpt source")
    source_pcm = soundtrack(path, 0)
    if source_pcm is None:
        raise ValueError("No source audio for excerpts")
    for span in spans:
        start, end = span["start_ms"], span["end_ms"]
        if start is None or end-start > 8000:
            continue
        file = folder / f"{sha}-{start}-{end}.mp4"
        if not file.exists():
            subprocess.run(["ffmpeg", "-nostdin", "-v", "error", "-n", "-i", str(path),
                            "-ss", f"{start/1000:.3f}", "-t", f"{(end-start)/1000:.3f}",
                            "-map", "0:v:0", "-map", "0:a:0", "-vf", "scale=-2:'min(720,ih)'",
                            "-c:v", "libx264", "-threads", "2", "-preset", "veryfast", "-crf", "20",
                            "-c:a", "aac", "-b:a", "128k", "-movflags", "+faststart", str(file)],
                           check=True, timeout=120)
        span["excerpt"] = str(file.relative_to(folder.parent))
        span["excerpt_sha256"] = digest(file)
        span["audio_check"] = verify_excerpt(file, source_pcm, start, end)
    if digest(path) != sha:
        raise ValueError("Media changed while extracting evidence")


def write_index(entries, folder):
    with (folder / "disagreements.csv").open("x", encoding="utf-8-sig", newline="") as stream:
        writer = csv.writer(stream, delimiter=";")
        writer.writerow(["series", "file", "variant", "media_sha256", "engine", "kind", "expected",
                         "heard", "start_ms", "end_ms", "excerpt"])
        for row in entries:
            for variant in ("source", "cut"):
                for span in row.get(variant + "_disagreements", []):
                    for e in span["events"]:
                        values = [row["series"], row["file"], variant, row["independent_"+variant]["media_sha256"],
                                  e["engine"], e["kind"], e["expected"], e["heard"], e["start_ms"], e["end_ms"],
                                  span.get("excerpt")]
                        writer.writerow(["'" + v if isinstance(v, str) and v.lstrip().startswith(("=", "+", "-", "@"))
                                         else v for v in values])
