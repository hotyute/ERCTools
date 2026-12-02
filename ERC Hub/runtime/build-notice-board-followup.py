from __future__ import annotations

import argparse
import hashlib
import json
import re
import runpy
from collections import Counter
from datetime import datetime, timedelta
from pathlib import Path


FOLLOWUP_KEY = "notice_board_2026_followup_20260927_v1"
FOLLOWUP_PREFIX = "notice-board-2026:followup:20260927"
BASELINE_PREFIX = "notice-board-2026:"

# These cells contain examples, bare initials or an unrelated fragment rather
# than a reliably attributable reply. Keep their original text intact.
UNSPLIT_SOURCE_KEYS = {
    "notice-board-2026:feb:370",
    "notice-board-2026:april:205",
    "notice-board-2026:march:247",
}
TAIL_TO_PARENT = {
    "notice-board-2026:feb:196",
    "notice-board-2026:feb:226",
    "notice-board-2026:feb:467",
    "notice-board-2026:feb:625",
    "notice-board-2026:feb:703",
    "notice-board-2026:july-26:76",
}
TAIL_TO_LAST_REPLY = {
    "notice-board-2026:july-26:7",
    "notice-board-2026:sep2026:100",
    f"{FOLLOWUP_PREFIX}:sep2026:287",
}
AUTHOR_CORRECTIONS = {
    # The initial "(Leroy)" addresses Leroy; Nick signed the post as (NB).
    "notice-board-2026:feb:703": "notice-board-2026:author:nb",
    "notice-board-2026:april:137": "notice-board-2026:author:nb",
    "notice-board-2026:july-26:42": "notice-board-2026:author:nb",
    "notice-board-2026:july-26:175": "notice-board-2026:author:sm",
    "notice-board-2026:sep2026:39": "notice-board-2026:author:nb",
    "notice-board-2026:sep2026:95": "notice-board-2026:author:nb",
    f"{FOLLOWUP_PREFIX}:sep2026:304": "notice-board-2026:author:nb",
}

MANUAL_SPLITS = {
    "notice-board-2026:april:137": (
        r"(?P<parent>.*?)\s*-\s*NB\s+(?P<reply>.*?)\s*\(LT\)",
        [("LT", "reply")],
    ),
    "notice-board-2026:july-26:42": (
        r"(?P<parent>.*?)\s*-\s*NB\s+(?P<reply>.*?)\s*\(LT\)",
        [("LT", "reply")],
    ),
    "notice-board-2026:july-26:158": (
        r"(?P<parent>.*?)\s*\(LT\)\s*-\s*(?P<reply>.*?)\s*-\s*NB",
        [("NB", "reply")],
    ),
    "notice-board-2026:july-26:175": (
        r"(?P<parent>.*?)\s*-\s*SM\s*-\s*(?P<reply>.*?)\s*\(LT\)",
        [("LT", "reply")],
    ),
    "notice-board-2026:sep2026:39": (
        r"(?P<parent>.*?)\s*-\s*NB\s+(?P<reply>.*?)\s*\(LT\)",
        [("LT", "reply")],
    ),
    "notice-board-2026:sep2026:95": (
        r"(?P<parent>.*?)\s*-\s*Nick\s*\n(?P<reply1>.*?)\s*\(LT\)\s*-\s*(?P<reply2>.*?)\s*-\s*NB",
        [("LT", "reply1"), ("NB", "reply2")],
    ),
    f"{FOLLOWUP_PREFIX}:sep2026:304": (
        r"(?P<parent>.*?)\s*-\s*NB\s+(?P<reply>.*?)\s*\(LT\)",
        [("LT", "reply")],
    ),
    "notice-board-2026:aug-2026:246": (
        r"(?P<parent>.*?)\s*\(LT\)\s*\(JH\)",
        [("JH", "initials")],
    ),
}


def clean_reply(text: str) -> str:
    return re.sub(r"^[\s\-/|–—:;,.]+", "", text).strip()


