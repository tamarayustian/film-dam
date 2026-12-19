# Production architecture and cost assessment (pre-v1)

Date: 2026-12-19 (revised, Wasabi Singapore locked architecture)
Status: **LOCKED production architecture (2026-12-19).** Locked stack: DigitalOcean Droplet (Singapore, 8 vCPU / 32 GB) + DigitalOcean Block Storage 1.5 TB + Wasabi Hot Cloud Storage Singapore originals (~12 TB) + Backblaze B2 offsite backup (~12 TB) + separate DigitalOcean local Ollama CPU worker (4 vCPU / 32 GB) + Cloudflare Free for DNS/WAF/TLS. Hetzner Cloud Singapore / OVHcloud Singapore compute remain post-pilot cost benchmarks only. Dedicated server not chosen.

**Current gate status: PENDING — staging validation required (not executed locally).** ResourceSpace 11 has no native S3 originals driver; the chosen Wasabi originals path must pass the production gate in [`deploy/STORAGE_GATE.md`](../deploy/STORAGE_GATE.md) (community `s3_storage` plugin adaptation, official `s3fs` route, or approved equivalent) on a production-like staging stack before migrating the ~11 TB library. Do not silently switch architecture if the gate fails; record an approved fallback decision (§4).

**Worker placement / preview-access gate (PENDING — staging validation required, not executed locally):** The main app droplet holds ResourceSpace, MariaDB and previews on its single-attach 1.5 TB DO Block Storage volume. A separate 4 vCPU / 32 GB DigitalOcean worker droplet runs local Ollama (and likely action/worker processing) but **cannot mount** the app droplet's single-attach block volume. Current `hmcc-worker` code reads previews from local `HMCC_FILESTORE_PATH`, so preview access/worker placement is a required Step E gate decision (co-locate worker on main app droplet with remote private Ollama, split worker roles, add authenticated private HTTP preview fetch, or approved object-storage preview cache). Staging must mirror the two-droplet topology and validate the chosen/approved path; do not silently change the locked architecture. See `deploy/STORAGE_GATE.md` Step E and evidence rows E0/B3.

Settled constraints: **privacy-first, local Ollama only — no external AI provider and no previews/frames sent outside church infrastructure.** ~10 regular users, 2–3 maintainers. Existing accounts: DigitalOcean, Railway, Cloudflare. Existing Google Drive is ~11 TB; exact file count/type breakdown is not available; trimable duplicates exist but cannot be relied on for initial sizing. Prices are public list prices checked 2026-12-18/19 in USD, excluding tax.

## 0. Recommendation (2026-12-19)

**Launch architecture: cloud-only, privacy-first, lowest-risk:**

- **Compute:** keep **DigitalOcean Droplet 8 vCPU / 32 GB** in Singapore for the launch; run ResourceSpace 11.x, MariaDB, `clip`, `faces`, `hmcc_workspace` and reverse proxy, and hold previews on the single-attach 1.5 TB block volume. Use a separate **DO 4 vCPU / 32 GB memory-optimized worker** (~$168/mo) for local Ollama. **Worker placement/preview access is a required PENDING gate decision:** the single `hmcc-worker` container currently reads previews from local filestore, which a separate worker droplet cannot mount from the app block volume; choose/validate the path in `deploy/STORAGE_GATE.md` Step E before sign-off.
- **Originals:** **Wasabi Hot Cloud Storage, Singapore** (`ap-southeast-1`, endpoint `https://s3.ap-southeast-1.wasabisys.com`), private bucket (~$96/mo for 12 TB, ~$88 for 11 TB; S3-compatible; no egress/API fees within fair use; 1 TB monthly minimum, 90-day minimum storage duration per object). Keep **Cloudflare Free** for DNS/proxy/WAF/TLS only; Cloudflare R2 is not the originals store in this locked architecture.
- **Integration gate (PENDING):** validate ResourceSpace 11 originals in Wasabi (community `s3_storage` plugin adapted for RS 11, official `s3fs` mount, or approved equivalent) with **previews local on the DO block volume** before migration. Full checklist, commands and evidence template: [`deploy/STORAGE_GATE.md`](../deploy/STORAGE_GATE.md). Status: **PENDING — staging validation required (not executed locally)**. If the gate fails, STOP and record an approved fallback decision (§4); never silently switch architecture.
- **Preview/cache disk:** **DO Block Storage 1.5 TB** (~$154/mo) attached to the main droplet for previews/renditions/temp/cache (regenerable; excluded from offsite backup).
- **Offsite backup:** **Backblaze B2** (~$83/mo for 12 TB; ~$76 for 11 TB) + encrypted nightly DB dumps; Wasabi→B2 append-only checksum copy (`scripts/backup.sh`, no deletes); previews excluded.
- **Estimated total:** **~$753–$763/mo** with $0–$10 monitoring, i.e. **~$750–$770/mo** (about **HK$5,860–$6,000/mo**).
- **Why not switch compute now:** DO account/stack is already known and supports the 10 users; switching compute saves roughly $50–$100/mo but adds a new provider/order process and transfer/volume unknowns. **After the pilot**, benchmark **Hetzner Cloud Singapore CPX62** (16 vCPU/32 GB/640 GB NVMe, €172.49/mo ≈ $204) and **OVHcloud Public Cloud Singapore b3-32** (8 vCPU/32 GB, ~S$190–224/mo ≈ $150–175) as main-droplet replacements; Hetzner first for price/performance/reputation, OVHcloud second for lowest possible compute cost (verify local storage/volume). Keep Wasabi + B2 regardless.
- **Dedicated server:** not chosen (hardware risk/physical single point); retained only as a cost benchmark (§4.2).
- **Single point of failure:** one cloud VM is still a logical single point, but the provider handles physical hardware; use automated snapshots, offsite DB/original backups, Compose/IaC and a tested restore runbook. True HA (second app node + load balancer + failover DB) is deferred unless uptime needs justify added cost.

