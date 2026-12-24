"""Local, unprompted checks for uncertain words and speech boundaries."""

from collections import Counter
from statistics import median

from faster_whisper.vad import VadOptions, get_speech_timestamps

from inspect_performance import delivery, soundtrack
from repair_dialogue import asr, token

TOLERANCE_MS = 250


def boundaries(spans, passes, lines):
    """Match by overlap, never by closest script time or by index after a split."""
    results = []
    for index, span in enumerate(spans):
        windows = [(span["start_ms"], span["end_ms"])]
        for regions in passes:
            hits = [(a, b) for a, b in regions if a < span["end_ms"] and b > span["start_ms"]]
            if len(hits) == 1:
                a, b = hits[0]
                if sum(a < s["end_ms"] and b > s["start_ms"] for s in spans) == 1:
                    windows.append((a, b))
        edges = list(zip(*windows))
        stable = len(windows) == len(passes) + 1 and all(max(e) - min(e) <= 160 for e in edges)
        result = {"windows_ms": windows, "stable": stable}
        if lines and len(lines) == len(spans):
            target = [lines[index][key] for key in ("start_ms", "end_ms")]
            result["median_errors_ms"] = [median(e) - t for e, t in zip(edges, target)]
            result["within_tolerance"] = stable and all(
                abs(v - t) <= TOLERANCE_MS for e, t in zip(edges, target) for v in e)
        results.append(result)
    return results


def consensus(readings, prior=None):
    """Vote on whole utterances. Never splice words or replace ASR probabilities."""
    sequences = [tuple(map(token, words)) for words in readings]
    winner, votes = Counter(sequences).most_common(1)[0]
    matching = [words for words, seq in zip(readings, sequences) if seq == winner]
    majority = bool(winner) and votes >= 2 and votes * 2 > len(readings)
    best = max(matching, key=lambda words: min((w["probability"] for w in words), default=0))
    decisions = []
    for i, key in enumerate(winner):
        scores = [words[i]["probability"] for words in matching]
        if majority and sum(score >= .5 for score in scores) >= 2:
            status = "supported"
        elif (majority and votes == len(readings) and prior and tuple(map(token, prior["words"])) == winner
              and prior["decisions"][i]["status"] == "supported"):
            status = "source_supported"
        else:
            status = "uncertain"
        decisions.append({"word": key, "probabilities": scores, "status": status})
    return {"words": best, "majority": majority, "decisions": decisions, "readings": readings}


def edge_candidate(full, words, regions):
    """Flag only a single weak non-repeated edge token outside every VAD pass."""
    if not words or len(full) != len(words) + 1:
        return None
    expected = list(map(token, words))
    for index in (0, -1):
        extra = full[index]
        remaining = full[1:] if index == 0 else full[:-1]
        if (extra["probability"] >= .25 or token(extra) in expected
                or list(map(token, remaining)) != expected):
            continue
        if index == 0 and extra["end_ms"] + 200 <= min(a for a, _ in regions):
            return extra
        if index == -1 and extra["start_ms"] >= max(b for _, b in regions) + 200:
            return extra
    return None


def review(path, model, language, lines=None, prior=None):
    samples = soundtrack(path, 0)
    spans = delivery(samples)["segments"]
    if samples is None:
        return {"status": "no_audio", "segments": []}
    passes = []
    for threshold in (.35, .6):
        options = VadOptions(threshold=threshold, min_speech_duration_ms=180,
                             min_silence_duration_ms=240, speech_pad_ms=50)
        passes.append([(s["start"] // 16, s["end"] // 16) for s in get_speech_timestamps(samples, options)])
    unmatched = [(a, b) for group in passes for a, b in group
                 if not any(a < s["end_ms"] and b > s["start_ms"] for s in spans)]
    if not spans and not unmatched:
        return {"status": "no_speech", "segments": []}
    edges = boundaries(spans, passes, lines)
    duration = len(samples) // 16
    full = asr["decode_window"](model, samples, language, 0, duration)
    full.extend(asr["recheck_gaps"](model, samples, language, full))
    full.sort(key=lambda w: w["start_ms"])
    for i, span in enumerate(spans):
        left = (spans[i-1]["end_ms"] + span["start_ms"]) // 2 if i else 0
        right = (span["end_ms"] + spans[i+1]["start_ms"]) // 2 if i+1 < len(spans) else duration
        windows = dict.fromkeys((max(left, span["start_ms"] - margin), min(right, span["end_ms"] + margin))
                                for margin in (100, 240, 400))
        readings = [asr["decode_window"](model, samples, language, a, b) for a, b in windows]
        previous = prior[i] if prior and len(prior) == len(spans) else None
        span.update(consensus(readings, previous), boundaries=edges[i], contexts_ms=list(windows))
    words = [word for span in spans for word in span["words"]]
    regions = [(s["start_ms"], s["end_ms"]) for s in spans] + [pair for group in passes for pair in group]
    extra = edge_candidate(full, words, regions)
    disagreement = list(map(token, full)) != list(map(token, words))
    uncertain = bool(unmatched) or any(not s["majority"] or not s["boundaries"]["stable"]
                    or any(w["status"] == "uncertain" for w in s["decisions"]) for s in spans)
    return {"status": "review" if uncertain or disagreement else "consistent", "segments": spans,
            "unmatched_regions_ms": unmatched, "full_mix_words": full, "asr_disagreement": disagreement, "unconfirmed_edge": extra}
