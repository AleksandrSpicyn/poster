import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3] / "resources/assets"))
from speech_excerpts import differences, windows


def heard(text, start):
    return dict(text=text, start_ms=start, end_ms=start+200)


class DisagreementsTest(unittest.TestCase):
    def test_show_repeated_word_on_its_own_clock_without_shifting_next_speaker(self):
        lines = [dict(text="Is it ready?"), dict(text="I think so")]
        mix = [heard(w, i*500) for i, w in enumerate("is it ready ready I think so".split())]

        result = differences(lines, dict(whisper=mix, ctc=None))

        self.assertEqual(len(result), 1)
        self.assertEqual((result[0]["kind"], result[0]["heard"], result[0]["start_ms"]), ("insert", "ready", 1500))

    def test_merge_overlapping_windows_but_retain_distinct_findings_and_speakers(self):
        findings = differences([dict(text="Keep going")], dict(ctc=[heard("Keep", 1000), heard("rowing", 1400)]), 3)
        second = differences([dict(text="going")], dict(whisper=[heard("glowing", 1450)]), 3)
        grouped = windows(findings+second)

        self.assertEqual(len(grouped), 1)
        self.assertEqual(grouped[0]["start_ms"], 1000)
        self.assertEqual([e["lines"] for e in grouped[0]["events"]], [[3], [3]])

    def test_empty_recording_has_no_invented_time_and_skipped_long_audio_has_no_reading(self):
        events = differences([dict(text="Wait")], dict(ctc=[], whisper=None))
        self.assertEqual(windows(events), [dict(start_ms=None, end_ms=None, events=events)])

    def test_missing_word_between_utterances_marks_only_the_observed_gap(self):
        readings = dict(ctc=[heard("go", 100), heard("home", 600)])
        event, = differences([dict(text="Go straight home")], readings)
        self.assertEqual((event["kind"], event["expected"], event["start_ms"], event["end_ms"]),
                         ("delete", "straight", 300, 600))