## 1. Recommended architecture

### Compute — DigitalOcean Droplet (Singapore/SGP1), Linux Docker Compose

One primary production droplet runs ResourceSpace 11.x (Apache/PHP), MariaDB, `clip`, `faces`, `hmcc_workspace`, reverse proxy, and holds previews on its single-attach 1.5 TB DO block volume. **`hmcc-worker` placement/preview access is a pending Step E gate decision:** current worker code reads previews from local `HMCC_FILESTORE_PATH`; a worker placed on the separate Ollama droplet cannot mount this block volume, so that placement fails until an approved co-location/split/private-HTTP/object-preview path is chosen, implemented/adapted as needed and validated on production-like staging (`deploy/STORAGE_GATE.md` Step E; status PENDING). ~10 regular users is light web concurrency; 2–3 maintainers can operate the Compose host(s) with a runbook and automated backups.

- Plan for **8 vCPU / 32 GB General Purpose** (~$252/mo) for the full 12 TB library. At ~1M resources, MariaDB + face/CLIP vectors + workers need headroom.
- A **4 vCPU / 16 GB** droplet (~$126/mo) is enough for the 334-file demo/pilot and can be resized in place later. Start pilot here if useful; budget the 32 GB plan for full production.

### Preview / cache disk — DigitalOcean Block Storage volume

- Start with the **1.5 TB** attached volume for ResourceSpace previews/renditions, temporary files and safety headroom: 1 TiB ≈ **$102/mo**, 1.5 TiB ≈ **$154/mo**; each extra TB ≈ $102/mo.
- Rationale: sample filestore 4.1 GB vs. 3.8 GB originals (~8% preview overhead for JPG), but RAW/HEIC/video mix is unknown; budget 1.5 TiB for ~11–12 TB originals and expand if needed. Previews are regenerable and excluded from offsite backup. The production gate verifies previews remain on this local block volume while originals live in Wasabi.
- Keep MariaDB on the droplet's local NVMe SSD. At the upper file-count estimate the DB may exceed the included 100 GB boot SSD; monitor and, if needed, choose a larger local boot disk (v5 configurable Droplet) or a separate local-SSD DB plan. Do not put the hot DB on network block storage without testing. Measure DB/vector/preview disk during the storage gate (§5).

### Originals — Wasabi Hot Cloud Storage Singapore, private bucket

- **~12 TB budget** at **$7.99/TB-mo**: 11 TB ≈ **$88/mo**; 12 TB ≈ **$96/mo**. S3-compatible, Singapore region/endpoint (`https://s3.ap-southeast-1.wasabisys.com`), private bucket, TLS only, no public CORS needed. **1 TB monthly minimum** and **90-day minimum storage duration per object** (early deletes are billed for the remaining days — relevant to quarantine deletes and retention); no egress/API fees within fair use (monthly egress ≤ stored volume). Pricing checked 2026-12-18/19.
- **Access model:** separate least-privilege keys: a read/write/delete app key for ResourceSpace on the originals bucket/prefix, and a **read-only worker key** (ListBucket/GetObject only) for `hmcc-worker`; the backup job uses a read-only rclone key. Keys are stored only in mode-600 host/env files, never in git, logs or evidence; evidence records key IDs only.
- **ResourceSpace 11 integration gate:** ResourceSpace **has no native S3 originals driver**. The **official Knowledge Base route is `s3fs`** (FUSE mount) and the **community `s3_storage` plugin** (built for ResourceSpace 9.6, last updated 2022; keeps originals in S3 and previews locally) must be **validated and adapted for ResourceSpace 11** on staging. ResourceSpace 11 uses `include/boot.php` and `ps_query()`/`ps_value()`; legacy `sql_query()` / `include/general.php` are gone, and the demo has **no AWS SDK and no `s3_storage` plugin installed**. Core files and official plugins must not be modified; any plugin adaptation is tracked as a reviewable plugin-only patch/config. Staging must also verify the worker's S3 key mapping (worker `S3Storage._original_key` vs plugin key layout; current worker DB metadata does not include `s3_key`) and the worker's boto3 region configuration against Wasabi Singapore.
- **Gate status: PENDING — staging validation required (not executed locally).** Complete [`deploy/STORAGE_GATE.md`](../deploy/STORAGE_GATE.md) (bucket/key setup, RS 11 staging stack, JPG/HEIC/RAW/MP4 upload/preview/download, **worker placement/preview-access path (separate Ollama worker droplet cannot mount the single-attach block preview volume; Step E W1–W4 decision)**, worker read-only access and analysis, quarantine delete, Wasabi→B2 backup/restore, 11 TB sizing/latency, Cloudflare upload path, security/licensing/PDPO) and attach evidence before migrating 11 TB. **If the gate fails, STOP migration and record an approved fallback decision (§4) — never silently switch storage architecture.**
- **Fallback if S3 originals integration fails:** DO block-storage fallback or dedicated server benchmark (§4); both require a documented, approved decision and architecture update.
- **Do not use DO block storage for 11 TB originals** unless forced: 11 TiB × $0.10/GiB ≈ **$1,126/mo** just for primary storage, plus backup (see §4.1).
- **Not chosen for originals:** Cloudflare R2 is no longer the primary originals store; Cloudflare remains DNS/proxy/WAF/TLS. DO Spaces/other S3 providers remain benchmarks; a switch would require an approved decision and re-running the storage gate for that provider.

