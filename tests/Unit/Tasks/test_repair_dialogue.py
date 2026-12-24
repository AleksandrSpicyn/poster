"""Offline speech repair tests, using the same environment as inspect_performance."""
import sys
import unittest
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).resolve().parents[3] / "resources/assets"))
import repair_dialogue as repair


class DialogueRepairTest(unittest.TestCase):
    def setUp(self):
        self.spans = [
            {"start_ms": start, "end_ms": start + 400,
             "words": [{"text": word, "probability": .93, "start_ms": start, "end_ms": start + 400}]}
            for start, word in [(200, "Wait!"), (1100, "Wait."), (2100, "Why?")]
        ]
        self.report = {
            "media_sha256": "source",
            "inspection": {
                "media_sha256": "source", "speech_evidence": {"gaps_rechecked": True},
                "dialogue_repetitions": [{"word": "wait", "start_ms": 1120, "end_ms": 1490, "probability": .92}],
            },
            "quality": {"repair_suggestions": [
                {"method": "replace_audio", "reason": "repeated_word", "repetition_index": 0,
                 "start_ms": 1120, "end_ms": 1490}
            ]},
        }
        self.pcm = np.zeros((2, 3400), dtype=np.float32)
        for span in self.spans:
            self.pcm[:, span["start_ms"]:span["end_ms"]] = .5

    def test_remove_only_confirmed_duplicate_including_its_edges(self):
        operations = repair.edits(self.report, self.spans, False)
        output = repair.render(self.pcm, 1000, self.spans, operations, None)
        expected = self.pcm.copy()
        expected[:, 1100:1500] = 0
        np.testing.assert_array_equal(output, expected)
        self.assertEqual(self.pcm[0, 1100], .5)

    def test_reject_unverified_or_merged_word(self):
        for field, value in [("media_sha256", "other"), ("speech_evidence", {"gaps_rechecked": False})]:
            with self.subTest(field=field), self.assertRaises(ValueError):
                repair.edits({**self.report, "inspection": {**self.report["inspection"], field: value}}, self.spans, False)
        self.spans[1]["words"].append({"text": "here"})
        with self.assertRaises(ValueError):
            repair.edits(self.report, self.spans, False)

    def test_refuse_background_damage_or_destination_overlap(self):
        for target, bed in [(None, None), (200, self.pcm*0 + .1), (200, self.pcm*0)]:
            with self.subTest(target=target), self.assertRaises(ValueError):
                repair.render(self.pcm + .1, 1000, self.spans, {1: target}, bed)

    def test_move_whole_line_over_matching_background(self):
        self.report["quality"]["repair_suggestions"] = [
            {"method": "retime_dialogue", "line": 2, "start_ms": 1100, "end_ms": 1500,
             "target_start_ms": 1350, "target_end_ms": 1800}
        ]
        self.report["inspection"]["dialogue_timing"] = [
            {"line": 2, "status": "outside_window", "observed_start_ms": 1100, "observed_end_ms": 1500,
             "planned_start_ms": 1350, "planned_end_ms": 1800}
        ]
        operations = repair.edits(self.report, self.spans, True)
        bed = np.linspace(-.1, .1, 6800, dtype=np.float32).reshape(2, -1)
        output = repair.render(self.pcm + bed, 1000, self.spans, operations, bed)
        expected = self.pcm.copy()
        expected[:, 1100:1500] = 0
        expected[:, 1350:1750] = .5
        np.testing.assert_allclose(output, expected + bed, atol=1e-7)

    def test_recheck_rejects_lost_reply_or_remaining_speech(self):
        words = [s["words"][0] for s in self.spans]
        kept = self.spans[::2]
        repair.verify(self.spans, kept, {1: None}, words, words[::2])
        with self.assertRaises(ValueError):
            repair.verify(self.spans, kept, {1: None}, words, words[:1])
        with self.assertRaises(ValueError):
            repair.verify(self.spans, self.spans, {1: None}, words, words[::2])
