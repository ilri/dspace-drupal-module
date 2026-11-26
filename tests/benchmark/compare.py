"""Reproduce paired populated and small-sample measurements in the Drupal 10 lab."""
import argparse
import json
from pathlib import Path
import subprocess
import sys
sys.dont_write_bytecode = True
from deploy import deploy
from prepare import project


def verify_pairs(label):
    results = project(10) / 'bench-data/results'
    for volume in (1000, 10000, 100000):
        scenarios = ('create', 'repeat', 'update') if volume == 1000 else ('repeat', 'update')
        for scenario in scenarios:
            def read(variant):
                return json.loads((results / f'{variant}-{scenario}-{volume}-{label}.json').read_text())
            before, after = read('baseline'), read('working')
            if not after['complete']:
                raise ValueError(f'Incomplete working {scenario} at {volume}: {after["reason"]}')
            if not before['complete'] and 'exhausted' in before['reason'].lower():
                print(f'{scenario} {volume}: baseline stopped at {before["examined"]} records', flush=True)
                continue
            if not before['complete']:
                raise ValueError(f'Incomplete baseline {scenario} at {volume}: {before["reason"]}')
            if before['signature'] != after['signature'] or before['verification'] != after['verification']:
                raise ValueError(f'Different persisted publications, relations or files for {scenario} at {volume}')
            print(f'{scenario} {volume}: identical publication data, UUID to NID mapping and sampled files', flush=True)


def full_replay(label):
    """Measure the optimized code at every volume and on the full Drupal 11 archive."""
    def measure(major, variant, scenario, volume, *options):
        root = project(major)
        result = root / f'bench-data/results/{variant}-{scenario}-{volume}-{label}.json'
        if result.exists():
            if json.loads(result.read_text())['complete']:
                return
            raise RuntimeError(f'Incomplete measurement in {result}. Choose another label to retain it.')
        subprocess.run(['ddev', 'exec', '--raw', '--', 'python3', 'bench-tool/run.py',
                        scenario, str(volume), '--label', label, *options], cwd=root, check=True)

    deploy(10, 'baseline', True)
    try:
        measure(10, 'baseline', 'update', 100000, '--initial', 'neutral-100000')
        deploy(10, 'working', True)
        measure(10, 'working', 'create', 250, '--diagnostics')
        for volume in (1000, 10000, 100000):
            measure(10, 'working', 'create', volume)
            initial = ['--initial', f'neutral-{volume}'] if volume > 1000 else []
            for scenario in ('repeat', 'update'):
                measure(10, 'working', scenario, volume, *initial)
        deploy(11, 'working', True)
        manifest = json.loads((project(11) / 'bench-data/manifest.json').read_text())
        measure(11, 'working', 'create', manifest['items'])
    finally:
        deploy(10, 'working', False)
        deploy(11, 'working', False)


def compare(label):
    root = project(10)
    state = Path('bench-data/state')
    def run(*args):
        subprocess.run(['ddev', 'exec', '--raw', '--', 'python3', *args], cwd=root, check=True)
    def measure(scenario, volume, *options):
        variant=(root/state).read_text().strip()
        result=root/f'bench-data/results/{variant}-{scenario}-{volume}-{label}.json'
        def measured():
            if not result.exists():
                return False
            data=json.loads(result.read_text())
            return data['complete'] or (variant=='baseline' and 'exhausted' in data['reason'].lower())
        if measured():
            return
        try:
            run('bench-tool/run.py',scenario,str(volume),'--label',label,*options)
        except subprocess.CalledProcessError:
            if not measured():
                raise
            print(f'Saved the baseline memory-limit result in {result.name}',flush=True)
    deploy(10, 'working', True)
    for volume in [10000,100000]:
        name=f'neutral-{volume}.sql.gz'
        if not (root/'.ddev/db_snapshots/cgspace-importer'/name).exists():
            run('bench-tool/neutral.py',str(volume))
    for variant in ['baseline','working']:
        deploy(10, variant, True)
        measure('create',250,'--diagnostics')
        for mode in ['create','repeat','update']:
            measure(mode,1000)
        for volume in [10000,100000]:
            for mode in ['repeat','update']:
                measure(mode,volume,'--initial',f'neutral-{volume}')
    for variant in ['compatibility','small']:
        deploy(10, variant, True)
        measure('create',1000)
    deploy(10, 'working', True)
    verify_pairs(label)


if __name__ == '__main__':
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--label',default='paired')
    modes = parser.add_mutually_exclusive_group()
    modes.add_argument('--verify-only', action='store_true', help='Compare the saved database fingerprints without running Drush')
    modes.add_argument('--full-replay', action='store_true', help='Measure all optimized Drupal 10 scenarios and the full Drupal 11 manifest using the existing snapshots')
    args = parser.parse_args()
    if args.verify_only:
        verify_pairs(args.label)
    elif args.full_replay:
        full_replay(args.label)
    else:
        compare(args.label)
