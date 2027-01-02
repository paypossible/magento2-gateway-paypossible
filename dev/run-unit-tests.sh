#!/usr/bin/env bash
# Run the module's unit tests inside a Magento dependency set, with that Magento release's PHPUnit.
#
# Usage: dev/run-unit-tests.sh <magento-version> [php-binary]
#   e.g. dev/run-unit-tests.sh 2.4.7-p10 php8.3
#        dev/run-unit-tests.sh 2.4.9 /opt/homebrew/opt/php@8.4/bin/php
#
# Builds a scratch Composer project from the Mage-OS mirror (no credentials needed) that requires
# magento/product-community-edition at <magento-version>, the PHPUnit that release's project uses, and this
# module. The module is copied in, not symlinked, so it lands in the project's vendor/ the way merchants
# install it and its tests load the project's autoloader rather than this repository's vendor/.
#
# Environment:
#   WORK_DIR  where to build the project (default: ${TMPDIR:-/tmp}/paypossible-unit-<magento-version>)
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
work_dir="${WORK_DIR:-${TMPDIR:-/tmp}/paypossible-unit-$magento_version}"
work_dir="${work_dir%/}"

# The PHPUnit each release's magento/project-community-edition requires (require-dev).
# PHPUnit 12 reports mocks that configure no expectations; fail on those so stubs stay stubs. The option exists only
# in PHPUnit 12, so it's passed here rather than set in phpunit.xml.dist, which must stay valid on 9 and 10.
phpunit_args=()
case "$magento_version" in
    2.4.7|2.4.7-*) phpunit_constraint="^9.5" ;;
    2.4.8|2.4.8-*) phpunit_constraint="^10.5" ;;
    2.4.9|2.4.9-*) phpunit_constraint="^12.0"; phpunit_args=(--fail-on-phpunit-notice) ;;
    *)
        echo "Unsupported Magento version '$magento_version'; expected 2.4.7, 2.4.8 or 2.4.9 (optionally -pN)." >&2
        exit 64
        ;;
esac

# Composer 2.9+ refuses packages with security advisories, and 2.11 also holds back recent releases. Magento's
# own requirements hit this (2.4.9 requires predis/predis ^2.0, and every 2.x release has an advisory), so no
# release would resolve. This project is a throwaway test environment, so turn the policy blocking off.
# COMPOSER_NO_BLOCKING is 2.11's name; COMPOSER_NO_SECURITY_BLOCKING is 2.9's; older Composer ignores both.
export COMPOSER_NO_BLOCKING=1 COMPOSER_NO_SECURITY_BLOCKING=1

echo "==> Magento $magento_version, PHPUnit $phpunit_constraint, $("$php_binary" -r 'echo "PHP ", PHP_VERSION;')"
echo "==> Building $work_dir"
rm -rf "$work_dir"
mkdir -p "$work_dir/module"

# A clean snapshot of the working tree, uncommitted changes included.
rsync -a --delete \
    --exclude '/.git' --exclude '/vendor' --exclude '/.phpunit.result.cache' --exclude '/.phpunit.cache' \
    "$module_dir/" "$work_dir/module/"

cat > "$work_dir/composer.json" <<JSON
{
    "name": "paypossible/unit-test-environment",
    "type": "project",
    "minimum-stability": "stable",
    "repositories": [
        {"type": "path", "url": "module", "options": {"symlink": false}},
        {"type": "composer", "url": "https://mirror.mage-os.org/"}
    ],
    "require": {
        "magento/product-community-edition": "$magento_version",
        "paypossible/payment-gateway": "@dev",
        "phpunit/phpunit": "$phpunit_constraint"
    },
    "config": {"allow-plugins": false, "sort-packages": true}
}
JSON

"$php_binary" "$composer_bin" install --working-dir="$work_dir" --no-interaction --no-progress \
    --no-plugins --no-scripts --ignore-platform-req='ext-*' --ignore-platform-req='lib-*'

# shellcheck disable=SC2016 # PHP code: the $variables are PHP's, not the shell's.
"$php_binary" -r '
$installed = json_decode(file_get_contents($argv[1]), true);
foreach ($installed["packages"] ?? $installed as $package) {
    if (in_array($package["name"], ["magento/framework", "phpunit/phpunit"], true)) {
        echo "==> Installed ", $package["name"], " ", $package["version"], "\n";
    }
}' "$work_dir/vendor/composer/installed.json"

installed_module="$work_dir/vendor/paypossible/payment-gateway"
# The path repository honours .gitattributes export-ignore, so the install above has exactly what a store gets: no
# tests or PHPUnit config. Add them back to the installed copy, so the tests run against the installed package.
rsync -a "$work_dir/module/Test" "$work_dir/module/phpunit.xml.dist" "$installed_module/"

echo "==> Running tests"
"$php_binary" "$work_dir/vendor/bin/phpunit" -c "$installed_module/phpunit.xml.dist" --do-not-cache-result \
    ${phpunit_args[@]+"${phpunit_args[@]}"}
