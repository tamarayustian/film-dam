# ResourceSpace 11 local demo

A local ResourceSpace **11.0** stack in Docker with two local AI sidecars:
**CLIP** (embeddings, visual/semantic search and auto keywords) and **Faces**
(face detection, similarity search and manual naming).

This is a local demo only. Credentials and keys in `config.php` are demo
values — do not reuse them in production.

## Requirements

- Docker + Compose v2 (or Docker Desktop)
- Native `arm64` images on Apple Silicon (the faces sidecar is built locally)

## Start

```sh
docker compose up -d
```

Open **http://localhost:8082** and sign in with `admin` / `Dam#Admin2026`.

Wait ~15–30s for MariaDB to become healthy before the web UI responds. The
`faces` container may build/download its model on first boot.

| what            | value                  |
| --------------- | ---------------------- |
| URL             | http://localhost:8082  |
| login user      | `admin`                |
| login password  | `Dam#Admin2026`        |
| DB host         | `db`                   |
| DB name / user  | `resourcespace` / `resourcespace` |
| DB password     | `admin123`             |
| MariaDB root pw | `password123`          |

### Services

| service         | image                              | purpose                                  |
| --------------- | ---------------------------------- | ---------------------------------------- |
| `db`            | `mariadb:10.11`                    | database                                 |
| `resourcespace` | `davidloe/resourcespace:11.0`      | app (Apache/PHP 8.5) on port `8082`      |
| `clip`          | `davidloe/resourcespace-clip:11.0` | CLIP embeddings on internal `:8000`      |
| `faces`         | `rs-faces:10.6` (built locally)    | InsightFace on internal `:8001`          |

Current local demo state after the 10.6 → 11.0 upgrade:

- 334 resources, 1,908 faces and 378 CLIP vectors
- schema level `upgrade_system_level = 30`
- stock v11 UI screenshots in `screenshots/`

See `DEMO-NOTES.md` for upgrade details and `docs/face-plugin-findings.md` for
the earlier face-plugin feasibility findings.

## Import a folder

`docker-compose.yml` bind-mounts `../data` read-only at `/import`. That folder is
**local-only and not committed to this repository**. To import files from it:

```sh
docker cp import_folder.php resourcespace11:/tmp/import_folder.php
docker exec resourcespace11 php /tmp/import_folder.php --dry-run   # list only
docker exec resourcespace11 php /tmp/import_folder.php --limit=5   # trial batch
docker exec resourcespace11 php /tmp/import_folder.php             # import all
```

`--dir=/path` imports a different folder (mount it in `docker-compose.yml`
first). Re-running skips filenames already present in `originalfilename` (field
51). `archive=0` and the title field are set explicitly so imported resources are
active and searchable.

After a bulk import, backfill CLIP vectors:

```sh
docker exec -w /var/www/resourcespace resourcespace11 \
  php plugins/clip/scripts/generate_vectors.php
```

## AI search

CLIP vectors are generated from uploaded/imported resources and use the
`Keywords` field. Use the `!clipsearch` prefix for natural-language visual
search:

```sh
# Example queries from the seeded demo library:
!clipsearch people cheering
!clipsearch crowd of people
```

Face similarity search uses `!face<face_ref>`; face references come from the
`resource_face` table. Person names are only assigned manually — nothing is
written to the person field until a human names a face.

> The faces model (InsightFace `buffalo_l`) is licensed for **non-commercial
> use**. Fine for a local test stack; not for a production service.

## Stop

```sh
docker compose stop     # halt, keep everything (fastest restart)
docker compose start    # resume
docker compose down     # remove containers + network, keep volumes
docker compose down -v  # full reset: containers, network AND volumes
```

`down -v` destroys the database and filestore. Back up first if you need them:

```sh
docker exec resourcespace11-db mysqldump -uroot -ppassword123 resourcespace > db.sql
```

## Files

| file                     | purpose                                                        |
| ------------------------ | -------------------------------------------------------------- |
| `docker-compose.yml`     | services, named volumes, DB healthcheck                        |
| `config.php`             | bind-mounted app config (DB creds, baseurl, `$plugins`)        |
| `DEMO-NOTES.md`          | v11 upgrade and local demo notes                               |
| `import_folder.php`      | bulk-import a mounted folder as resources                      |
| `docker/clip_config.php` | clip plugin settings (service URL, which fields to tag)        |
| `docker/clip_service.py` | patched CLIP service: reads DB host from `RS_DB_HOST`          |
| `docker/faces_config.php`| faces plugin settings (service URL, thresholds)                |
| `docker/faces_service.py`| patched faces service: binds `0.0.0.0`, takes `--db-host`      |
| `docker/faces/`          | Dockerfile for the locally built faces sidecar                 |
| `screenshots/`           | stock ResourceSpace 11 UI screenshots                          |

## Volumes

Two named volumes hold the local demo data:

| volume                                | mounted at                        | contents                         |
| ------------------------------------- | --------------------------------- | -------------------------------- |
| `resourcespace11-demo_db_data`        | `/var/lib/mysql`                  | database                         |
| `resourcespace11-demo_rs_filestore`   | `/var/www/resourcespace/filestore`| uploaded/derived resources       |

`config.php` is not in a volume — it is bind-mounted from this directory and
survives `down`/`up`.

## Troubleshooting

- **Port 8082 not responding:** check `docker compose ps` and `docker logs
  resourcespace11-db`; MariaDB applies `MYSQL_ROOT_PASSWORD` only on first
  initialization of an empty data volume.
- **CLIP search/tagging empty:** `docker logs resourcespace11-clip` should end
  with `Uvicorn running on http://0.0.0.0:8000`; from the app container,
  `curl http://clip:8000/` should answer (404 is expected on `/`).
- **Faces errors:** `docker logs resourcespace11-faces` should show
  `Uvicorn running on http://0.0.0.0:8001`.
- **Thumbnails/previews return 403:** `$hide_real_filepath = true` in
  `config.php` forces previews through `pages/download.php`; Apache denies
  direct `/filestore` paths in this image.
