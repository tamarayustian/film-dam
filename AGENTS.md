# AGENTS.md — film-dam

Guidelines for agents working in this repository.

## Project scope

- This repository contains **only the working ResourceSpace 11 local demo** under `resourcespace11-demo/`.
- Root `data/` (sample media) and `docs/` (local design/planning docs) are local-only, listed in `.gitignore`, and must never be committed or pushed.
- Other trial stacks (`immich-demo`, `phrasea-demo`, `resourcespace-demo`) are archived outside the repo at `../film-dam-archive/` and are not part of this project.
- Keep `resourcespace11-demo/README.md` and `DEMO-NOTES.md` accurate when changing the demo stack.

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

- None currently recorded for this repository.
