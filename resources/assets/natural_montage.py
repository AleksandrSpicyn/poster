"""Preserve speech and story beats, retime only gaps and isolated visual cues."""

import numpy as np

from inspect_performance import soundtrack
from repair_dialogue import token


def check_cue(samples, cue):
    """Locate a distinct sound onset near an observed event, on the same rendered clock."""
    frame, tolerance = cue["ms"], cue["tolerance_ms"]
    if (samples is None or type(frame) is not int or type(tolerance) is not int
            or not 0 <= frame < len(samples) / 16 or not 0 < tolerance <= 500):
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
    result.pop("delta_ms", None)
    if len(hits) != 1:
        return dict(result, status="unclear")
    delta = hits[0] - frame
    return dict(result, delta_ms=delta, status="aligned" if abs(delta) <= tolerance else "offset")


def mapped(points, ms):
    if not points[0][0] <= ms <= points[-1][0]:
        raise ValueError("Event outside media")
    return round(float(np.interp(ms, *zip(*points))))


def source_cues(brief, previous):
    """Annotations on a previous edit must be projected back onto the original clock."""
    cues = brief.get("sound_cues", {})
    if not cues:
        return []
    if brief["source_sha256"] in cues:
        return cues[brief["source_sha256"]]
    if (not previous or previous["source_sha256"] != brief["source_sha256"]
            or previous["script_sha256"] != brief["script_sha256"]
            or previous.get("media_sha256") not in cues):
        raise ValueError("Unknown event clock")
    inverse = [(b, a) for a, b in previous.get("picture_ms") or previous["timeline_ms"]]
    if len(inverse) < 2 or any(a >= b or x >= y for (a, x), (b, y) in zip(inverse, inverse[1:])):
        raise ValueError("Invalid prior timeline")
    return [dict(cue, ms=mapped(inverse, cue["ms"])) for cue in cues[previous["media_sha256"]]]


def prepare(lines, review):
    spans = review["segments"]
    if len(lines) != len(spans) or review["unmatched_regions_ms"]:
        raise ValueError("Speech count changed or additional voice detected")
    full = [w for w in review["full_mix_words"] if w != review["unconfirmed_edge"]]
    isolated = [w for span in spans for w in span["words"]]
    if not isolated or len(full) != len(isolated):
        raise ValueError("Unexpected word count in full mix")
    if "".join(map(token, full)) != "".join(map(token, lines)):
        raise ValueError("Full recording conflicts with script")
    # A homophone or ambiguous boundary permits a review copy, never automatic acceptance.
    return all(s["majority"] and s["boundaries"]["stable"]
               and "".join(map(token, s["words"])) == token(line) for line, s in zip(lines, spans))


def timeline(lines, spans, duration, beats):
    """Fit only unprotected pauses. Never shorten speech to hit a target."""
    if not lines or len(lines) != len(spans):
        raise ValueError("Missing speech")
    protected = []

    def protect(a, b):
        if type(a) is not int or type(b) is not int or not 0 <= a < b <= duration:
            raise ValueError("Invalid protected interval")
        protected.append((a, b))

    for beat in beats:
        protect(beat["start_ms"], beat["end_ms"])
    end = last_target = 0
    for line, span in zip(lines, spans):
        start, stop = span["start_ms"], span["end_ms"]
        if any(type(line[k]) is not int for k in ("start_ms", "end_ms")):
            raise ValueError("Invalid script times")
        if start < end or not last_target <= line["start_ms"] < line["end_ms"]:
            raise ValueError("Overlapping dialogue")
        protect(start, stop)
        # Preserve consonants and breaths beyond the nominal VAD window.
        windows = span["boundaries"]["windows_ms"]
        protect(max(0, min(a for a, _ in windows)-120), min(duration, max(b for _, b in windows)+120))
        end, last_target = stop, line["end_ms"]

    points = [(0, 0)]
    for line, span in zip(lines, spans):
        start, end = span["start_ms"], span["end_ms"]
        left, at = points[-1]
        marks = sorted({left, start} | {t for pair in protected for t in pair if left < t < start})
        pieces = [(a, b, b-a >= 200 and not any(x < b and y > a for x, y in protected))
                  for a, b in zip(marks, marks[1:])]
        free = sum(b-a for a, b, flexible in pieces if flexible)
        desired = line["start_ms"] - at - (start-left-free)
        # Allow a shorter lead-in, but give reactions between speakers more time.
        minimum = .5 if left == 0 else .65
        ratio = min(1.4, max(minimum, desired/free)) if free else 1
        for a, b, flexible in pieces:
            at += round((b-a)*ratio) if flexible else b-a
            points.append((b, at))
        points.append((end, at + end-start))
    if duration > end:
        points.append((duration, points[-1][1] + duration-end))
    # Merge adjacent 1x intervals, avoiding extra crossfades near a word.
    result = []
    for a, b in points:
        if len(result) >= 2 and a-b == result[-1][0]-result[-1][1] == result[-2][0]-result[-2][1]:
            result.pop()
        result.append((a, b))
    return result


