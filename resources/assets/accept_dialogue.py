"""Verify timing of a rendered cut. Never change a take selection or publish media."""

import json
import os
import subprocess
from pathlib import Path
from statistics import median

import numpy as np

from inspect_performance import soundtrack
from repair_dialogue import asr, token
from review_dialogue import TOLERANCE_MS, consensus


def reverse_readings(cut, points, spans, model, language, stretch):
    # Listen only to the rendered mix. Undo its speed changes in memory; do not reuse source PCM.
    samples = soundtrack(cut, 0)
    origin = points[0][0]
    inverse = [(b, a - origin) for a, b in points]
    restored = stretch(samples[None, :], 16000, inverse)[0]
    times, original = zip(*inverse)
    checks = []
    for span in spans:
        windows = [tuple(round(t) for t in np.interp(pair, times, original)) for pair in span["contexts_ms"]]
        reads = [asr["decode_window"](model, restored, language, a, b) for a, b in dict.fromkeys(windows)]
        checks.append(consensus(reads))
    return checks


def align(span, reverse, points):
    """Use a complete unprompted reading. Anchor only its outside edges to measured speech."""
    boundaries = span["boundaries"]
    windows = boundaries["windows_ms"]
    if not boundaries["within_tolerance"] or len(windows) != 3:
        raise ValueError("Unstable acoustic boundaries")
    keys = list(map(token, span["words"]))
    if (not keys or not reverse["majority"] or list(map(token, reverse["words"])) != keys
            or any(list(map(token, reading)) != keys for reading in reverse["readings"])):
        raise ValueError("Words change when restoring tempo")
    for i, decision in enumerate(span["decisions"]):
        if decision["status"] != "supported" and not (
            span["majority"] and len(span["readings"]) >= 2
            and all(list(map(token, reading)) == keys for reading in span["readings"])
            and (reverse["decisions"][i]["status"] == "supported"
                 or min(max(decision["probabilities"]), max(reverse["decisions"][i]["probabilities"])) >= .5)
        ):
            raise ValueError("Weak word without corroboration")
    words = [dict(w) for w in span["words"]]
    if any(w["probability"] < .5 for w in words):
        source, target = zip(*points)
        words = [dict(w) for w in reverse["words"]]
        for word in words:
            for edge in ("start_ms", "end_ms"):
                word[edge] = round(np.interp(word[edge] + source[0], source, target))
        if any(w["probability"] < .5 for w in words):
            raise ValueError("No reliable complete reading")
    start, end = map(median, zip(*windows))
    if max(abs(start - words[0]["start_ms"]), abs(end - words[-1]["end_ms"])) > 400:
        raise ValueError("Speech and recognition clocks diverge")
    words[0]["start_ms"], words[-1]["end_ms"] = start, end
    previous = 0
    for word in words:
        if word["start_ms"] < previous or word["end_ms"] <= word["start_ms"]:
            raise ValueError("Overlapping aligned words")
        previous = word["end_ms"]
    return words


def reconcile(post, checks, points):
    spans = post["segments"]
    words = []
    vocabulary = {token(w) for span in spans for w in span["words"]}
    full = [w for w in post["full_mix_words"] if w != post["unconfirmed_edge"]]
    if post["unmatched_regions_ms"] or len(full) != sum(len(s["words"]) for s in spans):
        raise ValueError("Unexpected speech in the rendered mix")
    for span, reverse in zip(spans, checks, strict=True):
        aligned = align(span, reverse, points)
        for i, word in enumerate(aligned):
            other = full[len(words)]
            if token(other) != token(word) and not (
                span["decisions"][i]["status"] == "source_supported"
                and reverse["decisions"][i]["status"] == "supported"
                and token(other) not in vocabulary
            ):
                raise ValueError("Unresolved full-mix conflict")
            words.append(word)
    return words


def verify_inspection(result, checksum, lines):
    inspection = result["inspection"]
    timing = inspection["dialogue_timing"]
    acoustics = inspection["dialogue_acoustics"]
    speech = result["quality"]["speech"]
    if (result["media_sha256"] != checksum or inspection["media_sha256"] != checksum
            or not lines or len(timing) != len(lines) or len(acoustics) != len(lines)
            or speech["timed_lines"] != len(lines)
            or speech["outside_window"] or speech["unresolved"] or speech["near_silent"]
            or speech["repetitions"] or inspection["dialogue_repetitions"]
            or not inspection["speech_evidence"]["gaps_rechecked"]):
        raise ValueError("Incomplete or conflicting archive inspection")
    for index, (row, signal, line) in enumerate(zip(timing, acoustics, lines), 1):
        if row["status"] != "within_tolerance":
            raise ValueError("Unresolved archive timing")
        if (signal["line"] != index or signal["near_silent"] is not False or signal["status"] != "candidate"
                or abs(signal["candidate_end_ms"] - row["observed_end_ms"]) > TOLERANCE_MS):
            raise ValueError("Acoustic signal does not corroborate the aligned end")
        if (row["line"] != index
                or any(row["planned_" + key] != line[key]
                       or abs(row["observed_" + key] - line[key]) > TOLERANCE_MS
                       for key in ("start_ms", "end_ms"))):
            raise ValueError("Archive inspector disagrees on dialogue timing")


def inspect_words(cut, lines, transcript, words):
    candidate = dict(transcript, words=words)
    plan = cut.parent / "plan.json"
    evidence = cut.parent / "transcript.json"
    plan.write_text(json.dumps({"dialogue": lines}))
    evidence.write_text(json.dumps({"transcript": candidate}))
    run = subprocess.run(["php", "artisan", "quality:archive", "--no-interaction",
                          f"--plan={plan.resolve()}", f"--transcript={evidence.resolve()}", str(cut.resolve())],
                         cwd=Path(__file__).resolve().parents[2], env=dict(os.environ, CACHE_STORE="array"),
                         check=True, capture_output=True, timeout=120)
    return json.loads(run.stdout)


def assess(cut, points, post, model, language, stretch, lines, transcript):
    decision = {"status": "review"}
    try:
        checks = reverse_readings(cut, points, post["segments"], model, language, stretch)
        decision["restored_readings"] = checks
        words = reconcile(post, checks, points)
        result = inspect_words(cut, lines, transcript, words)
        decision["inspection"] = result["inspection"]
        verify_inspection(result, transcript["media_sha256"], lines)
        transcript["words"] = words
        decision["status"] = "accepted"
    except (OSError, ValueError, KeyError, TypeError, subprocess.SubprocessError) as error:
        decision["reason"] = str(error)
    return decision
