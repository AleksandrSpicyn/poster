"""Create a local visual repair preview after repair_dialogue.py or for an isolated blank frame."""

import argparse
import json
import os
import subprocess
import tempfile
from pathlib import Path

import numpy as np

from inspect_motion import detector, inspect
from inspect_performance import digest, open_video
from repair_dialogue import WhisperModel, decode, evidence, token


def bounds(report, motion):
    if report["status"] != "preview" or len(report["edits"]) != 1:
        raise ValueError("Expected a single verified audio repair")
    edit = report["edits"][0]
    start, end = edit["start_ms"], edit["end_ms"]
    if edit["target_ms"] is not None or not 0 < end-start <= 1300:
        raise ValueError("Expected a removed word")
    cues = [cue for cue in motion["mouth_without_voice"]
            if cue["start_ms"] <= end+150 and cue["end_ms"] >= start-150]
    if not cues:
        raise ValueError("No residual mouth motion near edit")
    left = min(start, *(cue["start_ms"] for cue in cues)) - 175
    right = max(end, *(cue["end_ms"] for cue in cues)) + 175
    if right-left > 2000:
        raise ValueError("Motion extends beyond word")
    if any(s["start_ms"] < right+150 and s["end_ms"] > left-150 for s in motion["speech"]):
        raise ValueError("Speech overlaps repair")
    return left, right


def score(a, b):
    delta = np.abs(a-b)
    # Penalize local jumps even against a large, nearly static background.
    tiles = delta.reshape(8, 20, 8, 12).mean(axis=(1, 3))
    return float(delta.mean() + .4 * tiles.max())


def choose(frames, times, left, right, speech, cuts):
    candidates = []
    for i in frames:
        if not i or not left-450 <= times[i] <= left:
            continue
        for j in frames:
            if not right <= times[j] <= right+550 or j+1 >= len(times):
                continue
            if any(times[i-1] <= cut <= times[j+1] for cut in cuts):
                continue
            if any(times[i]-150 < s["end_ms"] and times[j]+150 > s["start_ms"] for s in speech):
                continue
            if i-1 not in frames or j+1 not in frames:
                continue
            cost = score(frames[i-1], frames[j])
            velocity = score(frames[i-1]-frames[i], frames[j]-frames[j+1])
            if cost < 32 and velocity < 20:
                candidates.append((round(cost + .3*velocity, 3), i, j))
    if not candidates:
        raise ValueError("No safe match across the defect")
    return min(candidates)


def timeline(path, window):
    frames, times = {}, []
    with open_video(path) as source:
        if len(source.streams.video) != 1 or len(source.streams.audio) > 1 or len(source.streams) != 1+len(source.streams.audio):
            raise ValueError("Unsupported tracks")
        if source.streams.audio and source.streams.audio[0].start_time != 0:
            raise ValueError("Unsupported audio clock")
        for index, frame in enumerate(source.decode(video=0)):
            ms = frame.time*1000
            if times and ms <= times[-1]:
                raise ValueError("Non-monotonic timestamps")
            times.append(ms)
            if window and window[0]-650 <= ms <= window[1]+750:
                frames[index] = frame.reformat(width=96, height=160, format="gray").to_ndarray().astype(np.int16)
    return frames, np.array(times)


