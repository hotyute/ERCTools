import json
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
BASELINE = ROOT / "database/imports/notice-board-2026.json"
FOLLOWUP = ROOT / "database/imports/notice-board-2026-followup-20260927.json"


class NoticeBoardFollowupTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.baseline = json.loads(BASELINE.read_text(encoding="utf-8"))
        cls.followup = json.loads(FOLLOWUP.read_text(encoding="utf-8"))

    def test_import_counts_and_source_keys(self):
        import_data = self.followup
        self.assertEqual(import_data["expected_new_notices"], 79)
        self.assertEqual(import_data["expected_corrections"], 129)
        self.assertEqual(import_data["expected_replies"], 181)
        self.assertEqual(len(import_data["new_notices"]), 79)
        self.assertEqual(len(import_data["corrections"]), 129)
        self.assertEqual(len(import_data["replies"]), 181)

        baseline_keys = {row["legacy_source_key"] for row in self.baseline["notices"]}
        new_keys = [row["legacy_source_key"] for row in import_data["new_notices"]]
        reply_keys = [row["legacy_source_key"] for row in import_data["replies"]]
        self.assertEqual(len(new_keys), len(set(new_keys)))
        self.assertEqual(len(reply_keys), len(set(reply_keys)))
        self.assertFalse(baseline_keys.intersection(new_keys))
        self.assertTrue(all(row["source_row"] >= 176 for row in import_data["new_notices"]))

        all_notice_keys = baseline_keys | set(new_keys)
        author_keys = {author["source_key"] for author in import_data["authors"]}
        for reply in import_data["replies"]:
            self.assertIn(reply["notice_legacy_source_key"], all_notice_keys)
            self.assertIn(reply["author_source_key"], author_keys)

    def test_ups_notice_has_leroys_reply(self):
        source_key = "notice-board-2026:aug-2026:370"
        correction = next(
            item for item in self.followup["corrections"]
            if item["legacy_source_key"] == source_key
        )
        reply = next(
            item for item in self.followup["replies"]
            if item["notice_legacy_source_key"] == source_key
        )
        self.assertEqual(
            correction["body"],
            "The UPS that is fitted to pod9 appears to not be charging ?",
        )
        self.assertEqual(reply["body"], "can we get this checked it set up right Sam")
        self.assertEqual(reply["author_source_key"], "notice-board-2026:author:lt")

    def test_existing_rows_are_guarded_by_original_body(self):
        baseline = {row["legacy_source_key"]: row for row in self.baseline["notices"]}
        for correction in self.followup["corrections"]:
            source = baseline[correction["legacy_source_key"]]
            self.assertEqual(correction["original_body"], source["body"])
            self.assertEqual(correction["original_title"], source["title"])

    def test_shifted_september_rows_are_not_duplicated(self):
        new_rows = {row["source_row"] for row in self.followup["new_notices"]}
        self.assertIn(176, new_rows)
        self.assertNotIn(170, new_rows)
        self.assertNotIn(172, new_rows)
        self.assertNotIn(174, new_rows)
        parents = {reply["notice_legacy_source_key"] for reply in self.followup["replies"]}
        self.assertIn("notice-board-2026:sep2026:172", parents)
        self.assertIn("notice-board-2026:sep2026:174", parents)


if __name__ == "__main__":
    unittest.main()
