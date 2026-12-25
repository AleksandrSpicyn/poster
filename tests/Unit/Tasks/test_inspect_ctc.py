"""An independent transcript can corroborate a word clock only on complete matching audio."""
import csv
import sys
import tempfile
import unittest
from copy import deepcopy
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).resolve().parents[3] / "resources/assets"))
from inspect_ctc import compare_lines, confirmed_words, words
from montage_report import recognition_report


class AcousticEvidenceTest(unittest.TestCase):
    def setUp(self):
        self.lines = [dict(text="All"), dict(text="Well")]
        first = dict(text="all", start_ms=300, end_ms=460, confidence=.97)
        second = dict(text="well", start_ms=950, end_ms=1120, confidence=.98)
        self.measured = dict(status="measured", full=[first.copy(), second.copy()], regions=[[first], [second]],
                             unpadded_ms=[[270, 500], [920, 1200]])
        self.review = dict(full_mix_words=self.measured["full"], unconfirmed_edge=None, unmatched_regions_ms=[],
                           segments=[dict(words=[w], majority=True, start_ms=a, end_ms=b,
                                          boundaries=dict(stable=True, windows_ms=[[a, b]]*3))
                                     for w, (a, b) in zip(self.measured["full"], self.measured["unpadded_ms"])])

    def test_decode_duplicates_after_blank_and_keep_complete_emission_time(self):
        ids = [0, 2, 2, 0, 3, 0, 3, 1, 0, 2]
        logits = np.full((len(ids), 4), -7.)
        logits[np.arange(len(ids)), ids] = 7.

        result = words(logits, {0: "<pad>", 1: "|", 2: "A", 3: "L"}, 400)

        self.assertEqual([(w["text"], w["start_ms"], w["end_ms"]) for w in result],
                         [("all", 420, 545), ("a", 580, 605)])

    def test_independent_clock_is_never_snapped_to_a_script_time(self):
        result = confirmed_words(self.lines, self.review, self.measured)

        self.assertEqual([w["end_ms"] for w in result], [460, 1120])
        self.assertEqual([w["probability"] for w in result], [.97, .98])

    def test_missing_audio_whole_reading_repeats_weak_words_and_shifted_regions_stay_open(self):
        for mutate in [
            lambda m: m.update(status="no_audio"), lambda m: m.update(full=None),
            lambda m: m["full"].append(m["full"][-1]), lambda m: m["full"][0].update(text="old"),
            lambda m: m["regions"][0][0].update(confidence=.79),
            lambda m: m["full"][0].update(start_ms=1), lambda m: m["unpadded_ms"][0].__setitem__(1, 900),
            lambda m: m.update(unpadded_ms=[[200, 1210]])]:
            measured = deepcopy(self.measured)
            mutate(measured)
            with self.assertRaises(ValueError):
                confirmed_words(self.lines, self.review, measured)

    def test_diagnose_each_line_even_when_another_is_wrong(self):
        measured = deepcopy(self.measured)
        measured["regions"][0][0]["text"] = "old"

        result = compare_lines(self.lines, self.review, measured)

        self.assertEqual([line["status"] for line in result], ["whisper_matches_script", "agreement"])
        self.assertEqual(result[1]["edge_delta_ms"], [30, -80])

    def test_missing_line_count_gives_no_invented_word_assignment(self):
        result = compare_lines(self.lines + [dict(text="Late")], self.review, self.measured)
        self.assertEqual([line["status"] for line in result], ["region_count_mismatch"] * 3)

    def test_short_clips_long_compilations_and_no_audio_have_distinct_coverage(self):
        base = dict(series="one", file="=clip.mp4")
        measured = dict(status="measured", media_sha256="m", pcm_sha256="same", full=[])
        entries = [dict(base, independent_source=measured, independent_cut=dict(measured)),
                   dict(base, independent_source=dict(measured, full=None)),
                   dict(base, independent_source=dict(status="no_audio"))]
        with tempfile.TemporaryDirectory() as tmp:
            coverage = recognition_report(entries, Path(tmp))
            with (Path(tmp) / "speech.csv").open(encoding="utf-8-sig") as stream:
                rows = list(csv.DictReader(stream, delimiter=";"))

        self.assertEqual(coverage["unique_series_recordings"], 1)
        self.assertEqual([r["status"] for r in rows], ["no_words", "no_words", "partial_recording", "no_audio"])
        self.assertEqual(rows[0]["file"], "'=clip.mp4")
