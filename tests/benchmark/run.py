"""Run inside a dedicated DDEV web container; keep snapshots outside the timed interval."""
import argparse
from collections import defaultdict
from contextlib import contextmanager
import gzip
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import signal
import subprocess
import sys
import time
from threading import Thread

sys.dont_write_bytecode = True
from capture import discover
from replay import serve
from verify import replay_data

ROOT = Path('/var/www/html')
DATA = ROOT / 'bench-data'
STORE = Path('/mnt/cgspace-snapshots')
DRUSH = str(ROOT / 'vendor/bin/drush')
FILES = ROOT / 'web/sites/default/files'
LOCAL = 'http://127.0.0.1:18172'
STAGE = 'https://dspacetest.ilri.org'
STAGE_SELECTION = {
    'f2ac8f30-9617-4fa9-9d52-0e14de050755': ['e7b9d9ce-9f9d-4fd5-82d0-2ea1576c9c10'],
    '8a8aeed1-077e-4360-bdf8-a5f3020193b1': ['9966d22f-0369-4e1c-83b1-a1725924b87b'],
}


def sql(statement):
    return subprocess.check_output(['mariadb', '-BN', 'db', '-e', statement], text=True).strip()


def cli(*args, **kwargs):
    return subprocess.run([DRUSH, *args], check=True, **kwargs)


def guard():
    name = os.environ.get('DDEV_PROJECT', '')
    if name not in ['cgspace-importer-bench10', 'cgspace-importer-bench11'] or (ROOT / '.cgspace-benchmark-project').read_text() != name[-2:]:
        raise RuntimeError('This runner needs a dedicated benchmark container.')
    memory_limit = subprocess.check_output(['php','-r','echo ini_get("memory_limit");'],text=True)
    if memory_limit != '512M' or os.environ.get('XDEBUG_MODE') != 'off':
        raise RuntimeError('The comparison requires Xdebug off and a PHP memory limit of 512M.')
    settings = json.loads(cli('status', '--fields=root,db-hostname,db-name,bootstrap', '--format=json', capture_output=True, text=True).stdout)
    if (settings.get('root'), settings.get('db-hostname'), settings.get('db-name')) != (str(ROOT / 'web'), 'db', 'db') or sql('SELECT DATABASE()') != 'db':
        raise RuntimeError('Drush and MariaDB must select the dedicated DDEV database.')
    if not STORE.is_mount():
        raise RuntimeError('The dedicated host-backed snapshot mount is missing. Run prepare.py and restart this benchmark DDEV project.')
    (DATA / 'results').mkdir(exist_ok=True)


def configure(origin, scopes=False):
    settings = {'endpoint': origin, 'node_chunk_size': 50, 'page_size': 100, 'debug': False, 'importer': 'Local CGSpace benchmark'}
    payload = json.dumps([settings, STAGE_SELECTION if scopes else {}])
    cli('php:eval', "$p=json_decode(" + repr(payload) + ",TRUE); foreach (['general','collections'] as $i=>$k) { \\Drupal::configFactory()->getEditable('cgspace_importer.settings.'.$k)->setData($p[$i])->save(); }")


def snapshot(name, files_from=None):
    tmp = STORE / (name + '.sql.gz.part')
    with gzip.open(tmp, 'wb', compresslevel=1) as output:
        command = ['mariadb-dump', '--single-transaction', '--quick', '--skip-lock-tables', '--skip-comments', 'db']
        with subprocess.Popen(command, stdout=subprocess.PIPE) as dump:
            shutil.copyfileobj(dump.stdout, output, 1024*1024)
            if dump.wait():
                raise RuntimeError('Database dump failed')
    if files_from:
        os.link(STORE/(files_from+'.files.tgz'), STORE/(name+'.files.tgz.part'))
    else:
        subprocess.run(['tar','-czf',str(STORE/(name+'.files.tgz.part')),'-C',str(FILES),'.'],check=True)
    (STORE/(name+'.files.tgz.part')).replace(STORE/(name+'.files.tgz'))
    tmp.replace(STORE/(name+'.sql.gz'))


