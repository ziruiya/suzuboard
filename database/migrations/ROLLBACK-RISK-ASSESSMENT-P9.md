# FIX-P9 stock assessment - "down() deletes data this migration did not create"

Date: 2026-12-20. Scope: every downgraded migration item in the
2026-12-18 full-code audit verification slices V6/V7
(`p1-verification.md`, fid families F-D-01..F-D-04): 59 unique fids
graded P2/P3 after verification. Retained-P1 migration items
(F-D-01-53/54/55/61, F-D-03-49, F-D-04-44) belong to FIX-P7 and are out
of scope here; F-D-04-85 was graded "not a defect" and is excluded.

Method: candidates for the target class were selected three ways and
each was re-read in the current source, line by line:

1. every `->delete()` call in `database/migrations/` (repo-wide grep -
   exactly three files contain one);
2. every cross-migration drop named in a J2 exemption note or in the
   verification evidence (exactly one: `v2_settings`);
3. every up()/down() guard asymmetry (guarded `up()`, unconditional
   `down()`) named in the verification evidence.

That produced 8 in-depth items (7 with fids, 1 found by the sweep).
The remaining 52 fids are registered in summary in section 3 with the
reason each is **not** in the target class. No executed migration file
was modified by this batch.

## 1. True risks (5)

### T1 - F-D-03-20 - `2026_11_27_000002_add_receipt_hash_to_suzu_traffic_batches.php`
**True risk, row deletion.** `down()` line 18 runs
`DB::table('suzu_traffic_batches')->where('processor', 'batch_receipt')->delete()`
before dropping the `receipt_hash` column. The table was created by
`2026_11_25_000004`, not by this migration (its `up()` only adds the
column), and the deleted rows are runtime dedup-ledger rows written by
application code, not rows this migration inserted. The delete is
scoped by a runtime predicate, not by migration-owned keys - exactly
the pattern Rule 3 in README.md now forbids. It also escaped the J2
static guard, which did not scan query-builder `->delete()` calls;
the guard is extended by this batch (see section 4).
Disposition: executed migration - never rewritten. Operational rule:
**do not roll back this migration without first exporting the
`processor = 'batch_receipt'` rows** (or accepting the loss of those
dedup markers). No forward migration can change another migration's
`down()`; creating one anyway would be a no-op migration, so the
disposition is this registration plus the guard extension.

### T2 - F-D-01-22 - `2023_03_19_000000_create_v2_tables.php`
**True risk, cross-migration table drop.** `down()` line 493 drops
`v2_settings`, which is created by `2023_08_14_221234_create_v2_settings_table`
(line 16), not by this migration - the J2 exemption note on line 492
itself registers it as a cross-migration drop. Rolling this migration
back destroys the whole settings table owned by a later migration.
Disposition: executed migration - never rewritten. Operational rule:
**never roll back the 2023_03_19 batch on its own**; if a rollback to
before 2023_08_14 is ever required, export `v2_settings` first.
Prevention: README Rule 2 (ownership) for all new migrations.

### T3 - F-D-02-107 - `2026_11_25_000004_create_suzu_traffic_batches.php`
**True risk, conditional (guard asymmetry).** `up()` line 22 is
`hasTable`-guarded and skips creation when the table already exists;
`down()` lines 38-39 drop it unconditionally. If the table pre-dated
the migration (manually created, restored from backup, imported DB),
rollback deletes a dedup ledger this migration never created.
Disposition: executed migration - never rewritten. Operational rule:
before rolling back, confirm from the `migrations` table / deploy
history that this migration actually created the table; if it
pre-existed, rename-archive the table first, then roll back.
Prevention: README Rule 2 (guard symmetry).

### T4 - F-D-02-24 - `2026_03_28_161536_add_traffic_fields_to_servers.php`
**True risk, conditional (guard asymmetry, column level).** `up()`
adds `transfer_enable` / `u` / `d` to `v2_server` only when each column
is missing (`hasColumn` guards, lines 15/22/28); `down()` line 44
drops all three unconditionally. A pre-existing column (with real
traffic counters in `u`/`d`) would be destroyed by rollback even
though this migration never created it.
Disposition: as T3 - verify per-column ownership before rollback;
archive first if any column pre-existed. Prevention: README Rule 2.

### T5 - F-D-01-11 - `2019_12_14_000001_create_personal_access_tokens_table.php`
**True risk, conditional, low (guard asymmetry).** Same pattern as
T3: `up()` line 13 is `hasTable`-guarded, `down()` line 33 drops
unconditionally. `personal_access_tokens` is a stock Laravel/Sanctum
table, so pre-existence in an imported database is a realistic case.
Disposition: as T3. Prevention: README Rule 2.

## 2. Evaluated, not true risks (3)

