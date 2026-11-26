"""Kill a real Drush worker after its first block, then rerun against the same site."""
import json
import os
import signal
import subprocess
import sys
import time

sys.dont_write_bytecode = True
from run import DATA, DRUSH, LOCAL, configure, guard, restore, source, sql


if __name__ == '__main__':
    guard()
    restore('empty')
    configure(LOCAL)
    metrics = DATA/'results/interruption.jsonl'
    metrics.write_text('')
    env = dict(os.environ, XDEBUG_MODE='off', PHP_INI_SCAN_DIR=':'+str(DATA/'ini'),
               CGSPACE_METRICS=str(metrics), CGSPACE_BENCH_ORIGIN=LOCAL, CGSPACE_STOP_AFTER='50')
    def identities():
        rows=sql('SELECT field_cg_uuid_value,entity_id FROM node__field_cg_uuid ORDER BY entity_id').splitlines()
        result=dict(row.split('\t') for row in rows)
        if len(result)!=len(rows):
            raise RuntimeError('Duplicate persisted UUIDs')
        return result

    def checkpoint():
        return sql("SELECT HEX(value) FROM key_value WHERE collection='state' AND name='cgspace_importer.last_run'")

    prior = checkpoint()
    with source(120, False, False), (DATA/'results/interruption.log').open('w') as log:
        invocation=[DRUSH, 'cgspace_importer:create', '--all']
        proc=subprocess.Popen(invocation, env=env, stdout=log, stderr=log, start_new_session=True)
        try:
            end=time.monotonic()+180
            while proc.poll() is None and time.monotonic()<end:
                if 'controlled-stop' in metrics.read_text():
                    break
                time.sleep(.2)
            if 'controlled-stop' not in metrics.read_text():
                raise RuntimeError('The worker did not reach its first work block')
        finally:
            if proc.poll() is None:
                os.killpg(proc.pid,signal.SIGKILL)
            proc.wait()
        first=identities()
        if len(first)!=50 or checkpoint()!=prior:
            raise RuntimeError('Interrupted run advanced its checkpoint or saved an unexpected number of nodes')
        del env['CGSPACE_STOP_AFTER']
        subprocess.run(invocation,env=env,stdout=log,stderr=log,check=True)
    final=identities()
    report=dict(interrupted=len(first),completed=len(final),stable_nids=first.items()<=final.items(),
                checkpoint_retained_after_kill=True,checkpoint_advanced_after_retry=checkpoint()!=prior)
    (DATA/'results/interruption.json').write_text(json.dumps(report)+'\n')
    print(json.dumps(report))
    if len(final)!=120 or not report['stable_nids'] or not report['checkpoint_advanced_after_retry']:
        raise SystemExit(1)
