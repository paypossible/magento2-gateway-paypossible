#!/usr/bin/env bash
# Check that every class, function and constant the module uses comes from a declared dependency.
#
# Requires composer-require-checker 4.x (PHP 8.4+), e.g. its release phar:
#   COMPOSER_REQUIRE_CHECKER="php /path/to/composer-require-checker.phar" dev/check-dependencies.sh
# Run `composer install` first.
#
# The module's PSR-4 namespace maps to the package root, so the checker would also parse vendor/ as module
# code. composer.json can't exclude vendor/ itself: a root package's exclude-from-classmap applies to every
# package's classmap and would break autoloading (e.g. PHPUnit). So check a temporary copy of composer.json
# that excludes vendor/ as well.
set -euo pipefail

cd "$(dirname "$0")/.."
checker="${COMPOSER_REQUIRE_CHECKER:-composer-require-checker}"
scan_file=".require-checker.composer.json"
trap 'rm -f "$scan_file"' EXIT

# shellcheck disable=SC2016 # PHP code: the $variables are PHP's, not the shell's.
php -r '
$composer = json_decode(file_get_contents("composer.json"), true, 512, JSON_THROW_ON_ERROR);
$composer["autoload"]["exclude-from-classmap"][] = "/vendor/";
echo json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
' > "$scan_file"

# $checker is deliberately unquoted so it can be a command with arguments, such as "php checker.phar".
# shellcheck disable=SC2086
$checker check --config-file=composer-require-checker.json "$scan_file"
