"""Run in the same local environment as inspect_performance.py."""
import importlib.util
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

import numpy as np

path = Path(__file__).resolve().parents[3] / "resources/assets/inspect_performance.py"
spec = importlib.util.spec_from_file_location("inspect_performance", path)
inspector = importlib.util.module_from_spec(spec)
spec.loader.exec_module(inspector)


class TestAppearance(unittest.TestCase):
    def test_same_region_requires_margin_against_other_characters_only(self):
        refs = [{"character": label, "kind": "face"} for label in ("A", "A", "B")]
        scores = np.zeros((3, 13, 13))
        scores[:, 4, 5] = [.85, .84, .75]
        hits = inspector.classify(inspector.compete(scores, refs, (0, 0, 224, 224)), refs)
        self.assertEqual(hits["A"]["status"], "candidate")
        self.assertEqual(hits["B"]["status"], "ambiguous")
        scores[2, 4, 5] = .84
        hits = inspector.classify(inspector.compete(scores, refs, (0, 0, 224, 224)), refs)
        self.assertEqual({hit["status"] for hit in hits.values()}, {"ambiguous"})

    def test_single_patch_or_weak_face_cannot_identify_a_character(self):
        scores = np.zeros((256, 16))
        scores[0] = 1
        self.assertLess(inspector.support(scores).max(), .60)
        refs = [{"character": "A", "kind": "face"}]
        hits = inspector.compete(np.full((1, 13, 13), .65), refs, (0, 0, 224, 224))
        self.assertEqual(inspector.classify(hits, refs)["A"]["status"], "weak")

    def test_sustained_change_at_same_position_requires_review(self):
        refs = [{"character": "A", "kind": "costume"}]
        samples = [{"frame_ms": i * 500, "matches": {"A": {"reference": 0, "status": "candidate",
                    "score": score, "center": [.25, .25]}}} for i, score in enumerate([.89, .87, .71, .72])]
        result = inspector.stability(samples, refs)[0]
        self.assertEqual(result["kind"], "costume")
        self.assertEqual(result["review"], [{"frame_ms": 1000, "drop": .15}])
        samples[-1]["matches"]["A"]["center"] = [.8, .8]
        self.assertEqual(inspector.stability(samples, refs)[0]["review"], [])

    def test_disallow_reference_symlink_outside_series(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp) / "series"
            root.mkdir()
            (Path(tmp) / "other").touch()
            (root / "link").symlink_to(Path(tmp) / "other")
            with self.assertRaises(ValueError):
                inspector.local(root, "link")


class TestDelivery(unittest.TestCase):
    def test_silence_and_absent_track_have_no_pitch(self):
        self.assertEqual(inspector.delivery(None)["status"], "no_audio")
        self.assertEqual(inspector.delivery(np.zeros(32000, np.float32))["status"], "no_speech_detected")
        self.assertIsNone(inspector.pitch(np.zeros(800)))

    def test_pitch_uses_period_and_rejects_noise(self):
        rng = np.random.default_rng(123)
        self.assertAlmostEqual(inspector.pitch(np.tile(rng.normal(size=80), 10)), 200, delta=.5)
        self.assertIsNone(inspector.pitch(rng.normal(size=800)))

    def test_tail_direction_excludes_quiet_background(self):
        levels = np.ones(7200)
        levels[6400:] = .01
        for begin, end, direction in [(130, 200, "rising"), (220, 145, "falling"), (125, 127, "level")]:
            with patch.object(inspector, "pitch", side_effect=[*np.linspace(begin, end, 20), 70]):
                segment = inspector.contour(levels, 0, len(levels))
            self.assertEqual(segment["direction"], direction)

    def test_noise_and_unrelated_words_cannot_confirm_delivery(self):
        segment = {"start_ms": 200, "end_ms": 800, "direction": "rising"}
        words = [{"start_ms": 0, "end_ms": 200, "text": "Go", "probability": .99},
                 {"start_ms": 300, "end_ms": 700, "text": "Wait", "probability": .4}]
        inspector.speech_support(segment, words)
        self.assertIsNone(segment["intonation"])
        words[1]["probability"] = .98
        inspector.speech_support(segment, words)
        self.assertEqual(segment["intonation"], "rising")
        self.assertEqual(segment["word_count"], 1)


class TestArchive(unittest.TestCase):
    def test_no_overlap_or_missing_series_and_separate_cast_per_folder(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            for folder in ("one", "two", "three"):
                (root / folder).mkdir()
                (root / folder / "video.mp4").touch()
            profiles = [{"root": name} for name in ("one", "two", "three")]
            groups = inspector.batches(root, profiles, [])
            self.assertEqual([g[0].name for g in groups], ["one", "two", "three"])
            self.assertEqual(groups[1][2], [Path("video.mp4")])
            with self.assertRaises(ValueError):
                inspector.batches(root, profiles[:2], [])
            with self.assertRaises(ValueError):
                inspector.batches(root, [*profiles, profiles[0]], [])

    def test_reuse_requires_same_version_series_reference_and_video(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            video = root / "source.mp4"
            video.write_bytes(b"original")
            profiles = [{"character": "A", "kind": "face", "box": [0, 0, 1, 1]}]
            profile = {"series": "demo", "references": profiles}
            previous = {"series": "demo", "file": video.name, "media_sha256": inspector.digest(video),
                        "signature": "v1", "references": profiles}
            source = root / "old.jsonl"
            source.write_text(inspector.json.dumps(previous))
            self.assertFalse(inspector.cached_reports(source, "v2"))
            cached = inspector.cached_reports(source, "v1")

            def replay(cast):
                return list(inspector.analyze(root, cast, None, 500, [video.name], "v1", cached))

            with patch.object(inspector, "Appearance") as model, \
                    patch.object(inspector, "appearances", side_effect=ValueError("recompute")):
                model.return_value.reference.return_value = np.ones((16, 384))
                self.assertEqual(replay(profile), [previous])
                model.return_value.reference.assert_called_once()
                with self.assertRaisesRegex(ValueError, "recompute"):
                    replay({**profile, "series": "another"})
                with self.assertRaisesRegex(ValueError, "recompute"):
                    replay({**profile, "references": [{**profiles[0], "box": [0, 0, .5, .5]}]})
                video.write_bytes(b"modified")
                with self.assertRaisesRegex(ValueError, "recompute"):
                    replay(profile)
