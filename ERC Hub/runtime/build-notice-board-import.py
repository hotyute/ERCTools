from __future__ import annotations

import argparse
import json
import re
import textwrap
from collections import Counter, defaultdict
from datetime import date, datetime, time, timedelta, timezone
from pathlib import Path
from zoneinfo import ZoneInfo

import openpyxl


IMPORT_KEY = "notice_board_2026_import_v1"
SOURCE_PREFIX = "notice-board-2026"
LOCAL_ZONE = ZoneInfo("Europe/London")
SHEET_MONTHS = {
    "FEB": 2,
    "MARCH": 3,
    "APRIL": 4,
    "MAY": 5,
    "JUNE 26": 6,
    "JULY 26": 7,
    "AUG 2026": 8,
    "SEP2026": 9,
}
NAME_ALIASES = {
    "SAMUEL": ["Sam"],
    "SHANDY": ["Jon"],
}
EXTRA_AUTHORS = {
    "SA": {"display_name": "SA", "aliases": []},
    "TF": {"display_name": "Tony", "aliases": ["Tony Foote"]},
}


def compact(value: object) -> str:
    text = str(value or "").replace("\r", "\n")
    text = re.sub(r"[ \t\f\v]+", " ", text)
    text = re.sub(r" *\n *", "\n", text)
    return text.strip()


def sheet_key(title: str) -> str:
    return re.sub(r"\s+", " ", title.strip()).upper()


def source_slug(value: str) -> str:
    slug = re.sub(r"[^a-z0-9]+", "-", value.lower()).strip("-")
    return slug or "unknown"


def parse_date(value: object, expected_month: int) -> date | None:
    if isinstance(value, datetime):
        parsed = value.date()
    elif isinstance(value, date):
        parsed = value
    else:
        raw = compact(value)
        if not raw:
            return None
        raw = re.sub(r"/\s*-+\s*", "/", raw)
        match = re.match(r"^(\d{1,4})\s*[-/]\s*(\d{1,2})\s*[-/]\s*(\d{1,4})(?:\D|$)", raw)
        if not match:
            return None
        first, second, third = (int(part) for part in match.groups())
        if len(match.group(1)) == 4:
            year, month, day = first, second, third
        else:
            day, month, year = first, second, third
        if year < 1000:
            year = 2026
        try:
            parsed = date(year, month, day)
        except ValueError:
            return None
    if parsed.year == 2027 and parsed.month == expected_month:
        parsed = parsed.replace(year=2026)
    if expected_month == 2 and parsed.year == 2026 and parsed.month > 2:
        parsed = parsed.replace(year=2025)
    return parsed


def colour_rgb(cell) -> str:
    colour = cell.fill.fgColor
    if colour.type == "rgb" and colour.rgb:
        return colour.rgb[-6:].upper()
    if colour.type == "indexed" and colour.indexed in {9, 64}:
        return "FFFFFF" if colour.indexed == 9 else ""
    return ""


def is_required_cell(cell) -> bool:
    if cell.value is True:
        return True
    if isinstance(cell.value, str) and compact(cell.value).upper() in {"TRUE", "YES", "Y", "X", "✓", "✔"}:
        return True
    return cell.fill.fill_type == "solid" and colour_rgb(cell) in {"FFFFFF", "F2F2F2", "F7F7F7"}


def is_read_cell(cell) -> bool:
    if cell.value is True:
        return True
    return isinstance(cell.value, str) and compact(cell.value).upper() in {"TRUE", "YES", "Y", "X", "✓", "✔"}


def make_title(body: str) -> str:
    one_line = re.sub(r"\s+", " ", body).strip()
    candidate = re.split(r"(?<=[.!?])\s+", one_line, maxsplit=1)[0]
    if len(candidate) < 18:
        candidate = one_line
    return textwrap.shorten(candidate, width=112, placeholder="…")[:180]


def utc_created(day: date, row: int) -> str:
    local = datetime.combine(day, time(9, 0), LOCAL_ZONE) + timedelta(seconds=row)
    return local.astimezone(timezone.utc).strftime("%Y-%m-%d %H:%M:%S")