### Offsite backup — Backblaze B2

- B2 **$6.95/TB/mo**, first 10 GB free, free API calls, egress free up to 3× stored monthly: 11 TB ≈ **$76/mo**, 12 TB ≈ **$83/mo**.
- Back up **Wasabi originals** (`rclone copy --checksum`, append/update only, **no deletes**) + nightly encrypted MariaDB dumps (`mysqldump --single-transaction --routines --events --triggers`, gzip + `age`) + configuration/plugin code. Exclude previews (regenerable). Separate provider for 3-2-1.
- B2 is US/EU only: confirm cross-border personal-data/PDPO handling and test restore time/cost. Restore drills: `scripts/restore_smoke.sh` for the encrypted DB into a temporary DB, plus Wasabi/B2→fresh MinIO or separate Wasabi test-bucket restore verification (§5, `deploy/STORAGE_GATE.md` Step G) and a quarterly restore test. B2 retains historical copies after Wasabi deletes by design; B2 deletions are a deliberate lifecycle/retention action.

### Action AI — local Ollama only, self-hosted

- **No OpenAI, Workers AI, or external AI provider.** Worker sends previews/frames only to local Ollama; no media leaves church-controlled DO/Wasabi/B2 infrastructure.
- Recommended: **separate DigitalOcean Memory-Optimized CPU droplet, 4 vCPU / 32 GB (~$168/mo)** running local Ollama (and potentially action-worker processing). Keeps Ollama CPU/RAM contention off the main app/MariaDB droplet; 32 GB gives headroom for a 7B-class quantized vision model, model loading and concurrent requests. **Worker preview-access caveat (PENDING gate decision):** this separate droplet cannot mount the main droplet's single-attach DO block volume, while current `hmcc-worker` reads previews from local filestore. Resolve/approve/implement/validate the worker placement or preview-access path in `deploy/STORAGE_GATE.md` Step E (for example run the worker on the main app droplet while Ollama remains on this separate droplet, split worker roles, add authenticated private HTTP preview fetch, or approve an object-storage preview cache) before sign-off; do not silently change the locked architecture.
  - A smaller **4 vCPU / 16 GB (~$126/mo)** may work for a smaller 3B–7B quantized model; benchmark memory/throughput before production. Colocating Ollama on the main 32 GB droplet saves $168/mo but risks slowing review/upload/DB during inference; not recommended for 10 regular users without benchmark.
  - CPU vision inference is slow (seconds per image, more for a 12-frame video). Action suggestions are queued post-finalization and never block library visibility, so overnight processing may be acceptable. Pilot must measure throughput/model choice (e.g. 3B vs 7B VLM) before production; if accepted monthly volume outpaces CPU, options are adding vCPUs or occasional local GPU batch.
  - Privacy-preserving GPU burst: DigitalOcean on-demand RTX 4000 Ada GPU droplet **$0.76/GPU-hour** (~$38 for 50 h, ~$152 for 200 h) for large initial backfill or backlog; still local/private; shut it down after batch. Do not run a GPU 24/7 at ~$555/mo without justification.
- Face detection / CLIP embeddings / blur/QC metrics run on existing CPU sidecars on the main droplet; `hmcc-worker` placement/preview access is subject to the pending Step E decision above. No additional API or GPU cost required for normal monthly volume. Initial 11 TB backfill (faces, CLIP, clustering) can take days–weeks; run throttled/off-peak or use local GPU burst.
- Action model remains assistive; all suggestions pending human approval (no auto-published tags). **Face model licensing gate** (InsightFace `buffalo_l`: Montala support/hosting contract or commercial license) still applies; keep face features disabled in production until cleared.

### Edge / DNS / WAF — Cloudflare Free

