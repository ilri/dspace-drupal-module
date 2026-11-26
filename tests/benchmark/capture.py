"""Capture a frozen staging manifest and a small set of replay templates."""
from datetime import datetime, timezone
from email.utils import parsedate_to_datetime
import hashlib
import json
import os
from pathlib import Path
import sqlite3
import sys
import time
from urllib.error import HTTPError
from urllib.parse import urlencode, urljoin, urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener
from uuid import UUID
from xml.etree import ElementTree

BASE = 'https://dspacetest.ilri.org'
SCOPES = ['e7b9d9ce-9f9d-4fd5-82d0-2ea1576c9c10', '9966d22f-0369-4e1c-83b1-a1725924b87b']


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def fetch(url):
    for _ in range(5):
        u = urlsplit(url)
        if (u.scheme, u.netloc) != ('https', 'dspacetest.ilri.org'):
            raise ValueError(f'Origin outside staging: {u.hostname}')
        try:
            with build_opener(NoRedirect()).open(Request(url, headers={'User-Agent': 'CGSpace local importer benchmark'}), timeout=45) as resp:
                if resp.status != 200:
                    raise RuntimeError(f'HTTP {resp.status}')
                return resp.read()
        except HTTPError as exc:
            if exc.code in (301, 302, 303, 307, 308):
                url = urljoin(url, exc.headers['Location'])
            elif exc.code in (429, 503):
                retry = exc.headers.get('Retry-After', '5')
                wait = int(retry) if retry.isdecimal() else (parsedate_to_datetime(retry) - datetime.now(timezone.utc)).total_seconds()
                time.sleep(max(1, wait))
            else:
                raise
    raise RuntimeError('Staging did not return a complete response')


def locations(url):
    return [loc.text for loc in ElementTree.fromstring(fetch(url)).findall('.//{*}loc')]


def discover(scope='', size=1, page=0):
    args = {'dsoType': 'item', 'page': page, 'size': size}
    if scope:
        args['scope'] = scope
    return json.loads(fetch(BASE + '/server/api/discover/search/objects?' + urlencode(args)))['_embedded']['searchResult']


def capture(dest):
    dest.mkdir(parents=True, exist_ok=True)
    if (dest / 'replay.sqlite').exists():
        raise SystemExit('A frozen replay already exists in this directory.')
    path = dest / ('capture-' + str(os.getpid()) + '.sqlite')
    db = sqlite3.connect(path)
    db.executescript('CREATE TABLE item (seq INTEGER PRIMARY KEY, uuid TEXT UNIQUE NOT NULL); CREATE TABLE template (seq INTEGER PRIMARY KEY, detail TEXT NOT NULL, cover BLOB);')
    manifest = hashlib.sha256()
    pages = locations(BASE + '/sitemap_index.xml')
    for page in pages:
        for loc in locations(page):
            u = urlsplit(loc)
            if '/items/' in u.path:
                if (u.scheme, u.netloc) != ('https', 'dspacetest.ilri.org'):
                    raise ValueError('Unexpected origin in sitemap')
                uid = str(UUID(u.path.rstrip('/').split('/')[-1]))
                row = db.execute('INSERT OR IGNORE INTO item(uuid) VALUES (?)', (uid,))
                if row.rowcount:
                    manifest.update((uid + '\n').encode())
    count = db.execute('SELECT COUNT(*) FROM item').fetchone()[0]
    if count != discover()['page']['totalElements']:
        raise ValueError('Sitemap and Discover counts disagree')
    for scope in SCOPES:
        for row in discover(scope, 8)['_embedded']['objects']:
            uid = str(UUID(row['_embedded']['indexableObject']['uuid']))
            item = json.loads(fetch(BASE + '/server/api/core/items/' + uid + '?embed=bundles/bitstreams,owningCollection,mappedCollections/parentCommunity'))
            cover_url = None
            for bundle in item.get('_embedded', {}).get('bundles', {}).get('_embedded', {}).get('bundles', []):
                for bit in bundle.get('_embedded', {}).get('bitstreams', {}).get('_embedded', {}).get('bitstreams', []):
                    if bit.get('bundleName') == 'THUMBNAIL':
                        cover_url = bit['_links']['content']['href']
            cover = fetch(cover_url) if cover_url else None
            db.execute('INSERT INTO template(detail,cover) VALUES (?,?)', (json.dumps(item, separators=(',', ':')), cover))
    templates = db.execute('SELECT COUNT(*) FROM template').fetchone()[0]
    db.commit()
    db.close()
    path.rename(dest / 'replay.sqlite')
    report = dict(utc=datetime.now(timezone.utc).isoformat(), items=count, sitemap_pages=len(pages), templates=templates, manifest_sha256=manifest.hexdigest())
    (dest / 'manifest.json').write_text(json.dumps(report, indent=2) + '\n')
    print(json.dumps(report))


if __name__ == '__main__':
    capture(Path(sys.argv[1]))
