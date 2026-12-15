"""Export a read-only Poster take inspection request from a local video and Whisper model.

Usage: python transcribe-take.py TAKE.mp4 --model-dir LOCAL_MODEL --language en > inspection.json
Requires faster-whisper, numpy, ffmpeg and ffprobe in the operator's environment.
The audio is processed on CPU. No provider or Poster API calls are made.
"""

import argparse
import hashlib
import json
import subprocess
from pathlib import Path

import numpy as np
from faster_whisper import WhisperModel


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("video", type=Path)
    parser.add_argument("--model-dir", required=True, type=Path)
    parser.add_argument("--language", help="Spoken language code; default is automatic detection")
    args = parser.parse_args()
    if not args.model_dir.is_dir():
        parser.error("Supply an existing local CTranslate2 model directory.")

    with args.video.open("rb") as video:
        digest = hashlib.file_digest(video, "sha256").hexdigest()
    common = ["-v", "error", "-protocol_whitelist", "file,pipe", "-f", "mov"]
    stream = subprocess.run(
        ["ffprobe", *common, "-select_streams", "v:0", "-show_entries", "stream=start_time,duration",
         "-of", "json", str(args.video)], capture_output=True, check=True, timeout=20,
    )
    video = json.loads(stream.stdout)["streams"][0]
    duration = float(video["duration"])
    origin = float(video["start_time"])
    # Match the inspector's presentation clock, including delayed audio, container edits and preroll.
    pcm = subprocess.run(
        ["ffmpeg", *common, "-nostdin", "-copyts", "-i", str(args.video), "-map", "0:a:0", "-vn",
         "-t", f"{duration:.6f}", "-af", f"asetpts=PTS-({origin:.6f})/TB,aresample=16000:async=1:first_pts=0",
         "-ac", "1", "-f", "s16le", "pipe:1"], capture_output=True, check=True, timeout=120,
    ).stdout
    if not pcm:
        parser.error("The video contains no decodable audio samples.")
    samples = np.frombuffer(pcm, dtype="<i2").astype(np.float32) / 32768
    model = WhisperModel(str(args.model_dir), device="cpu", compute_type="int8", cpu_threads=4, local_files_only=True)
    segments, _ = model.transcribe(samples, language=args.language, beam_size=5, word_timestamps=True,
                                   condition_on_previous_text=False)
    words = []
    for segment in segments:
        for word in segment.words:
            start = round(word.start * 1000)
            end = min(round(word.end * 1000), round(duration * 1000))
            if end <= start or not word.word.strip():
                continue
            words.append({"text": word.word.strip(), "start_ms": start, "end_ms": end,
                          "probability": float(word.probability)})
    with args.video.open("rb") as video:
        if hashlib.file_digest(video, "sha256").hexdigest() != digest:
            parser.error("The video changed during transcription.")
    print(json.dumps({"transcript": {"media_sha256": digest, "words": words}}, ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
