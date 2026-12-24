"""Performance-preserving montage on unrelated fictional dialogue."""
import sys
import unittest
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).resolve().parents[3] / "resources/assets"))
from measure_art import variant_words
from montage_report import proposal, summary
from natural_montage import mapped, prepare, source_cues, synchronize, timeline, waveform


def line(start, end, text):
    return dict(start_ms=start, end_ms=end, text=text, speaker="Narrator", delivery="quietly")


def spoken(start, end, text):
    return dict(start_ms=start, end_ms=end, words=[dict(text=text)], majority=True,
                boundaries=dict(windows_ms=[[start, end]], stable=True))


def cue(frame, sound):
    return dict(ms=frame, candidates_ms=[sound], status="aligned" if frame == sound else "offset")


class MontageTest(unittest.TestCase):
    def test_original_and_cut_have_separate_recognition_clocks(self):
        report = dict(source_review=dict(full_mix_words=[dict(start_ms=3000)]),
                      media_sha256="b", transcript=dict(media_sha256="b", words=[dict(start_ms=1600)]))

        self.assertEqual(variant_words(report, True), [dict(start_ms=3000)])
        self.assertEqual(variant_words(report, False), [dict(start_ms=1600)])
        with self.assertRaises(ValueError):
            variant_words(dict(report, media_sha256="a"), False)

    def test_keep_opening_reaction_speech_and_tail_even_with_impossible_targets(self):
        lines = [line(0, 200, "Go"), line(4500, 6000, "Now"), line(6200, 6300, "Please")]
        spans = [spoken(1600, 2150, "Go"), spoken(3200, 3450, "Now"), spoken(4700, 5400, "Please")]
        beats = [dict(start_ms=0, end_ms=1000), dict(start_ms=2400, end_ms=2800)]

        points = timeline(lines, spans, 5800, beats)

        self.assertEqual(points[0], (0, 0))
        self.assertEqual(points[-1][0], 5800)
        for part in spans + beats + [dict(start_ms=5400, end_ms=5800)]:
            a, b = part["start_ms"], part["end_ms"]
            self.assertEqual(mapped(points, b) - mapped(points, a), b-a)
        self.assertEqual(mapped(points, 1600), 1360)
        self.assertTrue(all(.5 <= (y-x)/(b-a) <= 1.401 for (a, x), (b, y) in zip(points, points[1:])))

    def test_project_verified_picture_instead_of_previous_mix(self):
        brief = dict(source_sha256="a", script_sha256="b", sound_cues={"c": [dict(ms=800)]})
        prior = dict(source_sha256="a", script_sha256="b", media_sha256="c",
                     timeline_ms=[[0, 0], [2000, 2000]], picture_ms=[[400, 0], [2000, 2000]])

        self.assertEqual(source_cues(brief, prior), [dict(ms=1040)])
        for invalid in (None, dict(prior, script_sha256="x"), dict(prior, media_sha256="y"),
                        dict(prior, picture_ms=[[0, 0], [1, 0]])):
            with self.assertRaises(ValueError):
                source_cues(brief, invalid)

    def test_move_only_picture_around_distinct_hits(self):
        audio = [(0, 0), (1000, 500), (5000, 4500)]
        spans = [spoken(2300, 2700, "Go")]
        events = [cue(1600, 1700), cue(3800, 3700)]

        picture = synchronize(audio, spans, events)

        for event in events:
            self.assertEqual(mapped(picture, event["ms"]), mapped(audio, event["candidates_ms"][0]))
        for time in [2180, 2300, 2700, 2820]:
            self.assertEqual(mapped(picture, time), mapped(audio, time))

    def test_refuse_shared_reversed_unclear_and_speech_hits(self):
        for events in ([cue(900, 1000), cue(1000, 1000)], [cue(900, 1050), cue(1000, 980)],
                       [dict(ms=1000, status="unclear")], [cue(1800, 1930)], [cue(10, 450)]):
            with self.assertRaises(ValueError):
                synchronize([(0, 0), (4000, 4000)], [spoken(2000, 2500, "Wait")], events)

    def test_full_track_match_allows_disputed_word_for_preview_only(self):
        review = dict(segments=[spoken(50, 400, "Two")], unmatched_regions_ms=[], unconfirmed_edge=None,
                      full_mix_words=[dict(text="Too")])
        lines = [line(50, 400, "Too")]

        self.assertFalse(prepare(lines, review))
        for bad in (dict(review, unmatched_regions_ms=[[500, 850]]),
                    dict(review, full_mix_words=[dict(text="Too"), dict(text="Too")]),
                    dict(review, full_mix_words=[dict(text="Here")])):
            with self.assertRaises(ValueError):
                prepare(lines, bad)

    def test_speech_verification_rejects_changed_missing_or_stretched_samples(self):
        data = np.random.default_rng(21).normal(size=1600)
        shifted = np.pad(data, (161, 0))

        self.assertAlmostEqual(waveform(data, shifted, (0, 100), (10, 110)), 1)
        for changed, target in [(data[::-1], 100), (data[:-5], 100), (data, 101), (data*0, 100)]:
            with self.assertRaises(ValueError):
                waveform(data, changed, (0, 100), (0, target))

    def test_proposal_preserves_delivery_and_does_not_rewrite_or_approve_script(self):
        lines = [line(50, 400, "Wait")]
        row = dict(speech_ms=[[200, 450]], before=[spoken(100, 350, "Wait")], timeline_ms=[[0, 0], [500, 600]],
                   script_sha256="s", source_sha256="a", media_sha256="b", timing_acceptance=dict(reason="review"))

        result = proposal(row, lines)

        self.assertEqual(result["status"], "proposal")
        self.assertEqual(lines, [line(50, 400, "Wait")])
        self.assertEqual(result["dialogue"], [line(200, 450, "Wait")])
        with self.assertRaises(ValueError):
            proposal(dict(row, speech_ms=[[200, 451]]), lines)

    def test_reject_incomplete_or_stale_cut_evidence(self):
        row = dict(file="clip", series="third", status="preview", source_sha256="a", media_sha256="b",
                   speech_correlation=[.99], before=[{}], source_cues=[cue(900, 1000)])
        original = dict(media_sha256="a", verdict="review", issues=[])

        for cut in (None, dict(media_sha256="a"), dict(media_sha256="b", sound_cues=[])):
            with self.assertRaises(ValueError):
                summary(row, original, cut)
