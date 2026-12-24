"""Checks for local same-shot reflection repair."""
import sys
import tempfile
import unittest
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).resolve().parents[3] / "resources/assets"))
from repair_reflection import apply_patch, box_pixels, locate, planes, repair


class ReflectionTest(unittest.TestCase):
    def test_masked_match_tracks_the_border_despite_an_animated_center(self):
        frame = np.random.default_rng(42).integers(0, 255, (120, 120), dtype=np.uint8)
        reference = frame[30:90, 30:90].copy()
        mask = np.ones_like(reference)
        mask[10:50, 10:50] = 0
        frame[40:80, 40:80] = 0
        shifted = np.roll(frame, (3, -5), axis=(0, 1))
        self.assertEqual(locate(shifted, reference, mask, (30, 30, 90, 90), 18), (-5, 3))
        with self.assertRaises(ValueError):
            locate(shifted*0, reference, mask, (30, 30, 90, 90), 18)

    def test_feathered_patch_preserves_exterior_and_original(self):
        pixels = np.zeros((129, 100), dtype=np.uint8)
        donor = pixels+180
        result = apply_patch(pixels, donor, (20, 20, 60, 60), (4, 6), .5)
        self.assertEqual(result[46, 44], 90)
        self.assertEqual(result[26, 44], 0)
        self.assertFalse(pixels.any())
        for plane in planes(result):
            self.assertEqual(plane.max(), 90)
        np.testing.assert_array_equal(apply_patch(pixels, donor, (20, 20, 60, 60), (0, 0), 0), pixels)
        with self.assertRaises(ValueError):
            apply_patch(pixels, donor, (20, 20, 60, 60), (50, 0), 1)

    def test_reject_foreign_source_and_out_of_bounds_box(self):
        with self.assertRaises(ValueError):
            box_pixels([-.1, 0, .5, .6], 720, 1280)
        with tempfile.TemporaryDirectory() as folder:
            video = Path(folder)/"take.mp4"
            video.write_bytes(b"wrong source")
            destination = Path(folder)/"preview.mp4"
            with self.assertRaises(ValueError):
                repair(video, destination, {"media_sha256": "other", "start_ms": 0, "end_ms": 900})
            self.assertFalse(destination.exists())
