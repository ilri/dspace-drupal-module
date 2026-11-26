"""Generate dedicated DDEV projects from the local Composer project."""
import argparse
import hashlib
import json
from pathlib import Path
import shutil

ROOT = Path(__file__).resolve().parents[4]
LAB = ROOT / '.cgspace-benchmark'
MODULE = ROOT / 'packages/cgspace_importer'


def tree_digest(tree):
    digest = hashlib.sha256()
    for f in sorted(path for path in tree.rglob('*') if path.is_file() and '.git' not in path.parts):
        digest.update(str(f.relative_to(tree)).encode() + b'\0' + hashlib.sha256(f.read_bytes()).digest())
    return digest.hexdigest()


def project(major):
    return ROOT.parent / f'cgspace-importer-bench{major}'


def prepare(major):
    dest = project(major)
    dest.mkdir(parents=True, exist_ok=True)
    marker = dest / '.cgspace-benchmark-project'
    if any(dest.iterdir()) and not marker.exists():
        raise RuntimeError(f'Unrecognized benchmark directory: {dest}')
    marker.write_text(str(major))
    ddev = dest / '.ddev'
    (ddev / 'php').mkdir(parents=True, exist_ok=True)
    (ddev / 'config.yaml').write_text(f'''name: cgspace-importer-bench{major}
type: drupal{major}
docroot: web
php_version: "8.3"
webserver_type: nginx-fpm
database:
  type: mariadb
  version: "10.11"
xdebug_enabled: false
web_environment:
  - XDEBUG_MODE=off
  - TZ=UTC
''')
    (ddev / 'php/benchmark.ini').write_text('memory_limit=512M\n')
    (ddev / 'db_snapshots/cgspace-importer').mkdir(parents=True, exist_ok=True)
    (ddev / 'docker-compose.cgspace-snapshots.yaml').write_text(
        'services:\n  web:\n    volumes:\n      - "${DDEV_APPROOT}/.ddev/db_snapshots/cgspace-importer:/mnt/cgspace-snapshots"\n'
    )
    baseline = LAB / 'states/baseline'
    if not baseline.exists() and not (MODULE / 'src/InventoryBatch.php').exists():
        baseline.parent.mkdir(parents=True, exist_ok=True)
        shutil.copytree(MODULE, baseline, ignore=shutil.ignore_patterns('.git', '__pycache__'))
    (LAB / 'results').mkdir(parents=True, exist_ok=True)
    checksum = LAB / 'states/baseline.sha256'
    if baseline.exists():
        actual = tree_digest(baseline)
        if checksum.exists() and checksum.read_text().strip() != actual:
            raise RuntimeError('The baseline differs from its frozen checksum.')
        checksum.write_text(actual + '\n')
    code = dest / 'packages/cgspace_importer'
    code.parent.mkdir(exist_ok=True)
    if not code.exists():
        shutil.copytree(baseline if major == 10 and baseline.exists() else MODULE, code, ignore=shutil.ignore_patterns('.git', '__pycache__'))
    config = json.loads((ROOT / 'composer.json').read_text())
    if major == 10:
        shutil.copy2(ROOT / 'composer.lock', dest / 'composer.lock')
    else:
        for package in ['core-composer-scaffold', 'core-project-message', 'core-recommended']:
            config['require']['drupal/' + package] = '11.4.13'
        config['require-dev'] = {'drush/drush': '13.8.1', 'drupal/core-dev': '11.4.13'}
        config['config']['allow-plugins']['symfony/runtime'] = True
    (dest / 'composer.json').write_text(json.dumps(config, indent=4) + '\n')
    (dest / 'web').mkdir(exist_ok=True)
    print(dest, flush=True)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('major', choices=(10, 11), type=int)
    prepare(parser.parse_args().major)
