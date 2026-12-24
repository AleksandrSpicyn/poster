"""Local motion analysis and repair contracts. No model download or external service."""
import sys
import unittest
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).resolve().parents[3] / "resources/assets"))
from inspect_motion import assess, blink, track_samples
from repair_motion import bounds, check_pause, check_speech, choose


class MotionTest(unittest.TestCase):
    def test_visible_voice_missing_face_and_silent_motion(self):
        samples = [(i*125, [(60, 80, 110, gap)]) for i, gap in enumerate([0, .06, .05, 0])]
        lines, pauses = assess(samples, [], [{"start_ms": 0, "end_ms": 500}, {"start_ms": 600, "end_ms": 1200}])
        self.assertEqual([line["status"] for line in lines], ["motion_during_voice", "inconclusive"])
        self.assertFalse(pauses)
        self.assertEqual(assess(samples, [], [])[1][0]["start_ms"], 125)

    def test_cut_and_occlusion_reset_tracks(self):
        face = [(20, 60, 150, .03)]
        tracks = track_samples([(0, face), (125, face), (250, face), (780, face)], [200])
        self.assertEqual([len(track) for track in tracks], [2, 1, 1])

    def test_two_moving_faces_do_not_identify_speaker(self):
        samples = [(i*125, [(50, 80, 100, gap), (120, 80, 100, gap)]) for i, gap in enumerate([0, .06, 0])]
        lines, _ = assess(samples, [], [{"start_ms": 0, "end_ms": 375}])
        self.assertEqual(lines[0]["status"], "multiple_moving_mouths")

    def test_flash_needs_matching_neighbors_and_blank_center(self):
        a = np.full((10, 10), 100, np.int16)
        blank = a*0
        self.assertTrue(blink(a, blank, a+1))
        self.assertTrue(blink(a, blank+255, a))
        self.assertFalse(blink(a, blank, a+70))
        self.assertFalse(blink(a, blank, blank))
        self.assertFalse(blink(a, a+70, a))

    def test_splice_rejects_speech_transition_or_incompatible_picture(self):
        times = np.arange(0, 2000, 100)
        frames = {i: np.zeros((160, 96), np.int16) for i in range(len(times))}
        self.assertEqual(choose(frames, times, 500, 1100, [], [])[0], 0)
        with self.assertRaises(ValueError):
            choose(frames, times, 500, 1100, [{"start_ms": 700, "end_ms": 900}], [])
        with self.assertRaises(ValueError):
            choose(frames, times, 500, 1100, [], [800])
        for i in range(10, len(times)):
            frames[i][:] = 200
        with self.assertRaises(ValueError):
            choose(frames, times, 500, 1100, [], [])

    def test_repair_requires_motion_near_deleted_word(self):
        report = {"status": "preview", "edits": [{"start_ms": 1000, "end_ms": 1600, "target_ms": None}]}
        motion = {"speech": [], "mouth_without_voice": []}
        with self.assertRaises(ValueError):
            bounds(report, motion)
        motion["mouth_without_voice"].append({"start_ms": 990, "end_ms": 1270})
        self.assertEqual(bounds(report, motion), (815, 1775))
        motion["speech"].append({"start_ms": 1600, "end_ms": 2100})
        with self.assertRaises(ValueError):
            bounds(report, motion)

    def test_pause_protects_effect_on_one_channel(self):
        pcm = np.zeros((2, 2000))
        check_pause(pcm, 1000, 300, 1200)
        pcm[1, 650:670] = .1
        with self.assertRaises(ValueError):
            check_pause(pcm, 1000, 300, 1200)

    def test_timing_after_splice(self):
        before = [{"start_ms": 2200, "end_ms": 2800}]
        check_speech(before, [{"start_ms": 1200, "end_ms": 1800}], 500, 1500)
        with self.assertRaises(ValueError):
            check_speech(before, before, 500, 1500)
        with self.assertRaises(ValueError):
            check_speech(before, [], 500, 1500)
