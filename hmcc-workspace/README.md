# hmcc-workspace

Custom ResourceSpace 11 plugin (`hmcc_workspace`) plus its bundled internal
worker for the HMCC FILM one-stop DAM. This repository is developed and
tested against the local ResourceSpace 11 demo running in the outer
`film-dam` repository's `resourcespace11-demo/` stack.

## Layout

```text
plugin/hmcc_workspace/   ResourceSpace plugin (yaml, config, dbstruct, hooks,
                         pages/api.php + pages/index.php, include/Api.php +
                         include/Auth.php, gfx/frontend/ built SPA assets)
frontend/                React/Vite/TypeScript SPA source (built on the host)
tests/php/               PHP tests (schema/bootstrap + API/auth) and runner
scripts/                 dev sync + test helpers (+ hmcc_cron.php, sync_face_observations.php)
```

## Development against the local demo

The demo runs in the `resourcespace11` container (docroot
`/var/www/resourcespace`). Two helpers sync this repo into it:

- `./scripts/dev_sync.sh` — copies `plugin/hmcc_workspace` into the running
  container, activates it (`activate_plugin('hmcc_workspace')`), and
  idempotently installs its `dbstruct` schema and seed rows.
- `./scripts/test_php.sh [tests/php/<Test>.php]` — copies the plugin and tests
  into the container and runs the PHP test runner, printing
  `PASS <test>` / `FAIL <test>: <message>` and exiting non-zero on failure.

Both are idempotent and safe to re-run.

## Frontend (SPA shell)

The `frontend/` directory is a React 19 + Vite + TypeScript single-page app
that renders inside the plugin's `pages/index.php` shell (no ResourceSpace
legacy header/footer). It is built **on the host** — the ResourceSpace
container has no Node/npm — and the output is committed to
`plugin/hmcc_workspace/gfx/frontend/` so `dev_sync.sh` deploys a working
shell without a build step.

```bash
cd frontend
npm install          # once
npm test -- --run    # Vitest (App + apiCall unit tests)
npm run build        # emits hashed assets + .vite/manifest.json into
                     # ../plugin/hmcc_workspace/gfx/frontend/
```

`pages/index.php` reads `.vite/manifest.json` to resolve the content-hashed
asset filenames and serves them with `?css_reload_key=` cache-busting. The
Vite-emitted `gfx/frontend/index.html` is ignored (not served); the hashed
`assets/*` and the manifest are committed. After changing frontend source,
run `npm run build` and commit the updated `gfx/frontend/`.

The SPA authenticates via the ResourceSpace session cookie and sends the CSRF
token returned in `window.HMCC_BOOTSTRAP` as the `X-HMCC-CSRF` header on API
calls to `pages/api.php`.

## Schema

All plugin tables are prefixed `hmcc_` and are created via ResourceSpace's
`dbstruct` mechanism (`CheckDBStruct`). The full data model is specified in
the one-stop DAM design doc (§5.1–5.7). Seed data (the ten action labels)
lives in `plugin/hmcc_workspace/dbstruct/data_hmcc_action_label.txt`.

ResourceSpace's `CheckDBStruct` creates tables and plain secondary indexes,
but it does not emit `UNIQUE` or `NOT NULL` clauses. The spec §5 unique keys
and required-column constraints are therefore applied by
`plugin/hmcc_workspace/include/Schema.php` (`hmcc_apply_schema_constraints()`),
which runs after `CheckDBStruct` from both `scripts/dev_sync.sh` and the test
runner. It is idempotent (it inspects `information_schema` before altering) and
safe for fresh and existing installs. The unique keys are:

- `hmcc_event (event_date, event_slug)`, `(event_date, display_name)`
- `hmcc_batch (event_id, card_label)`
- `hmcc_item (resource_id)`, `(event_id, final_sequence)`
- `hmcc_action_suggestion (resource_id, label, provider, model, prompt_version)`
- `hmcc_person (node_ref)`
- `hmcc_face_observation (source, source_ref)` — NULL `source_ref` (video frames) may repeat, per MySQL unique-key NULL semantics
- `hmcc_face_cluster_member (observation_id)`
- `hmcc_job (dedupe_key)`

