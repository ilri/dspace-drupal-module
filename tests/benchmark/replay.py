"""Indexed, deterministic HTTP replay. Requests touch only the requested page."""
import argparse
from http.server import BaseHTTPRequestHandler, HTTPServer
import json
from pathlib import Path
import re
import sqlite3
from urllib.parse import parse_qs, urlsplit


class Replay(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def reply(self, body, mime='application/json'):
        if not isinstance(body, bytes):
            body = json.dumps(body, separators=(',', ':')).encode()
        self.send_response(200)
        self.send_header('Content-Type', mime)
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        u = urlsplit(self.path)
        path = u.path
        args = parse_qs(u.query)
        base = 'http://127.0.0.1:' + str(self.server.server_port)
        db = self.server.db
        n = self.server.volume
        if path == '/sitemap_index.xml':
            pages = ''.join(f'<sitemap><loc>{base}/sitemap-{i}.xml</loc></sitemap>' for i in range((n + 49999) // 50000))
            return self.reply(f'<sitemapindex>{pages}</sitemapindex>'.encode(), 'application/xml')
        if match := re.fullmatch(r'/sitemap-(\d+)\.xml', path):
            start = int(match[1]) * 50000
            rows = db.execute('SELECT uuid FROM item WHERE seq>? AND seq<=? ORDER BY seq', (start, min(n, start + 50000)))
            page = ''.join(f'<url><loc>{base}/items/{uid}</loc></url>' for uid, in rows)
            return self.reply(f'<urlset>{page}</urlset>'.encode(), 'application/xml')
        if path == '/server/api/discover/search/objects':
            page = int(args.get('page', ['0'])[0])
            size = int(args.get('size', ['100'])[0])
            query = args.get('query', [''])[0]
            total = n
            if match := re.fullmatch(r'search\.resourceid:"([^"]+)"', query):
                rows = db.execute('SELECT uuid FROM item WHERE uuid=? AND seq<=?', (match[1], n)).fetchall()
                total = len(rows)
            else:
                stride = 100 if query.startswith('lastModified:') else 1
                total = n // stride
                rows = db.execute('SELECT uuid FROM item WHERE seq>? AND seq<=? AND seq % ?=0 ORDER BY seq LIMIT ?', (page * size * stride, n, stride, size))
            objects = [{'_embedded': {'indexableObject': {'uuid': uid}}} for uid, in rows]
            return self.reply({'_embedded': {'searchResult': {'page': {'number': page, 'size': size, 'totalElements': total, 'totalPages': (total + size - 1) // size}, '_embedded': {'objects': objects}}}})
        if match := re.fullmatch(r'/server/api/core/items/([0-9a-f-]+)', path):
            result = db.execute('SELECT seq FROM item WHERE uuid=? AND seq<=?', (match[1], n)).fetchone()
            if not result:
                return self.send_error(404)
            seq = result[0]
            template, _ = self.server.templates[(seq-1) % len(self.server.templates)]
            item = json.loads(template)
            item['uuid'] = match[1]
            item['name'] = f'{item["name"][:180]} [{seq}]'
            if self.server.updated and seq % 100 == 0:
                item['name'] += ' revised'
            # Introduce distinct and recurring values in the frozen template mix.
            item['metadata'].setdefault('dc.contributor.author', []).append({'value': f'Replay author {seq % 2500}'})
            for bundle in item.get('_embedded', {}).get('bundles', {}).get('_embedded', {}).get('bundles', []):
                for bit in bundle.get('_embedded', {}).get('bitstreams', {}).get('_embedded', {}).get('bitstreams', []):
                    if bit.get('bundleName') == 'THUMBNAIL':
                        bit['name'] = f'cover-{seq}.jpg'
                        bit['_links']['content']['href'] = f'{base}/cover/{seq}'
            return self.reply(item)
        if match := re.fullmatch(r'/cover/(\d+)', path):
            _, cover = self.server.templates[(int(match[1])-1) % len(self.server.templates)]
            return self.reply(cover, 'image/jpeg') if cover else self.send_error(404)
        self.send_error(404)


def serve(database, n, updated, port):
    db = sqlite3.connect(f'file:{database}?mode=ro', uri=True, check_same_thread=False)
    if n > db.execute('SELECT COUNT(*) FROM item').fetchone()[0]:
        raise ValueError('Requested volume exceeds the frozen manifest')
    server = HTTPServer(('127.0.0.1', port), Replay)
    server.db = db
    server.volume = n
    server.updated = updated
    server.templates = db.execute('SELECT detail,cover FROM template ORDER BY seq').fetchall()
    return server


if __name__ == '__main__':
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('database', type=Path)
    p.add_argument('volume', type=int)
    p.add_argument('--port', type=int, default=18172)
    p.add_argument('--updated', action='store_true')
    a = p.parse_args()
    serve(a.database, a.volume, a.updated, a.port).serve_forever()
