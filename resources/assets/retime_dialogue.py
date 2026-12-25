"""Build a local dialogue cut by mapping the entire picture and mix to script time."""

import argparse
import json
import os
import subprocess
import tempfile
from fractions import Fraction
from pathlib import Path

import av
import numpy as np
from faster_whisper import WhisperModel

import natural_montage
from accept_dialogue import assess
from inspect_performance import digest, open_video
from repair_dialogue import decode, mux, token
from review_dialogue import review


def check_lines(lines, spans, words):
    if not lines or len(lines) != len(spans):
        raise ValueError("Each dialogue line needs one isolated speech region")
    if [word for span in spans for word in span["words"]] != words:
        raise ValueError("Ambiguous word boundaries")
    for line, span in zip(lines, spans):
        expected = token(line)
        if not expected or expected != "".join(map(token, span["words"])):
            raise ValueError("Recognized dialogue differs from the script")


def timeline(lines, spans, duration):
    """Return (source ms, cut ms) knots. Trim only excess lead-in. Keep the tail."""
    if not lines or len(lines) != len(spans):
        raise ValueError("Missing dialogue")
    points = []
    for line, span in zip(lines, spans):
        start, end = [(span[key], line[key]) for key in ("start_ms", "end_ms")]
        if any(type(t) is not int or t < 0 for t in (*start, *end)):
            raise ValueError("Expected nonnegative integer milliseconds")
        if not points:
            points.append((max(0, start[0] - start[1]), 0))
        if start != points[-1]:
            gap, target = (a - b for a, b in zip(start, points[-1]))
            if min(gap, target) <= 0 or not .5 <= gap / target <= 2.5:
                raise ValueError("Overlapping lines or unsafe pause speed")
            points.append(start)
        speech, window = (a - b for a, b in zip(end, start))
        if min(speech, window) <= 0 or not .7 <= speech / window <= 1.3:
            raise ValueError("Unsafe speech speed")
        points.append(end)
    tail = duration - points[-1][0]
    if tail < 0:
        raise ValueError("Speech outside the recording")
    if tail:
        points.append((duration, points[-1][1] + tail))
    return points