def first_attribution(body: str, people: dict[str, dict]) -> tuple[str, str, str, list[str]] | None:
    by_name: dict[str, str] = {}
    for code, person in people.items():
        name = compact(person.get("display_name", ""))
        if name:
            by_name[name.casefold()] = code
        for alias in person.get("aliases", []):
            by_name[compact(alias).casefold()] = code

    for token in re.findall(r"\(([^()]{1,30})\)", body):
        cleaned = compact(token).strip("-–—:;,. ")
        upper = re.sub(r"[^A-Z0-9]", "", cleaned.upper())
        if upper in people:
            person = people[upper]
            return upper, person["display_name"], upper, list(person.get("aliases", []))
        if cleaned.casefold() in by_name:
            code = by_name[cleaned.casefold()]
            person = people[code]
            return code, person["display_name"], code, list(person.get("aliases", []))
        if upper in EXTRA_AUTHORS:
            extra = EXTRA_AUTHORS[upper]
            return upper, extra["display_name"], upper, list(extra["aliases"])
        for possible_code in re.findall(r"[A-Za-z]{2,6}", cleaned):
            code = possible_code.upper()
            if code in people:
                person = people[code]
                return code, person["display_name"], code, list(person.get("aliases", []))
            if code in EXTRA_AUTHORS:
                extra = EXTRA_AUTHORS[code]
                return code, extra["display_name"], code, list(extra["aliases"])

    known_codes = sorted(people, key=len, reverse=True)
    if known_codes:
        match = re.search(r"(?:^|[-–—]\s*|\s)(" + "|".join(map(re.escape, known_codes)) + r")[\s.,;:!?]*$", body, re.I)
        if match:
            code = match.group(1).upper()
            person = people[code]
            return code, person["display_name"], code, list(person.get("aliases", []))
    return None


