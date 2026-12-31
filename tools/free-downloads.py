"""Public release smoke test. Only follow the exact raw GitHub URL in the Free manifest."""
from hashlib import sha256
import json
from pathlib import Path
import re
import sys
import time
from urllib.error import HTTPError, URLError
from urllib.request import build_opener, HTTPRedirectHandler, Request

ROOT = Path(__file__).resolve().parents[1]
RAW = 'https://raw.githubusercontent.com/tuluzov-star/wss-free-plugins/main/'
SITE = 'https://website-support.ru/wp-json/'
DOWNLOAD = SITE + 'wss-plugin-pages/v1/download/'
UPDATES = SITE + 'wss-updates/v1/'
PAIRED = {'order_status_colors_free', 'wss_yandex_calendar_sync_free', 'ydzs_free',
          'wss_bookings_schedule_free', 'wss_woocommerce_bookings_free'}


class Delivery(HTTPRedirectHandler):
    def __init__(self, target):
        self.target = target

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        if not self.target or newurl != self.target:
            raise ValueError('Unexpected public download location')
        return super().redirect_request(req, fp, code, msg, headers, newurl)


def read(url, target=None):
    req = Request(url, headers={'User-Agent': 'WSS-Free-QA/1.0'})
    with build_opener(Delivery(target)).open(req, timeout=16) as response:
        if response.status != 200 or response.geturl() != (target or url):
            raise ValueError('Unexpected final URL or HTTP status')
        return response.read(4 * 1024 * 1024)


class StaleVersion(ValueError):
    """The site still advertises an older stable version."""


def check_version(value, expected):
    if value == expected:
        return
    if isinstance(value, str) and re.fullmatch(r'[0-9]+[.][0-9]+[.][0-9]+', value):
        if tuple(map(int, value.split('.'))) < tuple(map(int, expected.split('.'))):
            raise StaleVersion('Cached version ' + value + ', expected ' + expected)
    raise ValueError('Invalid or unexpected version, expected ' + expected)


def check(key, item):
    path = item['zip_path']
    version = item['version']
    if (item['type'] != 'free' or not re.fullmatch(r'[a-z0-9_]+_free', key)
            or not re.fullmatch(r'[0-9]+[.][0-9]+[.][0-9]+', version)
            or not re.fullmatch(r'releases/[a-z0-9-]+/free/[a-z0-9.-]+[.]zip', path)):
        raise ValueError('Invalid Free package metadata')
    source = (ROOT / path).resolve()
    if not source.is_relative_to(ROOT / 'releases') or not 0 < source.stat().st_size < 4 * 1024 * 1024:
        raise ValueError('Unexpected ZIP size or directory')
    expected = source.read_bytes()
    target = RAW + path
    if key in PAIRED:
        check_url = UPDATES + 'check?product=' + key + '&version='
        offer = json.loads(read(check_url + '0.0.0'))
        current = json.loads(read(check_url + version))
        for data in (offer, current):
            if not data.get('success') or data.get('product') != key:
                raise ValueError('Update metadata mismatch')
            check_version(data.get('new_version'), version)
        if current.get('package'):
            raise ValueError('Version already installed but offered again')
        package = offer.get('package')
        if package not in (UPDATES + 'download?product=' + key, target) or read(package) != expected:
            raise ValueError('Wrong update ZIP')
        print('PASS updater', key, version, flush=True)
    metadata = json.loads(read(DOWNLOAD + key + '?debug=1'))
    check_version(metadata.get('version'), version)
    if metadata.get('download_url') != target:
        raise ValueError('Product page has an unexpected ZIP URL')
    actual = read(DOWNLOAD + key, target)
    if actual != expected:
        raise ValueError('ZIP does not match the repository')
    print('PASS download', key, version, len(actual), sha256(actual).hexdigest(), flush=True)


def verify(items):
    if not PAIRED.issubset(items):
        sys.exit('Paired products missing')
    # Allow one full 10-minute site transient only for confirmed older versions.
    pending = dict(items)
    failed = []
    for attempt, delay in enumerate((0, 40, 75, 180, 180, 180)):
        if not pending:
            break
        if delay:
            time.sleep(delay)
        for key in list(pending):
            try:
                check(key, items[key])
            except (HTTPError, URLError, TimeoutError, ValueError) as err:
                print('CHECK', key, str(err)[:110], flush=True)
                if attempt >= 2 and not isinstance(err, StaleVersion):
                    failed.append(key)
                    del pending[key]
            else:
                del pending[key]
    if pending or failed:
        sys.exit('Unconfirmed: ' + ', '.join(failed + list(pending)))
    print('Verified', len(items), 'Free downloads and', len(PAIRED), 'update channels')


if __name__ == '__main__':
    verify(json.loads((ROOT / 'manifest.json').read_bytes())['plugins'])
