#!/usr/bin/env python3
"""Render the reviewed HR baseline + synthetic fixtures. Never connects to a DB.

Schema digest deliberately fails closed on ANY source change, even a comment.
Do not update digest without reviewing the complete SQL and dependencies.
This is ONLY for an empty tphrstaging DB; migrations / full CRM are not included.
"""
import hashlib
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = HERE.parents[1]
SOURCE = ROOT / "database" / "schema.sql"
REVIEWED_SHA256 = "b82ba214e6e09e53c42ff2a46a59a7793af62f5a1a0c304b10e6b154e59023df"
EXPECTED_TABLES = 21
EXPECTED_VIEWS = 2


def render(source: bytes) -> str:
    if hashlib.sha256(source).hexdigest() != REVIEWED_SHA256:
        raise ValueError("HR schema differs from reviewed version; stop and review")
    text = source.decode("utf-8")
    if text.count("USE tp_crm;") != 1:
        raise ValueError("Unexpected original schema selector")
    text = text.replace("USE tp_crm;", "-- Production DB selector removed.", 1)
    if re.search(r"\btp_crm\b", text, re.IGNORECASE):
        raise ValueError("Unexpected production schema reference")
    if len(re.findall(r"^CREATE TABLE IF NOT EXISTS hr_\w+\s*\(", text, re.M)) != EXPECTED_TABLES:
        raise ValueError("Unexpected HR table list")
    if len(re.findall(r"^CREATE OR REPLACE VIEW v_\w+ AS", text, re.M)) != EXPECTED_VIEWS:
        raise ValueError("Unexpected HR view list")
    return (
        "-- CI/SYNTHETIC ONLY: empty dedicated database; do not import into production.\n"
        "USE tphrstaging;\n"
        + (HERE / "crm-fixture.sql").read_text(encoding="utf-8")
        + "\n" + text + "\n"
        + (HERE / "hr-fixture.sql").read_text(encoding="utf-8")
    )


def main() -> int:
    if len(sys.argv) != 1:
        print("No arguments supported; stage DB name is fixed.", file=sys.stderr)
        return 2
    try:
        sys.stdout.write(render(SOURCE.read_bytes()))
    except (OSError, UnicodeError, ValueError) as exc:
        print(f"Schema rendering refused: {exc}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
