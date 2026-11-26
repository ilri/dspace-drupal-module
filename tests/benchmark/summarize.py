"""Export measured throughput, memory, HTTP, SQL and batch state as TSV."""
import argparse
import csv
import json
from pathlib import Path
import sys


MIB = 1024 ** 2
HTTP_KINDS = ('sitemap', 'search', 'detail', 'file')
SQL_KINDS = ('uuid', 'term', 'file', 'node')
IDENTIFIERS = ('project', 'source', 'state', 'scenario', 'requested', 'examined', 'nodes', 'distinct', 'writes')


def process_peaks(summary, trace):
    peaks = {}
    if trace.exists():
        with trace.open() as stream:
            for line in stream:
                row = json.loads(line)
                command = row['role'].split(' ', 1)[0]
                role = 'worker' if command in ('batch-process', 'batch:process') else 'parent'
                rss = summary['rss_pid_peak'].get(str(row['pid']), 0)
                php, resident = peaks.get(role, (0, 0))
                peaks[role] = max(php, row['peak_bytes']), max(resident, rss)
    for role in ('parent', 'worker'):
        for value in peaks.get(role, (None, None)):
            yield round(value / MIB, 2) if value is not None else ''


def summary_row(path, run):
    yield path.stem
    yield from (run[key] for key in IDENTIFIERS)
    yield round(run['seconds'], 3)
    yield round(run['rate'], 3)
    yield round(run['php_peak'] / MIB, 2)
    yield round(run['rss_tree_peak'] / MIB, 2)
    yield from process_peaks(run, path.with_suffix('.jsonl'))
    yield run['batch_bytes']
    yield max((point[3] for point in run['trend']), default=0)
    yield round(run['map_seconds'], 4)
    yield round(run['save_seconds'], 4)
    for kind in HTTP_KINDS:
        metric = run['http'].get(kind, {})
        yield metric.get('count', 0)
        yield round(metric.get('seconds', 0), 4)
    for kind in SQL_KINDS:
        if 'lookups' in run:
            metric = run['lookups'].get(kind, {})
            yield metric.get('count', 0)
            yield round(metric.get('seconds', 0), 4)
        else:
            yield from ('', '')
    for group, keys in [('serialized', ('results', 'sandbox')), ('persisted', ('batch', 'queue'))]:
        yield from (run.get(group, {}).get(key, '') for key in keys)
    yield run['complete']
    yield run['reason']


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('directories', type=Path, nargs='+')
    args = parser.parse_args()
    out = csv.writer(sys.stdout, delimiter='\t', lineterminator='\n')
    out.writerow([
        'run', *IDENTIFIERS, 'seconds', 'records_per_second', 'peak_php_MiB', 'peak_tree_RSS_MiB',
        'parent_php_MiB', 'parent_RSS_MiB', 'worker_php_MiB', 'worker_RSS_MiB',
        'sampled_batch_bytes', 'max_queued', 'map_s', 'save_s',
        *(kind + suffix for kind in HTTP_KINDS for suffix in ('_requests', '_seconds')),
        *(kind + suffix for kind in SQL_KINDS for suffix in ('_selects', '_select_seconds')),
        'serialized_results_bytes', 'serialized_sandbox_bytes', 'persisted_batch_bytes',
        'persisted_queue_bytes', 'complete', 'reason',
    ])
    for path in sorted(file for directory in args.directories for file in directory.glob('*.json')):
        run = json.loads(path.read_text())
        if 'examined' in run:
            out.writerow(summary_row(path, run))
