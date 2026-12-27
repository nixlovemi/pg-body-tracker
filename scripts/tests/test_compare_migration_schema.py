"""Unit tests using synthetic metadata only; no database or production data."""
import csv
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest

SCRIPT = Path(__file__).resolve().parents[1] / "compare-migration-schema.py"
spec = importlib.util.spec_from_file_location("schema_compare", SCRIPT)
mod = importlib.util.module_from_spec(spec)
spec.loader.exec_module(mod)


def records():
    result = [{"kind": "server", "version": "10.6.28-MariaDB"}]
    for table in ("migrations", "users", "clients", "avaliations"):
        result += [{"kind": "table", "table": table, "type": "BASE TABLE", "engine": "InnoDB", "collation": "utf8mb4_unicode_ci"},
                   {"kind": "column", "table": table, "column": "id", "position": 1,
                    "type": "bigint(20) unsigned", "nullable": "NO", "default": None,
                    "extra": "auto_increment", "charset": None, "collation": None,
                    "comment": "", "generation": None}]
    return result


class TestSchemaCompare(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)

    def write(self, name, rows, csv_format=False):
        path = self.root / name
        with path.open("w", encoding="utf-8", newline="") as f:
            if csv_format:
                writer = csv.writer(f)
                writer.writerow(["schema_record"])
                writer.writerows([[json.dumps(row)] for row in rows])
            else:
                for row in rows:
                    f.write(json.dumps(row) + "\n")
        return path

    def test_equal_jsonl_and_csv(self):
        result = mod.compare(mod.inventory(self.write("a.jsonl", records())),
                             mod.inventory(self.write("b.csv", reversed(records()), csv_format=True)))
        self.assertTrue(result["schema_metadata_equal"])
        self.assertFalse(result["migration_registration_authorized"])

    def test_diff_reports_fields_without_values(self):
        before = records()
        after = records()
        after[-1]["default"] = "SENSITIVE-EXAMPLE"
        result = mod.compare(mod.inventory(self.write("a.jsonl", before)),
                             mod.inventory(self.write("b.jsonl", after)))
        self.assertFalse(result["schema_metadata_equal"])
        self.assertEqual(result["changed"], [{"object": ["column", "avaliations", "id"], "fields": ["default"]}])
        self.assertNotIn("SENSITIVE-EXAMPLE", json.dumps(result))

    def test_missing_and_extra_object(self):
        m = records()
        m.append({"kind": "event", "name": "legacy"})
        n = records()
        n.append({"kind": "trigger", "table": "users", "name": "review"})
        result = mod.compare(mod.inventory(self.write("a", m)), mod.inventory(self.write("b", n)))
        self.assertEqual(result["missing"], [["event", "legacy"]])
        self.assertEqual(result["extra"], [["trigger", "users", "review"]])

    def test_duplicate_object_is_rejected(self):
        rows = records()
        rows.append(rows[-1])
        with self.assertRaises(ValueError):
            mod.inventory(self.write("duplicate", rows))

    def test_wrong_database_is_rejected(self):
        with self.assertRaises(ValueError):
            mod.inventory(self.write("wrong", records()[:3]))

    def test_missing_fields_is_rejected(self):
        rows = records()
        del rows[-1]["default"]
        with self.assertRaises(ValueError):
            mod.inventory(self.write("bad", rows))

    def test_wrong_database_version_is_rejected(self):
        rows = records()
        rows[0]["version"] = "8.0.42"
        with self.assertRaises(ValueError):
            mod.inventory(self.write("wrong-version", rows))

    def test_no_schema_registration_even_if_equal(self):
        snapshot = mod.inventory(self.write("same", records()))
        self.assertFalse(mod.compare(snapshot, snapshot)["migration_registration_authorized"])

    def test_missing_export_field_rejects(self):
        rows = records()
        rows[0] = {"kind": "server", "version": "10.6.28-MariaDB", "private": "x"}
        with self.assertRaises(ValueError):
            mod.inventory(self.write("bad-server", rows))


if __name__ == "__main__":
    unittest.main()