- Cloudflare DNS + proxy/WAF/CDN: **$0** (Pro ~$25/mo optional). TLS via Let's Encrypt/origin certificate; use Full (strict) TLS on proxied hostnames; restrict origin firewall to Cloudflare/proxy or use Cloudflare Tunnel.
- **Upload limit caveat:** Cloudflare Free/Pro proxy request-body limit (~100 MB) may block large RAW/video uploads. Plan and validate a direct/DNS-only upload hostname (separate limited-purpose vhost with origin firewall allow-list) or resumable/chunked uploads; keep the main app behind Cloudflare. Test during the storage gate (`deploy/STORAGE_GATE.md` Step I).
- **Railway:** not suitable for primary DAM. Volume limits (~1 TB on Pro / 5 TB Enterprise) and $0.15/GB-mo, plus $0.05/GB egress and CPU/RAM rates ($20/vCPU, $10/GB-mo), make 11 TB impractical/expensive. Keep Railway only for a small dev/staging helper if desired; no production dependency needed.
- **Cloudflare Workers AI is banned under the privacy constraint** (external AI). Cloudflare is still valuable for DNS/WAF/CDN/proxy.

## 2. Estimated monthly cost (privacy-first, local AI only)

Assumptions: ~11 TB originals today, budget ~12 TB with growth; 1.5 TB local preview/cache volume; 12 TB B2 backup; 10 regular users; no external AI spend; Wasabi Singapore and B2 list prices checked 2026-12-18/19.

| Item | Est. monthly USD | Annual USD |
| --- | ---: | ---: |
| DigitalOcean Droplet 8 vCPU / 32 GB (app + DB + CLIP/faces + previews/root; `hmcc-worker` placement gate Step E) | $252 | $3,024 |
| DigitalOcean Block Storage 1.5 TB for previews/cache (1 TiB $102, 1.5 TiB ~$154) | $154 | $1,848 |
| Wasabi Hot Cloud Storage Singapore originals ~12 TB (11 TB ≈ $88; $7.99/TB-mo; 90-day min) | $96 | $1,152 |
| Backblaze B2 offsite backup ~12 TB (11 TB ≈ $76; $6.95/TB-mo) | $83 | $996 |
| Separate local Ollama CPU worker 4 vCPU / 32 GB (Ollama; worker placement/preview access PENDING Step E) | $168 | $2,016 |
| Cloudflare DNS/proxy/WAF (Free) | $0 | $0 |
| Monitoring/uptime alerts (free tiers; optional paid) | $0–10 | $0–120 |
| **Total steady state** | **~$753–$763/mo (~$750–$770/mo incl. rounding)** | **~$9,036–$9,156/yr** |
| In HKD (×7.8) | **~HK$5,870–$5,950/mo (~HK$5,860–$6,000/mo)** | **~HK$70,500–$71,400/yr** |

Notes:
- 11 TB without growth (Wasabi $88, B2 $76) instead of 12 TB reduces total by ~$15/mo to ~$738–$748/mo.
- Growth is small: 1–2 GB+/month adds only ~24 GB/year (~$1–2/mo storage); Wasabi/B2 1 TB minimum and Wasabi 90-day minimum storage duration apply (early deletes billed for remaining days).
- Lean pilot (4 vCPU/16 GB main $126, 1 TB volume $102, Wasabi ~12 TB $96, B2 ~12 TB $83, Ollama on 4/16 worker $126, Cloudflare $0) ≈ **$533/mo** (+$0–$10 monitoring); production should budget the 32 GB setup and adjust after benchmark.
- Potential extra costs: additional preview volume (~$102/mo per TB); larger local DB disk if 1M-resource database exceeds 100 GB; optional Cloudflare Pro ($25/mo) or paid monitoring; local GPU batch hours ($0.76/hr) if needed for backfill; VAT/tax; egress/transfer beyond included/fair-use allowances.
- One-time migration: a temporary DO droplet/rclone VM copying 11 TB Google Drive → Wasabi (~$10–50 one-time, data transfer/time dependent) plus optional local GPU batch ($38–152 for 50–200 h); Google Workspace/Drive storage stays paid until migration is verified. Backfill runs on existing compute (no per-call AI fees). Migration time is estimated from measured staging throughput in `deploy/STORAGE_GATE.md` Step H.
- Wasabi/B2 backup sync runs from the main droplet via `scripts/backup.sh` (rclone checksum copy + encrypted DB dump); no separate backup VM cost in the table.

## 3. Sizing assumptions without file counts

Exact inventory unavailable, so size from ~11 TB (budget 12 TB) and sample average (~11.4 MB/file for 334 sample files → rough upper bound ~1 million files; larger RAW/HEIC/video could mean 300k–800k files). Plan for the upper range:

