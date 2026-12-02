"""Extract the reviewed Jan-Apr 2026 rota and Nat's remaining May-Jun history.

This is deliberately a bounded, one-time migration, not a fuzzy roster matcher.
The source workbook is never edited. Typed time values, note rows, confirmation
checkboxes and the colours distinguishing day/night vacancies are read in memory.
"""
from __future__ import annotations

import argparse
import calendar
import hashlib
import io
import json
import re
from collections import Counter
from datetime import date, datetime, time
from pathlib import Path

import openpyxl

SOURCE_SHA256 = "eea1f91acd58fbaf58d8100c8e89612f61e59147714c415d0dbe6415021bbe28"
FORMAT = "erc-hub-rota-history-2026-v1"
POSITION_IDS = [3, 221, 230, 232, 41, 207, 213, 245, 4, 1]
LAYOUTS = [
    ("JAN 26 ", 1, [7, 9, 11, 13, 15, 17, 19, 21, 23, 25], [3, 4, 5, 6, 27, 34], 2),
    ("FEB 26", 2, [4, 6, 8, 10, 12, 14, 16, 18, 21, 23], [3, 25], 2),
    ("MARCH 26", 3, [5, 7, 9, 11, 13, 15, 17, 19, 21, 23], [2, 3], 4),
    ("April 26", 4, [4, 6, 8, 10, 12, 14, 16, 18, 20, 22], [3], 2),
    ("MAY 26", 5, [18], [], 2),
    ("June 26", 6, [19], [], 2),
]


def text(value: object) -> str:
    if value is None or isinstance(value, bool):
        return ""
    if isinstance(value, time):
        return value.strftime("%H:%M")
    if isinstance(value, datetime):
        return value.strftime("%d %b %Y %H:%M")
    return str(value).strip()


def day_columns(sheet, month: int, weekday_row: int) -> list[int]:
    start = next((cell.column for cell in sheet[1] if not isinstance(cell.value, bool) and cell.value == 1), None)
    if start is None:
        raise ValueError(f"{sheet.title}: no first day of month.")
    columns = list(range(start, start + calendar.monthrange(2026, month)[1]))
    for day, column in enumerate(columns, 1):
        if sheet.cell(1, column).value != day:
            raise ValueError(f"{sheet.title}: non-contiguous calendar at day {day}.")
        expected = date(2026, month, day).strftime("%a").upper()
        if text(sheet.cell(weekday_row, column).value).upper()[:3] != expected:
            raise ValueError(f"{sheet.title}: weekday mismatch at day {day}.")
    return columns


def parse_shift(cell) -> dict | None:
    raw = text(cell.value)
    code = re.sub(r"\s+", "", raw).upper()
    if not code:
        return None
    # The sheet's black N24/N25 references and old D22 headers are not 2026 shifts.
    if re.fullmatch(r"[DN]2[2-5]", code):
        return None
    aliases = {"SICK": "S", "HOSP": "H", "XXX": "XX", "XXXX": "XX"}
    base = aliases.get(code, code)
    if base == "XX":
        colour = cell.fill.fgColor
        rgb = str(colour.rgb).upper() if colour.type == "rgb" else ""
        if rgb.endswith("FF0000"):
            base = "XXN"
        elif not rgb.endswith("FFFF00"):
            raise ValueError(f"{cell.parent.title}!{cell.coordinate}: vacancy has an unreviewed colour.")
    result = {"type_code": base, "display_code": "XX" if base in ("XX", "XXN") else raw,
              "confirmed": False, "extra_duty": False, "shift_swap": False,
              "pattern_changed": False, "pending_confirmation": False}
    if base in {"D", "N", "L", "S", "H", "A", "DO", "T", "C", "OFF", "XX", "XXN"}:
        return result
    compound = re.fullmatch(r"(DO|D|N|L)(?:(?:/)?(CS|SS|E))?(?:/(\?))?", code)
    if compound and (compound.group(2) or compound.group(3)):
        result["type_code"] = compound.group(1)
        result["display_code"] = compound.group(1) + ("/" + compound.group(2) if compound.group(2) else "") + ("/?" if compound.group(3) else "")
        result["extra_duty"] = compound.group(2) == "E"
        result["shift_swap"] = compound.group(2) == "SS"
        result["pattern_changed"] = compound.group(2) == "CS"
        result["pending_confirmation"] = bool(compound.group(3))
        return result
    if re.fullmatch(r"[DN]\d{1,2}:\d{2}", code):
        result["type_code"] = code[0]
        result["display_code"] = code
        return result
    # Free text is kept as a text cell, never guessed to be a shift from its fill.
    return None


def occupant(name: str, user_id: int | None = None) -> dict:
    vacant = name == "Vacant"
    return {"display_name": name, "user_id": user_id,
            "team_label": "Vacant rota position" if vacant else "ERC team", "is_vacant": vacant}


