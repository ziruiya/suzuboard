<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FIX-P7 / F-D-03-49: forward fix for the unsafe rollback of
 * 2026_11_29_000002_ent_r2_relay_bindings (original migration is
 * historical and MUST NOT be edited).
 *
 * Defect being fixed forward: the original down() restores the old
 * unique key (provider, public_entry_port) in the SAME Blueprint that
 * first drops the current unique key ent_rules_entry_uniq. But up()
 * deliberately allows a relay kit's primary and backup rules to share
 * one (provider, public_entry_port) pair, distinguished only by the
 * generated role_key column. With any such pair present, the old key
 * cannot be rebuilt: Laravel executes the DDL statements one by one,
 * so the rollback dies halfway - new key already dropped, old key
 * creation failed - leaving the table with NO entry uniqueness at all.
 *
 * What this migration does:
 *
 * up() - repair + assert the correct post-ENT-R2 state:
 *   1. If role_key exists but ent_rules_entry_uniq is missing (the
 *      half-rolled-back state described above, or any drift), rebuild
 *      ent_rules_entry_uniq - but only after prechecking that no
 *      duplicate (provider, public_entry_port, role_key) groups exist;
 *      on duplicates it aborts loudly BEFORE any DDL instead of
 *      failing midway through it.
 *   2. If the old ent_rules_provider_port_unique is somehow present
 *      alongside (partial manual intervention), it is dropped so the
 *      narrower legacy semantics cannot shadow the role-aware key.
 *   3. Otherwise (normal state) up() is a pure verification no-op.
 *   up() never touches row data.
 *
 * F-D-04-45: the entry-unique check verifies the index itself, not
 * just its name - ent_rules_entry_uniq only counts when it is a
 * UNIQUE index over exactly (provider, public_entry_port, role_key).
 * A same-name non-unique or wrong-column index is dropped and the
 * real unique is rebuilt (after the duplicate precheck), instead of
 * this guard certifying a state whose entry uniqueness is missing.
 *
 * down() - precheck guard, per checklist Q3 in
 * database/migrations/README.md ("before down() re-adds a narrower
 * unique key it must precheck for duplicates and abort BEFORE any
 * DDL runs"). Rollback order means this down() executes BEFORE the
 * original migration's down(). If any (provider, public_entry_port)
 * group has more than one row, restoring the legacy unique is
 * impossible without deleting legitimate relay rows, so down()
 * throws an informative RuntimeException before a single DDL
 * statement has run - the original down() is never reached and the
 * half-rolled-back state can no longer occur. If no such group
 * exists, down() is a no-op and the original rollback may proceed
 * safely.
 */
return new class extends Migration
{
    private const TABLE = 'suzu_enterprise_inventory_rules';
    private const ENTRY_UNIQUE = 'ent_rules_entry_uniq';
    private const LEGACY_UNIQUE = 'ent_rules_provider_port_unique';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE) || !Schema::hasColumn(self::TABLE, 'role_key')) {
            // ENT-R2 up() has not run (or was fully rolled back before
            // this fix existed): nothing to repair.
            return;
        }

        $allIndexes = Schema::getIndexes(self::TABLE);
        $indexes = collect($allIndexes)
            ->map(fn (array $index) => $index['name'] ?? null)
            ->filter()
            ->all();

        // F-D-04-45: satisfied only by a genuinely UNIQUE index over
        // exactly the role-aware columns, under any name.
        $entryUniqueSatisfied = collect($allIndexes)->contains(
            fn (array $index) => !empty($index['unique'])
                && ($index['columns'] ?? null) === ['provider', 'public_entry_port', 'role_key']
        );
        $namedEntryIndex = collect($allIndexes)
            ->first(fn (array $index) => ($index['name'] ?? null) === self::ENTRY_UNIQUE);

        if (in_array(self::LEGACY_UNIQUE, $indexes, true) && $entryUniqueSatisfied) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropUnique(self::LEGACY_UNIQUE);
            });
            $indexes = array_values(array_diff($indexes, [self::LEGACY_UNIQUE]));
        }

        if (!$entryUniqueSatisfied) {
            // Precheck BEFORE any DDL (checklist Q3): duplicates under
            // the role-aware key would make the rebuild fail midway.
            $duplicates = DB::table(self::TABLE)
                ->selectRaw('provider, public_entry_port, role_key, COUNT(*) as dup_count')
                ->groupBy('provider', 'public_entry_port', 'role_key')
                ->havingRaw('COUNT(*) > 1')
                ->limit(10)
                ->get();

            if ($duplicates->isNotEmpty()) {
                $summary = $duplicates
                    ->map(fn ($row) => $row->provider . ':' . $row->public_entry_port . ':' . ($row->role_key ?? 'NULL') . ' x' . $row->dup_count)
                    ->implode(', ');
                throw new RuntimeException(
                    'FIX-P7 guard: cannot rebuild ' . self::ENTRY_UNIQUE . ' on ' . self::TABLE
                    . ' - duplicate (provider, public_entry_port, role_key) groups exist: ' . $summary
                    . '. Resolve the duplicates manually; no DDL has been executed.'
                );
            }

            // F-D-04-45: a same-name impostor (non-unique or wrong
            // columns) must be dropped first, or creating the real
            // unique under the canonical name would collide with it.
            // This runs only after the duplicate precheck above has
            // passed, so no DDL precedes the precheck.
            if ($namedEntryIndex !== null) {
                $namedIsUnique = !empty($namedEntryIndex['unique']);
                Schema::table(self::TABLE, function (Blueprint $table) use ($namedIsUnique) {
                    if ($namedIsUnique) {
                        $table->dropUnique(self::ENTRY_UNIQUE);
                    } else {
                        $table->dropIndex(self::ENTRY_UNIQUE);
                    }
                });
            }

            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unique(['provider', 'public_entry_port', 'role_key'], self::ENTRY_UNIQUE);
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        // Precheck before ANY DDL anywhere in the rollback chain: if
        // relay primary/backup rows share a (provider, port) pair, the
        // original migration's down() cannot restore the legacy unique
        // and would strand the table without any entry unique. Abort
        // here, while nothing has been executed yet.
        $duplicates = DB::table(self::TABLE)
            ->selectRaw('provider, public_entry_port, COUNT(*) as dup_count')
            ->groupBy('provider', 'public_entry_port')
            ->havingRaw('COUNT(*) > 1')
            ->limit(10)
            ->get();

        if ($duplicates->isNotEmpty()) {
            $summary = $duplicates
                ->map(fn ($row) => $row->provider . ':' . $row->public_entry_port . ' x' . $row->dup_count)
                ->implode(', ');
            throw new RuntimeException(
                'FIX-P7 guard: rollback of 2026_11_29_000002_ent_r2_relay_bindings is unsafe - '
                . 'duplicate (provider, public_entry_port) groups exist (' . $summary . ') and the legacy unique '
                . self::LEGACY_UNIQUE . ' cannot be rebuilt over them. Rolling back would drop '
                . self::ENTRY_UNIQUE . ' first and then fail, leaving no entry uniqueness. '
                . 'No DDL has been executed. Retire or re-point the conflicting relay rules first, '
                . 'or correct the state with a forward migration instead of rolling back.'
            );
        }

        // No conflicting rows: nothing to undo in this migration itself
        // (up() changed no data and, in the normal state, no schema).
        // The original migration's down() may now proceed safely.
    }
};
