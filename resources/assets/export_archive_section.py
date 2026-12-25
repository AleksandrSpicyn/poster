"""Export a contiguous section and verify its picture, playback clock and original mix."""
import subprocess
import tempfile
from pathlib import Path

import numpy as np

from inspect_performance import digest, open_video, soundtrack


def bounds(path, start, end):
    if type(start) is not int or type(end) is not int or not 0 <= start < end:
        raise ValueError("Invalid section")
    first = last = None
    with open_video(path) as source:
        stream = source.streams.video[0]
        if stream.start_time != 0 or not stream.duration:
            raise ValueError("Unsupported video clock")
        duration = float(stream.duration*stream.time_base)
        if end > round(duration*1000):
            raise ValueError("Section exceeds the recording")
        for index, frame in enumerate(source.decode(video=0)):
            ms = round(frame.time*1000)
            if first is None and ms >= start:
                first = index,frame.time
            if ms >= end:
                last = index,frame.time
                break
            last = index+1,duration
    if first is None or last is None or first[0] >= last[0]:
        raise ValueError("Section contains no frame")
    return first, last


def export_section(path, checksum, span, folder):
    if span["crosses"] or not span["contains"]:
        raise ValueError("Section cuts a protected event or lacks measured content")
    if digest(path) != checksum:
        raise ValueError("Changed section source")
    (first, start), (last, stop) = bounds(path, span["start_ms"], span["end_ms"])
    target = folder/f"{checksum}-{first}-{last}.mp4"
    original = soundtrack(path,0)
    with tempfile.TemporaryDirectory(dir=folder) as tmp:
        file = Path(tmp)/"section.mp4"
        command = ["ffmpeg","-nostdin","-v","error","-n","-i",str(path),"-map","0:v:0",
                   "-vf",f"trim=start_frame={first}:end_frame={last},setpts=PTS-STARTPTS",
                   "-fps_mode","vfr","-enc_time_base","1:90000","-video_track_timescale","90000",
                   "-c:v","libx264","-preset","veryfast","-crf","0","-threads","2","-bf","0"]
        if original is None:
            command += ["-an"]
        else:
            command += ["-map","0:a:0","-af",f"aresample=async=1:first_pts=0,atrim=start={start:.9f}:end={stop:.9f},asetpts=PTS-STARTPTS",
                        "-c:a","alac"]
        subprocess.run([*command,"-movflags","+faststart",str(file)],check=True,timeout=240)
        count = 0
        with open_video(path) as source, open_video(file) as copy:
            selected = (f for index,f in enumerate(source.decode(video=0)) if first <= index < last)
            for expected, actual in zip(selected, copy.decode(video=0), strict=True):
                if (abs(actual.time-(expected.time-start)) > 1/45000
                        or not np.array_equal(actual.to_ndarray(),expected.to_ndarray())):
                    raise ValueError("Changed section picture or timestamp")
                count += 1
            duration = copy.streams.video[0].duration * copy.streams.video[0].time_base
            if abs(float(duration)-(stop-start)) > .1:
                raise ValueError("Section duration mismatch")
        rendered = soundtrack(file,0)
        score = None
        if original is not None:
            reference = original[round(start*16000):round(stop*16000)]
            if rendered is None or abs(len(rendered)-len(reference)) > 32:
                raise ValueError("Changed section audio duration")
            n = min(len(reference),len(rendered))
            if not n:
                raise ValueError("Empty section audio")
            reference = reference[:n]
            rendered = rendered[:n]
            if np.linalg.norm(reference) > 1e-5:
                score = float(np.dot(reference,rendered) / max(1e-12,np.linalg.norm(reference)*np.linalg.norm(rendered)))
                if not np.isfinite(score) or score < .99:
                    raise ValueError("Changed section audio on source clock")
            elif np.linalg.norm(rendered) > 1e-5:
                raise ValueError("Unexpected sound in silent section")
        elif rendered is not None:
            raise ValueError("Unexpected audio track")
        if count != last-first or digest(path) != checksum:
            raise ValueError("Incomplete section verification")
        file.rename(target)
    return dict(file=str(target.relative_to(folder.parent)), media_sha256=digest(target), frames=count,
                source_sha256=checksum, audio_correlation=score, start_ms=round(start*1000),end_ms=round(stop*1000))