def restore(name, before_update=None):
    source = STORE/(name+'.sql.gz')
    archive = STORE/(name+'.files.tgz')
    if not source.is_file() or not archive.is_file():
        raise FileNotFoundError(name)
    cli('sql:drop','-y',stdout=subprocess.DEVNULL)
    with gzip.open(source,'rb') as stream, subprocess.Popen(['mariadb','db'],stdin=subprocess.PIPE) as proc:
        shutil.copyfileobj(stream,proc.stdin,1024*1024)
        proc.stdin.close()
        if proc.wait():
            raise RuntimeError('Database restore failed')
    if FILES.resolve() != FILES:
        raise RuntimeError('Unexpected public files directory')
    for entry in FILES.iterdir():
        if entry.is_dir() and not entry.is_symlink():
            shutil.rmtree(entry)
        else:
            entry.unlink()
    subprocess.run(['tar','-xzf',str(archive),'-C',str(FILES)],check=True)
    if before_update:
        before_update()
    cli('updatedb','-y',stdout=subprocess.DEVNULL)
    cli('cr',stdout=subprocess.DEVNULL)


def signature():
    # Read rows incrementally, including every multivalue delta and actual file ID.
    tables = sql("SHOW TABLES WHERE Tables_in_db LIKE 'node\\\\_\\\\_%'").splitlines()
    selects = {
        'nodes': 'SELECT nid,vid,type,langcode,title,status FROM node_field_data ORDER BY nid,langcode',
        'terms': 'SELECT tid,vid,langcode,name FROM taxonomy_term_field_data ORDER BY tid,langcode',
        'files': 'SELECT fid,uri,filesize,status FROM file_managed ORDER BY fid',
        'revisions': 'SELECT nid,vid,langcode,title,status FROM node_field_revision ORDER BY nid,vid,langcode',
    }
    selects.update({t: f'SELECT * FROM {t} ORDER BY entity_id,langcode,delta' for t in tables})
    result = {}
    for table, query in selects.items():
        digest = hashlib.sha256()
        with subprocess.Popen(['mariadb','--quick','-BN','db','-e',query],stdout=subprocess.PIPE) as proc:
            for block in iter(lambda:proc.stdout.read(65536),b''):
                digest.update(block)
            if proc.wait():
                raise RuntimeError('Could not verify ' + table)
        result[table] = digest.hexdigest()
    samples = {}
    for uri in sql('SELECT uri FROM file_managed ORDER BY fid LIMIT 8').splitlines():
        if uri.startswith('public://'):
            samples[uri] = hashlib.sha256((FILES / uri[9:]).read_bytes()).hexdigest()
    result['file_samples'] = samples
    return result


@contextmanager
def source(volume, updated, staging):
    if staging:
        yield
        return
    server = serve(DATA/'replay.sqlite',volume,updated,18172)
    thread = Thread(target=server.serve_forever,daemon=True)
    thread.start()
    try:
        yield
    finally:
        server.shutdown()
        thread.join()
        server.server_close()


def staging_scopes():
    unique=set()
    occurrences=0
    for scope in (scope for collection_ids in STAGE_SELECTION.values() for scope in collection_ids):
        page=0
        seen=set()
        while True:
            result=discover(scope,100,page)
            total=result['page']['totalElements']
            seen.update(row['_embedded']['indexableObject']['uuid'].lower() for row in result.get('_embedded',{}).get('objects',[]))
            page+=1
            if page*100>=total:
                break
        if len(seen)!=total:
            raise RuntimeError('Staging collection changed during independent verification')
        occurrences+=len(seen)
        unique.update(seen)
    return unique,occurrences


def memory(group):
    resident = {}
    for p in Path('/proc').glob('[0-9]*/stat'):
        try:
            stat = p.read_text().rsplit(')',1)[1].split()
            if int(stat[2]) == group:
                resident[p.parent.name] = int(stat[21])*os.sysconf('SC_PAGE_SIZE')
        except (OSError, IndexError, ValueError):
            continue
    return resident


def progress():
    present = sql("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('batch','queue')").splitlines()
    batch = 'COALESCE((SELECT MAX(OCTET_LENGTH(batch)) FROM batch),0)' if 'batch' in present else '0'
    queue = "(SELECT COUNT(*) FROM queue WHERE name LIKE 'drupal_batch:%')" if 'queue' in present else '0'
    values = sql(f"SELECT (SELECT COUNT(*) FROM node WHERE type='cgspace_publication'), {batch}, {queue}").split()
    return list(map(int, values))


