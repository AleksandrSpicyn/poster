"""Exercise shared picture/mix clocks without speech models or production media."""
import sys
import tempfile
import unittest
from pathlib import Path

import av
import numpy as np

sys.path.insert(0, str(Path(__file__).resolve().parents[3] / "resources/assets"))
import retime_dialogue as edit


def intervals(*pairs):
    return [{"start_ms": a, "end_ms": b} for a, b in pairs]


class DialogueCutTest(unittest.TestCase):
    def test_three_lines_keep_order_reaction_and_tail(self):
        targets = intervals((200, 700), (900, 1400), (1600, 2100))
        speech = intervals((500, 1100), (1500, 1900), (2100, 2600))

        points = edit.timeline(targets, speech, 3000)

        self.assertEqual(points, [(300, 0), (500, 200), (1100, 700), (1500, 900),
                                  (1900, 1400), (2100, 1600), (2600, 2100), (3000, 2500)])

    def test_reject_ambiguous_or_extreme_edits(self):
        for lines in ([], intervals((0, 100)), intervals((0, 0)), intervals((-1, 500)),
                      intervals((0, 500), (400, 900)), intervals((0, 500), (510, 1010))):
            with self.subTest(lines=lines), self.assertRaises(ValueError):
                edit.timeline(lines, intervals((0, 500), (800, 1300))[:max(len(lines), 1)], 1500)

    def test_no_extra_or_misattributed_words(self):
        words = [{"text": "Да!"}, {"text": "Нет."}]
        spans = [{"words": [w]} for w in words]
        edit.check_lines(words, spans, words)
        with self.assertRaises(ValueError):
            edit.check_lines(words, spans, words + words[:1])
        with self.assertRaises(ValueError):
            edit.check_lines(words[::-1], spans, words)

    def test_variable_frame_clock_and_stereo_mix(self):
        with tempfile.TemporaryDirectory() as folder:
            source, video, cut = [Path(folder) / name for name in ("source.mp4", "v.mp4", "cut.mp4")]
            with av.open(str(source), "w") as dest:
                stream = dest.add_stream("libx264", rate=25)
                stream.codec_context.width = stream.codec_context.height = 64
                for i in range(40):
                    frame = av.VideoFrame.from_ndarray(np.full((64, 64, 3), i * 5, np.uint8), format="rgb24")
                    frame.pts = i
                    dest.mux(stream.encode(frame))
                dest.mux(stream.encode(None))
            points = edit.timeline(intervals((150, 650)), intervals((400, 1000)), 1600)
            pcm = np.zeros((2, 76800), np.float32)
            pcm[0, 24000:28800] = .1

            audio = edit.stretch(pcm, 48000, points)
            edit.picture(source, video, points)
            edit.mux(video, cut, audio, 48000)

            self.assertEqual(edit.verify_picture(source, cut, points), 34)
            self.assertEqual(audio.shape, (2, 60000))
            self.assertGreater(audio[0, 10560:16800].max(), .05)
            self.assertFalse(audio[1].any())
            self.assertEqual(edit.decode(cut)[0].shape, audio.shape)
