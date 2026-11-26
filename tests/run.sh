#!/usr/bin/env bash
# Run from the Composer project root. All services and test data live in this run.
set -euo pipefail
export XDEBUG_MODE=off TZ=UTC
project=$(pwd -P)
module=$(cd "$(dirname "$0")/.." && pwd -P)
if [[ ! -x "$project/vendor/bin/phpunit" ]]; then
  echo "Install the development dependencies from tests/README.md and run from the Composer project root." >&2
  exit 2
fi
install_path() {
  php -r 'require $argv[1]; echo realpath(Composer\InstalledVersions::getInstallPath($argv[2]));' "$project/vendor/autoload.php" "$1"
}
source_web=$(dirname "$(install_path drupal/core)")
web_relative=$(realpath --relative-to="$project" "$source_web")
if [[ "$web_relative" == ..* ]]; then
  echo "The Drupal document root must be inside the Composer project." >&2
  exit 2
fi
export CGSPACE_TEST_ROOT
CGSPACE_TEST_ROOT=$(mktemp -d /tmp/cgspace-importer-tests.XXXXXXXX)
web="$CGSPACE_TEST_ROOT/$web_relative"
module_copy="$CGSPACE_TEST_ROOT/packages/cgspace_importer"
server_pids=()
cleanup() {
  for pid in "${server_pids[@]}"; do
    kill "$pid" 2>/dev/null || true
    wait "$pid" 2>/dev/null || true
  done
  # The Drupal installer makes its test site directories read-only.
  find "$CGSPACE_TEST_ROOT" -type d -exec chmod u+w {} +
  rm -rf -- "$CGSPACE_TEST_ROOT"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

mkdir -p "$web"/{sites/default,sites/simpletest,profiles,themes,modules/custom,modules/contrib} \
  "$module_copy" "$CGSPACE_TEST_ROOT/fixtures"
cp "$project"/composer.{json,lock} "$CGSPACE_TEST_ROOT/"
cp -a "$project/vendor" "$CGSPACE_TEST_ROOT/"
cp -a "$source_web/core" "$web/"
cp "$source_web"/{autoload.php,index.php,.ht.router.php} "$web/"
if [[ -f "$source_web/autoload_runtime.php" ]]; then
  cp "$source_web/autoload_runtime.php" "$web/"
fi
cp "$source_web"/sites/default/default.{settings.php,services.yml} "$web/sites/default/"
cp -aL "$(install_path drupal/country)" "$web/modules/contrib/country"
rsync -a --exclude='/.git' "$module/" "$module_copy/"
ln -s "$module_copy" "$web/modules/custom/cgspace_importer"

# Batch subprocesses keep the site URI even when bootstrapped outside PHPUnit.
cp "$module_copy/tests/support/sites.php" "$web/sites/sites.php"
export SIMPLETEST_DB="sqlite://localhost/$CGSPACE_TEST_ROOT/tests.sqlite"
export BROWSERTEST_OUTPUT_DIRECTORY="$web/sites/simpletest/browser_output"
mkdir -p "$BROWSERTEST_OUTPUT_DIRECTORY"
unset BROWSERTEST_OUTPUT_BASE_URL BROWSERTEST_OUTPUT_FILE

start_server() {
  local name="$1" directory="$2" router="$3" log="$CGSPACE_TEST_ROOT/$1.log"
  : >"$log"
  (cd "$directory" && exec php -S 127.0.0.1:0 -t "$directory" "$router") >"$log" 2>&1 &
  local pid=$!
  server_pids+=("$pid")
  for ((attempt=0; attempt<100; attempt++)); do
    server_url=$(sed -nE 's/.*\((http:\/\/127\.0\.0\.1:[0-9]+)\) started.*/\1/p' "$log")
    [[ -n "$server_url" ]] && return 0
    kill -0 "$pid" 2>/dev/null || break
    sleep 0.05
  done
  echo "Could not start the $name test server." >&2
  return 1
}
start_server drupal "$web" "$web/.ht.router.php"
export SIMPLETEST_BASE_URL="$server_url"
start_server dspace "$CGSPACE_TEST_ROOT/fixtures" "$module_copy/tests/support/dspace.php"
export CGSPACE_TEST_API="$server_url"

cd "$web"
"$CGSPACE_TEST_ROOT/vendor/bin/phpunit" -c core/phpunit.xml.dist "$@" "$module_copy/tests/src"
