"""Unprompted English word and emission-time evidence on the original playback clock."""

import hashlib
import json
from itertools import groupby

import numpy as np
import onnxruntime as ort
from faster_whisper.vad import VadOptions, get_speech_timestamps

from inspect_performance import digest, open_video, soundtrack
from repair_dialogue import token
from review_dialogue import TOLERANCE_MS

MODEL_HASH = "cd5040c147381580ed73258143dd8e0c28e800a09e74ee42ee2b3e8cb4d760a3"
VOCAB_HASH = "4178db26b3c7570f6a47f14ac6a1c7b32950b8c2800fb097287e53776934f1c5"


def words(logits, labels, offset):
    """Collapse identical adjacent symbols before removing CTC blanks."""
    if logits.ndim != 2 or logits.shape[1] != len(labels) or not np.isfinite(logits).all():
        raise ValueError("Invalid speech logits")
    output = []
    letters = []
    end = start = 0
    scores = []
    frame = 0
    for index, group in groupby(logits.argmax(axis=1)):
        length = sum(1 for _ in group)
        stop = frame + length
        symbol = labels[index]
        if symbol == "|":
            if letters:
                output.append(dict(text="".join(letters), start_ms=start, end_ms=end, confidence=min(scores)))
            letters, scores = [], []
        elif symbol != "<pad>":
            if not letters:
                start = offset + frame * 20
            end = offset + (stop-1) * 20 + 25
            relative = logits[frame:stop] - logits[frame:stop, index, None]
            confidence = (1 / np.exp(relative).sum(axis=1)).max()
            scores.append(float(confidence))
            letters.append(symbol.lower())
        frame = stop
    if letters:
        output.append(dict(text="".join(letters), start_ms=start, end_ms=end, confidence=min(scores)))
    return output


class AcousticReader:
    def __init__(self, directory):
        model, vocab = directory / "model_quantized.onnx", directory / "vocab.json"
        if digest(model) != MODEL_HASH or digest(vocab) != VOCAB_HASH:
            raise ValueError("Unexpected speech model or vocabulary")
        self.labels = {i: k for k, i in json.loads(vocab.read_text()).items()}
        options = ort.SessionOptions()
        options.intra_op_num_threads = 4
        self.session = ort.InferenceSession(str(model), options, providers=["CPUExecutionProvider"])

    def decode(self, samples, start, end):
        part = samples[start*16:end*16]
        if len(part) < 400:
            return []
        signal = (part - part.mean()) / np.sqrt(part.var() + 1e-7)
        logits = self.session.run(["logits"], {"input_values": signal[None]})[0][0]
        return words(logits, self.labels, start)

    def inspect(self, path, expected_hash, segments, language):
        if language != "en":
            return {"status": "unsupported_language"}
        if digest(path) != expected_hash:
            raise ValueError("Changed speech evidence source")
        with open_video(path) as video:
            if video.streams.video[0].start_time != 0:
                return {"status": "unsupported_clock", "media_sha256": expected_hash}
        samples = soundtrack(path, 0)
        if samples is None:
            return {"status": "no_audio", "media_sha256": expected_hash}
        duration = len(samples)//16
        # Long compilations are analysed by utterance. A missing whole-track reading cannot clear a gap.
        full = self.decode(samples, 0, duration) if duration <= 30000 else None
        options = VadOptions(min_speech_duration_ms=180, min_silence_duration_ms=240, speech_pad_ms=0)
        unpadded = [[s["start"] // 16, s["end"] // 16] for s in get_speech_timestamps(samples, options)]
        readings = []
        for i, span in enumerate(segments):
            a, b = span["start_ms"], span["end_ms"]
            left = max(0, a-400, (segments[i-1]["end_ms"] + a)//2 if i else 0)
            right = min(duration, b+400, (b + segments[i+1]["start_ms"])//2 if i+1 < len(segments) else duration)
            readings.append(self.decode(samples, left, right) if 0 < right-left <= 30000 else [])
        if digest(path) != expected_hash:
            raise ValueError("Media changed during speech measurement")
        return dict(status="measured", media_sha256=expected_hash, model_sha256=MODEL_HASH,
                    full=full, regions=readings, unpadded_ms=unpadded, pcm_sha256=hashlib.sha256(samples.astype("<f4", copy=False)).hexdigest())


def compare_lines(lines, review, measured):
    if measured["status"] != "measured":
        return []
    results = []
    spans = review["segments"]
    for i, line in enumerate(lines):
        expected = line["text"].split()
        keys = [token({"text": w}) for w in expected]
        if len(lines) != len(spans):
            results.append(dict(line=i+1, status="region_count_mismatch"))
            continue
        isolated = measured["regions"][i]
        span = spans[i]
        heard = [token(w) for w in isolated]
        whisper = [token(w) for w in span["words"]]
        result = dict(line=i+1, expected=expected, independent=isolated, whisper=span["words"])
        if keys and keys == heard == whisper:
            status = "agreement"
        elif heard == keys:
            status = "independent_matches_script"
        elif whisper == keys:
            status = "whisper_matches_script"
        else:
            status = "disputed"
        if isolated:
            result["edge_delta_ms"] = [isolated[0]["start_ms"]-span["start_ms"], isolated[-1]["end_ms"]-span["end_ms"]]
        results.append(dict(result, status=status))
    return results


def confirmed_words(lines, review, measured):
    """Require complete unprompted agreement before using independent word timestamps."""
    expected = [token({"text": w}) for line in lines for w in line["text"].split()]
    if (not expected or measured["status"] != "measured" or not measured["full"]
            or expected != list(map(token, measured["full"]))
            or expected != list(map(token, review["full_mix_words"]))
            or review["unmatched_regions_ms"] or review["unconfirmed_edge"]):
        raise ValueError("Whole-track readings disagree or contain additional speech")
    if len(lines) != len(measured["unpadded_ms"]):
        raise ValueError("Unpadded speech count differs")
    output = []
    for line, span, region, (start, end) in zip(lines, review["segments"], measured["regions"],
                                                measured["unpadded_ms"], strict=True):
        keys = [token({"text": w}) for w in line["text"].split()]
        if (not span["majority"] or not span["boundaries"]["stable"] or not region
                or list(map(token, region)) != keys or list(map(token, span["words"])) != keys):
            raise ValueError("Isolated readings disagree")
        for local_word, full in zip(region, measured["full"][len(output):len(output)+len(region)], strict=True):
            if (min(local_word["confidence"], full["confidence"]) < .8
                    or any(abs(full[k]-local_word[k]) > 120 for k in ("start_ms", "end_ms"))
                    or (output and local_word["start_ms"] < output[-1]["end_ms"])):
                raise ValueError("Uncertain independent word timing")
            output.append(dict(text=local_word["text"], start_ms=local_word["start_ms"],
                               end_ms=local_word["end_ms"], probability=local_word["confidence"]))
        windows = span["boundaries"]["windows_ms"]
        if (len(windows) != 3 or any(a >= end or b <= start for a, b in windows)
                or abs(region[0]["start_ms"] - start) > TOLERANCE_MS
                or abs(region[-1]["end_ms"] - end) > TOLERANCE_MS):
            raise ValueError("Independent reading disagrees with acoustic boundaries")
    return output
