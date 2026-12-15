"""Export a read-only Poster take inspection request from a local video and Whisper model.

Usage: python transcribe-take.py TAKE.mp4 --model-dir LOCAL_MODEL --language en > inspection.json
Requires faster-whisper with its bundled Silero VAD, onnxruntime, numpy, ffmpeg and ffprobe.
The audio is processed on CPU. No provider or Poster API calls are made.
"""

import argparse
import hashlib
import json
import subprocess
import unicodedata
from pathlib import Path

import numpy as np
from faster_whisper import WhisperModel
from faster_whisper.vad import VadOptions, get_speech_timestamps


def word_key(text):
    return "".join(char for char in unicodedata.normalize("NFKC", text).casefold() if char.isalnum())


def recognized_words(segments, offset_ms, limit_ms):
    words = []
    for segment in segments:
        for word in segment.words:
            start = offset_ms + round(word.start * 1000)
            end = min(offset_ms + round(word.end * 1000), limit_ms)
            if end > start and word.word.strip():
                words.append({"text": word.word.strip(), "start_ms": start, "end_ms": end,
                              "probability": float(word.probability)})
    return words


def decode_window(model, samples, language, start, end):
    segments, _ = model.transcribe(samples[start * 16:end * 16], language=language, beam_size=5,
                                   word_timestamps=True, condition_on_previous_text=False)
    return recognized_words(segments, start, end)


def recheck_gaps(model, samples, language, words):
    """Recover only distinct, consistently decoded speech missed by the full-track pass."""
    # VAD and ASR clocks run on the same decoded 16 kHz PCM. Inspect only separate speech islands:
    # a noisy tail or a boundary shared with an existing word cannot establish an extra utterance.
    options = VadOptions(threshold=0.6, min_speech_duration_ms=120,
                         min_silence_duration_ms=150, speech_pad_ms=0)
    regions = [(r["start"] // 16, r["end"] // 16) for r in get_speech_timestamps(samples, options)]
    duration = len(samples) // 16
    added = []
    for i, (start, end) in enumerate(regions):
        if any(w["end_ms"] + 240 > start and w["start_ms"] - 240 < end for w in words):
            continue

        left = regions[i - 1][1] if i else 0
        right = regions[i + 1][0] if i + 1 < len(regions) else duration
        narrow = (max(left, start - 200), min(right, end + 200))
        wide = (max(left, start - 400), min(right, end + 400))
        if narrow == wide:
            continue
        first = decode_window(model, samples, language, *narrow)
        second = decode_window(model, samples, language, *wide)
        tokens = [word_key(w["text"]) for w in first]
        if not tokens or not all(tokens) or tokens != [word_key(w["text"]) for w in second]:
            continue
        if any(w["probability"] < 0.75 or w["end_ms"] <= start or w["start_ms"] >= end for w in first + second):
            continue

        # When the transcript already covers a neighboring island, a wider crop must identify
        # the new phrase in its own acoustic interval, apart from words in the neighbor.
        neighbors = []
        for neighbor in regions[max(0, i - 1):i] + regions[i + 1:i + 2]:
            a, b = neighbor
            covered = [w for w in words if w["end_ms"] > a and w["start_ms"] < b]
            if covered:
                neighbors.append((max(start - b, a - end), a, b, covered))
        if neighbors:
            distance, a, b, covered = min(neighbors, key=lambda n: n[0])
            if distance < 5000:
                context = decode_window(model, samples, language, max(0, min(a, start) - 400),
                                        min(duration, max(b, end) + 400))
                local = [w for w in context if w["end_ms"] > start and w["start_ms"] < end]
                adjacent = [word_key(w["text"]) for w in context
                            if w["end_ms"] > a and w["start_ms"] < b and w not in local]
                if (tokens != [word_key(w["text"]) for w in local] or any(w["probability"] < 0.75 for w in local)
                        or not any(word_key(w["text"]) in adjacent for w in covered)):
                    continue

        # ASR commonly aligns isolated words to the silence at the crop edge. Use the VAD
        # envelope for the utterance edges; require agreement on any interior word boundaries.
        recovered = []
        for j, (x, y) in enumerate(zip(first, second)):
            if j and abs(x["start_ms"] - y["start_ms"]) > 180:
                break
            if j + 1 < len(first) and abs(x["end_ms"] - y["end_ms"]) > 180:
                break
            begin = start if not j else max(start, round((x["start_ms"] + y["start_ms"]) / 2))
            finish = end if j + 1 == len(first) else min(end, round((x["end_ms"] + y["end_ms"]) / 2))
            if finish <= begin or (recovered and begin < recovered[-1]["end_ms"]):
                break
            recovered.append({"text": x["text"], "start_ms": begin, "end_ms": finish,
                              "probability": min(x["probability"], y["probability"])})
        else:
            added.extend(recovered)
    return added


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
    segments, info = model.transcribe(samples, language=args.language, beam_size=5, word_timestamps=True,
                                      condition_on_previous_text=False)
    words = recognized_words(segments, 0, round(duration * 1000))
    additions = recheck_gaps(model, samples[:round(duration * 16000)], info.language, words)
    words = sorted(words + additions, key=lambda w: w["start_ms"])
    with args.video.open("rb") as video:
        if hashlib.file_digest(video, "sha256").hexdigest() != digest:
            parser.error("The video changed during transcription.")
    print(json.dumps({"transcript": {"media_sha256": digest, "words": words, "gaps_rechecked": True}}, ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