- Main droplet 32 GB RAM / 8 vCPU, with 1.5 TB preview volume (expandable).
- MariaDB schema/metadata, ~5–7M face embeddings (if ~1M images), CLIP vectors, audit/job tables: likely tens of GB (possibly >100 GB with indexes); monitor DB disk during migration and resize boot disk/DB plan before full backfill. Measure during the storage gate/production-like staging.
- Preview overhead estimated ~8% from JPG sample; budget 1.5 TB local volume for 11–12 TB originals due to unknown RAW/HEIC/video mix. Expand on measurement; previews stay on DO block storage, not Wasabi.
- Wasabi originals: ~11 TB now / ~12 TB budget; single objects/multipart thresholds, latency and 11 TB upload time budget must be measured in the storage gate (`deploy/STORAGE_GATE.md` Step H). B2 backup: ~12 TB budget; nightly DB dumps + append-only originals copy; restore drills quarterly.
- 10 regular users add negligible compute/licensing cost; ResourceSpace self-hosted has no per-user fee. 2–3 maintainers run a single Docker Compose host with a written runbook, automated nightly DB dumps and Wasabi→B2 sync, alerts and quarterly restore test.
- Trimming duplicates may reduce future storage but is not counted in initial budget; migration imports full 11 TB first, culling can reclaim later after approved purge (note Wasabi 90-day minimum duration and B2 backup retention; B2 deletion is deliberate).

## 4. Fallback benchmark and dedicated-server alternative

There are two different fallbacks; they should not be confused, and **neither is automatically chosen**. If the production storage gate (`deploy/STORAGE_GATE.md`) fails, **stop migration and record an approved fallback decision** with updated architecture/cost before any switch.

### 4.1 DO block-storage fallback (if Wasabi/S3 integration fails but staying on DigitalOcean)

ResourceSpace stores all files (originals + previews) on attached block storage instead of S3/Wasabi:

- 11 TiB DO Block Storage at $0.10/GiB-mo ≈ **$1,126/mo** just for originals.
- Add main droplet $252 + 1.5 TB preview/headroom volume ~$154 + Ollama worker $168 + B2 backup ~$83 + monitoring → roughly **$1,780–$1,800/mo** (~$1,700–$1,900/mo budget depending on volume layout/headroom). This is technically simple/native (no S3 adapter gate) but expensive and removes Wasabi; not recommended unless S3 integration is unworkable and dedicated server is rejected. Requires explicit approval and architecture doc update.

### 4.2 Dedicated bare-metal server alternative (the ~$350–400/mo benchmark)

This is a completely different host, not an add-on to DO: rent one physical server in a European data centre and run the **entire** ResourceSpace stack and local Ollama on it using its internal disks. No Wasabi/S3 integration is needed; originals and previews live on local disks. The cost estimate below is the "dedicated-server alternative" benchmark.

**Example tested in market data (prices Dec 2026, excl. VAT; Hong Kong customers outside the EU generally pay no EU VAT, confirm at order):**

| Item | Details | Price |
| --- | --- | ---: |
| Hetzner **SX65-1** dedicated root server | AMD Ryzen 7 3700X (8 cores/16 threads), **64 GB DDR4 ECC**, 2× 1 TB NVMe + 4× 22 TB SATA Enterprise HDD, 1 Gbit/s unmetered, IPv4+IPv6, full root | **€274/mo ≈ US$324/mo** + one-time €134 (~$159) setup |
| Option: **SX65-3** | Same hardware with **128 GB DDR4 ECC** (better for MariaDB + local Ollama in one machine) | **€294/mo** (~US$348/mo) + ~€144 setup (verify configurator) |
| Hetzner **Storage Box BX41** | 20 TB backup space, unlimited traffic, 40 snapshots, SFTP/Borg/restic/rsync (not S3) | **€40.60/mo ≈ US$48/mo** |
| Cloudflare DNS/proxy/WAF | Optional CDN/edge caching; no Wasabi needed | $0 |
| **Total (SX65-1 + BX41)** | | **~€315/mo ≈ US$372/mo (~HK$2,900/mo)** |
| **Total (128 GB SX65-3 + BX41)** | | **~€335/mo ≈ US$396/mo (~HK$3,090/mo)** |
| Optional third copy | Backblaze B2 ~11 TB if not keeping Google Drive/another copy | +~$76/mo |
| One-time setup | Server setup fee (not Storage Box) | ~€134–144 + possible identity/payment verification |

**What runs on the dedicated box:**

- Linux (Debian/Ubuntu) with Docker Compose: ResourceSpace 11.x, MariaDB, `clip`, `faces`, `hmcc_workspace`, `hmcc-worker`, and local Ollama all on the same machine.
- 2× 1 TB NVMe in RAID1 for OS, MariaDB, containers and model weights; 4× 22 TB HDD in RAIDZ1/RAID6 or RAID10 for originals/previews (with 4×22 TB, RAIDZ1 ~60 TB usable; RAID10 ~44 TB usable — far beyond the 11 TB current need, with room for growth).
- 64 GB RAM works; the 128 GB SX65-3 option is only ~€20/mo more and leaves comfortable room for DB cache + local vision model. 8 cores are shared by app/DB/Ollama — offline action batches can run overnight; CPU inference is slower than GPU, same caveat as the DO Ollama worker.
- Nightly encrypted backup (Borg/restic) of originals, DB dumps and config to the 20 TB Storage Box; Storage Box is same-provider/EU, so for true 3-2-1 add Backblaze B2 or keep Google Drive read-only during/after migration. Test restore to a fresh disk/stack.
- Unmetered 1 Gbit/s server network; Hong Kong users will have ~200–350 ms latency to Germany/Finland, so the UI and large RAW/video uploads will feel slower than Singapore. Cloudflare can cache static/public assets, but authenticated app traffic still goes to the EU origin.

