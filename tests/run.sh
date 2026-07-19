#!/usr/bin/env bash
# Run the DMS password driver unit suite inside the roundcube image, so the PHP
# version and crypt() implementation match production exactly.
set -euo pipefail

IMAGE="roundcube/roundcubemail:1.7.2-apache"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

echo "Running unit suite in ${IMAGE}"
docker run --rm -v "${ROOT}:/w:ro" -w /w "${IMAGE}" php tests/dms_password_test.php

echo
echo "Running concurrency suite in ${IMAGE}"
docker run --rm -v "${ROOT}:/w:ro" -w /w "${IMAGE}" php tests/concurrency_test.php
