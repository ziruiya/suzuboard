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