**Tradeoffs versus the locked DO + Wasabi architecture (~$753–$763/mo):**

- Saves roughly **$350–$390/mo (~HK$2,700–$3,050/mo)** before optional B2/third copy and preview-volume differences, and removes the S3-adapter technical gate and 11 TB object-storage dependency.
- Requires a **new Hetzner account** (outside your current DO/Cloudflare accounts), identity/order verification, and EU data residency (PDPO cross-border check applies just as with Wasabi Singapore/B2).
- One physical server is a single point of failure: RAID protects disks, backups protect data, but a mainboard/CPU/power failure means downtime while Hetzner repairs/replaces hardware or you restore on another server. The 2–3 maintainers take on OS patching, RAID/ZFS monitoring, backup verification and incident recovery. Hetzner is unmanaged; no managed database or app support.
- Location is Germany/Finland only; latency to Hong Kong is higher. Verify current stock/order eligibility and VAT treatment at checkout.

### 4.3 Hybrid

Keep Wasabi originals + B2 backup on the DO stack as the locked design, with a dedicated server considered only if the storage gate or local-Ollama throughput benchmark makes the cloud architecture unacceptable; if so, record an explicit decision and new cost/risk analysis rather than partially switching components silently. A small cloud edge cache for public share pages can be added without changing originals storage.

### 4.4 Cheaper cloud-only alternatives (no dedicated hardware)

The dedicated server is **not chosen** because it requires owning hardware risk and is a physical single point of failure. Cloud-only alternatives can still reduce cost substantially while leaving hardware management to a provider.

#### Cheaper/alternative object storage (benchmarks around the locked Wasabi SG)

| Provider / region | Price for ~12 TB | Terms / caveats |
| --- | ---: | --- |
| **Wasabi Hot Cloud Storage, Singapore (LOCKED originals)** | **~$96/mo** ($7.99/TB-mo; 11 TB ≈ $88) | S3-compatible; no egress or API fees within fair use (monthly egress ≤ stored volume); 1 TB monthly minimum; **90-day minimum storage duration** per object (early deletes billed for remaining days); good for a stable media archive; requires ResourceSpace 11 S3 integration gate |
| **OVHcloud Object Storage, Singapore (1-AZ Standard)** | **~€85–100/mo** (€0.0071/GB-mo; ~€87 for 12 TB) | S3-compatible; no egress/API fees; no minimum storage duration; 1-AZ SLA 99.9% (3-AZ at €0.014/GB-mo ~€170/mo, SLA 99.99%); alternative benchmark requiring the same ResourceSpace S3 gate and approved decision |
| **Hetzner Object Storage (EU)** | ~€6.49 base + extra TB hours (roughly €70+/mo for 12 TB) | Very cheap, no egress/API fees; EU only, higher latency from HK; not available in Hetzner Singapore |
| **Vultr Object Storage (SGP)** | 12 TB ≈ $216/mo at $18/TB standard | S3-compatible, 1 TB bandwidth included then $0.01/GB; not cheaper than Wasabi/OVH at this scale |
| **Backblaze B2** | 12 TB ≈ $83/mo | Cheapest, but no APAC region; best kept as the offsite backup copy rather than primary |

Switching only the primary bucket from Wasabi SG (~$96/mo for 12 TB) to another provider would require an approved architecture change and re-running `deploy/STORAGE_GATE.md`; it is not a fallback to apply silently. The ResourceSpace S3-adapter validation gate applies to any S3-compatible provider.

#### Cheaper cloud compute (Singapore/APAC VMs as alternatives to DO Droplet)

| Provider | Example 8 vCPU / 32 GB instance | Indicative compute cost | Notes |
| --- | --- | ---: | --- |
| **Hetzner Cloud Singapore** | CPX62: 16 vCPU (shared) / 32 GB / 640 GB NVMe | **€172.49/mo (~US$204)** | Strong value; 0.5 TB egress included then €7.40/TB; APAC pricing higher than EU; attach volume for previews; Cloud volumes/backups extra |
| **Vultr (Singapore/Tokyo)** | High Frequency 8 vCPU / 32 GB / 512 GB NVMe | ~$192/mo (check current regional pricing) | 6–7 TB transfer included; block storage/backups extra; S3 object storage is not the cheapest here |
| **OVHcloud Public Cloud Singapore** | b3-32: 8 vCPU / 32 GB local storage | ~S$190–224/mo (≈US$150–175) depending on commitment/on-demand | Local storage size/volume pricing needs checkout verification; OVHcloud Object Storage SG in same ecosystem; strong APAC latency |
| **DigitalOcean (current, LOCKED)** | 8 vCPU / 32 GB General Purpose | $252/mo | Known quantity/account; simplest migration; 1.5 TB block preview volume ~$154/mo |

