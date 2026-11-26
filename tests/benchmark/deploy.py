"""Stage a named module snapshot and optional probes in a dedicated DDEV project."""
import argparse
from pathlib import Path
import shutil
import subprocess
import sys
sys.dont_write_bytecode = True
from prepare import LAB, MODULE, project

HERE = Path(__file__).resolve().parent


def sync(source, target):
    target.mkdir(parents=True, exist_ok=True)
    subprocess.run(['rsync', '-a', '--delete', '--exclude=/.git', '--exclude=__pycache__', str(source) + '/', str(target) + '/'], check=True)


def deploy(major, state, profile):
    dest = project(major)
    if (dest / '.cgspace-benchmark-project').read_text() != str(major):
        raise RuntimeError('Unrecognized benchmark project')
    source = MODULE if state == 'working' else LAB / 'states' / state
    if not (source/'cgspace_importer.info.yml').is_file():
        raise RuntimeError(f'Missing module snapshot {source}')
    target = dest / 'packages/cgspace_importer'
    sync(source, target)
    sync(HERE, dest / 'bench-tool')
    sync(HERE / 'cgspace_lab', dest / 'web/modules/custom/cgspace_lab')
    data = dest / 'bench-data'
    data.mkdir(exist_ok=True)
    for name in ['manifest.json', 'replay.sqlite']:
        if not (data / name).exists():
            shutil.copy2(LAB / 'dataset' / name, data / name)
    (data / 'state').write_text(state + '\n')
    ini = data / 'ini'
    ini.mkdir(exist_ok=True)
    (ini / 'profile.ini').write_text('auto_prepend_file=/var/www/html/bench-tool/profile.php\nmemory_limit=512M\n')
    if not profile:
        return
    node = target / 'src/NodeImporter.php'
    code = node.read_text()
    for needle, metric in [('$data = $this->getNodeData($item);', 'map_ns'), ('$node->save();', 'save_ns')]:
        if code.count(needle) != 1:
            raise ValueError('Unrecognized NodeImporter timing point')
        code = code.replace(needle, "$started = hrtime(TRUE);\n      " + needle + "\n      if (isset($GLOBALS['cg_profile'])) { $GLOBALS['cg_profile']['" + metric + "'] += hrtime(TRUE) - $started; " + ("$GLOBALS['cg_profile']['writes']++;" if metric == 'save_ns' else '') + " }")
    node.write_text(code)
    batch = target / 'src/BatchNodeService.php'
    lines = batch.read_text().splitlines()
    for i, line in enumerate(lines):
        if 'Processed, $added Added' in line or "$this->printMessage($node ? 'Updating'" in line or '// End of an inventory work block.' in line:
            lines[i] += "\n    if (function_exists('cg_profile_boundary')) { cg_profile_boundary($context); }"
    code = '\n'.join(lines) + '\n'
    needle = '$this->initContext($context);'
    batch.write_text(code.replace(needle, needle + "\n    if (function_exists('cg_profile_queries')) { cg_profile_queries(); }"))
    inventory = target / 'src/InventoryBatch.php'
    if inventory.exists():
        code = inventory.read_text()
        needle = "$cursor['processed'] = ($cursor['processed'] ?? 0) + count($block);"
        if code.count(needle) != 1:
            raise ValueError('Unrecognized inventory block timing point')
        code = code.replace("    $context['results']['inventory'] = $run;", "    if (function_exists('cg_profile_queries')) { cg_profile_queries(); }\n    $context['results']['inventory'] = $run;")
        inventory.write_text(code.replace(needle, needle + "\n      if (function_exists('cg_profile_boundary')) { cg_profile_boundary($context); }"))


if __name__ == '__main__':
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('major', type=int, choices=[10, 11])
    p.add_argument('state', choices=['baseline', 'compatibility', 'small', 'working'])
    p.add_argument('--profile', action='store_true')
    a = p.parse_args()
    deploy(a.major, a.state, a.profile)
