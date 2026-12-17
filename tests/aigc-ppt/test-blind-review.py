"""Only synthetic entries. Never use test ratings in a pilot review."""
import copy
import runpy
import unittest
from pathlib import Path

score = runpy.run_path(str(Path(__file__).with_name("blind-review.py")))["score"]


class ReviewContracts(unittest.TestCase):
    def setUp(self):
        samples = {str(i): dict(name=str(i), sha256=str(i), pages=3, revision=4) for i in range(8)}
        self.key = dict(packets={"A": "a", "B": "b"}, samples=samples)
        self.papers = [dict(packet=arm, reviewer="tester " + arm, ratings={
            k: [dict(score=4, page=2, note="test") for _ in range(5)] for k in samples
        }) for arm in ("a", "b")]

    def test_only_the_visual_gate(self):
        result = score(self.key, self.papers)
        self.assertTrue(result["passed"] and result["visual_only"])

    def test_outlier_needs_reassessment(self):
        for r in self.papers:
            for v in r["ratings"]["3"]:
                v["score"] = 5
        self.papers[0]["ratings"]["3"][0]["score"] = 3
        result = score(self.key, self.papers)
        self.assertFalse(result["passed"])
        self.assertEqual(result["decks"]["3"]["differences"], [1])

    def test_each_axis_and_mean(self):
        for r in self.papers:
            for v in r["ratings"]["3"]:
                v["score"] = 5
            r["ratings"]["3"][0]["score"] = 2
        self.assertEqual(score(self.key, self.papers)["decks"]["3"]["decision"], "fail")
        self.papers[0]["ratings"]["0"][2]["score"] = 3
        self.assertEqual(score(self.key, self.papers)["decks"]["0"]["decision"], "fail")

    def test_missing_or_reused_work(self):
        for patch in [dict(reviewer=" Tester a "), dict(packet="a"), dict(ratings={})]:
            with self.assertRaises(ValueError):
                score(self.key, [self.papers[0], {**self.papers[1], **patch}])
        for patch in [dict(score=True), dict(page=4), dict(score=0), dict(note=" ")]:
            papers = copy.deepcopy(self.papers)
            papers[0]["ratings"]["2"][1].update(patch)
            with self.assertRaises(ValueError):
                score(self.key, papers)


if __name__ == "__main__":
    unittest.main()