def parse_workbook(path: Path) -> dict:
    workbook = openpyxl.load_workbook(path, data_only=True, read_only=False)
    people: dict[str, dict] = {}
    monthly = []

    for sheet in workbook.worksheets:
        key = sheet_key(sheet.title)
        if key not in SHEET_MONTHS:
            continue
        expected_month = SHEET_MONTHS[key]
        sheet_people = []
        for column in range(3, sheet.max_column + 1):
            code = compact(sheet.cell(2, column).value).upper()
            name = compact(sheet.cell(1, column).value)
            if not code or not name or not re.fullmatch(r"[A-Z0-9]{1,6}", code):
                continue
            aliases = list(NAME_ALIASES.get(name.upper(), []))
            person = people.setdefault(code, {
                "source_key": f"{SOURCE_PREFIX}:person:{source_slug(code)}",
                "display_name": name,
                "initials": code,
                "aliases": aliases,
            })
            if name and len(name) > len(person["display_name"]):
                person["display_name"] = name
            person["aliases"] = sorted(set(person.get("aliases", [])) | set(aliases))
            sheet_people.append((column, code))
        monthly.append((sheet, key, expected_month, sheet_people))

    notices = []
    author_records: dict[str, dict] = {}
    author_counts = Counter()
    missed_date_like = []

    for sheet, key, expected_month, sheet_people in monthly:
        date_rows = []
        for row in range(3, sheet.max_row + 1):
            parsed = parse_date(sheet.cell(row, 1).value, expected_month)
            if parsed:
                date_rows.append((row, parsed))
            else:
                raw_date = compact(sheet.cell(row, 1).value)
                if raw_date and re.match(r"^\d{1,4}\s*[-/]", raw_date):
                    missed_date_like.append({"sheet": sheet.title, "row": row, "value": raw_date})

        for index, (start_row, notice_date) in enumerate(date_rows):
            end_row = date_rows[index + 1][0] - 1 if index + 1 < len(date_rows) else sheet.max_row
            body_parts = []
            for row in range(start_row, end_row + 1):
                value = sheet.cell(row, 2).value
                if value is not None and compact(value):
                    body_parts.append(compact(value))
            body = re.sub(r"\uFFFD(?=\d)", "£", "\n".join(body_parts)).strip()
            if not body:
                continue

            attribution = first_attribution(body, people)
            if attribution:
                code, display_name, initials, aliases = attribution
                author_key = f"{SOURCE_PREFIX}:author:{source_slug(code)}"
            else:
                display_name, initials, aliases = "Unidentified spreadsheet author", "?", []
                author_key = f"{SOURCE_PREFIX}:author:unknown:{source_slug(key)}:{start_row}"
            author_records.setdefault(author_key, {
                "source_key": author_key,
                "display_name": display_name,
                "initials": initials,
                "aliases": aliases,
            })
            author_counts[author_key] += 1

            required_codes = []
            read_codes = []
            for column, code in sheet_people:
                cells = [sheet.cell(row, column) for row in range(start_row, end_row + 1)]
                if any(is_required_cell(cell) for cell in cells):
                    required_codes.append(code)
                if any(is_read_cell(cell) for cell in cells):
                    read_codes.append(code)

            notices.append({
                "legacy_source_key": f"{SOURCE_PREFIX}:{source_slug(key)}:{start_row}",
                "source_sheet": sheet.title.strip(),
                "source_row": start_row,
                "created_at": utc_created(notice_date, start_row),
                "title": make_title(body),
                "body": body,
                "category": "General",
                "priority": "normal",
                "pinned": False,
                "author_source_key": author_key,
                "required_person_codes": required_codes,
                "read_person_codes": [code for code in read_codes if code in required_codes],
            })

    latest_sheet, latest_key, _, latest_people = monthly[-1]
    first_date_row = min(
        row for row in range(3, latest_sheet.max_row + 1)
        if parse_date(latest_sheet.cell(row, 1).value, SHEET_MONTHS[latest_key])
    )
    pinned_day = date(2026, SHEET_MONTHS[latest_key], 1)
    for row in range(3, first_date_row):
        body = compact(latest_sheet.cell(row, 1).value)
        if not body:
            continue
        author_key = f"{SOURCE_PREFIX}:author:permanent:{row}"
        author_records[author_key] = {
            "source_key": author_key,
            "display_name": "Unidentified spreadsheet author",
            "initials": "?",
            "aliases": [],
        }
        author_counts[author_key] += 1
        required_codes = [code for column, code in latest_people if is_required_cell(latest_sheet.cell(row, column))]
        read_codes = [code for column, code in latest_people if is_read_cell(latest_sheet.cell(row, column))]
        notices.append({
            "legacy_source_key": f"{SOURCE_PREFIX}:permanent:{row}",
            "source_sheet": latest_sheet.title.strip(),
            "source_row": row,
            "created_at": utc_created(pinned_day, row),
            "title": make_title(body),
            "body": body,
            "category": "Operations",
            "priority": "important",
            "pinned": True,
            "author_source_key": author_key,
            "required_person_codes": required_codes,
            "read_person_codes": [code for code in read_codes if code in required_codes],
        })

    notices.sort(key=lambda item: (item["created_at"], item["legacy_source_key"]))
    import_people = sorted(people.values(), key=lambda person: person["source_key"])
    result = {
        "import_key": IMPORT_KEY,
        "source_name": path.name,
        "timezone": "Europe/London",
        "expected_notices": len(notices),
        "people": import_people,
        "authors": sorted(author_records.values(), key=lambda author: author["source_key"]),
        "notices": notices,
    }
    result["analysis"] = {
        "sheet_counts": dict(Counter(notice["source_sheet"] for notice in notices)),
        "month_counts": dict(Counter(notice["created_at"][:7] for notice in notices)),
        "author_counts": dict(sorted(author_counts.items())),
        "required_receipts": sum(len(notice["required_person_codes"]) for notice in notices),
        "completed_receipts": sum(len(notice["read_person_codes"]) for notice in notices),
        "max_body_length": max((len(notice["body"]) for notice in notices), default=0),
        "missed_date_like": missed_date_like,
    }
    return result


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("workbook", type=Path)
    parser.add_argument("--output", type=Path)
    parser.add_argument("--analysis", action="store_true")
    args = parser.parse_args()
    result = parse_workbook(args.workbook)
    analysis = result.pop("analysis")
    if args.output:
        args.output.parent.mkdir(parents=True, exist_ok=True)
        args.output.write_text(json.dumps(result, ensure_ascii=False, separators=(",", ":")), encoding="utf-8")
    if args.analysis or not args.output:
        compact_authors = [
            {**author, "notice_count": analysis["author_counts"].get(author["source_key"], 0)}
            for author in result["authors"]
            if not ":unknown:" in author["source_key"]
        ]
        print(json.dumps({
            "expected_notices": result["expected_notices"],
            "people": result["people"],
            "authors": compact_authors,
            "sheet_counts": analysis["sheet_counts"],
            "month_counts": analysis["month_counts"],
            "required_receipts": analysis["required_receipts"],
            "completed_receipts": analysis["completed_receipts"],
            "max_body_length": analysis["max_body_length"],
            "unidentified_author_count": sum(
                count for key, count in analysis["author_counts"].items() if ":unknown:" in key
            ),
            "missed_date_like": analysis["missed_date_like"],
        }, ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
