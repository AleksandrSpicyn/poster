"""Run with the local motion environment, including OpenCV."""
import sys
import tempfile
import unittest
from fractions import Fraction
from pathlib import Path

import av
import cv2 as cv
import numpy as np

sys.path.insert(0, str(Path(__file__).resolve().parents[3] / "resources/assets"))
from inspect_continuity import MotionPair, ObjectTrack, reconcile, speakers, suggestions, validated
from inspect_performance import MODEL_SHA256, digest
from repair_motion import nearby_motion
from repair_region import distortions, isolated, rectangles, repair, restore, transient_boxes


class ContinuityTest(unittest.TestCase):
    def test_speaker_needs_words_and_repeated_agreement_on_the_moving_face(self):
        row = {"references": [{"character": "A", "kind": "face"}],
               "samples": [{"frame_ms": ms, "matches": {
                   "A": {"center": [.3, .4], "reference": 0, "status": "candidate"}
               }} for ms in (0, 500)],
               "delivery": {"segments": [{"start_ms": 0, "end_ms": 750, "word_count": 1}]}}
        frames = [(i*125, [(60, 100, 100, gap), (150, 100, 100, 0)]) for i, gap in enumerate([0, .08, 0, .06, 0, .05])]

        def speaker():
            return speakers(row, frames, [], 200, 200)[0]["character"]

        self.assertEqual(speaker(), "A")
        row["delivery"]["segments"][0]["word_count"] = 0
        self.assertIsNone(speaker())
        row["delivery"]["segments"][0]["word_count"] = 1
        row["samples"][1]["matches"]["A"]["center"] = [.75, .4]
        self.assertIsNone(speaker())
        row["samples"][1]["matches"]["A"]["center"] = [.3, .4]
        row["references"][0]["kind"] = "costume"
        self.assertIsNone(speaker())

    def test_foreign_scope_and_changed_reference_are_rejected(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root/"a").mkdir()
            media = root/"a"/"shot"
            media.write_bytes(b"shot")
            ref = root/"a"/"face"
            ref.write_bytes(b"reference")
            refs = [{"image": "face", "sha256": digest(ref)}]
            profiles = {"a": {"root": "a", "references": refs}}
            row = {"file": "shot", "series": "a", "media_sha256": digest(media),
                   "references": refs, "model_sha256": MODEL_SHA256}
            self.assertEqual(validated(root, profiles, row), media)
            (root/"other").write_bytes(b"shot")
            with self.assertRaises(ValueError):
                validated(root, profiles, dict(row, file="../other"))
            ref.write_bytes(b"different")
            with self.assertRaises(ValueError):
                validated(root, profiles, row)

    def test_object_survives_translation_reports_occlusion_and_stops_at_cut(self):
        track = ObjectTrack({"name": "cup", "box": [.2, .2, .5, .5], "frame_ms": 0})
        picture = np.random.default_rng(42).integers(0, 255, (100, 100), dtype=np.uint8)
        track.observe(picture, 0, False)
        track.observe(np.roll(picture, 5, axis=1), 100, False)
        track.observe(picture*0, 200, False)
        track.observe(picture*0, 300, False)
        track.observe(picture, 400, False)
        track.observe(picture, 500, True)
        track.observe(picture, 600, False)
        self.assertEqual([e["status"] for e in track.events], ["anchor", "lost_or_occluded", "reacquired", "shot_ended"])
        self.assertEqual(track.last, 400)

    def test_pair_needs_sustained_one_sided_motion(self):
        objects = [ObjectTrack({"name": name, "box": [0, 0, 1, 1], "frame_ms": 0}) for name in ("A", "B")]
        pair = MotionPair(*objects)
        for i, (a, b) in enumerate([(.2, .2), (.2, .01), (None, .2), (.01, .2), (.01, .2)]):
            pair.last = i*200
            pair.compare(pair.last+200, a, b)
        self.assertEqual(pair.events, [{"from_ms": 600, "to_ms": 1000, "more_motion": "B", "pair": ["A", "B"]}])

    def test_only_a_stable_isolated_rectangle_is_repairable(self):
        base = np.full((100, 100), 140, np.uint8)
        broken = base.copy()
        broken[20:30, 40:50] = 0
        self.assertTrue(transient_boxes(base, broken, base))
        self.assertEqual(list(rectangles(base, broken, base)), [(40, 20, 10, 10)])
        self.assertFalse(list(rectangles(base, broken, broken)))
        broken[18:20, 40:50] = 240
        self.assertFalse(list(rectangles(base, broken, base)))

    def test_patch_is_limited_to_luma_and_two_chroma_planes_even_for_height_854(self):
        base = np.full((854*3//2, 480), 100, np.uint8)
        damaged = base.copy()
        damaged[452:464, 224:240] = 0
        damaged[0, 0] = 5
        for offset in (854*480, 854*480*5//4):
            damaged.reshape(-1)[offset+226*240+112] = 25
        fixed = restore(base, damaged, base, (224, 452, 16, 12))
        base[0, 0] = 5
        np.testing.assert_array_equal(fixed, base)
        self.assertEqual(damaged[452, 224], 0)

    def test_variable_frame_clock_including_last_duration_survives_export(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory)/"input.mp4"
            preview = Path(directory)/"output.mp4"
            lengths = [40, 50, 40, 50, 20]
            with av.open(str(path), "w") as container:
                stream = container.add_stream("libx264", rate=25, options={"crf": "0", "tune": "zerolatency"})
                stream.codec_context.width = stream.codec_context.height = 128
                stream.codec_context.sample_aspect_ratio = Fraction(1, 1)
                stream.codec_context.time_base = Fraction(1, 1000)
                for i, duration in enumerate(lengths):
                    plane = np.full((192, 128), 128, np.uint8)
                    if i == 2:
                        plane[40:50, 50:60] = 16
                    frame = av.VideoFrame.from_ndarray(plane, format="yuv420p")
                    frame.time_base, frame.pts = Fraction(1, 1000), sum(lengths[:i])
                    for packet in stream.encode(frame):
                        packet.duration = duration
                        container.mux(packet)
                container.mux(stream.encode(None))

            result = repair(path, preview)

            self.assertEqual(result["repair"]["frame"], 2)
            with av.open(str(preview)) as output:
                self.assertEqual([f.duration*f.time_base*1000 for f in output.decode(video=0)], lengths)
            with self.assertRaises(ValueError):
                repair(path, preview)

    def test_automatic_regions_need_detail_and_do_not_duplicate_one_another(self):
        picture = np.random.default_rng(42).integers(0, 255, (200, 200), dtype=np.uint8)
        regions = suggestions(picture, np.roll(picture, 3, axis=1), 200)
        self.assertEqual(len(regions), 5)
        self.assertFalse(suggestions(picture*0, picture*0, 200))
        for item in regions:
            self.assertTrue(all(0 <= n <= 1 for n in item["box"]))
            self.assertEqual(item["frame_ms"], 200)

    def test_cropped_view_can_fill_a_gap_but_must_not_override_conflicting_evidence(self):
        primary = [{"character": None, "status": "inconclusive"}, {"character": "A"},
                   {"character": None, "status": "multiple_moving_mouths"}]
        secondary = [{"character": "B", "status": "visual_speaker_candidate"}]*3
        result = reconcile(primary, secondary)
        self.assertEqual([s["character"] for s in result], ["B", None, None])
        self.assertEqual(result[1]["status"], "conflicting_views")

    def test_secondary_motion_is_distinct_from_the_speaking_mouth(self):
        rng = np.random.default_rng(24)
        frames = [np.full((160, 160), 120, np.uint8) for _ in range(7)]
        for i, frame in enumerate(frames):
            patch = rng.integers(0, 255, (16, 16), dtype=np.uint8)
            frame[72:88, 32:48] = patch
            frame[72:88, 80:96] = patch
        frames[0] = frames[1]
        frames[-1] = frames[-2]
        hits = nearby_motion(frames, [False, False, True, True, True, True, False], (40, 80))
        self.assertTrue(hits)
        self.assertTrue(all(item["box"][0] > .3 for item in hits))

    def test_deformation_requires_an_isolated_excursion_between_stable_neighbors(self):
        rng = np.random.default_rng(19)
        base = cv.GaussianBlur(rng.integers(0, 255, (400, 400), dtype=np.uint8), (5, 5), 1)
        y, x = np.indices(base.shape, dtype=np.float32)
        shift = 7*np.exp(-((x-160)**2+(y-180)**2)/180)
        warped = cv.remap(base, x, y-shift, cv.INTER_LINEAR)
        regions = list(distortions(base, warped, base))
        self.assertEqual(len(regions), 1)
        self.assertTrue(isolated([base, base, warped, base, base], regions[0]))
        self.assertFalse(isolated([warped, base, warped, base, warped], regions[0]))
        self.assertFalse(list(distortions(base, warped, warped)))
