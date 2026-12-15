"""Run with the local Python environment used by resources/assets/transcribe-take.py."""
import importlib.util
import unittest
from pathlib import Path
from unittest.mock import patch

import numpy as np


path = Path(__file__).resolve().parents[3] / "resources/assets/transcribe-take.py"
spec = importlib.util.spec_from_file_location("transcribe_take", path)
exporter = importlib.util.module_from_spec(spec)
spec.loader.exec_module(exporter)


def word(text, start, end, probability=0.91):
    return {"text": text, "start_ms": start, "end_ms": end, "probability": probability}


class TestRecheckGaps(unittest.TestCase):
    def recover(self, regions, decodes, words):
        regions = [{"start": a * 16, "end": b * 16} for a, b in regions]
        with patch.object(exporter, "get_speech_timestamps", return_value=regions), \
                patch.object(exporter, "decode_window", side_effect=decodes):
            return exporter.recheck_gaps(None, np.zeros(48000, dtype=np.float32), "en", words)

    def test_repeated_word_is_separate_from_the_neighbor_in_context(self):
        prior = word("Wait", 300, 590)
        isolated = word("Wait!", 1450, 1650)
        context = [prior, word("wait", 1510, 1690)]
        self.assertEqual(self.recover([(310, 580), (1500, 1700)],
                                      [[isolated], [isolated], context], [prior]),
                         [word("Wait!", 1500, 1700)])

    def test_disagreement_or_weak_evidence_keeps_the_gap(self):
        island = [(1500, 1700)]
        first = [word("Stop", 1480, 1650)]
        for second in [[word("Top", 1490, 1640)], [word("Stop", 1490, 1640, 0.4)]]:
            with self.subTest(second=second):
                self.assertEqual(self.recover(island, [first, second], []), [])

    def test_one_long_context_word_cannot_count_as_both_occurrences(self):
        prior = word("Wait", 300, 590)
        isolated = [word("Wait", 1470, 1650)]
        self.assertEqual(self.recover([(310, 580), (1500, 1700)],
                                      [isolated, isolated, [word("Wait", 400, 1600)]], [prior]), [])

    def test_silence_and_already_covered_speech_are_not_decoded_again(self):
        existing = [word("Yes", 300, 600)]
        self.assertEqual(self.recover([], [], existing), [])
        self.assertEqual(self.recover([(300, 640)], [], existing), [])


if __name__ == "__main__":
    unittest.main()