A fully cloud-only optimized stack could use an APAC cloud VM (Hetzner SG / Vultr / OVHcloud to be benchmarked) for app+DB+sidecars and a smaller worker VM for local Ollama; Wasabi SG or OVHcloud Object Storage SG for originals (~$85–100/mo for 12 TB); Backblaze B2 offsite backup (~$83/mo); Cloudflare Free DNS/proxy/WAF ($0); local Ollama worker cloud VM e.g. 4 vCPU / 16–32 GB (~$95–170/mo depending on provider); plus ~1 TB preview volume where not included. Rough revised estimate roughly **$520–$660/mo** once preview volume is added, before pilot verification and storage-gate re-validation; exact totals depend on preview volume/transfer and provider checkout prices. Not chosen for launch (keep DO account/known stack). The same ResourceSpace storage gate and worker placement/preview-access Step E decision apply.

**Single-point-of-failure reality:** every single cloud VM (like the DO droplet) still has a logical single point of failure even though the provider handles physical hardware. Mitigation for a 2–3 person team is automated snapshots/backups, infrastructure-as-code/compose for fast redeploy, and tested restore, not zero-downtime. If true high availability is required later, add a second app instance + load balancer + managed/failover DB (or scheduled active-passive), which costs materially more; 10 regular users generally do not justify that in v1.

## 5. Risks/gates before production

1. **Wasabi originals + ResourceSpace 11 storage gate — status PENDING — staging validation required (not executed locally).** Prove S3-backed originals on production-like staging with previews local on the DO block volume, byte-identical downloads, **worker placement/preview-access decision/validation on the production-like two-droplet topology (E0/B3; separate Ollama worker droplet cannot mount the single-attach block preview volume)**, quarantine delete cleanup, Wasabi→B2 backup and B2→fresh MinIO/separate bucket restore, 11 TB sizing/latency/multipart and Cloudflare large-upload path. Full checklist/scripts/evidence: [`deploy/STORAGE_GATE.md`](../deploy/STORAGE_GATE.md); validator: `deploy/scripts/validate_object_storage.php`. Do not migrate the 11 TB library before this gate passes. If it fails, STOP and record an approved fallback decision (§4) — do not silently switch architecture.
2. Benchmark local Ollama vision model RAM/CPU throughput on a representative set; decide 3B vs 7B model and whether separate 32 GB CPU worker is sufficient or local GPU batch is needed for backlog/backfill.
3. Confirm Cloudflare upload path for large RAW/video files (direct/DNS-only upload hostname and/or chunked/resumable upload) and validate WAF/TLS/origin firewall; the Free proxy body limit is ~100 MB.
4. Test B2 backup/restore of originals + DB dumps into fresh MinIO/separate Wasabi test bucket and a fresh stack; verify retention/RPO/RTO; schedule quarterly restore drills.
5. Confirm data residency/cross-border PDPO position for Wasabi Singapore originals and Backblaze B2 US/EU backup; all AI stays local and no external AI provider is used.
6. Face model license gate (Montala support/hosting contract or commercial InsightFace license) before enabling face features in production.
7. Migration pilot with a small event and then batched full import; verify previews for HEIC/RAW/video and duplicate trimming does not compromise originals (SD cards/Drive retained read-only until verified); record key mapping/patch/config in gate evidence.
8. **Worker placement/preview-access gate — status PENDING — staging validation required (not executed locally):** the locked main app droplet holds previews on its single-attach DO block volume; the separate 4 vCPU / 32 GB Ollama worker droplet cannot mount it, and current `hmcc-worker` assumes local preview filestore. Resolve, approve, implement/adapt if required, and validate a production-topology preview-access path in `deploy/STORAGE_GATE.md` Step E (W1 co-located worker on app droplet with remote Ollama, W2 split roles, W3 authenticated private HTTP preview fetch, or W4 approved object preview cache) before sign-off. W2/W3/W4 code changes outside Task 15 are gate blockers/PENDING until implemented/reviewed/tested; do not silently change the locked architecture.

## 6. Managed-cloud-only options (preference: no OS updates, backup tests, or incident recovery)

The DigitalOcean Droplet + Wasabi + B2 + local Ollama architecture (~$753–$763/mo) is **IaaS for the app server**: the 2–3 maintainers still own OS patching, Docker/app image updates, backup verification and incident recovery. If fully managed operations are required, the options checked are:

