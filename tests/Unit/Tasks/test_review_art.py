"""Offline editorial review of variants, without using production material."""
import sys
import unittest
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).resolve().parents[3] / "resources/assets"))
from review_art import benchmark, check_cue, diagnosis, evaluate


def segment(start, end, text):
    return {"start_ms": start, "end_ms": end, "words": [{"text": word} for word in text.split()]}


class ArtReviewTest(unittest.TestCase):
    def test_compare_series_equally_even_when_lengths_differ(self):
        episodes = [{"series": k, "integrated_lufs": -15, "median_gap_s": 2, "lra_lu": 4}
                    for k in ("a", "b")]
        refs = [{"media_sha256": k, "face_ratio": .4, "reference": k + "/first.mp4",
                 "picture": [dict(movement=x, contrast=3, detail=10)] * n,
                 "speech": [dict(span_st=3, dynamics_db=5)]} for k, x, n in (("a", 1, 100), ("b", 9, 1))]

        self.assertEqual(benchmark(episodes, refs)["movement"], [5, 5, 5])
        with self.assertRaises(ValueError):
            benchmark(episodes, refs * 2)

    def test_report_unsafe_speed_even_when_recognition_disagrees(self):
        span = segment(300, 800, "Here")
        timing = dict(status="blocked", source_review=dict(segments=[span], full_mix_words=[dict(text="Hear")]))
        lines = [dict(start_ms=100, end_ms=1100, text="Hear")]

        issues = diagnosis(lines, timing)

        self.assertEqual([i["reason"] for i in issues], ["recognition_conflict", "unsafe_tempo"])
        self.assertEqual(issues[1]["speed"], .5)

    def test_find_separate_repeat_with_its_own_time(self):
        spans = [segment(100, 700, "Not now"), segment(950, 1300, "now.")]
        timing = dict(status="blocked", source_review=dict(segments=spans, full_mix_words=[]))

        result = diagnosis([dict(text="Not now")], timing)

        self.assertEqual(result[0]["reason"], "repeated_tail")
        self.assertEqual(result[0]["ms"], [950, 1300])

    def test_isolated_sound_offset_is_distinct_from_multiple_candidates(self):
        samples = np.zeros(16000, dtype=np.float32)
        cue = dict(ms=500, tolerance_ms=60)
        self.assertEqual(check_cue(samples, cue)["status"], "unclear")
        samples[6400:6560] = .4
        self.assertEqual(check_cue(samples, cue)["delta_ms"], -100)
        self.assertEqual(check_cue(samples, dict(cue, ms=420))["status"], "aligned")
        samples[9600:9760] = .3
        self.assertEqual(check_cue(samples, cue)["status"], "unclear")

    def test_timing_alone_never_approves_an_edit_or_inherits_original_observations(self):
        span = dict(segment(200, 600, "Voilà"), direction="rising")
        row = dict(file="scene.mp4", media_sha256="cut", variant="cut", flash_candidates=[],
                   metrics=dict(has_audio=True, video_duration_ms=1200, changes_ms=[], still_intervals=[]),
                   continuity=dict(blank_rectangles=[], deformations=[], motion_mismatches=[],
                                   speech=[dict(span, status="visual_speaker_candidate", character="A")]),
                   cast=[dict(character="A", review=[], candidate_frames=3)],
                   picture=[dict(ms=0, movement=4, contrast=5, detail=6)])
        timing = dict(status="preview", timing_acceptance=dict(status="accepted", inspection=dict(media_sha256="cut")),
                      timeline_ms=[[500, 0], [1700, 1200]], cut_review=dict(segments=[span]))
        lines = [dict(speaker="voice")]
        ranges = {key: [1, 3, 5] for key in ("movement", "contrast", "detail")}
        notes = {area: dict(note="Checked", ms=800, verdict="pass") for area in
                 ("action", "emotion", "anatomy", "continuity", "composition", "sound", "editing")}
        profile = dict(speakers=dict(voice="A"), beats=[dict(start_ms=600)], observations=dict(original=notes))

        self.assertEqual(evaluate(row, timing, lines, profile, ranges)["verdict"], "review")
        profile["observations"]["cut"] = notes
        self.assertEqual(evaluate(row, timing, lines, profile, ranges)["verdict"], "recommend")
        profile["beats"][0]["start_ms"] = 400
        result = evaluate(row, timing, lines, profile, ranges)
        self.assertEqual(result["verdict"], "repair")
        self.assertEqual(result["issues"][0]["reason"], "required_action_trimmed")
