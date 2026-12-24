"""Consensus must not use the planned text as evidence."""
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3] / "resources/assets"))
from inspect_performance import digest
from retime_archive import resolve_script
from review_dialogue import boundaries, consensus, edge_candidate


def word(text, score=.9):
    return {"text": text, "probability": score, "start_ms": 0, "end_ms": 200}


class ReviewDialogueTest(unittest.TestCase):
    def test_weak_word_needs_an_independent_source_and_matching_context(self):
        original = consensus([[word("Как"), word("так?")]] * 3)
        readings = [[word("Как"), word("так", .32)]] * 3

        review = consensus(readings, original)

        self.assertEqual(review["decisions"][1]["status"], "source_supported")
        self.assertEqual(review["words"][1]["probability"], .32)
        self.assertEqual(consensus(readings)["decisions"][1]["status"], "uncertain")
        other = consensus([[word("Где"), word("так")]] * 3)
        self.assertEqual(consensus(readings, other)["decisions"][1]["status"], "uncertain")

    def test_split_vote_is_not_corroboration(self):
        review = consensus([[word("a")], [word("as")]])

        self.assertFalse(review["majority"])
        self.assertEqual(review["decisions"][0]["status"], "uncertain")
        self.assertFalse(consensus([[word("as")]])["majority"])

    def test_only_isolated_weak_nonrepeated_edge_can_be_flagged(self):
        words = [word("Stay")]
        extra = word("Ah", .12)

        self.assertEqual(edge_candidate([extra, *words], words, [(500, 900)]), extra)
        self.assertIsNone(edge_candidate([extra, *words], words, [(220, 900)]))
        self.assertIsNone(edge_candidate([word("Stay", .01), *words], words, [(500, 900)]))
        self.assertIsNone(edge_candidate([word("No"), *words], words, [(500, 900)]))

    def test_all_boundaries_must_fit_and_splits_are_inconclusive(self):
        spans = [{"start_ms": 500, "end_ms": 1000}]
        target = [{"start_ms": 500, "end_ms": 1250}]
        result = boundaries(spans, [[(500, 1000)], [(510, 999)]], target)[0]

        self.assertTrue(result["stable"])
        self.assertFalse(result["within_tolerance"])
        self.assertEqual(result["median_errors_ms"], [0, -250])
        self.assertFalse(boundaries(spans, [[(500, 720), (760, 990)]], target)[0]["stable"])
        self.assertFalse(boundaries(spans, [[(200, 990)]], target)[0]["stable"])

    def test_bindings_reject_other_series_and_stale_files(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder).resolve()
            nested = root / "other"
            nested.mkdir()
            script = root / "plan.json"
            script.write_text("{}")
            (nested / script.name).write_text("{}")
            binding = dict(media_sha256="abc", script_sha256=digest(script), script=script.name)

            self.assertEqual(resolve_script(root, [root, nested], binding, "abc"), script)
            with self.assertRaises(ValueError):
                resolve_script(root, [root, nested], dict(binding, script="other/plan.json"), "abc")
            with self.assertRaises(ValueError):
                resolve_script(root, [root], binding, "wrong")
            script.write_text("[]")
            with self.assertRaises(ValueError):
                resolve_script(root, [root], binding, "abc")
