"""Make one pre-upgrade database image for both runs on a populated archive."""
import argparse
import os
import sys
sys.dont_write_bytecode = True
from run import STORE, cli, guard, restore, signature, snapshot, sql

if __name__ == '__main__':
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('volume',type=int,choices=[10000,100000])
    n=parser.parse_args().volume
    guard()
    if os.environ['DDEV_PROJECT']!='cgspace-importer-bench10':
        raise RuntimeError('Use the Drupal 10 comparison site.')
    name=f'neutral-{n}'
    if (STORE/(name+'.sql.gz')).exists():
        raise SystemExit('The frozen comparison snapshot already exists.')
    restore(f'populated-{n}')
    before=signature()
    cli('php:eval', r"""
$field=\Drupal\field\Entity\FieldStorageConfig::loadByName('node','field_cg_uuid');
$indexes=$field->getIndexes();
unset($indexes['cgspace_uuid']);
$field->setIndexes($indexes)->save();
foreach (['cgspace_import_run','cgspace_import_row'] as $table) {
  if (\Drupal::database()->select($table,'t')->countQuery()->execute()->fetchField()) {
    throw new \RuntimeException('An inventory is still active.');
  }
  \Drupal::database()->schema()->dropTable($table);
}
\Drupal::keyValue('system.schema')->set('cgspace_importer',800103);
""")
    if signature()!=before or int(sql('SELECT COUNT(*) FROM node'))!=n:
        raise RuntimeError('Publication fingerprint changed while preparing the comparison.')
    if sql("SHOW INDEX FROM node__field_cg_uuid WHERE Key_name='field_cg_uuid_cgspace_uuid'"):
        raise RuntimeError('The performance index is still present.')
    snapshot(name,files_from=f'populated-{n}')
    print(name,flush=True)
