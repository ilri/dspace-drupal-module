"""Upgrade a populated benchmark copy in the dedicated Drupal 11 database."""
import json
import os
import shutil
import sys

sys.dont_write_bytecode = True
from run import DATA, STORE, cli, guard, restore, signature, sql


def image():
    return {
        'content': signature(),
        'configuration': sql("SELECT name, SHA2(data,256) FROM config WHERE name LIKE 'cgspace_importer.%' ORDER BY name"),
        'checkpoint': sql("SELECT name, SHA2(value,256) FROM key_value WHERE collection='state' AND name LIKE 'cgspace_importer.%' ORDER BY name"),
        'publications': int(sql('SELECT COUNT(DISTINCT field_cg_uuid_value) FROM node__field_cg_uuid')),
    }


if __name__ == '__main__':
    guard()
    if os.environ['DDEV_PROJECT'] != 'cgspace-importer-bench11':
        raise SystemExit('Upgrade verification requires the dedicated Drupal 11 site.')
    for suffix in ['sql.gz', 'files.tgz']:
        shutil.copyfile(DATA / f'upgrade-from10.{suffix}', STORE / f'upgrade-from10.{suffix}')
    before = {}
    def before_update():
        before.update(image())
        if before['publications'] != 1000 or not before['checkpoint']:
            raise RuntimeError('Expected the populated Drupal 10 image with an import checkpoint.')
    restore('upgrade-from10', before_update)
    after = image()
    commands = [name for name in json.loads(cli('list', '--format=json', capture_output=True, text=True).stdout)['commands']
                if name.get('name', '').startswith('cgspace_importer:')]
    versions = json.loads(cli('status','--fields=drupal-version,drush-version','--format=json',capture_output=True,text=True).stdout)
    report = dict(before=before, after=after, versions=versions, commands=[row['name'] for row in commands],
                  equal=(before==after))
    (DATA/'results/upgrade-10-to-11.json').write_text(json.dumps(report)+'\n')
    print(json.dumps(dict(equal=before==after, uuids=after['publications'], commands=report['commands'], versions=versions)))
    if before != after or len(commands)!=3:
        raise SystemExit(1)
    # Reuse exactly this source for command checks on the upgraded site.
    from run import snapshot
    snapshot('populated-1000')
