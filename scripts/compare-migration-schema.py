#!/usr/bin/env python3
"""Compare read-only MariaDB schema audit exports; never connect or generate SQL.

Accept CI JSONL or phpMyAdmin one-column CSV exported from migration-schema-audit.sql.
An exact comparison is deliberately conservative. Differences require human review.
"""
import argparse
import csv
import json
from pathlib import Path
import re
import sys

IDENTITY = {
    "table": ("table",),
    "column": ("table", "column"),
    "index": ("table", "index", "position"),
    "foreign_key": ("table", "constraint", "position"),
    "check": ("table", "constraint"),
    "view": ("table",),
    "trigger": ("table", "name"),
    "routine": ("name", "type"),
    "event": ("name",),
}
REQUIRED = {
    "table": {"type", "engine", "collation"},
    "column": {"position", "type", "nullable", "default", "extra", "charset", "collation", "comment", "generation"},
    "index": {"column", "unique", "prefix", "order", "type"},
    "foreign_key": {"column", "referenced_schema", "referenced_table", "referenced_column", "update", "delete"},
    "check": {"clause"},
    "view": {"definition", "check_option", "updatable", "security"},
    "trigger": set(), "routine": set(), "event": set(),
}
MINIMUM_TABLES = {"migrations", "users", "clients", "avaliations"}


def load_json(text):
    def pairs(items):
        result = {}
        for key, value in items:
            if key in result:
                raise ValueError("duplicate JSON field")
            result[key] = value
        return result
    return json.loads(text, object_pairs_hook=pairs)


def load_rows(path):
    # Explicit size bound prevents huge/damaged exports from being misinterpreted.
    if path.stat().st_size > 16 * 1024 * 1024:
        raise ValueError("schema export exceeds 16 MiB")
    with path.open(encoding="utf-8-sig", newline="") as handle:
        sample = handle.read(4096)
        handle.seek(0)
        if sample.lstrip().startswith("{"):
            for line in handle:
                if line.strip():
                    yield load_json(line)
        else:
            # One column: the delimiter is immaterial if JSON fields are correctly quoted.
            for row in csv.reader(handle, strict=True):
                if not row or row == ["schema_record"]:
                    continue
                if len(row) != 1:
                    raise ValueError("expected exactly one schema_record column")
                yield load_json(row[0])


def inventory(path):
    version = None
    result = {}
    for row in load_rows(path):
        if not isinstance(row, dict):
            raise ValueError("schema record is not an object")
        kind = row.get("kind")
        if kind == "server":
            if version is not None or set(row) != {"kind", "version"} or not isinstance(row["version"], str):
                raise ValueError("invalid/duplicate server record")
            version = row["version"]
            continue
        if kind not in IDENTITY:
            raise ValueError("unknown schema record kind")
        fields = {"kind"} | set(IDENTITY[kind]) | REQUIRED[kind]
        if set(row) != fields:
            raise ValueError(f"missing or unexpected fields for {kind}")
        key_parts = []
        for field in IDENTITY[kind]:
            value = row[field]
            if field == "position":
                if not isinstance(value, int) or isinstance(value, bool) or value <= 0:
                    raise ValueError("invalid index/foreign-key position")
            elif not isinstance(value, str) or not value:
                raise ValueError("invalid object identifier")
            key_parts.append(str(value))
        key = (kind, *key_parts)
        if key in result:
            raise ValueError("duplicate schema object key")
        result[key] = row
    if not version or not re.match(r"^10\.6\.[0-9]+.*MariaDB", version, re.IGNORECASE):
        raise ValueError("expected MariaDB 10.6 schema export")
    if not MINIMUM_TABLES <= {key[1] for key in result if key[0] == "table"}:
        raise ValueError("wrong database or incomplete schema export")
    for table in (key[1] for key in result if key[0] == "table"):
        if not any(key[:2] == ("column", table) for key in result):
            raise ValueError("incomplete columns inventory")
    return version, result


def compare(reference, observed):
    reference_version, expected = reference
    observed_version, actual = observed
    missing = sorted(expected.keys() - actual.keys())
    extra = sorted(actual.keys() - expected.keys())
    changed = []
    for key in sorted(expected.keys() & actual.keys()):
        if expected[key] != actual[key]:
            changed.append({
                "object": list(key),
                "fields": sorted(k for k in expected[key] if expected[key][k] != actual[key][k]),
            })
    # Names/field names only; definitions, defaults and other metadata remain local.
    return {
        "reference_version": reference_version,
        "observed_version": observed_version,
        "missing": [list(key) for key in missing],
        "extra": [list(key) for key in extra],
        "changed": changed,
        "schema_metadata_equal": not (missing or extra or changed),
        "migration_registration_authorized": False,
    }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("reference", type=Path, help="clean MariaDB CI schema JSONL")
    parser.add_argument("observed", type=Path, help="private production schema CSV or JSONL")
    args = parser.parse_args()
    try:
        result = compare(inventory(args.reference), inventory(args.observed))
    except (OSError, ValueError, csv.Error) as error:
        # Do not print paths/row contents (possibly sensitive).
        print(f"Invalid/incomplete schema export ({type(error).__name__}).", file=sys.stderr)
        return 64
    print(json.dumps(result, indent=2, ensure_ascii=False))
    return 0 if result["schema_metadata_equal"] else 1


if __name__ == "__main__":
    sys.exit(main())