def check_pause(pcm, rate, start, end):
    # VAD does not protect ambience, music or effects. Check each channel and both audio handles.
    left, right = round((start-20)*rate/1000), round((end+20)*rate/1000)
    if left < 0 or right > pcm.shape[1]:
        raise ValueError("Missing audio handles")
    for channel in pcm[:, left:right]:
        if np.mean(channel**2) > 1e-4 or any(np.mean(block**2) > .004
                                             for block in np.array_split(channel, max(1, len(channel)//(rate//50)))):
            raise ValueError("Loud background or transient in cut")


def splice(i, j, times, seconds):
    a, b = times[i]/1000, times[j]/1000
    # The two audio handles overlap symmetrically at the first retained picture.
    filters = (f"[0:v]select='lt(n,{i})+gte(n,{j})',setpts='if(gte(PTS*TB,{b-.000001}),PTS-{b-a}/TB,PTS)'[v];"
               f"[0:a]asplit[x][y];[x]atrim=end={a+.02},asetpts=PTS-STARTPTS[l];"
               f"[y]atrim=start={b-.02},asetpts=PTS-STARTPTS[r];[l][r]acrossfade=d=0.04,atrim=end={seconds-(b-a)}[a]")
    return ["-filter_complex", filters, "-map", "[v]", "-map", "[a]", "-c:a", "aac", "-b:a", "192k"]


def check_speech(before, after, start, end):
    if len(before) != len(after):
        raise ValueError("Speech count changed")
    for old, new in zip(before, after):
        offset = end-start if old["start_ms"] >= end else 0
        if any(abs(old[k]-new[k]-offset) > 100 for k in ("start_ms", "end_ms")):
            raise ValueError("Unexpected change in speech timing")


def audio_duration(path):
    with open_video(path) as video:
        if not video.streams.audio:
            return 0
        audio = video.streams.audio[0]
        if not audio.duration:
            raise ValueError("Unknown audio length")
        return float(audio.duration * audio.time_base)


def check_words(preview, report, model_dir, language):
    transcript = report["transcript"]
    if transcript["media_sha256"] != report["media_sha256"] or not transcript["gaps_rechecked"]:
        raise ValueError("Stale or incomplete transcript")
    model = WhisperModel(str(model_dir.resolve(strict=True)), device="cpu", compute_type="int8",
                         cpu_threads=4, local_files_only=True)
    _, words = evidence(preview, model, language)
    if not words or [token(w) for w in transcript["words"]] != [token(w) for w in words]:
        raise ValueError("Recognized dialogue changed")
    return {"words": words, "media_sha256": digest(preview), "gaps_rechecked": True}


def repair(source, output, engine, report, model_dir=None, language=None):
    if report is not None and model_dir is None:
        raise ValueError("Dialogue edits require a local Whisper model")
    original = digest(source)
    if output.exists() or output.suffix != ".mp4" or (report is not None and report["media_sha256"] != original):
        raise ValueError("Expected a matching source and unused MP4 destination")
    before = inspect(source, engine)
    window = bounds(report, before) if report is not None else None
    frames, times = timeline(source, window)
    seconds = audio_duration(source)
    if window:
        cost, i, j = choose(frames, times, *window, before["speech"], before["cuts_ms"])
        start, end = times[i], times[j]
        check_pause(*decode(source), start, end)
        expected = np.concatenate((times[:i], times[j:]-(end-start)))
        options = splice(i, j, times, seconds)
        action = {"method": "splice", "start_ms": round(start), "end_ms": round(end), "cost": cost}
    else:
        if len(before["flash_candidates"]) != 1:
            raise ValueError("Expected one isolated blank frame")
        i = before["flash_candidates"][0]["frame"]
        start = end = times[i]
        expected = times
        options = ["-filter_complex", f"[0:v]split[x][y];[x][y]freezeframes=first={i}:last={i}:replace={i-1}[v]",
                   "-map", "[v]", "-map", "0:a?", "-c:a", "copy"]
        action = {"method": "replace_flash", "frame": i, "time_ms": round(start)}
    with tempfile.TemporaryDirectory(dir=output.parent) as tmp:
        preview = Path(tmp) / "preview.mp4"
        subprocess.run(["ffmpeg", "-nostdin", "-loglevel", "error", "-n", "-protocol_whitelist", "file",
                        "-i", str(source.resolve()), *options, "-c:v", "libx264", "-crf", "15",
                        "-fps_mode", "vfr", "-enc_time_base:v", "demux", "-movflags", "+faststart", str(preview)],
                       check=True, timeout=600)
        _, actual = timeline(preview, None)
        if len(expected) != len(actual) or np.max(np.abs(actual-expected)) > 1:
            raise ValueError("Video clock changed")
        if abs(audio_duration(preview) - seconds + (end-start)/1000) > .002:
            raise ValueError("Audio length changed")
        after = inspect(preview, engine)
        check_speech(before["speech"], after["speech"], start, end)
        if before["audio"] != after["audio"] or after["flash_candidates"] or original != digest(source):
            raise ValueError("Unexpected picture, source or sound change")
        if window and (any(abs(c-start) < 150 for c in after["cuts_ms"])
                       or any(c["start_ms"] < start+200 and c["end_ms"] > start-200
                              for c in after["mouth_without_voice"])):
            raise ValueError("Unresolved seam or residual mouth motion")
        transcript = check_words(preview, report, model_dir, language) if window else None
        os.link(preview, output)
    return {"source_sha256": original, "media_sha256": digest(output), "status": "preview",
            "action": action, "transcript": transcript, "before": before, "after": after}


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("source", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--model", type=Path, required=True)
    parser.add_argument("--dialogue-report", type=Path, help="Use a verified removed word instead of flash repair")
    parser.add_argument("--model-dir", type=Path, help="Local Whisper directory for speech verification")
    parser.add_argument("--language")
    args = parser.parse_args()
    with detector(args.model) as model:
        result = repair(args.source, args.output, model,
                        json.loads(args.dialogue_report.read_text()) if args.dialogue_report else None, args.model_dir, args.language)
        print(json.dumps(result))
