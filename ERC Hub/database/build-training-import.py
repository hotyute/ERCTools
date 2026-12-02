"""Extract the supplied reading list without changing the workbook.

Usage: python database/build-training-import.py INPUT.xlsx OUTPUT.json
The source uses parallel blocks in Training Links and Staff Training Matrix.
Blank matrix cells remain assigned but unread; the five TBC certificates are
catalogued as inactive because the workbook has no links or reading dates.
"""

from __future__ import annotations

import json
import sys
from datetime import date, datetime
from pathlib import Path

import openpyxl


def iso_date(value: object) -> str | None:
    if isinstance(value, (date, datetime)):
        return value.date().isoformat() if isinstance(value, datetime) else value.isoformat()
    if isinstance(value, str):
        try:
            return datetime.strptime(value.strip(), "%d.%m.%Y").date().isoformat()
        except ValueError:
            pass
    return None


def text(value: object) -> str:
    return " ".join(str(value or "").split())


def main(source: Path, target: Path) -> None:
    workbook = openpyxl.load_workbook(source, data_only=True, read_only=False)
    links = workbook["Training Links"]
    matrix = workbook["Staff Training Matrix"]
    blocks = [
        # Category, link rows, matrix header row, staff rows, renewal months.
        ("General", range(5, 10), None, None, 0),
        ("General", range(10, 19), 17, range(18, 27), 10),
        ("Terrorism & Security", range(21, 47), 31, range(32, 41), 0),
        ("Reports", range(49, 55), 45, range(46, 55), 0),
        ("Posters", range(57, 68), 59, range(60, 69), 0),
    ]
    items: list[dict] = []
    for category, link_rows, header_row, staff_rows, renewal in blocks:
        for offset, row_number in enumerate(link_rows):
            title = text(links.cell(row_number, 2).value)
            if not title:
                raise ValueError(f"Missing training title at Training Links!B{row_number}")
            link_cell = links.cell(row_number, 3)
            url = link_cell.hyperlink.target if link_cell.hyperlink else text(link_cell.value)
            if not url.startswith(("https://", "http://")):
                url = None
            # These four introductory modules explicitly say they are not to
            # be redone. The subsequent General readings follow the 10-month
            # note in the matrix.
            renewal_months = 0 if category == "General" and row_number <= 13 else renewal
            edition = text(links.cell(row_number, 4).value)
            item = {
                "key": f"erc-reading-list:links:{row_number}",
                "category": category,
                "title": title,
                "url": url,
                "edition": edition if edition and edition.upper() != "N/A" else None,
                "source_date": iso_date(links.cell(row_number, 5).value),
                "renewal_months": renewal_months,
                "active": bool(url),
                "assignments": [],
            }
            if header_row is not None and staff_rows is not None:
                column = 2 + offset
                if not text(matrix.cell(header_row, column).value):
                    raise ValueError(f"Missing matrix header at {matrix.cell(header_row, column).coordinate}")
                for staff_row in staff_rows:
                    name = text(matrix.cell(staff_row, 1).value)
                    if not name:
                        raise ValueError(f"Missing staff name at A{staff_row}")
                    raw_read_date = matrix.cell(staff_row, column).value
                    read_date = iso_date(raw_read_date)
                    if raw_read_date is not None and read_date is None:
                        raise ValueError(f"Unexpected reading date at {matrix.cell(staff_row, column).coordinate}")
                    item["assignments"].append({"staff": name, "read_on": read_date})
            items.append(item)

    payload = {
        "source": source.name,
        "notes": "Dates are historical reading records. Blank matrix cells are assigned but unread. Five TBC certificates have no link and start inactive.",
        "items": items,
    }
    target.parent.mkdir(parents=True, exist_ok=True)
    target.write_text(json.dumps(payload, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    print(f"Extracted {len(items)} materials, {sum(len(item['assignments']) for item in items)} assignments, "
          f"{sum(bool(a['read_on']) for item in items for a in item['assignments'])} reading dates.")


if __name__ == "__main__":
    if len(sys.argv) != 3:
        raise SystemExit("Usage: build-training-import.py INPUT.xlsx OUTPUT.json")
    main(Path(sys.argv[1]), Path(sys.argv[2]))
