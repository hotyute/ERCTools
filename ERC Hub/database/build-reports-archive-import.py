#!/usr/bin/env python3
"""Build a reviewed, repeatable ERC Hub import from the archived Word reports.

The source ZIPs are read in place. No DOCX is extracted or changed.
"""

from __future__ import annotations

import argparse
import hashlib
import io
import json
import re
import sys
import zipfile
from collections import Counter
from datetime import date
from pathlib import Path

from dateutil import parser as date_parser
from docx import Document
from docx.oxml.ns import qn


REGIONS = {
    "AGL - UK School Incidents": "uk",
    "AGL - Non UK School Incidents": "non_uk",
    "AGL - Incidents": "general",
}
LOCKDOWN_LABELS = {
    "partial lockdown": "partial",
    "precautionry lockdown": "precautionary",
    "precautionary lockdown": "precautionary",
    "lockdown": "lockdown",
    "evacuation": "evacuation",
}
INCIDENT_LABELS = {
    "shooting": "shooting",
    "bombing": "bombing",
    "stabbing": "stabbing",
    "fighting": "fighting",
    "siege": "siege",
    "vehicle": "vehicle_weapon",
    "malicious email": "malicious_email",
    "misc": "misc",
}
COUNTRIES = [
    ("philipp", "Philippines"), ("turkey", "Turkey"),
    ("australia", "Australia"), ("canada", "Canada"),
    ("russia", "Russia"), ("sweden", "Sweden"),
    ("luxemb", "Luxembourg"), ("germany", "Germany"),
    ("ireland", "Ireland"), ("thailand", "Thailand"),
    ("united states", "United States"),
    ("usa", "United States"),
]


def tidy(value: str) -> str:
    value = value.replace("\r", "\n").replace("\u00a0", " ")
    return "\n".join(re.sub(r"[ \t]+", " ", line).strip()
                     for line in value.split("\n")).strip()


def compact(value: str) -> str:
    return re.sub(r"\s+", " ", tidy(value)).strip()


def table_text(table) -> str:
    return "\n".join(tidy(cell.text) for row in table.rows for cell in row.cells if tidy(cell.text))


def heading(table) -> str:
    return compact(table_text(table)).lower()


def heading_next(tables, starts: tuple[str, ...]) -> str:
    for index, table in enumerate(tables[:-1]):
        label = heading(table)
        if any(label.startswith(start) for start in starts) and len(label) < 80:
            return table_text(tables[index + 1])
    return ""


def field_map(table) -> dict[str, str]:
    result = {}
    for row in table.rows:
        if len(row.cells) < 2:
            continue
        label = compact(row.cells[0].text).lower().strip(": ")
        result[label] = tidy(row.cells[1].text)
    return result


def matching_field(fields: dict[str, str], *terms: str) -> str:
    for key, value in fields.items():
        if any(term in key for term in terms):
            return value
    return ""


def parse_date(value: str, filename: str) -> tuple[str, str]:
    warning = ""
    candidates = [value]
    match = re.search(r"(\d{1,2})[._/-](\d{1,2})[._/-](20\d{2}|\d{2})", filename)
    if match:
        candidates.append(match.group(0).replace("_", "/"))
    for index, candidate in enumerate(candidates):
        candidate = compact(candidate)
        if candidate.lower() in ("", "unknown", "unkown", "not known"):
            continue
        try:
            parsed = date_parser.parse(candidate, dayfirst=True, fuzzy=True).date()
        except (ValueError, OverflowError):
            continue
        if date(2000, 1, 1) <= parsed <= date(2100, 1, 1):
            if index:
                warning = "Incident date missing in document; used filename date"
            elif match:
                try:
                    file_date = date_parser.parse(match.group(0).replace("_", "/"), dayfirst=True).date()
                    if file_date != parsed:
                        warning = f"Filename date {file_date.isoformat()} differs from document date"
                except ValueError:
                    pass
            return parsed.isoformat(), warning
    return "", "Incident date not found"


def selected_cells(tables, mapping: dict[str, str]) -> list[str]:
    selected = []
    for table in tables:
        if not (4 <= len(table.columns) <= 8):
            continue
        for row in table.rows:
            for cell in row.cells:
                label = compact(cell.text).lower()
                shd = cell._tc.tcPr.find(qn("w:shd"))
                fill = (shd.get(qn("w:fill")) or "").lower() if shd is not None else ""
                if fill not in ("ff0000", "ffff00", "f00000", "ff0"):
                    continue
                for term, key in mapping.items():
                    if term in label:
                        selected.append(key)
                        break
    return list(dict.fromkeys(selected))