def run(scenario,n,label):
    state = (DATA/'state').read_text().strip()
    staging = scenario.startswith('stage')
    snap = 'empty' if scenario in ('create','stage-global','stage-collections') else os.environ.get('CGSPACE_BENCH_INITIAL', f'populated-{n}')
    if not re.fullmatch(r'[A-Za-z0-9_-]+',label):
        raise ValueError('Use letters, digits, underscores or hyphens in the result label')
    tag = f'{state}-{scenario}-{n}-{label}'
    out = DATA/'results'/tag
    if out.with_suffix('.json').exists():
        raise RuntimeError('Result already exists; choose a new label')
    restore(snap)
    prior = replay_data(DATA,FILES,n) if scenario in ('update','repeat') else None
    origin = STAGE if staging else LOCAL
    configure(origin, scenario == 'stage-collections')
    stage_uuids,stage_rows = staging_scopes() if scenario=='stage-collections' else (set(),0)
    metrics = out.with_suffix('.jsonl')
    metrics.write_text('')
    cmd = ['cgspace_importer:update','2025-01-01','--all'] if scenario == 'update' else ['cgspace_importer:create']
    if scenario not in ('stage-collections','update'):
        cmd.append('--all')
    env = dict(os.environ, XDEBUG_MODE='off', PHP_INI_SCAN_DIR=':'+str(DATA/'ini'), CGSPACE_METRICS=str(metrics), CGSPACE_BENCH_ORIGIN=origin)
    if scenario=='stage-global':
        env['CGSPACE_STOP_AFTER']='50'
    samples = []
    peak = 0
    peak_pid = {}
    reason = ''
    initial = progress()[0]
    with source(n,scenario=='update',staging), out.with_suffix('.log').open('w') as log:
        start = time.monotonic()
        proc = subprocess.Popen([DRUSH,*cmd],env=env,stdout=log,stderr=log,start_new_session=True)
        last_sql = -5
        last_changed = start
        previous = None
        while proc.poll() is None:
            elapsed = time.monotonic()-start
            rss = memory(proc.pid)
            peak = max(peak,sum(rss.values()))
            for pid, value in rss.items():
                peak_pid[pid] = max(peak_pid.get(pid,0),value)
            if elapsed-last_sql >= 2:
                count, size, queued = progress()
                samples.append([round(elapsed,3),count,size,queued,rss])
                last_sql=elapsed
                indicator=(count,size,queued,out.with_suffix('.log').stat().st_size,metrics.stat().st_size)
                if indicator!=previous:
                    last_changed=time.monotonic()
                    previous=indicator
                if time.monotonic()-last_changed>300:
                    reason='No node, batch, queue, log or worker progress for 300 seconds'
            if scenario=='stage-global' and metrics.stat().st_size and 'controlled-stop' in metrics.read_text()[-3000:]:
                reason='Controlled stop at the first completed block'
            if reason:
                os.killpg(proc.pid,signal.SIGKILL)
                break
            time.sleep(.2)
        code=proc.wait()
        seconds=time.monotonic()-start
    rows=[json.loads(s) for s in metrics.read_text().splitlines() if s]
    latest={r['pid']:r for r in rows}
    http=defaultdict(lambda:{'count':0,'seconds':0.0})
    for row in latest.values():
        for k,stats in (row['http'] or {}).items():
            http[k]['count']+=stats['count']
            http[k]['seconds']+=stats['seconds']
    actual=progress()[0]
    distinct=int(sql('SELECT COUNT(DISTINCT field_cg_uuid_value) FROM node__field_cg_uuid'))
    expected=len(stage_uuids) if scenario=='stage-collections' else n
    writes=sum(x['writes'] for x in latest.values())
    if scenario=='update':
        expected_writes=n//100
    elif scenario=='repeat':
        expected_writes=0
    elif scenario=='stage-collections':
        expected_writes=stage_rows
    else:
        expected_writes=expected
    counts=re.search(r'(\d+)/(\d+)/(\d+)/(\d+) \(created/updated/deleted/skipped\)',out.with_suffix('.log').read_text(errors='replace'))
    recap=list(map(int,counts.groups())) if counts else None
    expected_recap=([0,0,0,n] if scenario=='repeat' else [0,expected_writes,0,0] if scenario=='update' else [expected_writes,0,0,0])
    if scenario=='stage-collections':
        expected_recap=[expected,stage_rows-expected,0,0]
    ok=code==0 and actual==distinct==expected and writes==expected_writes and recap==expected_recap
    if scenario=='stage-collections':
        ok=ok and set(sql('SELECT LOWER(field_cg_uuid_value) FROM node__field_cg_uuid').splitlines())==stage_uuids
    examined=expected if ok and scenario=='repeat' else max(writes, actual-initial)
    if not ok and scenario=='repeat':
        messages=out.with_suffix('.log').read_text(errors='replace')
        processed=re.findall(r'Processed (\d+) of|(\d+)(?: Processed,|/\d+ publications processed)',messages)
        examined=max([examined]+[int(a or b) for a,b in processed])
    if not ok and not reason:
        errors=[line.strip() for line in out.with_suffix('.log').read_text(errors='replace').splitlines()
                if 'exhausted' in line.lower() or 'fatal error' in line.lower()]
        reason=errors[0][:500] if errors else 'Exit status, persisted count or write count differs from expectation; inspect log'
    stat = {
        'project': os.environ['DDEV_PROJECT'],
        'state': state,
        'scenario': scenario,
        'source': 'staging' if staging else 'replay',
        'requested': n,
        'initial': initial,
        'nodes': actual,
        'distinct': distinct,
        'writes': writes,
        'examined': examined,
        'seconds': seconds,
        'rate': examined / seconds,
        'rss_tree_peak': peak,
        'rss_pid_peak': peak_pid,
        'php_peak': max((row['peak_bytes'] for row in rows), default=0),
        'batch_bytes': max((sample[2] for sample in samples), default=0),
        'map_seconds': sum(row['map_ns'] for row in latest.values()) / 1e9,
        'save_seconds': sum(row['save_ns'] for row in latest.values()) / 1e9,
        'http': dict(http),
        'exit': code,
        'complete': ok,
        'reason': reason,
        'trend': samples,
    }
    if os.environ.get('CGSPACE_BENCH_DIAGNOSTICS'):
        stat['lookups']={}
        stat['serialized']={}
        stat['persisted']={}
        for row in latest.values():
            for key, value in row.get('lookups', {}).items():
                metric=stat['lookups'].setdefault(key, {'count':0,'seconds':0.0})
                metric['count'] += value['count']
                metric['seconds'] += value['seconds']
            for group in ['serialized','persisted']:
                for key,value in row.get(group,{}).items():
                    stat[group][key]=max(stat[group].get(key,0), value)
    stat['batch_counts']=recap
    stat['signature']=signature()
    if not staging and (ok or scenario == 'create'):
        try:
            audit=replay_data(DATA,FILES,actual,scenario=='update')
            if prior and prior['uuid_nid_sha256']!=audit['uuid_nid_sha256']:
                raise ValueError('The UUID to NID mapping changed during replay')
            stat['verification']=audit
        except (ValueError,OSError) as exc:
            ok=False
            stat['complete']=False
            stat['reason']=str(exc)
    out.with_suffix('.json').write_text(json.dumps(stat)+'\n')
    print(json.dumps({k:v for k,v in stat.items() if k not in ['signature','trend','rss_pid_peak']}),flush=True)
    if ok and scenario=='create' and not (STORE/f'populated-{n}.sql.gz').exists():
        snapshot(f'populated-{n}')
    return ok