def split_signed_replies(notice: dict, signer_pattern: re.Pattern) -> tuple[str, list[tuple[str, str]], str]:
    source_key = notice["legacy_source_key"]
    body = notice["body"]
    if source_key in UNSPLIT_SOURCE_KEYS:
        return body, [], "ambiguous cell"

    if source_key in MANUAL_SPLITS:
        pattern, reply_groups = MANUAL_SPLITS[source_key]
        match = re.fullmatch(pattern, body, flags=re.S | re.I)
        if not match:
            raise ValueError(f"Manually reviewed reply boundaries changed in {source_key}.")
        parent = match.group("parent").strip()
        replies = [(code, code if group == "initials" else match.group(group).strip())
                   for code, group in reply_groups]
        if not parent or any(not text for _, text in replies):
            raise ValueError(f"A manually reviewed reply is empty in {source_key}.")
        return parent, replies, "split"

    signatures = list(signer_pattern.finditer(body))
    if len(signatures) < 2:
        return body, [], "fewer than two sign-offs"
    if len(body[:signatures[0].start()].strip()) < (8 if source_key == "notice-board-2026:april:210" else 12):
        return body, [], "leading sign-off is not the post author"

    first_signer = signatures[0].group(1).upper()
    author_key = AUTHOR_CORRECTIONS.get(source_key, notice["author_source_key"])
    if not author_key.endswith(":" + first_signer.lower()):
        return body, [], "first sign-off does not match the post author"

    parent = body[:signatures[0].start()].strip()
    replies = []
    for previous, current in zip(signatures, signatures[1:]):
        content = clean_reply(body[previous.end():current.start()])
        if not content:
            return body, [], "empty reply between sign-offs"
        replies.append((current.group(1).upper(), content))

    tail = body[signatures[-1].end():].strip()
    if tail and not re.fullmatch(r"[\s.,;:!?-]+", tail):
        if source_key in TAIL_TO_PARENT:
            parent += "\n" + tail
        elif source_key in TAIL_TO_LAST_REPLY:
            signer, content = replies[-1]
            replies[-1] = (signer, content + " " + tail)
        elif source_key == "notice-board-2026:july-26:74" and tail == "Yes JM":
            replies.append(("JM", "Yes"))
        else:
            return body, [], "unattributed trailing text"

    return parent, replies, "split"


