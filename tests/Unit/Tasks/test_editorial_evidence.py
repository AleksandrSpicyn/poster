import json
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3] / "resources/assets"))
from editorial_evidence import collect, issue_frame, targets
from export_archive_section import bounds, export_section
from inspect_performance import digest
from retime_archive import resolve_script, series_dialogue_policy, spoken_language
from retime_dialogue import script_lines
from review_art import combine_observations, evaluate, read_observations
from select_archive_edit import decide, sections


class EditorialEvidenceTest(unittest.TestCase):
    def setUp(self):
        self.review = dict(variant="cut", media_sha256="clip", cuts_ms=[1400, 2100],
                           sound_cues=[dict(ms=1700)], speech=[dict(start_ms=1200,end_ms=1550)],
                           issues=[dict(reason="observed_issue", area="editing", severity="repair", evidence=dict(ms=1400))])
        self.row = dict(series="series", media_sha256="clip", metrics=dict(video_duration_ms=3000))
        self.proof = dict(ms=500, note="Hand reaches the bowl", verdict="pass")

    def test_sections_respect_every_voice_action_and_cue(self):
        first, second = sections(self.review, 3000, [[400, 800]])

        self.assertEqual(first["contains"], ["action 1"])
        self.assertEqual(first["excludes"], ["sound cue"])
        self.assertEqual(first["crosses"], ["line 1"])
        self.assertEqual(second["crosses"], ["line 1"])
        self.assertFalse(any(p["required_events_covered"] for p in (first,second)))
        self.assertEqual(sections(dict(self.review, issues=[]), 3000, []), [])

    def test_timing_cannot_overrule_a_confirmed_cut(self):
        item = dict(alternate_timing="verified")
        decision = decide(item, {}, dict(self.review,verdict="repair"))

        self.assertEqual(decision["next"], "repair")
        self.assertEqual(decision["media_sha256"], "clip")
        self.assertEqual(decision["defects"][0]["evidence"], dict(ms=1400))

    def test_more_than_one_note_per_area_and_prior_failure_survives(self):
        first = dict(ms=250,note="Discontinuity",verdict="fail")
        brief = dict(observations=dict(clip=dict(action=first)))
        entry = dict(series="series", media_sha256="clip", observations=dict(action=[self.proof]))
        actual = combine_observations(brief,self.row,entry)

        self.assertEqual(actual["observations"]["clip"]["action"], [first,self.proof])
        self.assertIs(brief["observations"]["clip"]["action"],first)
        for bad in (dict(entry,series="other"),dict(entry,media_sha256="other"),
                    dict(entry,observations=dict(action=dict(self.proof,ms=3000)))):
            with self.assertRaises(ValueError):
                combine_observations(brief,self.row,bad)

    def test_duplicate_judgment_input_is_rejected(self):
        with tempfile.TemporaryDirectory() as tmp:
            p = Path(tmp)/"observations.jsonl"
            row = dict(file="x.mp4",variant="cut",observations=dict(action=self.proof))
            p.write_text((json.dumps(row)+"\n")*2)
            with self.assertRaises(ValueError):
                read_observations(p)

    def test_sheet_contains_real_decoded_times_and_marks_on_the_correct_frame(self):
        path=Path(__file__).resolve().parents[2]/"Fixtures"/"shot.mp4"
        selected=collect(path,dict(cuts_ms=[],speech=[],sound_cues=[],observations=dict(action=dict(ms=1))),[])
        self.assertTrue(selected)
        self.assertEqual(selected[0][0]["ms"],0)
        self.assertIn(1,selected[0][0]["targets_ms"])
        self.assertIn("action",selected[0][0]["labels"])
        self.assertTrue(all(t >= row["ms"] for row,_ in selected for t in row["targets_ms"]))

    def test_evidence_queue_finds_note_and_event_points(self):
        moments=targets(3000,self.review,[[500,850]])
        self.assertEqual(moments[1400],{"cut"})
        self.assertIn("line 1",moments[1550])
        self.assertIn("action",moments[850])
        ms, frame=issue_frame(self.review["issues"][0],[dict(ms=0),dict(ms=1390)])
        self.assertEqual((ms,frame["ms"]),(1400,1390))

    def test_export_an_interior_section_without_sound_and_reject_partial_dialogue(self):
        source = Path(__file__).resolve().parents[2]/"Fixtures"/"shot.mp4"
        span = dict(start_ms=200, end_ms=760, contains=["action"], crosses=[])
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            item = export_section(source, digest(source), span, folder)
            first, last = bounds(source, 200, 760)
            self.assertEqual(item["frames"], last[0]-first[0])
            self.assertEqual(item["media_sha256"], digest(folder.parent/item["file"]))
            self.assertIsNone(item["audio_correlation"])
            with self.assertRaises(ValueError):
                export_section(source, digest(source), dict(span, crosses=["line 2"]), folder)

    def test_required_payoff_is_reported_when_cutting_after_dialogue(self):
        proof = dict(ms=1750, end_ms=1900, verdict="pass", note="The letter comes into view", required=True)
        review = dict(self.review, observations=dict(action=[proof]), speech=[dict(start_ms=200,end_ms=400)])
        before, after = sections(review, 3000, [])
        self.assertIn("action 1",before["excludes"])
        self.assertIn("line 1",after["excludes"])
        self.assertFalse(before["required_events_covered"])
        self.assertFalse(after["required_events_covered"])
        for bad in [dict(proof,end_ms=1700),dict(proof,end_ms=9000),dict(proof,verdict="fail")]:
            with self.assertRaises(ValueError):
                combine_observations({},self.row,dict(series="series",media_sha256="clip",observations=dict(action=bad)))

    def test_series_direction_cannot_be_borrowed_from_a_neighbor(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            other = folder/"neighbor"
            other.mkdir()
            script = other/"series.md"
            script.write_text("A silent world")
            policy = dict(mode="nonverbal",sha256=digest(script),instruction="silent",source="series.md")
            self.assertEqual(series_dialogue_policy(other,[folder,other],dict(dialogue_policy=policy)),policy)
            with self.assertRaises(ValueError):
                series_dialogue_policy(folder,[folder,other],dict(dialogue_policy=dict(policy,source="neighbor/series.md")))

    def test_language_is_scoped_to_file_series_and_default(self):
        self.assertEqual(spoken_language("fr",{},None),"fr")
        self.assertEqual(spoken_language("fr",dict(language="de"),None),"de")
        self.assertEqual(spoken_language("fr",dict(language="de"),dict(language="en")),"en")
        with self.assertRaises(ValueError):
            spoken_language("en",dict(language=""),None)

    def test_nonverbal_script_requires_bound_local_direction(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=Path(tmp)
            script=root/"silent.md"
            script.write_text("An entirely silent conversation")
            binding=dict(script=script.name,script_sha256=digest(script),media_sha256="film",
                         dialogue_mode="nonverbal",instruction="silent conversation")
            self.assertEqual(resolve_script(root,[root],binding,"film"),script)
            self.assertEqual(script_lines(script,binding,[]),[])
            with self.assertRaises(ValueError):
                script_lines(script,dict(binding,instruction="singing contest"),[])
            with self.assertRaises(ValueError):
                resolve_script(root,[root],dict(binding,dialogue_mode="script"),"film")
            script=root/"scene.json"
            script.write_text(json.dumps(dict(dialogue=[dict(text="hello")])))
            with self.assertRaises(ValueError):
                script_lines(script,binding,[])
