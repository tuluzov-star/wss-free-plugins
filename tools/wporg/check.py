#!/usr/bin/env python3
"""Read Plugin Check strict-json. Never treat a preview as a submission."""
from __future__ import annotations

import argparse
import json
from pathlib import Path
import zipfile

from build import MAIN, SLUG


def parse(text: str) -> list[dict]:
    # PCP 2.2.0 prints this WP-CLI success line even with --format=strict-json.
    if text.strip() == "Success: Checks complete. No errors found.":
        return []
    rows = json.loads(text)
    if not isinstance(rows, list) or not all(
        isinstance(row, dict) and row.get("type") in ("ERROR", "WARNING")
        and row.get("code") and row.get("message") for row in rows
    ):
        raise ValueError("Malformed Plugin Check output")
    return rows


def review(rows: list[dict], preview: bool) -> int:
    unexpected = 0
    for row in rows:
        print(f"{row['type']} {row['code']} {row.get('file', '')}:{row.get('line', '')} {row['message']}")
        if row["type"] == "ERROR":
            if preview and row["code"] == "missing_readme_header_contributors":
                print("BLOCKED: preview is missing the confirmed WordPress.org contributor.")
            else:
                unexpected += 1
    print(f"Plugin Check findings: {len(rows)}. Unexpected errors: {unexpected}.")
    if preview:
        print("PREVIEW ONLY. Review warnings, confirm the username and rebuild before submission.")
    return int(bool(unexpected))


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("archive", type=Path)
    parser.add_argument("report", type=Path)
    args = parser.parse_args()
    with zipfile.ZipFile(args.archive) as z:
        z.getinfo(f"{SLUG}/{MAIN}")
        header = z.read(f"{SLUG}/readme.txt").decode("utf-8").split("\n\n", 1)[0]
    preview = "-wporg-preview-" in args.archive.name
    if preview == ("\nContributors: " in header):
        raise ValueError("Archive name and contributor status do not match")
    return review(parse(args.report.read_text(encoding="utf-8")), preview)


if __name__ == "__main__":
    raise SystemExit(main())