| Option | What is managed | 12 TB fit / cost (Dec 2026) | Key blocker |
| --- | --- | --- | --- |
| **Montala ResourceSpace Cloud** (official vendor) | App, OS, upgrades, backups, monitoring, support; AI plugins included; UK data centres | Published plan data: Business £9,560/yr includes 3 TB; Enterprise £16,910/yr includes 8 TB; extra TB ≈ £1,440/yr. 11 TB derived ≈ **£21,000/yr ≈ £1,750/mo (~US$2,200–2,300/mo)**; quote required | Likely cannot deploy our custom `hmcc_workspace` worker container + local Ollama setup; vendor AI may use external providers unless negotiated; far more expensive; validate its storage/privacy model |
| **Stellar Hosted ResourceSpace** (managed EU, Amsterdam) | App, OS, upgrades, daily backups, monitoring, TLS; custom plugins allowed on Premium/Custom | Custom base €149/mo (3 CPU/6GB/200GB); extra 100GB storage €25/mo → 12 TB ≈ **€3,100/mo (~US$3,600/mo)** before extra CPU/RAM/custom worker; quote required | Storage add-on very expensive at 12 TB; local Ollama worker/custom container not standard; need custom/BYOC quote |
| **DigitalOcean App Platform + Managed MySQL** | Fully managed app containers + OS/DB patching/backups (DB) | App Platform has no persistent volumes, local FS 4 GiB ephemeral; app 8 vCPU/32GB $392/mo + managed MySQL ~$61/mo + Wasabi originals ~$96 + B2 backup ~$83 + separate Ollama worker ~$168 → **~$800/mo before preview storage/redesign** | Requires redesigning ResourceSpace/storage so previews persist outside ephemeral local FS (the local-preview architecture does not fit); not drop-in; Ollama worker still a VM/container needing OS management; Wasabi integration gate still applies to app platform |
| **Railway** (managed app + managed MySQL) | App/DB container OS/patching; optional backup schedules/PITR | Pro volume cap ~1 TB at $0.15/GB-mo; 1.5 TB previews would exceed; compute 8 vCPU/32GB ≈ $480/mo, plus DB, Wasabi ~$96, Ollama worker → likely **$1,100–$1,500/mo+** (volume limits/egress; local Ollama expensive/managed constraints) | Volume limit/price; local Ollama on managed compute expensive; Wasabi integration/backup still owner-run; not cheaper |
| **Other managed PHP/container PaaS** (Wodby, Hostim, Platform.sh, Render, etc.) | Varies; usually app runtime/K8s managed, DB/volume backups extra | No verified turnkey fit for Docker Compose + 1.5 TB persistent previews + local Ollama + Wasabi originals at lower cost; would require quotes/POCs | Persistent local previews and local VLM worker are unusual for cheap PaaS; not proven cheaper or lower responsibility |
| **DO Droplet + DO Managed MySQL** (semi-managed) | DB backups/patching/failover; app droplet still IaaS | Main droplet $252 + block previews $154 + Wasabi ~$96 + B2 ~$83 + Ollama droplet $168 + Managed MySQL 4GiB ~$61 ≈ **~$814–$824/mo** (similar cost to locked IaaS) | Still own OS updates, app/plugin/integration upgrades, originals backup verification and incident recovery on app/Ollama servers |
| **Hetzner dedicated** (unmanaged, benchmark) | Hardware/network only | ~$372–$396/mo | You own OS/backups/repairs/incident recovery — opposite of preference |

### Conclusion for managed-only preference

- **No cheaper fully managed cloud option was found** for a custom ResourceSpace + local Ollama deployment holding ~11–12 TB. Fully managed ResourceSpace hosting costs roughly **$2,200–$3,600/mo** at 11–12 TB and may not permit our custom worker/local Ollama stack; managed app platforms either lack persistent storage for ResourceSpace previews/filestore or cost more than the DO droplet setup while still leaving Wasabi integration, backup/restore verification and the Ollama worker partly unmanaged.
- If zero-ops is a hard requirement, the realistic routes are: (a) get custom quotes from Montala and Stellar Hosted explicitly asking whether they support our custom plugin, a local/self-hosted Ollama worker (or bring-your-own cloud/Kubernetes), and ~12 TB external/object storage billing; or (b) accept a **minimal-ops** DO architecture: keep the droplet + Wasabi + B2 + Ollama, add **DO Managed MySQL** (DB backups/patching/failover), use unattended OS security updates, script nightly Wasabi→B2 sync and health alerts, and pay a ResourceSpace/sysadmin consultant for scheduled maintenance/restore checks. This keeps cost near **~$814–$830/mo** but does not eliminate all maintainer responsibility and still requires the storage gate.
- If budget is the hard constraint and managed-only is preferred, use Montala/Stellar hosted for the **current** library without custom local AI (or ask vendors to support the plugin), but neither is cheaper than the DO + Wasabi plan at 11–12 TB.

## 7. Related documents and scripts

- Production storage gate/checklist/evidence: [`deploy/STORAGE_GATE.md`](../deploy/STORAGE_GATE.md) (status **PENDING — staging validation required (not executed locally)**)
- S3-compatible validator: `deploy/scripts/validate_object_storage.php`
- Operations runbook: [`docs/operations-runbook.md`](operations-runbook.md)
- Deployment notes: [`deploy/README.md`](../deploy/README.md)
- Backups/restore: `scripts/backup.sh`, `scripts/restore_smoke.sh`