def parse_school_cells(tables) -> list[dict[str, str]]:
    for index, table in enumerate(tables[:-1]):
        if heading(table).startswith("school details"):
            schools = []
            for row in tables[index + 1].rows:
                for cell in row.cells:
                    text = tidy(cell.text)
                    if not text:
                        continue
                    match = re.search(r"\bSchool\s*:\s*(.*?)\bAddress\s*:\s*(.*)", text, re.I | re.S)
                    if not match:
                        continue
                    name = compact(match.group(1))
                    address = compact(match.group(2))
                    if not address and "\n" in tidy(match.group(1)):
                        lines = [compact(line) for line in tidy(match.group(1)).split("\n") if compact(line)]
                        if len(lines) >= 2:
                            name, address = lines[0], " ".join(lines[1:])
                    if name or address:
                        schools.append({"name": name[:255], "address": address[:1500]})
            return schools
    return []


def parse_location(tables) -> list[dict[str, str]]:
    for index, table in enumerate(tables[:-1]):
        if heading(table).startswith("location details"):
            parts = [compact(c.text) for row in tables[index + 1].rows for c in row.cells]
            parts = [part for part in parts if part]
            if parts:
                return [{"name": "", "address": " · ".join(parts)[:1500]}]
    return []


def parse_numbers(tables) -> dict[str, int]:
    for index, table in enumerate(tables[:-1]):
        if heading(table).startswith("casualties"):
            values = field_map(tables[index + 1])
            return {key: int(re.search(r"\d+", values.get(label, "0")).group(0))
                    if re.search(r"\d+", values.get(label, "0")) else 0
                    for key, label in (("casualties_amount", "amount"),
                                       ("casualties_injured", "injured"),
                                       ("casualties_dead", "dead"))}
    return {"casualties_amount": 0, "casualties_injured": 0, "casualties_dead": 0}


def parse_police(tables) -> tuple[str, str]:
    raw = heading_next(tables, ("police response",))
    values = dict((key.lower(), compact(value)) for key, value in
                  re.findall(r"\b(Reported|Arrived)\s*:\s*(.*?)(?=\b(?:Reported|Arrived)\s*:|$)",
                             raw.replace("\n", " "), re.I))
    return values.get("reported", "")[:120], values.get("arrived", "")[:120]


def infer_country(region: str, schools: list[dict[str, str]], filename: str) -> str:
    if region == "uk":
        return "United Kingdom"
    corpus = " ".join([filename] + [v for school in schools for v in school.values()]).lower()
    if "northern ireland" in corpus or re.search(r"\buk\b", corpus):
        return "United Kingdom"
    for token, country in COUNTRIES:
        if token in corpus:
            return country
    if re.search(r"\b(?:tx|ri|la|wa|fl|ga|al)\s*\d{5}\b", corpus) or "michigan" in corpus:
        return "United States"
    if "qld" in corpus or "nsw" in corpus or "vic" in corpus:
        return "Australia"
    return ""


