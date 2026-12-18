# hmcc-workspace

Custom ResourceSpace 11 plugin (`hmcc_workspace`) plus its bundled internal
worker for the HMCC FILM one-stop DAM. This repository is developed and
tested against the local ResourceSpace 11 demo running in the outer
`film-dam` repository's `resourcespace11-demo/` stack.

## Layout

```text
plugin/hmcc_workspace/   ResourceSpace plugin (yaml, config, dbstruct, hooks)
tests/php/               PHP schema/bootstrap tests and their runner
scripts/                 dev sync + test helpers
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

## Schema

All plugin tables are prefixed `hmcc_` and are created via ResourceSpace's
`dbstruct` mechanism (`CheckDBStruct`). The full data model is specified in
the one-stop DAM design doc (§5.1–5.7). Seed data (the ten action labels)
lives in `plugin/hmcc_workspace/dbstruct/data_hmcc_action_label.txt`.

> **Note:** ResourceSpace's `dbstruct` mechanism creates primary keys from
> the `table_*.txt` files and secondary indexes from `index_*.txt` files, but
> it does not enforce `UNIQUE` constraints (it only issues plain
> `CREATE INDEX`). Unique constraints are therefore represented as indexes
> here and are additionally enforced at the application layer.
