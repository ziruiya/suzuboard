# Domain pool — how to run the integrated engine (E2E wiring)

Scope: S2 registry + per-label DNS writer + issuance/retirement/breaker/
replenishment drills, wired end to end against the isolated test domain
`ziruiceshi.xyz` (CF zone 50ee5b0b95893f676fff0f3617fd325d) and the Bunny
test Pull Zone 7229924 (`s3-wildcard-test-20261219.b-cdn.net`). Production
zones, the production database and r8 are never touched by this wiring.

## Runtime (UMIDORI, /root/pool-work, branch pool-registry-s2-20261219)

- `.env` (not committed): sqlite file DB `database/pool-e2e.sqlite`,
  array cache/session, sync queue. Create it from `.env.example`, set
  `DB_CONNECTION=sqlite` and `DB_DATABASE=/root/pool-work/database/pool-e2e.sqlite`.
- Apply only the pool migration:
  `php artisan migrate --path=database/migrations/2026_12_19_000001_create_pool_registry_tables.php`
- `vendor/` is a copy of a sibling Xboard checkout's vendor (same
  composer.lock); `php vendor/bin/phpunit tests/Feature/Pool/` runs the
  registry + E2E drill suites.

## Commands

- `php artisan pool:mint <domain> --count=N` — mint N labels into RESERVE
  (12-char base32, verdict spec) and print them.
- `php artisan pool:labels-export <domain> <file.json>` — export labels
  for the DNS writer.
- `tools/pool_dns_provision.py write --labels <file.json> --zone-id <cf-zone> --target s3-wildcard-test-20261219.b-cdn.net --out refs.json`
  — one individual CNAME per label via the Cloudflare API (credential:
  `POOL_CF_API_TOKEN` env, or the registered custom.cloudflare connector
  surrogate when run on the Muse VM). No wildcard DNS is ever written.
- `tools/pool_dns_provision.py verify --labels <file.json> --zone-id <id> --expect-absent <random.fqdn>`
  — zone readback + public DoH resolution readback; unregistered names
  return an empty answer (CF returns NOERROR with no records, the
  functional equivalent of NXDOMAIN for resolvers).
- `php artisan pool:labels-import-refs <refs.json>` — store `cf:<id>`
  record refs back into `pool_labels.dns_record_ref`.
- `php artisan pool:cohort --size=14 --base=900001` — create a fictional
  cohort and read back its primary name + URL via PoolIssuanceGuard.
- `php artisan pool:inject <fqdn> --verdict=CONFIRMED --rounds=2` —
  inject simulated sentinel rounds; prints ingest result, label state,
  guard before/after and the final round's wall-clock ms.
  `--verdict=ANOMALOUS` records anomaly signals (B3 input);
  `--offset-min=11` timestamps signals outside the 10-minute B3 window.
- `php artisan pool:breakers` / `pool:breaker-release <id>` — breaker
  readback and manual release (the freeze-to-manual path).
- `php artisan pool:replenish` — water-level evaluation for all domains
  (auto-mint back to target when a domain's reserve is < 6 or < 20% of
  in-service).
- `php artisan pool:status` — per-domain per-state counts.

## Wiring notes

- Minting goes through `ReplenishmentService::forceMint()` (batch
  bookkeeping shared with the scheduled replenishment path); the
  registry's `DnsProvisioner` boundary stays the seam for the panel-side
  provisioner, while the live CF writes for the pool are performed by
  `tools/pool_dns_provision.py` because the Cloudflare credential is held
  by the connector on the Muse VM, not on UMIDORI.
- Retirement, breakers and issuance all run through the S2 services
  (`SentinelSignalIngestor`, `RetirementService`, `CircuitBreakerService`,
  `PoolIssuanceGuard`); the artisan commands are thin drivers.
