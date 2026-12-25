import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]/"resources/assets"))
from archive_benchmark import compare, sample, state


def entry(file, series, scene, sha, tags):
    return dict(file=file,series=series,scene=scene,source_sha256=sha,script_sha256="script",tags=tags)


class BenchmarkTest(unittest.TestCase):
    def test_diverse_sources_without_multiple_encodes_or_repeated_scene(self):
        a=entry("a","first","one","sha1",["dialogue"])
        b=entry("b","first","one","sha2",["dialogue"])
        c=entry("c","second","two","sha3",["action"])
        d=entry("d","third","three","sha4",["nonverbal"])
        e=entry("e","third","four","sha1",["dialogue"])
        rows=[a,b,c,d,e]

        result=sample(rows,16)

        self.assertEqual(result,sample(rows[::-1],16))
        self.assertEqual(len(result),3)
        self.assertEqual({r["series"] for r in result},{"first","second","third"})

    def test_frozen_cohort_excludes_changed_media_plan_and_selector(self):
        source=entry("file","series","scene","original",[])
        current=dict(file="file",series="series",source_sha256="original",benchmark_script_sha256="script",
                     benchmark_scene="scene",original="review",original_flags=["issue"],status="no_speech")
        saved=dict(source,baseline=state(current))

        for changed,status in [(None,"missing"),(dict(current,source_sha256="other"),"different_source"),
                               (dict(current,benchmark_script_sha256="new"),"different_script"),
                               (dict(current,benchmark_scene="different"),"different_script")]:
            result=compare([saved],{"file":changed})[0]
            self.assertEqual(result["status"],status)
            self.assertNotIn("changes",result)
        result=compare([saved],{"file":dict(current,original="repair")})[0]
        self.assertEqual(result["changes"],dict(original=["review","repair"]))