### N1 - F-D-02-82 - `2026_11_24_000003_enterprise_model_a_sku_catalog.php`
`down()` deletes rows (lines 123-124), but only rows whose `code` is
in `$newCodes` - the four codes this migration's `up()` introduced -
and only after reference checks across kits/rules/intents/alerts and
`v2_order` that throw on any use (lines 107-121), inside a
transaction. Registered reason: the delete is scoped to
migration-owned keys and precondition-guarded; it satisfies Rule 3(a)+(b).
Residual edge, noted not acted on: if a row with one of the four codes
had pre-existed, `up()` would have treated it as legacy and updated
it, and `down()` would still delete it. No such pre-existence is
expected (the codes were introduced by this migration) and the
reference checks still apply.

### N2 - F-D-02-12 - `2025_07_27_000001_create_v2_subscribe_templates_table.php`
The file's only `->delete()` (line 122) is in `up()`'s seed step: it
deletes `v2_settings` rows **after** copying their values into the new
`v2_subscribe_templates` table (a move, not a loss), and this file's
`down()` writes the values back inside a transaction and verifies the
write-back before dropping its own table (lines 29-48). Registered
reason: not a down()-deletes-foreign-data case; the up() delete is a
copy-then-delete move with a verified reverse path. It is entered in
the guard's legacy registry (section 4) because the extended guard
scans `->delete()` in both directions.

### N3 - (sweep find, no fid) - `2026_11_27_000003_add_retry_schedule_to_suzu_traffic_batches.php`
Found by the repo-wide sweep, not by the audit. `down()` line 17
**updates** rows in the foreign-owned `suzu_traffic_batches` table
(`status: 'unrecoverable' -> 'received'`) before dropping its own two
columns. Registered reason: it rewrites values to the pre-migration
vocabulary so the older code can read the rows after rollback; it
deletes nothing and drops only its own columns. Noted as a pattern to
declare in the migration header (README checklist Q3) when used again.

## 3. Summary registration - remaining downgraded items (52 fids)

Each fid below was checked against the target class definition
("down() removes a table/column/rows that this migration did not
create, or physically deletes rows"). None matches; the grouping is
the reason.

| Group | Why not in class | Fids |
|---|---|---|
| Self-created objects only | down() drops only tables/columns this migration's own up() created - standard rollback semantics; data loss is the designed meaning of rollback | F-D-01-21, F-D-01-24, F-D-02-18, F-D-02-22, F-D-02-30, F-D-02-6, F-D-02-65, F-D-02-77, F-D-02-90, F-D-02-95, F-D-02-114, F-D-02-118, F-D-02-123, F-D-02-127, F-D-03-94, F-D-04-5, F-D-04-9, F-D-04-23, F-D-04-27, F-D-04-31, F-D-04-34, F-D-04-40 |
| Archive-by-rename | down() renames tables to an archive name; rows are preserved verbatim and recoverable by rename-back; the residual risk (re-up creates an empty table, archive not auto-restored) is a documentation gap now covered by README Rule 4, not a deletion | F-D-03-11, F-D-03-13, F-D-03-8, F-D-04-36, F-D-04-42, F-D-04-56, F-D-04-61, F-D-04-73 |
| Intentional retention | down() is a deliberate no-op / keeps the seeded row per a documented design contract (INV-07 / C01); nothing is deleted | F-D-04-68, F-D-04-77 |
| Value/type restore in down() | down() restores column types or re-derives values for objects this migration itself changed; the risk is truncation/NULL on restore (needs length/overflow precheck, README checklist Q3), not deletion of foreign-owned data | F-D-01-39, F-D-01-49, F-D-01-51, F-D-01-65, F-D-01-66, F-D-01-90 |
| up()-side mechanism | the verified defect lives in up() (missing transaction/checkpoint, split unique-key swap, unhandled return value, mid-migration failure window); down() removes nothing foreign | F-D-01-47, F-D-01-60, F-D-01-98, F-D-02-45, F-D-02-54, F-D-02-55, F-D-02-97, F-D-02-115, F-D-03-1, F-D-03-36, F-D-03-50, F-D-03-54, F-D-04-46, F-D-04-59 |

## 4. Prevention landed by this batch

- `README.md` (this directory): Rules 1-4 - transaction boundaries
  for multi-step DDL, down() ownership + guard symmetry, guarded
  row-deleting rollbacks, archive-vs-drop separation.
- `stubs/guarded-migration.stub`: copyable skeleton implementing the
  rules (ordered steps, assertion before drop, scoped/guarded delete
  example, ownership header).
- `tests/Feature/Migrations/MigrationDestructiveGuardTest.php`: the
  static guard now also flags query-builder `->delete()` calls. The
  three frozen stock files containing one are registered in the test's
  legacy registry with their assessment verdicts (T1, N1, N2) -
  executed migration files were not edited to add notes. Any new
  `->delete()` without an in-file `migration-guard: exempt` note, or
  any change to the registered lines, fails the suite.
