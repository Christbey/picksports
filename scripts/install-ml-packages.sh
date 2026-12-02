#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PYTHON_BINARY="${ML_PYTHON_BINARY:-}"
if [[ -z "${PYTHON_BINARY}" || "${PYTHON_BINARY}" != /* ]]; then
    echo "Set ML_PYTHON_BINARY to the reviewed absolute interpreter in a new unactivated runtime." >&2
    exit 78
fi
OPTIONAL="${1:-}"

if [[ ! -x "${PYTHON_BINARY}" ]]; then
    if [[ "${OPTIONAL}" == "--if-available" ]]; then
        echo "ML package installation was NOT performed: runtime is absent; optional mode is not runtime readiness." >&2
        exit 78
    fi
    echo "ML Python binary is not executable: ${PYTHON_BINARY}" >&2
    exit 1
fi

for package in mlb nfl; do
    if [[ ! -f "${ROOT_DIR}/ml/${package}/pyproject.toml" ]]; then
        echo "ML package is missing: ${ROOT_DIR}/ml/${package}" >&2
        exit 1
    fi
done

echo "Installing Picksports ML packages from ${ROOT_DIR}..."
"${PYTHON_BINARY}" -m pip --isolated --disable-pip-version-check install \
    --no-index \
    --no-build-isolation \
    --no-deps \
    --force-reinstall \
    "${ROOT_DIR}/ml/mlb" \
    "${ROOT_DIR}/ml/nfl"

"${PYTHON_BINARY}" -c \
    "import picksports_mlb_ml, picksports_nfl_ml; print('ML package imports passed.')"
"${PYTHON_BINARY}" -m pip --isolated --disable-pip-version-check check

echo "Picksports ML packages are ready."