def parse_report(archive: Path, entry: str, data: bytes) -> dict:
    document = Document(io.BytesIO(data))
    tables = document.tables
    if not tables:
        raise ValueError("No report tables")
    region = REGIONS[next(part for part in REGIONS if archive.name.startswith(part + "-"))]
    fields = field_map(tables[0])
    filename = Path(entry).name
    raw_date = fields.get("date", "") or matching_field(fields, "date & time of incident")
    incident_date, date_warning = parse_date(raw_date, filename)
    source = matching_field(fields, "source")
    incident = matching_field(fields, "incident")
    time = fields.get("time", "") or matching_field(fields, "local time", "time of incident")
    uk_time = ""
    if "local time / uk time" in fields and "/" in time:
        time, uk_time = [compact(part) for part in time.split("/", 1)]
    source_date_time = matching_field(fields, "date /time of source", "date / time of source", "date/time of source", "date & time of source")
    if not source_date_time:
        source_date_time = next((v for k, v in fields.items() if "source" in k and "date" in k), "")
    schools = parse_school_cells(tables) if region != "general" else parse_location(tables)
    if region == "uk" and not schools:
        location = parse_location(tables)
        if location:
            raw_location = location[0]["address"]
            school_name = {
                "04.06.2026 Willow Primary Academy fire arms_.docx": "Willow Primary Academy",
                "10.06.2026 Bedford College Precautionary Lockdown.docx": "Bedford College",
                "19.06.2026 Salford school lockdown.docx": "St Marks R C Primary School",
            }.get(filename, "")
            schools = [{"name": school_name, "address": raw_location}]
    if filename == "27.05.2026 Multiple School Ireland Email Threat_.docx" and schools:
        schools[0]["name"] = "Multiple schools in Carlow"
    place = schools[0]["name"] or schools[0]["address"].split(" · ")[0] if schools else ""
    title = f"{place} — {incident}" if place and incident else (place or incident or Path(filename).stem)
    title = compact(title)[:255]
    if filename == "07.05.2026 Ceder Mount Academy Malicious Communications_.docx":
        title = "Cedar Mount Academy — Malicious communications"
    narrative = heading_next(tables, ("incident report",))[:30000]
    updates_text = heading_next(tables, ("incident updates",))[:5000]
    updates = [{"when": "", "body": updates_text}] if updates_text else []
    lockdowns = selected_cells(tables, LOCKDOWN_LABELS)
    incident_types = selected_cells(tables, INCIDENT_LABELS)
    reported, arrived = parse_police(tables)
    warnings = []
    if date_warning:
        warnings.append(date_warning)
    if not source or source.lower() == "unknown":
        warnings.append("Source not identified")
    if not schools:
        warnings.append("No school/location parsed")
    if region != "general" and not lockdowns:
        warnings.append("No lockdown classification selected")
    if len(lockdowns) > 1:
        warnings.append("Multiple lockdown classifications selected: " + ", ".join(lockdowns))
    if not narrative:
        warnings.append("Incident narrative empty")
    country = infer_country(region, schools, filename)
    if filename == "15.04.2026 Ayser Calik Secondary School - Shooting_.docx":
        country = "Turkey"
    elif filename == "30.04.2026 Foss High School - stabbing_.docx":
        country = "United States"
    if region == "non_uk" and not country:
        warnings.append("Country not inferred")
    if not incident_date:
        warnings.append("Cannot import without a date")
    digest = hashlib.sha256((archive.name + "\n" + entry).encode()).hexdigest()
    content_digest = hashlib.sha256("\n".join(table_text(table) for table in tables).encode()).hexdigest()
    source_links = []
    for hyperlink in tables[0].cell(0, 1)._tc.findall(".//" + qn("w:hyperlink")):
        rel_id = hyperlink.get(qn("r:id"))
        if rel_id in document.part.rels:
            url = document.part.rels[rel_id].target_ref
            if url.startswith(("https://", "http://")) and "." in url.split("/")[2] \
                    and url.split("/")[2] != "com.au":
                source_links.append(url)
    values = {
        "legacy_source_key": digest,
        "legacy_source_path": archive.name + "/" + entry,
        "content_hash": content_digest,
        "category_code": region,
        "region": region,
        "country": country,
        "incident_date": incident_date,
        "source_name": source[:255],
        "source_url": (source_links[0] if source_links else "")[:1000],
        "incident_title": title,
        "local_time": time[:80],
        "uk_time": uk_time[:80],
        "source_date_time": source_date_time[:120],
        "lockdown_type": lockdowns[0] if len(lockdowns) == 1 else "",
        "primary_incident_type": incident_types[0] if len(incident_types) == 1 else "",
        "school_phase": "",
        "incident_types": incident_types,
        "schools": schools,
        **parse_numbers(tables),
        "police_reported": reported,
        "police_arrived": arrived,
        "incident_report": narrative,
        "updates": updates,
        "status": "published",
    }
    return {"values": values, "warnings": warnings}


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("archive_dir", type=Path)
    parser.add_argument("output", type=Path)
    args = parser.parse_args()
    reports = []
    all_warnings = []
    seen_content = {}
    for archive in sorted(args.archive_dir.glob("*.zip")):
        if not any(archive.name.startswith(part + "-") for part in REGIONS):
            continue
        with zipfile.ZipFile(archive) as package:
            for entry in sorted(package.namelist()):
                if not entry.lower().endswith(".docx") or Path(entry).name.startswith("~$"):
                    continue
                if Path(entry).name in (
                    "incident template.docx",
                    "Copy of 20.05.2026 Walsall Studio School.docx",
                    "07.05.2026 Gorton Greater Threat made to school.docx",
                ):
                    all_warnings.append({"path": archive.name + "/" + entry,
                                         "warning": "Skipped duplicate/template copy"})
                    continue
                parsed = parse_report(archive, entry, package.read(entry))
                values = parsed["values"]
                if values["content_hash"] in seen_content:
                    all_warnings.append({"path": values["legacy_source_path"],
                                         "warning": "Duplicate of " + seen_content[values["content_hash"]]})
                    continue
                seen_content[values["content_hash"]] = values["legacy_source_path"]
                for warning in parsed["warnings"]:
                    all_warnings.append({"path": values["legacy_source_path"], "warning": warning})
                reports.append(values)
    if not reports:
        raise ValueError("No reports found")
    missing_dates = [r["legacy_source_path"] for r in reports if not r["incident_date"]]
    if missing_dates:
        print("Cannot build import: reports without dates", *missing_dates, sep="\n", file=sys.stderr)
        return 2
    result = {"format": "erc-hub-reports-archive-v1", "reports": reports}
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_text(json.dumps(result, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    print(f"Parsed {len(reports)} unique reports: {dict(Counter(r['region'] for r in reports))}")
    print(f"Audit warnings: {len(all_warnings)}")
    for item in all_warnings:
        print(f"  {Path(item['path']).name}: {item['warning']}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
