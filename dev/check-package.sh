#!/usr/bin/env bash
# Check what a Composer install of the module receives, and that development installs need no Marketplace keys.
#
# Packagist dists and GitHub zipballs are `git archive` of the tagged commit, so this checks the committed HEAD:
# commit first. Files marked export-ignore in .gitattributes (tests, dev scripts, CI and tool configs) are left out
# of the archive. Its top-level entries must be exactly the allowlist below, so a new top-level file or directory
# has to be either added here (it ships to stores) or marked export-ignore (it doesn't).
set -euo pipefail

cd "$(dirname "$0")/.."

expected='CHANGELOG.md
Console
Controller
Cron
Helper
Model
Observer
Plugin
README.md
composer.json
etc
registration.php
view'

actual="$(git archive HEAD | tar -t | cut -d/ -f1 | LC_ALL=C sort -u)"
expected="$(printf '%s\n' "$expected" | LC_ALL=C sort)"

status=0
if [ "$actual" != "$expected" ]; then
    echo "The package's top-level contents don't match dev/check-package.sh's allowlist:" >&2
    # diff exits 1 when the lists differ, which is expected here.
    { diff <(printf '%s\n' "$expected") <(printf '%s\n' "$actual") || true; } \
        | sed -n 's/^< /  missing: /p; s/^> /  unexpected: /p' >&2
    echo "Add a new top-level path to the allowlist if it ships to stores, or to .gitattributes (export-ignore)." >&2
    status=1
fi

# composer.json and composer.lock resolve from the public Mage-OS mirror, so `composer install` needs no keys.
if grep -l 'repo\.magento\.com' composer.json composer.lock >&2; then
    echo "repo.magento.com is referenced above; use https://mirror.mage-os.org/ so no Marketplace keys are needed." >&2
    status=1
fi

if [ "$status" -eq 0 ]; then
    echo "Package contents and repositories are as expected."
fi
exit "$status"
