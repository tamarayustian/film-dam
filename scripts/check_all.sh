#!/usr/bin/env bash
#
# Run all HMCC Workspace verification stages in order; fail fast/non-zero.
#
# Stages:
#   0. Static preflight: shell syntax, compose config, validator self-test
#   1. PHP suite inside the ResourceSpace 11 demo container
#   2. Worker image build + Python pytest suite
#   3. Frontend Vitest suite, TypeScript check and production build
#   4. End-to-end acceptance smoke (real worker analyze/duplicate path + cleanup)
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
cd "$REPO_DIR"

echo "============================================================"
echo "==> [0/4] Static preflight (shell syntax, compose config, validator self-test)"
echo "============================================================"
bash -n scripts/*.sh
docker compose -f deploy/docker-compose.worker.yml --env-file deploy/.env.example config >/dev/null
docker cp deploy/scripts/validate_object_storage.php resourcespace11:/tmp/validate_object_storage.php
docker exec resourcespace11 php /tmp/validate_object_storage.php --self-test

echo "============================================================"
echo "==> [1/4] PHP test suite (tests/php/run.php)"
echo "============================================================"
./scripts/test_php.sh

echo "============================================================"
echo "==> [2/4] Worker image build + pytest"
echo "============================================================"
docker build -q -t hmcc-worker:dev worker
docker run --rm hmcc-worker:dev pytest -q

echo "============================================================"
echo "==> [3/4] Frontend tests, typecheck and build"
echo "============================================================"
(
    cd frontend
    npm test -- --run
    npx tsc --noEmit
    npm run build
)

echo "============================================================"
echo "==> [4/4] End-to-end acceptance smoke"
echo "============================================================"
./scripts/e2e_smoke.sh

echo "============================================================"
echo "==> ALL CHECKS PASSED"
echo "============================================================"
