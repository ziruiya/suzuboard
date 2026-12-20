# Migration author checklist (mandatory)

Read this before writing or editing any migration in this directory.
Origin: D-P1-23 - the 2025_01_05 server-unification migration copied five
legacy server tables into `v2_server`, silently left the `excludes`/`ips`
access-control columns behind, dropped the legacy tables, and its `down()`
could not restore them either. The data loss was silent and permanent.

## The guard

`tests/Feature/Migrations/MigrationDestructiveGuardTest` runs with the test
suite and fails the build when a migration contains a destructive statement
without an exemption note directly above it:

- `Schema::drop(...)` / `Schema::dropIfExists(...)`
- `->dropColumn(...)` / `->dropConstrainedForeignId(...)`
- `->truncate()` / `TRUNCATE TABLE`
- `DB::statement(...)` / `DB::unprepared(...)` whose SQL contains `DROP`,
  `TRUNCATE` or `DELETE FROM`
- `->delete()` on a query builder chain (added by FIX-P9, 2026-12-20; the
  three frozen stock files containing one are registered in the test's
  legacy registry - see `ROLLBACK-RISK-ASSESSMENT-P9.md`)

Exemption format (comment within the 3 lines above the statement):

    // migration-guard: exempt - <why this is safe / intended> | approval: <who approved, when / ticket>

An exemption is a registration, not a rubber stamp: the reason must say
where the data went (copied to X, archived in Y, created by this same
migration, ...). "approval: PENDING-OWNER" is only acceptable for the
one-time stock registration done by batch J2 (2026-12-10); new migrations
must carry a real approval reference.

Index-only operations (`dropUnique` / `dropIndex` / `dropForeign`) are not
blocked by the guard because they destroy no row data - but see question 3
below: rebuilding a *narrower* unique key in `down()` is a data-dependent
failure and needs a precheck.

## Three questions every migration author must answer (in the migration file header)

1. **Copy field reconciliation** - if `up()` copies or transforms rows from
   an existing table/column into a new shape, list EVERY source column and
   its destination (another column, a key inside a JSON column, or an
   explicit "dropped because ..." with a reason). A source column that is
   not mentioned has not been thought about - that is exactly how
   `excludes`/`ips` were lost. After copying, assert row counts (and, for
   access-control or money columns, per-row spot equality) before any drop.
2. **Assertions before drop** - no table or column is dropped until the
   migration itself has asserted the precondition that makes the drop safe
   (copy completed and counts match / column is empty / backup table
   exists). If the assertion fails, throw - a loud failed deploy is always
   better than a silent loss.
3. **down() backfill** - `down()` must restore data, not just schema. If
   `up()` rewrote values (normalisation, JSON re-encoding, flag flips),
   `down()` either restores the original values (snapshot them first) or
   throws and declares itself irreversible in the header. Before `down()`
   re-adds a narrower unique key or a NOT NULL constraint, it must precheck
   for duplicates / NULLs and abort with an informative exception *before*
   any DDL runs - never discover the conflict halfway through the DDL.

## Also

- Free-text values going into JSON columns must be parsed and
  `json_encode`d, never copied raw (a CSV string in a JSON column aborts
  the copy halfway on MySQL - audit P2 #67).
- Make copies/creates re-runnable where feasible (`hasTable`/`hasColumn`
  guards); a migration that dies halfway must not brick the next deploy.
- Prices/money: store integer minor units or decimal strings in JSON, and
  in `down()` use `isset(...) ? (int) round($v * 100) : null` - never
  `$v * 100 ?? null` (operator precedence turns a missing price into 0 -
  D-P1-24).

## Rollback guard rules (FIX-P9, 2026-12-20)

Origin: the 2026-12 full-code audit first graded a large set of stock
`down()` methods as P1; verification (slices V6/V7) downgraded almost all
of them, but the downgrade exposed four structural gaps that the J2 guard
above does not cover. These rules are mandatory for every new migration.
The stock assessment behind them - every downgraded migration item in
V6/V7 checked for the "down() deletes data this migration did not create"
class - lives in `ROLLBACK-RISK-ASSESSMENT-P9.md` in this directory.
A ready-to-copy skeleton implementing all rules below is in
`stubs/guarded-migration.stub`.

### Rule 1 - Transaction boundaries for multi-step DDL

- MySQL DDL (`CREATE`/`ALTER`/`DROP`) implicitly commits. A
  `DB::transaction(...)` wrapping schema changes does **not** make them
  atomic; it only groups the DML statements between DDL statements.
- Order every multi-step migration so that each intermediate state is
  safe on its own: data copies and value rewrites first (inside a
  transaction, in idempotent chunks), assertions second, destructive
  DDL last. If the process dies between steps, re-running the migration
  must converge, not compound the damage (a value flip that runs twice
  must not flip twice - see the 2026_04_21 reply_status lesson in the
  assessment).
- Never place a destructive statement in the middle of a multi-step
  sequence with fallible steps after it. If a later step can fail, the
  destructive step moves after it or the migration is split.

### Rule 2 - down() only removes what this migration created

- `down()` may drop only tables, columns and indexes that this same
  migration's `up()` created, and may delete only rows that this same
  migration's `up()` inserted (identified by the exact keys/codes it
  inserted, never by a runtime predicate - see Rule 3).
- Cross-migration drops are forbidden: if `down()` must retire an object
  owned by another migration, that is a design error - write a new
  forward migration instead. (Stock violation on record:
  `2023_03_19_000000_create_v2_tables` down() drops `v2_settings`,
  created by the 2023_08_14 migration - registered, not repeated.)
- Guard symmetry: if `up()` is guarded (`hasTable` / `hasColumn` skip),
  the object may pre-date this migration, so `down()` must not remove it
  unconditionally. Either record ownership at `up()` time (a marker the
  `down()` can check) or make `down()` a documented no-op for the
  pre-existing case. An asymmetric guard pair is treated as a defect of
  the same class as an unguarded drop.

### Rule 3 - Row-deleting rollbacks need an explicit guard

- A `down()` (or `up()`) that deletes rows - `->delete()`, `DELETE FROM`,
  `truncate()` - must, before deleting: (a) scope the delete to rows
  this migration itself created, or (b) assert a precondition that makes
  the delete safe (reference checks that throw, a verified write-back,
  an archive copy), and carry a `migration-guard: exempt` note stating
  which of (a)/(b) applies. The static guard test enforces this for
  `->delete()` as of FIX-P9; before FIX-P9 it only caught raw
  `DB::statement` SQL, which is how the stock violation below shipped.
- Stock violation on record: `2026_11_27_000002_add_receipt_hash_to_
  suzu_traffic_batches` down() physically deletes every
  `processor = 'batch_receipt'` row from a table the migration did not
  create (it only added a column). Executed migrations are never
  rewritten, so the disposition is operational: see the assessment -
  do not roll that migration back without exporting those rows first.

### Rule 4 - Archive-by-rename and drop are separate operations

- Renaming a table to an archive name (`archiveTable` / `Schema::rename`)
  preserves rows; dropping destroys them. Never mix the two for the
  same object in one `down()`, and never describe an archive as a drop
  (or vice versa) in the exemption note - the note must say which one
  happens and where the rows live afterwards.
- If `down()` archives and a later `up()` re-creates an empty table,
  the header must state that archived rows are **not** auto-restored
  and name the manual restore path. Silent "re-up leaves history in the
  archive table" is a registered pattern in the stock (payment
  verification, shard registry, guest identity); new migrations must
  either restore from the archive in `up()` or declare the manual step.
