"""Build the private, deterministic Countries seed from the legacy workbook.

The country-list sheet owns names and assignments. Staff-sheet spelling variants
are reconciled only through reviewed aliases, never fuzzy matching at import time.
"""

from __future__ import annotations

import argparse
import json
import re
from datetime import date, datetime
from pathlib import Path

import openpyxl


ALIASES = {
    "bosnia herzegovina": "Bosnia and Herzegovina",
    "reunion": "R\u00e9union",
    "caribbean netherlands": "Caribbean Netherlands (Dutch dependant)",
    "dr congo (kinshasa)*": "Congo (DRC Kinshasa)",
    "ecuador *": "Ecuador",
    "pakistan *": "Pakistan",
    "antigua & barbuda": "Antigua and Barbuda",
    "bolivia *": "Bolivia",
    "columbia*": "Colombia",
    "guinea bissau": "Guinea-Bissau",
    "cote d'ivoire": "C\u00f4te d\u2019Ivoire",
    "curacao": "Cura\u00e7ao",
    "italy *": "Italy",
    "st helena": "Saint Helena",
    "aland island": "Aland Islands",
    "bahrain*": "Bahrain",
    "tajikstan": "Tajikistan",
    "timor-leste": "East Timor (Timor-Leste)",
    "republic of congo brazzaville": "Congo (Repulic Brazzaville)",
    "st martin": "Saint Martin",
    "st vincent & grenadines": "Saint Vincent and the Grenadines",
    "burkino faso": "Burkina Faso",
    "macau (sar china)": "Macau",
    "pitcairn islands": "Pitcairn Island",
    "russian federation": "Russia",
    "mexico*": "Mexico",
    "iran*": "Iran",
    "st kitts & nevis": "Saint Kitts and Nevis",
    "rwanda*": "Rwanda",
    "st lucia": "Saint Lucia",
    "st.pierre & miquelon": "Saint-Pierre and Miquelon",
    "svalbard & jan mayen": "Svalbard",
    "turks and caicos": "Turks and Caicos Islands",
    "trinidad & tobago": "Trinidad and Tobago",
    "us virgin islands": "United States Virgin Islands",
}


def text(value: object) -> str:
    return str(value).strip() if value is not None else ""


def iso_date(value: object) -> str | None:
    return value.date().isoformat() if isinstance(value, datetime) else value.isoformat() if isinstance(value, date) else None


def review_note(value: object) -> str:
    # The source repeats these labels inside each component's note column.
    return re.sub(r"^\((?:LI|Embassy|Country)\)\s*", "", text(value), flags=re.IGNORECASE).strip()


def component(staff_date: object, staff_marked: object, checked: object,
              checked_date: object, note: object, actioned_date: object) -> dict:
    return {
        "updated_on": iso_date(staff_date),
        "legacy_staff_checked": staff_marked if isinstance(staff_marked, bool) else None,
        "checked": checked if isinstance(checked, bool) else False,
        "checked_on": iso_date(checked_date),
        "review_note": review_note(note),
        "actioned_on": iso_date(actioned_date),
    }


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("workbook", type=Path)
    parser.add_argument("output", type=Path)
    args = parser.parse_args()
    book = openpyxl.load_workbook(args.workbook, data_only=True, read_only=True)
    master = book["country list to names"]
    countries: list[dict] = []
    by_name: dict[str, dict] = {}
    current: dict | None = None
    for row_no, values in enumerate(master.iter_rows(min_row=2, max_row=499, min_col=1, max_col=12, values_only=True), 2):
        country_name = text(values[0])
        if country_name:
            current = {
                "source_row": row_no,
                "name": country_name,
                "legacy_owner": text(values[1]),
                "set_code": "N",
                "cycle_months": None,
                "source_staff_name": None,
                "components": {
                    "local_intel": component(None, None, values[2], values[3], values[6], values[7]),
                    "embassy": component(None, None, False, None, None, None),
                    "country_intel": component(None, None, values[8], values[9], values[10], values[11]),
                },
            }
            countries.append(current)
            key = country_name.casefold()
            if key in by_name:
                raise ValueError(f"Duplicate master country: {country_name}")
            by_name[key] = current
        elif current is not None:
            current["components"]["embassy"] = component(None, None, values[4], values[5], values[6], values[7])

    matched = set()
    ignored = []
    for sheet in book.worksheets:
        if sheet.title == master.title:
            continue
        source_sets = {}
        for name_col in (1, 9):
            heading = text(sheet.cell(2, name_col + 1).value)
            set_match = re.search(r"\(([AB])\).*?EVERY\s+(3|6)\s+MONTHS", heading, re.IGNORECASE)
            if not set_match:
                raise ValueError(f"Unrecognised country set in {sheet.title}!{sheet.cell(2, name_col + 1).coordinate}: {heading}")
            source_sets[name_col] = (set_match.group(1).upper(), int(set_match.group(2)))
        for row_no, values in enumerate(sheet.iter_rows(min_row=3, max_row=80, min_col=1, max_col=16, values_only=True), 3):
            for name_col, (set_code, cycle) in source_sets.items():
                source_name = values[name_col]
                if not isinstance(source_name, str) or not source_name.strip():
                    continue
                staff_name = source_name.strip()
                canonical = ALIASES.get(staff_name.casefold(), staff_name)
                target = by_name.get(canonical.casefold())
                if target is None:
                    raise ValueError(f"Unmapped staff country {sheet.title}!{row_no}: {staff_name}")
                if target["legacy_owner"] != sheet.title:
                    # Preserve master-list ownership. These three source-sheet
                    # conflicts need a manager's decision, not a silent merge.
                    ignored.append((sheet.title, staff_name, target["legacy_owner"]))
                    continue
                if target["name"] in matched:
                    raise ValueError(f"Duplicate assigned country: {target['name']}")
                matched.add(target["name"])
                target["set_code"] = set_code
                target["cycle_months"] = cycle
                target["source_staff_name"] = staff_name
                for key, date_offset, mark_offset in (
                    ("local_intel", 1, 2), ("embassy", 3, 4), ("country_intel", 5, 6)
                ):
                    target["components"][key]["updated_on"] = iso_date(values[name_col + date_offset])
                    marked = values[name_col + mark_offset]
                    target["components"][key]["legacy_staff_checked"] = marked if isinstance(marked, bool) else False

    if len(countries) != 249 or len(matched) != 235 or ignored != [
        ("xxx", "French Guiana", ""),
        ("Nick", "North Korea", "Marlon"),
        ("xx", "Faroe Islands", "xxx"),
    ]:
        raise ValueError(f"Unexpected workbook mapping: {len(countries)} countries, {len(matched)} assigned, {ignored}")
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_text(json.dumps({
        "source": "country-profiles-2026",
        "countries": countries,
        "source_conflicts": [
            {"sheet": sheet, "country": country, "master_owner": owner}
            for sheet, country, owner in ignored
        ],
    }, ensure_ascii=False, separators=(",", ":")) + "\n", encoding="utf-8")
    print(f"Built {len(countries)} countries; {len(matched)} staff records matched; 3 conflicting records excluded for review.")


if __name__ == "__main__":
    main()
