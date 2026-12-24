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

from inspect_performance import digest, open_video, soundtrack
from repair_dialogue import asr, decode, evidence, mux, token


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


def isolated_words(path, spans, model, language):
    # Whole-take ASR can attach the leading silence to the next word.
    samples = soundtrack(path, 0)
    words = []
    for span in spans:
        start = max(0, span["start_ms"] - 100)
        end = min(len(samples) // 16, span["end_ms"] + 100)
        span["words"] = asr["decode_window"](model, samples, language, start, end)
        words.extend(span["words"])
    return words


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("source", "script", "output"):
        parser.add_argument(name, type=Path)
    parser.add_argument("--model-dir", type=Path, required=True)
    parser.add_argument("--language")
    args = parser.parse_args()
    if args.output.exists() or args.output.suffix != ".mp4":
        parser.error("Choose an unused MP4 path")
    script_hash = digest(args.script)
    lines = json.loads(args.script.read_text())["dialogue"]
    checksum = digest(args.source)
    pcm, rate = decode(args.source)
    model = WhisperModel(str(args.model_dir.resolve(strict=True)), device="cpu", compute_type="int8",
                         cpu_threads=4, local_files_only=True)
    before, words = evidence(args.source, model, args.language)
    check_lines(lines, before, words)
    points = timeline(lines, before, round(pcm.shape[1] * 1000 / rate))
    with tempfile.TemporaryDirectory(dir=args.output.parent) as folder:
        video, cut = Path(folder) / "video.mp4", Path(folder) / "cut.mp4"
        audio = stretch(pcm, rate, points)
        picture(args.source, video, points)
        mux(video, cut, audio, rate)
        count = verify_picture(args.source, cut, points)
        after, decoded = evidence(cut, model, args.language)
        isolated = isolated_words(cut, after, model, args.language)
        check_lines(lines, after, isolated)
        if len(decoded) != len(words):
            raise ValueError("Unexpected word count in full mix")
        errors = [span[key] - line[key] for line, span in zip(lines, after) for key in ("start_ms", "end_ms")]
        if max(map(abs, errors)) > 250 or digest(args.source) != checksum:
            raise ValueError(f"Source changed or unexpected speech offsets {errors}")
        if script_hash != digest(args.script):
            raise ValueError("Script changed during processing")
        media_hash = digest(cut)
        report = {"status": "preview", "script_sha256": script_hash, "source_sha256": checksum,
                  "media_sha256": media_hash, "verified_frames": count,
                  "timeline_ms": points, "before": before, "after": after, "errors_ms": errors,
                  "full_mix_words": decoded,
                  "asr_disagreement": list(map(token, decoded)) != list(map(token, isolated)),
                  "transcript": {"media_sha256": media_hash, "words": isolated, "gaps_rechecked": True}}
        os.link(cut, args.output)
        print(json.dumps(report, ensure_ascii=False))


if __name__ == "__main__":
    main()