def validate_cues(cues):
    last_frame = last_sound = -1
    for cue in sorted(cues, key=lambda c: c["ms"]):
        if cue["status"] not in ("aligned", "offset") or len(cue["candidates_ms"]) != 1:
            raise ValueError("Ambiguous sound onset")
        sound = cue["candidates_ms"][0]
        if cue["ms"] <= last_frame or sound <= last_sound:
            raise ValueError("Shared or reordered sound onset")
        last_frame, last_sound = cue["ms"], sound


def synchronize(audio, spans, cues):
    """The mix stays continuous. Only the picture in a speech-free gap can move."""
    points = dict(audio)
    duration = audio[-1][0]
    for span in spans:
        for a, b in span["boundaries"]["windows_ms"]:
            for ms in (max(0, a-120), min(duration, b+120)):
                points[ms] = mapped(audio, ms)
    validate_cues(cues)
    for cue in cues:
        if cue["status"] == "aligned":
            points[cue["ms"]] = mapped(audio, cue["ms"])
            continue
        t = cue["ms"]
        sound = cue["candidates_ms"][0]
        for span in spans:
            if any(min(t, sound) < b+120 and max(t, sound) > a-120
                   for a, b in span["boundaries"]["windows_ms"]):
                raise ValueError("Sound correction would move speech")
        if t in points:
            raise ValueError("Sound cue conflicts with an anchor")
        points[t] = mapped(audio, sound)
    picture = sorted(points.items())
    if any(not .5 <= (y-x)/(b-a) <= 1.5 for (a, x), (b, y) in zip(picture, picture[1:])):
        raise ValueError("Unsafe visual acceleration at event")
    return picture


def plan(source, lines, spans, duration, brief, previous):
    beats = brief.get("beats", [])
    cues = source_cues(brief, previous)
    samples = soundtrack(source, 0) if cues else None
    heard = [check_cue(samples, cue) for cue in cues]
    audio = timeline(lines, spans, duration, beats)
    picture = synchronize(audio, spans, heard) if heard else audio
    return {"timeline_ms": audio, "picture_ms": picture, "source_cues": heard,
            "preserved_beats": [dict(b, cut_ms=[mapped(picture, b[key]) for key in ("start_ms", "end_ms")])
                                for b in beats],
            "speech_ms": [[mapped(audio, s["start_ms"]), mapped(audio, s["end_ms"])] for s in spans]}


def waveform(before, after, original, target):
    """Compare the full voiced interval, allowing only the AAC resampling phase."""
    a, b = original
    x, y = target
    if b-a != y-x or a < 0 or x < 0 or b <= a:
        raise ValueError("Speech duration changed")
    reference = before[a*16:b*16]
    if len(reference) != (b-a)*16:
        raise ValueError("Truncated source speech")
    energy = float(np.linalg.norm(reference))
    if energy < 1e-5:
        raise ValueError("No audible speech to verify")
    matches = []
    for shift in range(-2, 3):
        start = x*16 + shift
        if start < 0:
            continue
        candidate = after[start:start+len(reference)]
        if len(candidate) == len(reference):
            matches.append(float(np.dot(candidate, reference)) / (energy * float(np.linalg.norm(candidate)) + 1e-12))
    score = max(matches, default=0)
    if not np.isfinite(score) or score < .95:
        raise ValueError(f"Speech waveform changed ({score:.3f})")
    return round(score, 5)


def verify(source, cut, plan, before, after):
    samples = soundtrack(cut, 0)
    original = soundtrack(source, 0)
    checks = [check_cue(samples, dict(c, ms=mapped(plan["picture_ms"], c["ms"])))
              for c in plan["source_cues"]]
    validate_cues(checks)
    if any(c["status"] != "aligned" for c in checks):
        raise ValueError("Sound cue still outside tolerance after encoding")
    if len(after) != len(plan["speech_ms"]):
        raise ValueError("Unexpected speech count after edit")
    for span, (start, end) in zip(after, plan["speech_ms"]):
        if max(abs(span["start_ms"]-start), abs(span["end_ms"]-end)) > 250:
            raise ValueError("Speech moved outside its preserved interval")
    scores = [waveform(original, samples, (s["start_ms"], s["end_ms"]), target)
              for s, target in zip(before, plan["speech_ms"], strict=True)]
    return checks, scores
