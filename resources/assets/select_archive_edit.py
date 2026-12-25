"""Evaluate an original and its proposed edit together, with evidence on both media clocks."""

from collections import Counter

from editorial_evidence import route


def confirmed_breaks(review):
    if not review:
        return []
    observed = [i["evidence"]["ms"] for i in review["issues"] if i["area"] == "editing"
                and i["reason"] == "observed_issue" and i["severity"] == "repair"]
    return [ms for ms in review["cuts_ms"] if any(abs(ms-t) <= 120 for t in observed)]


def sections(review, duration, beats):
    """Find reusable uninterrupted sections. Keep a split line or action visible in the report."""
    breaks = confirmed_breaks(review)
    if not breaks:
        return []
    notes = review.get("observations", {}).get("action", [])
    notes = notes if isinstance(notes,list) else [notes]
    beats = [*beats, *[(p["ms"],p["end_ms"]) for p in notes if p.get("required") and p.get("verdict")=="pass"]]
    protected = [(max(0,s["start_ms"]-120), min(duration,s["end_ms"]+120), f"line {i}") for i, s in enumerate(review["speech"], 1)]
    protected.extend((a, b, f"action {i}") for i, (a, b) in enumerate(beats, 1))
    protected.extend((c["ms"], c["ms"]+1, "sound cue") for c in review["sound_cues"])
    edges = [0, *sorted({ms for ms in breaks if 0 < ms < duration}), duration]
    fragments = []
    for start, end in zip(edges, edges[1:]):
        inside = [name for a,b,name in protected if start <= a and b <= end]
        clipped = [name for a,b,name in protected if a < end and b > start and not (start <= a and b <= end)]
        excluded = [name for a,b,name in protected if b <= start or a >= end]
        fragments.append(dict(start_ms=start, end_ms=end, contains=inside, crosses=clipped, excludes=excluded,
                              required_events_covered=bool(beats) and len(inside)==len(protected)))
    return fragments


def decide(item, original, cut):
    active = cut if cut is not None else original
    failures = [i for i in active["issues"] if i["severity"] == "repair"]
    questions = [i for i in active["issues"] if i["severity"] != "repair"]
    timing = item.get("alternate_timing")
    if failures:
        decision = "repair"
    elif active["verdict"] == "missing_context":
        decision = "link_script"
    elif active["verdict"] == "recommend":
        decision = "candidate"
    elif timing == "verified":
        decision = "review_art"
    elif cut is not None and item.get("timing") != "accepted":
        decision = "review_dialogue"
    else:
        decision = "review_art"
    reasons = failures or questions
    actions = list(dict.fromkeys(route(i) for i in reasons))
    return dict(next=decision, actions=actions, variant=active["variant"], media_sha256=active["media_sha256"],
                defects=[dict(area=i["area"], reason=i["reason"], evidence=i["evidence"]) for i in failures],
                checks=dict(Counter(i["area"] for i in questions)))
