"""Source extraction checks; no edits to the source workbook."""
import importlib.util
import sys
import unittest
from datetime import time
from pathlib import Path

import openpyxl
from openpyxl.styles import PatternFill

spec = importlib.util.spec_from_file_location("rota_import", Path(__file__).parents[1] / "deploy/build-rota-workbook-import.py")
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class ParserTests(unittest.TestCase):
    def setUp(self):
        self.sheet = openpyxl.Workbook().active

    def cell(self, value, colour="FFFFFF00"):
        cell = self.sheet.cell(1, 1, value)
        cell.fill = PatternFill("solid", fgColor=colour)
        return cell

    def test_vacancy_colours(self):
        self.assertEqual(module.parse_shift(self.cell("XXX"))["type_code"], "XX")
        self.assertEqual(module.parse_shift(self.cell("xx", "FFFF0000"))["type_code"], "XXN")
        with self.assertRaises(ValueError):
            module.parse_shift(self.cell("XXX", "FF00FFFF"))

    def test_types_and_flags(self):
        self.assertEqual(module.parse_shift(self.cell("Sick"))["type_code"], "S")
        self.assertEqual(module.parse_shift(self.cell("Hosp"))["type_code"], "H")
        self.assertTrue(module.parse_shift(self.cell("D CS"))["pattern_changed"])
        self.assertEqual(module.parse_shift(self.cell("D / CS"))["display_code"], "D/CS")
        self.assertTrue(module.parse_shift(self.cell("DO/?"))["pending_confirmation"])
        self.assertTrue(module.parse_shift(self.cell("N/SS"))["shift_swap"])
        self.assertTrue(module.parse_shift(self.cell("D/E"))["extra_duty"])
        self.assertEqual(module.parse_shift(self.cell("D15:00"))["type_code"], "D")
        self.assertIsNone(module.parse_shift(self.cell("TONY MEETING")))
        self.assertIsNone(module.parse_shift(self.cell("nat")))
        self.assertIsNone(module.parse_shift(self.cell("N24", "FF000000")))

    def test_time_and_boolean_cells(self):
        self.assertEqual(module.text(time(5, 30)), "05:30")
        self.assertEqual(module.text(time(21, 0)), "21:00")
        self.assertEqual(module.text(True), "")
        self.assertEqual(module.text(False), "")

    def test_calendar_spillover_and_validation(self):
        # February's Jan31 and Mar1 columns must not be imported twice.
        for i, value in enumerate([31, *range(1, 29), 1], 2):
            self.sheet.cell(1, i, value)
        for day, column in enumerate(range(3, 31), 1):
            self.sheet.cell(2, column, module.date(2026, 2, day).strftime("%a"))
        self.assertEqual(module.day_columns(self.sheet, 2, 2), list(range(3, 31)))
        self.sheet.cell(1, 10, 99)
        with self.assertRaises(ValueError):
            module.day_columns(self.sheet, 2, 2)

    def test_actual_reviewed_workbook(self):
        if len(sys.argv) < 2 or not sys.argv[1].lower().endswith(".xlsx"):
            self.skipTest("No actual workbook passed.")
        manifest = module.build(Path(sys.argv[1]))
        self.assertEqual(len(manifest["cells"]), 727)
        self.assertEqual(len(manifest["day_notes"]), 24)
        cells = {(row["staff_id"], row["shift_date"]): row for row in manifest["cells"]}
        self.assertEqual(cells[221, "2026-02-03"]["content"], "nat")
        self.assertEqual(cells[221, "2026-02-11"]["content"], "nat")
        self.assertEqual(cells[221, "2026-02-19"]["content"], "nat")
        self.assertIn("Stuart A: L", cells[245, "2026-02-26"]["note"])
        self.assertFalse(cells[245, "2026-02-26"]["confirmed"])
        self.assertEqual(cells[245, "2026-05-16"]["display_code"], "D/CS")
        self.assertTrue(cells[245, "2026-05-16"]["pattern_changed"])
        self.assertTrue(cells[245, "2026-06-20"]["confirmed"])
        self.assertEqual(cells[3, "2026-01-01"]["kind"], "text")
        self.assertEqual(cells[3, "2026-01-01"]["content"], "N24")
        self.assertTrue(all(row["staff_id"] == 245 for row in manifest["cells"] if row["shift_date"] >= "2026-05-01"))
        nat = next(row for row in manifest["histories"] if row["staff_id"] == 245)
        self.assertEqual(nat["segments"][1]["starts_on"], "2026-02-26")
        jon = next(row for row in manifest["histories"] if row["staff_id"] == 221)
        self.assertEqual(jon["segments"][0]["user_id"], 7)
        self.assertTrue(all(segment["user_id"] != 10 for segment in jon["segments"]))


if __name__ == "__main__":
    unittest.main(argv=[sys.argv[0]])
