"""Mirror propagation and exact-byte checks. No external requests or real sleeps."""
from contextlib import redirect_stdout
from io import StringIO
import json
from pathlib import Path
import runpy
import tempfile
import unittest
from unittest.mock import patch

CHECKER = Path(__file__).resolve().parents[1] / 'tools/free-downloads.py'


class DownloadTest(unittest.TestCase):
    def setUp(self):
        self.api = runpy.run_path(str(CHECKER))['check'].__globals__
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.api['ROOT'] = root = Path(tmp.name)
        self.now = 0
        self.calls = []
        self.items = {}
        for key in ('one_free', 'two_free'):
            path = 'releases/' + key.split('_')[0] + '/free/tool-1.1.10.zip'
            (root / path).parent.mkdir(parents=True)
            (root / path).write_bytes(key.encode())
            self.items[key] = dict(zip_path=path, version='1.1.10', type='free')
        self.api['read'] = self.read
        self.api['PAIRED'] = set()
        self.version = lambda: '1.1.9' if self.now < 600 else '1.1.10'
        self.bad_zip = False

    def read(self, url, target=None):
        key = 'one_free' if 'one_free' in url or '/one/' in url else 'two_free'
        self.calls.append((key, self.now))
        version = self.version() if key == 'one_free' else '1.1.10'
        address = self.api['RAW'] + self.items[key]['zip_path']
        if 'check?product=' in url:
            return json.dumps(dict(product=key, new_version=version, success=True,
                                   package=address if url.endswith('0.0.0') else '')).encode()
        if 'debug=1' in url:
            return json.dumps(dict(version=version, download_url=address)).encode()
        return b'wrong' if self.bad_zip else key.encode()

    def advance(self, seconds):
        self.now += seconds

    def verify(self):
        with patch.object(self.api['time'], 'sleep', self.advance), redirect_stdout(StringIO()):
            self.api['verify'](self.items)

    def test_expired_cache_with_numeric_versions(self):
        self.verify()
        self.assertTrue(600 <= self.now <= 700)
        self.assertEqual([t for key, t in self.calls if key == 'two_free'], [0, 0])

    def test_paired_updater_can_lag(self):
        self.api['PAIRED'] = {'one_free'}
        self.verify()
        self.assertGreaterEqual(self.now, 600)

    def test_old_version_never_becomes_a_pass(self):
        self.version = lambda: '1.0.9'
        with self.assertRaisesRegex(SystemExit, 'one_free'):
            self.verify()
        self.assertTrue(600 <= self.now <= 700)

    def test_future_or_invalid_version_does_not_get_long_retries(self):
        for version in ('1.2.0', 'invalid', None):
            self.now = 0
            self.version = lambda: version
            with self.assertRaisesRegex(SystemExit, 'one_free'):
                self.verify()
            self.assertLess(self.now, 120)

    def test_bad_bytes_remain_a_failure(self):
        self.version = lambda: '1.1.10'
        self.bad_zip = True
        with self.assertRaises(SystemExit):
            self.verify()
        self.assertLess(self.now, 120)

    def test_current_releases_pass_immediately(self):
        self.version = lambda: '1.1.10'
        self.verify()
        self.assertEqual(0, self.now)


if __name__ == '__main__':
    unittest.main()