def history() -> list[dict]:
    # Bound all corrections and restore the live timeline outside those dates.
    specifications = [
        (221, "2026-04-30", [("2026-01-01", "2026-03-07", "Jon", 7),
                              ("2026-03-08", "2026-04-30", "Vacant", None)]),
        (230, "2026-04-30", [("2026-01-01", "2026-03-22", "Daz", None),
                              ("2026-03-23", "2026-03-24", "Vacant", None),
                              ("2026-03-25", "2026-04-30", "Mick", 9)]),
        (232, "2026-04-30", [("2026-01-01", "2026-01-31", "Vacant", None),
                              ("2026-02-01", "2026-04-30", "Jon", 7)]),
        (245, "2026-06-30", [("2026-01-01", "2026-02-25", "Stuart A", None),
                              ("2026-02-26", "2026-06-30", "Nat", 10)]),
        (4, "2026-04-30", [("2026-01-01", "2026-01-22", "Lenny", None),
                            ("2026-01-23", "2026-03-21", "Vacant", None),
                            ("2026-03-22", "2026-04-30", "James", 4)]),
        (1, "2026-04-30", [("2026-01-01", "2026-04-22", "Vacant", None),
                            ("2026-04-23", "2026-04-30", "Sam", 1)]),
    ]
    return [{"staff_id": staff_id, "starts_on": "2026-01-01", "ends_on": end,
             "segments": [{"starts_on": start, "ends_on": stop, **occupant(name, account)}
                          for start, stop, name, account in segments]}
            for staff_id, end, segments in specifications]


def build(source: Path) -> dict:
    raw = source.read_bytes()
    digest = hashlib.sha256(raw).hexdigest()
    if digest != SOURCE_SHA256:
        raise ValueError("The workbook changed since review; re-inspect it before rebuilding the migration.")
    book = openpyxl.load_workbook(io.BytesIO(raw), data_only=True)
    cells, day_notes, source_counts = [], [], {}
    for title, month, rows, note_rows, weekday_row in LAYOUTS:
        sheet = book[title]
        columns = day_columns(sheet, month, weekday_row)
        month_cells = []
        for index, row in enumerate(rows):
            staff_id = 245 if month > 4 else POSITION_IDS[index]
            for day, column in enumerate(columns, 1):
                cell = sheet.cell(row, column)
                below = sheet.cell(row + 1, column)
                raw_text, below_text = text(cell.value), text(below.value)
                shift = parse_shift(cell)
                # February has a second, explicitly labelled Stu leave overlay.
                # Its ticks belong to Stu, not Nat's new shifts on the row above.
                if month == 2 and row == 18 and day >= 25:
                    if below_text:
                        confirmed = sheet.cell(row + 2, column).value is True
                        below_text = "Stuart A: " + below_text + (" (confirmed in source)" if confirmed else "")
                    confirmed = False
                else:
                    confirmed = below.value is True
                if not raw_text and not below_text:
                    continue
                record = {"staff_id": staff_id, "shift_date": date(2026, month, day).isoformat(),
                          "source_sheet": title, "source_cell": cell.coordinate,
                          "source_value": raw_text, "source_note_cell": below.coordinate,
                          "source_note": below_text}
                if shift:
                    shift["confirmed"] = confirmed
                    record.update({"kind": "shift", **shift, "note": below_text})
                else:
                    parts = list(dict.fromkeys(part for part in [raw_text, below_text] if part))
                    record.update({"kind": "text", "content": "\n".join(parts)})
                month_cells.append(record)
        # The extra Tony nights are explicitly named, and reuse his existing record.
        if month == 1:
            for day, column in enumerate(columns, 1):
                cell = sheet.cell(30, column)
                value = text(cell.value)
                if value:
                    if value.lower() != "tony nights":
                        raise ValueError(f"Unreviewed temporary cover at {title}!{cell.coordinate}.")
                    month_cells.append({"staff_id": 4394, "shift_date": date(2026, month, day).isoformat(),
                                        "source_sheet": title, "source_cell": cell.coordinate, "source_value": value,
                                        "kind": "shift", "type_code": "N", "display_code": "N", "note": value,
                                        "confirmed": False, "extra_duty": False, "shift_swap": False,
                                        "pattern_changed": False, "pending_confirmation": False})
        cells.extend(month_cells)
        source_counts[f"2026-{month:02}"] = dict(Counter(cell["kind"] for cell in month_cells))
        for day, column in enumerate(columns, 1):
            notes, references = [], []
            for row in note_rows:
                cell = sheet.cell(row, column)
                value = text(cell.value)
                if value and value != "*" and not re.fullmatch(r"[DN]2[2-5]", value.upper()):
                    notes.append(value)
                    references.append(cell.coordinate)
            if notes:
                day_notes.append({"shift_date": date(2026, month, day).isoformat(), "note": "\n".join(notes),
                                  "source_sheet": title, "source_cells": references})
    keys = [(cell["staff_id"], cell["shift_date"]) for cell in cells]
    if len(keys) != len(set(keys)):
        raise ValueError("Duplicate staff/date cells in the source extraction.")
    for cell in cells:
        if len(cell.get("display_code", "")) > 12 or len(cell.get("note", "")) > 1000 or len(cell.get("content", "")) > 500:
            raise ValueError("Source content exceeds a rota field; do not truncate it silently.")
    return {"format": FORMAT, "source_filename": source.name, "source_sha256": digest,
            "scope": "January-April 2026, plus Nat's May-June cells only",
            "reviewed_decisions": {"Stewart N": "Stewart (staff 41)", "stuart A": "Separate former staff member",
                                   "Nat": "Position 245 from 26 February; Jon's row keeps its nat text markers"},
            "source_counts": source_counts, "histories": history(),
            "temporary_periods": [{"staff_id": 4394, "starts_on": "2026-01-27", "ends_on": "2026-01-28"}],
            "cells": cells, "day_notes": day_notes}


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("workbook", type=Path)
    parser.add_argument("output", type=Path)
    args = parser.parse_args()
    manifest = build(args.workbook)
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_text(json.dumps(manifest, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    print(json.dumps({"source_sha256": manifest["source_sha256"], "source_counts": manifest["source_counts"],
                      "day_notes": len(manifest["day_notes"]), "dated_histories": len(manifest["histories"])}))


if __name__ == "__main__":
    main()