if __name__=='__main__':
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument('scenario',choices=['init','create','repeat','update','stage-global','stage-collections','matrix'])
    p.add_argument('volume',type=int,nargs='?',default=1000)
    p.add_argument('--label',default='1')
    p.add_argument('--initial', choices=['neutral-10000','neutral-100000'], help='Identical populated snapshot before installing the module index')
    p.add_argument('--diagnostics', action='store_true', help='Measure SQL and serialize the block context on small diagnostic samples')
    a=p.parse_args()
    if a.initial:
        if a.scenario not in ('repeat','update') or a.initial != f'neutral-{a.volume}':
            p.error('The initial snapshot must match the populated scenario and volume.')
        os.environ['CGSPACE_BENCH_INITIAL']=a.initial
    if a.diagnostics:
        if a.volume > 1000:
            p.error('Use a small diagnostic sample, independently of the timed volume series.')
        os.environ['CGSPACE_BENCH_DIAGNOSTICS']='1'
    guard()
    if a.scenario=='init':
        if not (STORE/'empty.sql.gz').exists():
            if int(sql('SELECT COUNT(*) FROM node')):
                raise RuntimeError('The initial image must have no nodes.')
            cli('en','cgspace_lab','-y')
            configure(LOCAL)
            snapshot('empty')
    elif a.scenario=='matrix':
        success=run('create',a.volume,a.label)
        if (STORE/f'populated-{a.volume}.sql.gz').exists():
            for step in ['repeat','update']:
                success=run(step,a.volume,a.label) and success
        sys.exit(0 if success else 1)
    else:
        sys.exit(0 if run(a.scenario,a.volume,a.label) else 1)
