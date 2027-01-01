#!/usr/bin/env bash
# Install the module into a real Magento and run the setup commands a merchant's deployment runs.
#
# Usage: dev/run-install-test.sh <magento-version> [php-binary]
#   e.g. dev/run-install-test.sh 2.4.7-p10 php8.3
#
# Creates magento/project-community-edition at <magento-version> from the Mage-OS mirror (no credentials
# needed), installs a copy of this module through a path repository, then runs setup:install, setup:upgrade,
# setup:di:compile and setup:static-content:deploy. It also checks that the module is enabled, that the
# committed db_schema_whitelist.json matches db_schema.xml, and that the module's console command loads.
#
# Needs a MySQL/MariaDB database and an OpenSearch node. The database is emptied first (--cleanup-database).
#
# Environment:
#   DB_HOST, DB_NAME, DB_USER, DB_PASSWORD  database (defaults: 127.0.0.1, magento, root, empty)
#   SEARCH_HOST, SEARCH_PORT                OpenSearch (defaults: 127.0.0.1, 9200)
#   WORK_DIR  where to build the project (default: ${TMPDIR:-/tmp}/paypossible-install-<magento-version>)
#   COMPOSER_BIN  path to composer (default: composer on PATH). Not COMPOSER, which Composer itself reads as the
#                 path to composer.json.
set -euo pipefail

if [ $# -lt 1 ] || [ $# -gt 2 ]; then
    echo "Usage: $0 <magento-version> [php-binary]" >&2
    exit 64
fi
magento_version="$1"
php_binary="${2:-php}"
composer_bin="${COMPOSER_BIN:-$(command -v composer)}"
module_dir="$(cd "$(dirname "$0")/.." && pwd)"
work_dir="${WORK_DIR:-${TMPDIR:-/tmp}/paypossible-install-$magento_version}"
work_dir="${work_dir%/}"

case "$magento_version" in
    2.4.7|2.4.7-*|2.4.8|2.4.8-*|2.4.9|2.4.9-*) ;;
    *)
        echo "Unsupported Magento version '$magento_version'; expected 2.4.7, 2.4.8 or 2.4.9 (optionally -pN)." >&2
        exit 64
        ;;
esac

# Composer 2.9+ refuses packages with security advisories, and 2.11 also holds back recent releases. Magento's
# own requirements hit this (see dev/run-unit-tests.sh), and this is a throwaway test project, so turn it off.
export COMPOSER_NO_BLOCKING=1 COMPOSER_NO_SECURITY_BLOCKING=1

composer() {
    "$php_binary" "$composer_bin" --working-dir="$work_dir" --no-interaction "$@"
}
magento() {
    echo "==> bin/magento $*" >&2
    "$php_binary" -d memory_limit=-1 "$work_dir/bin/magento" "$@"
}

echo "==> Magento $magento_version, $("$php_binary" -r 'echo "PHP ", PHP_VERSION;')"
echo "==> Building $work_dir"
rm -rf "$work_dir"

"$php_binary" "$composer_bin" create-project --no-interaction --no-progress --no-install \
    --repository-url=https://mirror.mage-os.org/ \
    "magento/project-community-edition=$magento_version" "$work_dir"

# A clean snapshot of the working tree, uncommitted changes included.
mkdir -p "$work_dir/module"
rsync -a --delete \
    --exclude '/.git' --exclude '/vendor' --exclude '/.phpunit.result.cache' --exclude '/.phpunit.cache' \
    "$module_dir/" "$work_dir/module/"

# The project template points at repo.magento.com, which needs Marketplace keys. Use the mirror instead, and
# install the module from the copy above (copied, not symlinked, the way merchants install it). Edited with PHP
# because `composer config --unset` can't address the template's unnamed repository on Composer 2.9+.
# shellcheck disable=SC2016 # PHP code: the $variables are PHP's, not the shell's.
"$php_binary" -r '
$file = $argv[1];
$composer = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
$composer["repositories"] = [
    ["type" => "path", "url" => "module", "options" => ["symlink" => false]],
    ["type" => "composer", "url" => "https://mirror.mage-os.org/"],
];
file_put_contents($file, json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
' "$work_dir/composer.json"
composer require --no-progress paypossible/payment-gateway:@dev

magento setup:install \
    --base-url=http://localhost/ \
    --db-host="${DB_HOST:-127.0.0.1}" \
    --db-name="${DB_NAME:-magento}" \
    --db-user="${DB_USER:-root}" \
    --db-password="${DB_PASSWORD:-}" \
    --search-engine=opensearch \
    --opensearch-host="${SEARCH_HOST:-127.0.0.1}" \
    --opensearch-port="${SEARCH_PORT:-9200}" \
    --admin-firstname=Admin \
    --admin-lastname=User \
    --admin-email=admin@example.com \
    --admin-user=admin \
    --admin-password=Admin123456 \
    --backend-frontname=admin \
    --language=en_US \
    --currency=USD \
    --timezone=UTC \
    --use-rewrites=1 \
    --cleanup-database

# Prints "PayPossible_PaymentGateway : Module is enabled" (or "... is disabled").
status="$(magento module:status PayPossible_PaymentGateway)"
echo "$status"
if [[ "$status" != *": Module is enabled" ]]; then
    echo "PayPossible_PaymentGateway is not enabled after setup:install." >&2
    exit 1
fi

magento setup:upgrade
magento setup:db:status

# Regenerate the whitelist from db_schema.xml and compare it with the committed one. A stale whitelist makes
# setup:upgrade skip dropping removed columns and indexes.
installed_module="$work_dir/vendor/paypossible/payment-gateway"
magento setup:db-declaration:generate-whitelist --module-name=PayPossible_PaymentGateway
# shellcheck disable=SC2016 # PHP code: the $variables are PHP's, not the shell's.
"$php_binary" -r '
$read = fn ($file) => json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
$sort = function (array $value) use (&$sort) {
    ksort($value);
    return array_map(fn ($item) => is_array($item) ? $sort($item) : $item, $value);
};
$committed = $sort($read($argv[1]));
$generated = $sort($read($argv[2]));
if ($committed !== $generated) {
    fwrite(STDERR, "etc/db_schema_whitelist.json is out of date. Generated from db_schema.xml:\n");
    fwrite(STDERR, json_encode($generated, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    exit(1);
}
echo "==> etc/db_schema_whitelist.json matches db_schema.xml\n";
' "$module_dir/etc/db_schema_whitelist.json" "$installed_module/etc/db_schema_whitelist.json"

magento setup:di:compile
magento setup:static-content:deploy -f en_US --theme=Magento/luma --theme=Magento/backend
magento paypossible:audit-orders --help

echo "==> Install test passed"
