#!/bin/sh
# Idempotent MinIO provisioning for the HMCC local staging prep stack.
# Creates the private originals bucket, the app read-write user and the worker
# read-only user, each attached to a bucket-scoped least-privilege policy.
set -eu

MC=/usr/bin/mc
ALIAS=local
POLICY_DIR=/policies
TMP_DIR=/tmp/hmcc-minio-init
mkdir -p "$TMP_DIR"

echo "[minio-init] configuring alias http://minio:9000"
$MC alias set "$ALIAS" http://minio:9000 "$MINIO_ROOT_USER" "$MINIO_ROOT_PASSWORD" >/dev/null
$MC ready "$ALIAS" >/dev/null

echo "[minio-init] ensuring private bucket $STAGING_S3_BUCKET"
$MC mb --ignore-existing "$ALIAS/$STAGING_S3_BUCKET" >/dev/null
# Explicitly keep the bucket private (no anonymous list/get).
$MC anonymous set none "$ALIAS/$STAGING_S3_BUCKET" >/dev/null 2>&1 || true

render_policy() {
    template="$1"
    destination="$2"
    content="$(cat "$template")"
    printf '%s\n' "${content//__BUCKET__/$STAGING_S3_BUCKET}" > "$destination"
}

render_policy "$POLICY_DIR/app-policy.json.tpl" "$TMP_DIR/app-policy.json"
render_policy "$POLICY_DIR/worker-policy.json.tpl" "$TMP_DIR/worker-policy.json"

ensure_policy() {
    name="$1"
    file="$2"
    if $MC admin policy info "$ALIAS" "$name" >/dev/null 2>&1; then
        $MC admin policy remove "$ALIAS" "$name" >/dev/null 2>&1 || true
    fi
    $MC admin policy create "$ALIAS" "$name" "$file" >/dev/null
}

ensure_user() {
    key="$1"
    secret="$2"
    policy="$3"
    if $MC admin user info "$ALIAS" "$key" >/dev/null 2>&1; then
        $MC admin user remove "$ALIAS" "$key" >/dev/null 2>&1 || true
    fi
    $MC admin user add "$ALIAS" "$key" "$secret" >/dev/null
    $MC admin policy attach "$ALIAS" "$policy" --user "$key" >/dev/null 2>&1 || true
    $MC admin user enable "$ALIAS" "$key" >/dev/null 2>&1 || true
}

echo "[minio-init] ensuring app read-write policy/user"
ensure_policy "hmcc-staging-app" "$TMP_DIR/app-policy.json"
ensure_user "$STAGING_S3_APP_ACCESS_KEY" "$STAGING_S3_APP_SECRET_KEY" "hmcc-staging-app"

echo "[minio-init] ensuring worker read-only policy/user"
ensure_policy "hmcc-staging-worker-ro" "$TMP_DIR/worker-policy.json"
ensure_user "$STAGING_S3_WORKER_ACCESS_KEY" "$STAGING_S3_WORKER_SECRET_KEY" "hmcc-staging-worker-ro"

echo "[minio-init] done (bucket=$STAGING_S3_BUCKET, app_user=$STAGING_S3_APP_ACCESS_KEY, worker_user=$STAGING_S3_WORKER_ACCESS_KEY)"
