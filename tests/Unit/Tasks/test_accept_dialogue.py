"""Timing acceptance uses unprompted readings, acoustic edges and a hash-bound inspection."""
import sys
import unittest
from copy import deepcopy
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3] / "resources/assets"))
from accept_dialogue import align, reconcile, verify_inspection
from review_dialogue import boundaries, consensus


def reading(middle="as", score=.9):
    return [dict(text="Just", start_ms=300, end_ms=650, probability=.8),
            dict(text=middle, start_ms=670, end_ms=900, probability=score),
            dict(text="good", start_ms=950, end_ms=1200, probability=.9)]


def region(prior=None, score=.9):
    span = consensus([reading(score=score)] * 3, prior)
    span["boundaries"] = boundaries([dict(start_ms=400, end_ms=1450)],
                                    [[(420, 1420)], [(390, 1480)]],
                                    [dict(start_ms=500, end_ms=1500)])[0]
    return span


class TimingAcceptanceTest(unittest.TestCase):
    def test_use_measured_edges_not_script_and_keep_raw_reading(self):
        span = region()
        original = deepcopy(span)

        words = align(span, region(), [(0, 0), (2000, 2000)])

        self.assertEqual((words[0]["start_ms"], words[-1]["end_ms"]), (400, 1450))
        self.assertEqual(words[1], original["words"][1])
        self.assertEqual(span, original)

    def test_map_a_complete_reverse_reading_on_the_cut_clock(self):
        span = region(region(), .3)
        reverse = region(score=.68)
        post = dict(segments=[span], full_mix_words=reading("a"), unconfirmed_edge=None, unmatched_regions_ms=[])

        words = reconcile(post, [reverse], [(100, 0), (1100, 1200), (2100, 2200)])

        self.assertEqual(words[1], dict(text="as", start_ms=804, end_ms=1080, probability=.68))
        self.assertEqual(span["words"][1]["probability"], .3)
        self.assertEqual(reverse["words"][1]["start_ms"], 670)

    def test_block_conflict_without_source_or_when_full_mix_repeats(self):
        for span, mix in [(region(), reading("a")), (region(region(), .3), reading("good")),
                          (region(), reading() + reading()[:1])]:
            post = dict(segments=[span], full_mix_words=mix, unconfirmed_edge=None, unmatched_regions_ms=[])
            with self.subTest(mix=mix), self.assertRaises(ValueError):
                reconcile(post, [region()], [(0, 0), (2000, 2000)])

    def test_never_force_an_inconsistent_or_unstable_reading(self):
        span = region()
        reverse = consensus([reading("was")] * 3)
        with self.assertRaises(ValueError):
            align(span, reverse, [(0, 0), (2000, 2000)])
        with self.assertRaises(ValueError):
            align(region(score=.3), region(score=.4), [(0, 0), (2000, 2000)])
        span["boundaries"]["within_tolerance"] = False
        with self.assertRaises(ValueError):
            align(span, region(), [(0, 0), (2000, 2000)])

    def test_require_inspection_of_same_media_and_all_planned_lines(self):
        row = dict(line=1, status="within_tolerance", planned_start_ms=500, planned_end_ms=1500,
                   observed_start_ms=400, observed_end_ms=1450)
        speech = dict(timed_lines=1, outside_window=[], unresolved=[], near_silent=[], repetitions=0)
        inspection = dict(media_sha256="a", dialogue_timing=[row], dialogue_repetitions=[],
                          dialogue_acoustics=[dict(line=1, near_silent=False, status="candidate", candidate_end_ms=1410)],
                          speech_evidence=dict(gaps_rechecked=True))
        result = dict(media_sha256="a", inspection=inspection, quality=dict(speech=speech))
        lines = [dict(start_ms=500, end_ms=1500)]

        verify_inspection(result, "a", lines)
        with self.assertRaises(ValueError):
            verify_inspection(result, "b", lines)
        with self.assertRaises(ValueError):
            verify_inspection(result, "a", 2 * lines)
        with self.assertRaises(ValueError):
            verify_inspection(result, "a", [dict(start_ms=600, end_ms=1500)])
        inspection["dialogue_acoustics"][0]["candidate_end_ms"] = 1000
        with self.assertRaises(ValueError):
            verify_inspection(result, "a", lines)
        inspection["dialogue_acoustics"][0]["candidate_end_ms"] = 1410
        speech["near_silent"] = [1]
        with self.assertRaises(ValueError):
            verify_inspection(result, "a", lines)
