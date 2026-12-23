#!/usr/bin/env bash
# Run inside the Drupal 10 CI project. Drupal says 10 core is unaffected by
# https://www.drupal.org/sa-core-2026-011 and 10.6 received additional hardening.
# Packagist lists every version before 11.3.14. Keep the notice in audit reports.
set -euo pipefail
composer require --no-interaction --no-update 'drupal/core:^10.6.24'
composer config --json --merge audit.ignore '{"PKSA-jny8-frgs-hf8q":{"apply":"block","reason":"SA-CORE-2026-011 excludes Drupal 10 core."}}'
