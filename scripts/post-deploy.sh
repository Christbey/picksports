#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_RUNNER="${ROOT_DIR}/scripts/php85.sh"

cd "${ROOT_DIR}"

echo "Checking enabled release-matched ML runtimes before database changes..."
bash "${PHP_RUNNER}" artisan ml:runtime-preflight

echo "Running database migrations..."
bash "${PHP_RUNNER}" artisan migrate --force

echo "Building Laravel production caches..."
bash "${PHP_RUNNER}" artisan optimize:clear
bash "${PHP_RUNNER}" artisan optimize

echo "Restarting queue workers on the optimized release..."
bash "${PHP_RUNNER}" artisan queue:restart

echo "Post-deployment optimization completed."
