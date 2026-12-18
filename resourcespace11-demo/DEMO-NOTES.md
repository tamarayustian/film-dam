# ResourceSpace 11.0 local demo (copy of 10.6 demo, upgraded)

Date: 2026-12-18
Purpose: see ResourceSpace's refreshed 11.0 interface and test plugin feasibility.

This is a copy of `../resourcespace-demo` with a cloned MariaDB dump and filestore so the
10.6 demo on port 8081 stays untouched. It was upgraded in place to `davidloe/resourcespace:11.0`
and `davidloe/resourcespace-clip:11.0`; faces service is the local `rs-faces:10.6` sidecar.

## Access

- URL: <http://localhost:8082>
- Login: `admin` / `Dam#Admin2026`
- DB: `resourcespace11-db` (MariaDB, same demo credentials)
- Data: 334 resources, 1908 faces, 378 CLIP vectors carried over from 10.6.
- Schema level after upgrade: `upgrade_system_level = 30` (v11 upgrade scripts 28–29 ran automatically on boot).
- This repo contains only the working ResourceSpace 11 demo; the earlier 10.6 demo and other trial stacks are not part of it.

## Screenshots (v11 stock UI)

- `screenshots/rs11-login.png`
- `screenshots/rs11-dash.png`
- `screenshots/rs11-search.png`
- `screenshots/rs11-resource-view.png`

## Notes

- Config.php base URL changed to `http://localhost:8082`; container names prefixed `resourcespace11-*`.
- v11 image ships many official plugins including `openai_gpt` (OpenAI and Ollama providers), `whisper`, `clip`, `faces`, `video_*`, `whisper`, `rse_workflow`, etc.
- v11 UI is visibly refreshed (new top bar/search, login, Lucide icons, cards/menus) compared with 10.6, but search results remain dense/truncated and complex settings remain in the legacy layout.
- ResourceSpace's plugin system supports custom pages, CSS (`css/style.css` auto-loaded), JS via `additionalheaderjs`, hooks, job handlers, dbstruct tables and API bindings. Plugin pages can run authenticated with the ResourceSpace session (see `plugins/clip/pages/search.php` pattern).
- Planned direction (not built yet): upgrade path to v11 base, then a custom in-DAM modern workspace plugin (React/Vite UI served from plugin pages on the same domain/session) covering Library/Search, Review/Culling, People/Faces and action-tag review; keep legacy RS admin/config pages underneath.