def stretch(pcm, rate, points):
    # Work in absolute sample offsets so rounding never accumulates between lines.
    knots = [(round(x * rate / 1000), round(y * rate / 1000)) for x, y in points]
    knots[-1] = (pcm.shape[1], knots[-1][1])
    channels = len(pcm)
    mix = np.zeros((channels, knots[-1][1]), np.float32)
    overlap = min(rate // 100, min(b-a for (_, a), (_, b) in zip(knots, knots[1:])) // 2)
    for (left, start), (right, end) in zip(knots, knots[1:]):
        speed = (right - left) / (end - start)
        fade = min(overlap, int(left / speed)) if start else 0
        # Include handles for the tempo filter's final analysis window and the crossfade.
        first = left - round(fade * speed)
        if abs(right - left - (end - start)) <= 1:
            first = max(0, min(first, pcm.shape[1] - (end - start + fade)))
            clip = pcm[:, first:]
        else:
            clip = pcm[:, first:right + rate // 10]
            tempo = f"rubberband=tempo={speed}:pitch=1:formant=preserved"
            raw = subprocess.run([
                "ffmpeg", "-nostdin", "-v", "error", "-f", "f32le", "-ar", str(rate),
                "-ac", str(channels), "-i", "pipe:0", "-af", tempo, "-f", "f32le", "pipe:1",
            ], input=clip.T.tobytes(), stdout=subprocess.PIPE, check=True).stdout
            clip = np.frombuffer(raw, "<f4").reshape(-1, channels).T
        size = end - start + fade
        if clip.shape[1] < size:
            raise ValueError(f"Insufficient audio handles at {left}, {clip.shape[1]} < {size}")
        if fade:
            weight = np.linspace(0, 1, fade, dtype=np.float32)
            mix[:, start-fade:start] *= 1 - weight
            mix[:, start-fade:start] += clip[:, :fade] * weight
        mix[:, start:end] = clip[:, fade:size]
    return mix


def frames(source, points):
    x, y = zip(*points)
    previous = None
    for frame in source.decode(video=0):
        if frame.pts is None or frame.format.name != "yuv420p":
            raise ValueError("Expected timestamped YUV420P frames")
        ms = frame.time * 1000
        if ms >= x[-1]:
            raise ValueError("Picture extends beyond audio")
        if ms < x[0]:
            previous = frame
            continue
        if previous is not None and ms > x[0] + 1:
            yield previous, 0
        pts = round(np.interp(ms, x, y) * 90)
        yield frame, 0 if previous is not None and ms <= x[0] + 1 else pts
        previous = None


def picture(path, output, points):
    with open_video(path) as source, av.open(str(output), "w") as dest:
        original = source.streams.video[0]
        video = dest.add_stream("libx264", rate=original.average_rate)
        video.codec_context.width, video.codec_context.height = original.codec_context.width, original.codec_context.height
        video.time_base = video.codec_context.time_base = Fraction(1, 90000)
        video.codec_context.options = {"crf": "0", "preset": "veryfast", "bf": "0"}
        for frame, pts in frames(source, points):
            frame.time_base, frame.pts = video.time_base, pts
            dest.mux(video.encode(frame))
        dest.mux(video.encode(None))


def verify_picture(path, output, points):
    with open_video(path) as source, open_video(output) as cut:
        count = 0
        for (before, pts), after in zip(frames(source, points), cut.decode(video=0), strict=True):
            if abs(after.time * 90000 - pts) > 1 or not np.array_equal(before.to_ndarray(), after.to_ndarray()):
                raise ValueError("Picture changed or drifted from the audio clock")
            count += 1
        stream = cut.streams.video[0]
        if not count or abs(float(stream.duration * stream.time_base) * 1000 - points[-1][1]) > 100:
            raise ValueError("Invalid video duration")
        return count


def checked_words(lines, assessment):
    spans = assessment["segments"]
    words = [word for span in spans for word in span["words"]]
    check_lines(lines, spans, words)
    if assessment["unmatched_regions_ms"]:
        raise ValueError("Additional possible speech outside aligned regions")
    if not all(s["majority"] and s["boundaries"]["stable"] for s in spans):
        raise ValueError("Unstable speech regions or conflicting transcripts")
    if len(assessment["full_mix_words"]) != len(words) and not assessment["unconfirmed_edge"]:
        raise ValueError("Unexpected word count in full mix")
    return words


def script_lines(path, binding, selector):
    if binding.get("dialogue_mode") == "nonverbal" and path.suffix == ".md":
        direction = binding.get("instruction")
        if selector or not isinstance(direction, str) or not direction.strip() or direction not in path.read_text():
            raise ValueError("Nonverbal direction is missing from the bound script")
        return []
    plan = json.loads(path.read_text())
    for key in selector:
        plan = plan[key]
    lines = plan["dialogue"]
    if not isinstance(lines, list) or (binding.get("dialogue_mode") == "nonverbal" and lines):
        raise ValueError("Dialogue contradicts the bound script")
    return lines


def process(source, script, output, model, language, report, selector=(), brief=None, previous=None):
    checksum = report["source_sha256"]
    lines = None
    if script:
        report["script_sha256"] = digest(script)
        if "binding" in report and report["script_sha256"] != report["binding"]["script_sha256"]:
            raise ValueError("Script changed during analysis")
        lines = script_lines(script, report.get("binding", {}), selector)
    assessment = review(source, model, language, lines)
    if digest(source) != checksum:
        raise ValueError("Source changed during analysis")
    report["source_review"] = assessment
    before = assessment["segments"]
    if (lines == [] and report.get("binding", {}).get("dialogue_mode") == "nonverbal"
            or lines is None and report.get("series_dialogue_policy", {}).get("mode") == "nonverbal"):
        report["status"] = "check_unplanned_voice" if before or assessment.get("unmatched_regions_ms") else "nonverbal"
        return
    if not before and lines:
        raise ValueError("No isolated speech for expected lines")
    if not before or not lines:
        report["status"] = "missing_script" if before else assessment["status"]
        return
    natural = brief is not None
    if natural and brief and (brief["source_sha256"] != checksum or brief["script_sha256"] != report["script_sha256"]):
        raise ValueError("Stale editing brief")
    if (not natural or not brief.get("sound_cues")) and len(lines) == len(before) and all(
            span["boundaries"]["within_tolerance"] for span in before):
        check_lines(lines, before, [w for span in before for w in span["words"]])
        report["status"] = "already_aligned" if assessment["status"] == "consistent" else "needs_review"
        return
    if natural:
        reliable = natural_montage.prepare(lines, assessment)
    else:
        checked_words(lines, assessment)
        if assessment["asr_disagreement"] and not assessment["unconfirmed_edge"]:
            raise ValueError("Source words disputed by full mix")
    pcm, rate = decode(source)
    duration = round(pcm.shape[1] * 1000 / rate)
    if natural:
        report.update(natural_montage.plan(source, lines, before, duration, brief, previous))
        points, visual = report["timeline_ms"], report["picture_ms"]
    else:
        points = visual = timeline(lines, before, duration)
    with tempfile.TemporaryDirectory(dir=output.parent) as folder:
        video, cut = Path(folder) / "video.mp4", Path(folder) / "cut.mp4"
        audio = stretch(pcm, rate, points)
        picture(source, video, visual)
        mux(video, cut, audio, rate)
        count = verify_picture(source, cut, visual)
        post = review(cut, model, language, lines, before)
        report["cut_review"] = post
        after = post["segments"]
        pending = None
        if natural:
            cues, scores = natural_montage.verify(source, cut, report, before, after)
            report.update(sound_cues=cues, speech_correlation=scores)
            isolated = [word for span in after for word in span["words"]]
            try:
                checked_words(lines, post)
            except ValueError as error:
                pending = str(error)
            if not reliable:
                pending = "Source recognition needs review"
            elif not all(s["boundaries"]["within_tolerance"] for s in after):
                pending = "Preserving performance requires different script windows"
        else:
            isolated = checked_words(lines, post)
            if not all(span["boundaries"]["within_tolerance"] for span in after):
                raise ValueError("Speech outside tolerance after edit")
        if digest(source) != checksum or report["script_sha256"] != digest(script):
            raise ValueError("Source or script changed during processing")
        media_hash = digest(cut)
        errors = [span[key] - line[key] for line, span in zip(lines, after) for key in ("start_ms", "end_ms")]
        transcript = {"media_sha256": media_hash, "words": isolated, "gaps_rechecked": True}
        decision = ({"status": "review", "reason": pending} if pending else
                    assess(cut, points, post, model, language, stretch, lines, transcript))
        if digest(cut) != media_hash or digest(source) != checksum or digest(script) != report["script_sha256"]:
            raise ValueError("Media or script changed during acceptance")
        os.link(cut, output)
        report.update(status="preview", media_sha256=media_hash, verified_frames=count,
                      timeline_ms=points, before=before, after=after, errors_ms=errors,
                      full_mix_words=post["full_mix_words"], asr_disagreement=post["asr_disagreement"],
                      transcript=transcript, timing_acceptance=decision)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("source", "script", "output"):
        parser.add_argument(name, type=Path)
    parser.add_argument("--model-dir", type=Path, required=True)
    parser.add_argument("--language")
    parser.add_argument("--montage", type=Path, help="Single shot brief with source-clock cues")
    args = parser.parse_args()
    if args.output.exists() or args.output.suffix != ".mp4":
        parser.error("Choose an unused MP4 path")
    model = WhisperModel(str(args.model_dir.resolve(strict=True)), device="cpu", compute_type="int8",
                         cpu_threads=4, local_files_only=True)
    report = {"source_sha256": digest(args.source)}
    brief = json.loads(args.montage.read_text()) if args.montage else None
    process(args.source, args.script, args.output, model, args.language, report, brief=brief)
    print(json.dumps(report, ensure_ascii=False))


if __name__ == "__main__":
    main()
