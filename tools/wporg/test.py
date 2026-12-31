#!/usr/bin/env python3
"""Offline build tests. Pass --root to use another wss-free-plugins checkout."""
import argparse
from contextlib import redirect_stdout
import io
from pathlib import Path
import struct
import unittest
import zipfile

import build
import check


class BuildTests(unittest.TestCase):
    def test_published_source_unchanged(self):
        before = build.sources(ROOT)
        archive = build.pack(build.candidate(ROOT, []))
        directory = build.directory_php(before)
        self.assertEqual(set(directory), {"includes/" + name + ".php" for name in ("Cart", "ProductEditor", "Plugin", "Labels")})
        self.assertEqual(archive, build.pack(build.candidate(ROOT, [])))
        self.assertEqual(before, build.sources(ROOT))
        with zipfile.ZipFile(io.BytesIO(archive)) as z:
            self.assertIsNone(z.testzip())
            self.assertEqual(z.namelist(), sorted(build.SLUG + "/" + f for f in build.FILES))
            for path in build.FILES:
                actual = z.read(build.SLUG + "/" + path)
                if path == build.MAIN:
                    expected = before[path]
                    for needle in build.REMOVE:
                        expected = expected.replace(needle.encode(), b"")
                    self.assertEqual(expected, actual)
                    for word in (b"Update URI", b"Updater", b"Update_State", b"githubusercontent"):
                        self.assertNotIn(word, actual)
                elif path in directory:
                    self.assertEqual(directory[path], actual)
                    self.assertEqual(actual.count(b"phpcs:ignore"), before[path].count(b"phpcs:ignore"))
                    self.assertNotIn(b"load_plugin_textdomain(", actual)
                    self.assertNotIn(b"return translate( $message", actual)
                    if path == "includes/Labels.php":
                        self.assertIn(b"__( 'Enter weight', 'wss-weight-products' )", actual)
                        self.assertIn(b"$ru->translate( $message )", actual)
                    if path in ("includes/Cart.php", "includes/ProductEditor.php"):
                        self.assertIn(b"trim( $raw ) === $value", actual)
                elif path == "readme.txt":
                    self.assertNotIn(b"Contributors:", actual)
                    self.assertNotIn(b"GitHub", actual)
                else:
                    self.assertEqual(before[path], actual, path)
                if path.endswith(".mo"):
                    _, _, n, start, translations, _, end = struct.unpack("<7I", actual[:28])
                    self.assertEqual((translations - start, end - translations), (8 * n, 8 * n))

    def test_literal_contributor_roundtrip_in_memory(self):
        original = build.candidate(ROOT, [])
        # Synthetic in-memory string only. No account is attributed or packaged.
        verified = build.candidate(ROOT, ["TestFixture_123"])
        self.assertEqual([k for k in verified if original[k] != verified[k]], ["readme.txt"])
        self.assertIn(b"\nContributors: TestFixture_123\n", verified["readme.txt"])
        for bad in ([""], ["a\nTags: test"], ["a, b"], ["a", "a"], ["fixture@example.invalid"]):
            with self.assertRaises(ValueError):
                build.readme(bad)

    def test_plugin_check_gate(self):
        missing = {"code": "missing_readme_header_contributors", "type": "ERROR", "message": "fixture"}
        other = dict(missing, code="unexpected_error")
        with redirect_stdout(io.StringIO()):
            self.assertEqual(check.review([missing], True), 1)
            self.assertEqual(check.review([missing], False), 1)
            self.assertEqual(check.review([missing, other], True), 1)
            self.assertEqual(check.review([other], False), 1)
            self.assertEqual(check.review([dict(other, type="WARNING")], False), 0)
        self.assertEqual(check.parse("Success: Checks complete. No errors found."), [])
        for bad in ("{}", "null", "", "[{}]", "Success: test"):
            with self.assertRaises(ValueError):
                check.parse(bad)


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--root", type=Path, default=Path.cwd())
    ROOT = parser.parse_args().root.resolve()
    unittest.main(argv=["test.py"], verbosity=2)