def build_followup(workbook_path: Path, baseline_path: Path) -> dict:
    original_builder = runpy.run_path(str(Path(__file__).with_name("build-notice-board-import.py")))
    parse_workbook = original_builder["parse_workbook"]
    make_title = original_builder["make_title"]
    old = json.loads(baseline_path.read_text(encoding="utf-8"))
    current = parse_workbook(workbook_path)
    old_notices = old["notices"]
    current_notices = current["notices"]
    original_by_key = {notice["legacy_source_key"]: notice for notice in old_notices}

    if old.get("import_key") != "notice_board_2026_import_v1" or len(old_notices) != 1356:
        raise ValueError("The expected original Notice Board import is not available.")

    original_other_sheets = {
        notice["legacy_source_key"]: notice["body"]
        for notice in old_notices if notice["source_sheet"] != "Sep2026"
    }
    current_other_sheets = {
        notice["legacy_source_key"]: notice["body"]
        for notice in current_notices if notice["source_sheet"] != "Sep2026"
    }
    if original_other_sheets != current_other_sheets:
        raise ValueError("Older workbook sheets changed; review them before building this follow-up.")

    september = {
        notice["source_row"]: notice
        for notice in current_notices
        if notice["source_sheet"] == "Sep2026"
        and notice["legacy_source_key"].startswith("notice-board-2026:sep2026:")
    }
    original_sep = {
        notice["source_row"]: notice
        for notice in old_notices
        if notice["source_sheet"] == "Sep2026"
        and notice["legacy_source_key"].startswith("notice-board-2026:sep2026:")
    }
    if len(original_sep) != 79 or len(september) != 157:
        raise ValueError("The September workbook layout changed; review the row alignment.")

    # The workbook lost the date marker at old row 126, merging part of that
    # notice into row 124. Preserve both previously imported posts. Rows 172,
    # 174 and 176 then shifted upward; 170/172 acquired genuine new replies.
    if not september[124]["body"].startswith(original_sep[124]["body"]):
        raise ValueError("September row 124 no longer matches the original notice.")
    for old_row, current_row in [(172, 170), (174, 172), (176, 174)]:
        if not september[current_row]["body"].startswith(original_sep[old_row]["body"]):
            raise ValueError(f"September row {old_row} did not align with its original post.")

    new_rows = [september[row].copy() for row in sorted(september) if row >= 176]
    if len(new_rows) != 79:
        raise ValueError("Expected 79 new September notices.")
    for notice in new_rows:
        notice["legacy_source_key"] = f"{FOLLOWUP_PREFIX}:sep2026:{notice['source_row']}"

    notice_sources = [(notice.copy(), False) for notice in old_notices]
    notice_sources += [(notice, True) for notice in new_rows]
    updated_cells = {
        original_sep[172]["legacy_source_key"]: september[170]["body"],
        original_sep[174]["legacy_source_key"]: september[172]["body"],
    }

    author_records = {author["source_key"]: author for author in current["authors"]}
    author_records.update({author["source_key"]: author for author in old["authors"]})
    signer_codes = sorted({person["initials"] for person in current["people"]} | {"SA", "TF"}, key=len, reverse=True)
    signer_pattern = re.compile(r"\((" + "|".join(re.escape(code) for code in signer_codes) + r")\)", re.I)

    new_notices = []
    corrections = []
    replies = []
    skipped = Counter()
    split_count = 0

    for notice, is_new in notice_sources:
        source_key = notice["legacy_source_key"]
        original_body = notice["body"]
        source_body = updated_cells.get(source_key, original_body)
        notice["body"] = source_body
        corrected_author = AUTHOR_CORRECTIONS.get(source_key, notice["author_source_key"])
        notice["author_source_key"] = corrected_author

        if source_key in updated_cells:
            appended = source_body[len(original_body):].strip()
            reply_match = re.fullmatch(r"[\s\-/|–—:;,.]*(.*?)\s*\((LT)\)", appended, re.S)
            if not reply_match or not reply_match.group(1).strip():
                raise ValueError(f"Could not identify the added reply in {source_key}.")
            parent_body = original_body
            extracted = [("LT", reply_match.group(1).strip())]
            reason = "split"
        else:
            parent_body, extracted, reason = split_signed_replies(notice, signer_pattern)

        if reason == "split":
            split_count += 1
        elif len(list(signer_pattern.finditer(source_body))) >= 2:
            skipped[reason] += 1

        if is_new:
            notice["body"] = parent_body
            notice["title"] = make_title(parent_body)
            new_notices.append(notice)
        elif parent_body != original_body or corrected_author != original_by_key[source_key]["author_source_key"]:
            corrections.append({
                "legacy_source_key": source_key,
                "original_body": original_body,
                "original_title": notice["title"],
                "body": parent_body,
                "title": make_title(parent_body),
                "author_source_key": corrected_author,
            })

        for ordinal, (code, content) in enumerate(extracted, start=1):
            author_source_key = f"{BASELINE_PREFIX}author:{code.lower()}"
            if author_source_key not in author_records:
                raise ValueError(f"Missing imported author for reply {code}.")
            created_at = (datetime.strptime(notice["created_at"], "%Y-%m-%d %H:%M:%S")
                          + timedelta(seconds=ordinal)).strftime("%Y-%m-%d %H:%M:%S")
            replies.append({
                "legacy_source_key": f"{FOLLOWUP_PREFIX}:reply:{source_key.removeprefix(BASELINE_PREFIX)}:{ordinal}",
                "notice_legacy_source_key": source_key,
                "author_source_key": author_source_key,
                "body": content,
                "created_at": created_at,
            })

    if len({reply["legacy_source_key"] for reply in replies}) != len(replies):
        raise ValueError("Duplicate reply source keys were generated.")

    result = {
        "import_key": FOLLOWUP_KEY,
        "source_name": workbook_path.name,
        "source_sha256": hashlib.sha256(workbook_path.read_bytes()).hexdigest(),
        "source_import_key": old["import_key"],
        "expected_new_notices": len(new_notices),
        "expected_corrections": len(corrections),
        "expected_replies": len(replies),
        "new_notices": new_notices,
        "corrections": corrections,
        "replies": replies,
        "authors": [author_records[key] for key in sorted(author_records)],
        "people": current["people"],
        "analysis": {
            "new_notices": len(new_notices),
            "corrected_existing_posts": len(corrections),
            "reply_count": len(replies),
            "split_posts": split_count,
            "ambiguous_posts_kept_intact": sum(skipped.values()),
            "ambiguous_reasons": dict(skipped),
        },
    }
    return result


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("workbook", type=Path)
    parser.add_argument("--baseline", type=Path, default=Path("database/imports/notice-board-2026.json"))
    parser.add_argument("--output", type=Path)
    parser.add_argument("--analysis", action="store_true")
    args = parser.parse_args()

    followup = build_followup(args.workbook, args.baseline)
    analysis = followup.pop("analysis")
    if args.output:
        args.output.parent.mkdir(parents=True, exist_ok=True)
        args.output.write_text(json.dumps(followup, ensure_ascii=False, separators=(",", ":")), encoding="utf-8")
    if args.analysis or not args.output:
        print(json.dumps(analysis, indent=2))


if __name__ == "__main__":
    main()
