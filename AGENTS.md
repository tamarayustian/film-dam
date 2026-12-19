# AGENTS.md — film-dam

Guidelines for agents working in this repository.

## Project scope

- `resourcespace11-demo/` is the working ResourceSpace 11 local demo (port 8082).
- `hmcc-workspace/` is the HMCC FILM one-stop DAM implementation: `hmcc_workspace` ResourceSpace plugin + React SPA, bundled Python `hmcc-worker`, deployment/ops docs, and end-to-end tests. Its architecture, deployment, and storage gate docs live under `hmcc-workspace/deploy/` and `hmcc-workspace/docs/`.
- Root `data/` (sample media) and `docs/` (local design/planning docs) are local-only, listed in `.gitignore`, and must never be committed or pushed.
- Other trial stacks (`immich-demo`, `phrasea-demo`, `resourcespace-demo`) are archived outside the repo at `../film-dam-archive/` and are not part of this project.
- Keep `resourcespace11-demo/README.md`, `DEMO-NOTES.md`, and `hmcc-workspace/README.md` accurate when changing the stack.

## Local demo

- URL: <http://localhost:8082>
- Start/stop: `docker compose up -d` / `docker compose down` from `resourcespace11-demo/`
- Services: ResourceSpace 11 (`resourcespace11`), MariaDB (`resourcespace11-db`), local CLIP (`resourcespace11-clip`), local Faces (`resourcespace11-faces`)
- ResourceSpace 11 uses `include/boot.php` and `ps_query()` / `ps_value()` — legacy `sql_query()` and `include/general.php` are gone.
- Import helper: copy `resourcespace11-demo/import_folder.php` into `resourcespace11:/tmp/import_folder.php` and test with `--dry-run` first.
- Demo credentials and keys in `resourcespace11-demo/config.php` are for local testing only; never reuse them in production.

## Commit conventions

Use [Conventional Commits](https://www.conventionalcommits.org/) format:

```
<type>[optional scope]: <description>
```

Accepted types: `feat`, `fix`, `refactor`, `perf`, `docs`, `test`, `chore`, `style`, `build`, `ci`.

- Use lowercase types and a concise imperative description.
- Add an optional scope when useful, e.g. `fix(demo): ...` or `docs(readme): ...`.
- Never use vague messages such as `update`, `fix stuff`, `changes`, or `wip`.

## Pre-launch TODOs

- Execute `hmcc-workspace/deploy/STORAGE_GATE.md` on real staging with witnesses (Wasabi Singapore originals, DO block storage previews, B2 backup/restore, Cloudflare >100 MB path, real HEIC/RAW); resolve worker preview-access/topology gate W1–W4 and ResourceSpace 11 S3 integration before any 11 TB migration. All real gate evidence is currently PENDING.
- Follow up pre-pilot gaps documented in `hmcc-workspace/docs/operations-runbook.md`: manual capture-time/QC-waiver/batch-offset/reviewer-reassignment/void recovery controls and generic existing-library face/video backfill.
