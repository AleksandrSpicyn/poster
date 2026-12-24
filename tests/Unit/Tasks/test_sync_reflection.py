"""Run with the same offline tools used for continuity checks."""

import sys
import unittest
from pathlib import Path

import cv2 as cv
import numpy as np

sys.path.insert(0, str(Path(__file__).resolve().parents[3] / "resources/assets"))
from sync_reflection import Mouth, clusters, follow, identify, motion_score, response_window, transfer


class SyncReflectionTest(unittest.TestCase):
    def test_last_response_respects_previous_speech_and_end_of_clip(self):
        segments = [{"end_ms": 1600}, {"start_ms": 1800, "end_ms": 2560}]
        self.assertEqual(response_window(segments, 2700), (1650, 2700))
        with self.assertRaises(ValueError):
            response_window([], 2700)
        with self.assertRaises(ValueError):
            response_window(segments, 2400)

    def test_pair_needs_distinct_faces_and_a_bounded_surface(self):
        a = Mouth(90, 110, 60, 0, .4, .02)
        b = Mouth(250, 260, 40, 0, .25, .03)
        gray = np.full((400, 400), 120, np.uint8)
        for m in (a, b):
            cv.line(gray, (m.x-m.width//2, m.y), (m.x+m.width//2, m.y), 40, 4)
        with self.assertRaises(ValueError):
            identify(gray, [a, b])
        for y in (230, 290):
            cv.line(gray, (150, y), (350, y), 245, 2)
        self.assertEqual(identify(gray, [a, b]), (a, b))
        with self.assertRaises(ValueError):
            identify(gray, [a, b, Mouth(100, 180, 55, 0, .5, .01)])
        self.assertEqual(clusters([a, a, b]), [a])

    def test_tracking_follows_translation_and_rejects_a_cut(self):
        frame = np.random.default_rng(114).integers(0, 255, (240, 240), dtype=np.uint8)
        point = np.array([125., 135.])
        result = follow(frame, np.roll(frame, (1, 2), axis=(0, 1)), point, 40)
        np.testing.assert_allclose(result, [127, 136], atol=.15)
        with self.assertRaises(ValueError):
            follow(frame, np.zeros_like(frame), point, 40)

    def test_transfer_changes_only_reflection_and_preserves_original(self):
        frame = np.full((480, 400), 128, np.uint8)
        frame[96:104, 60:120] = 64
        pair = Mouth(90, 100, 60, 0, .4, .02), Mouth(250, 200, 40, 0, .25, .03)
        centers = [(90, 100), (250, 200)]
        fixed = transfer(frame, pair, centers, 1)
        self.assertEqual(fixed[200, 250], 64)
        self.assertEqual(frame[200, 250], 128)
        np.testing.assert_array_equal(frame[:, :200], fixed[:, :200])
        np.testing.assert_array_equal(frame, transfer(frame, pair, centers, 0))

    def test_motion_score_rejects_static_source_and_distinguishes_delayed_motion(self):
        frames = np.array([0, 0, 10, 0, 2, 1, 12, 9, 8, 1, 0], dtype=float)[:, None, None]
        self.assertAlmostEqual(motion_score(frames, frames*.5), 1.)
        self.assertLess(motion_score(frames, np.roll(frames, 1, axis=0)), .7)
        with self.assertRaises(ValueError):
            motion_score(frames*0, frames)
