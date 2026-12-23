<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-004 / F-D-02-02: forward compensation for
 * 2025_07_01_122908_create_gift_card_tables (executed migration, never
 * edited).
 *
 * Defect: v2_gift_card_code.template_id and v2_gift_card_usage.code_id /
 * template_id were created as signed integer while the referenced
 * primary keys (v2_gift_card_template.id, v2_gift_card_code.id) are
 * bigint unsigned (`id()`). The narrower signed columns overflow /
 * implicitly convert for large referenced ids and cannot carry a
 * foreign key of matching type.
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no row copy; three in-place column
 *    type changes (integer -> bigint unsigned). Every stored value
 *    that fits the old signed integer type keeps its exact value.
 * 2. Assertions before drop: no destructive statement. up() prechecks
 *    for negative values (unrepresentable in the unsigned target) and
 *    throws BEFORE any DDL; down() prechecks for values above the
 *    signed integer maximum and throws BEFORE any DDL.
 * 3. down() backfill: down() restores the signed integer types only
 *    when every stored value fits; otherwise it throws and the
 *    rollback is blocked until those rows are handled operationally.
 * 4. Ownership: this migration creates no object; it alters columns
 *    owned by the 2025_07_01 migration, which is exactly the
 *    forward-compensation pattern for an executed migration.
 *
 * Foreign keys are intentionally NOT added: v2_gift_card_usage is a
 * redemption audit trail that must survive template/code deletion
 * (the same reasoning the D-01 batch recorded for traffic reset
 * logs), and no v2_* table in the stock schema carries an FK.
 * Referential integrity stays with the application layer, which
 * validates template/code existence on every write path
 * (V2\Admin\GiftCardController `exists:` rules). FK adoption is a
 * separate owner decision, registered in the R2-P3-004 build note.
 */
return new class extends Migration
{
    /** @var array<string, string[]> table => columns to align */
    private array $targets = [
        'v2_gift_card_code' => ['template_id'],
        'v2_gift_card_usage' => ['code_id', 'template_id'],
    ];

    public function up(): void
    {
        foreach ($this->targets as $table => $columns) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            foreach ($columns as $column) {
                if (!Schema::hasColumn($table, $column)) {
                    continue;
                }
                $negative = DB::table($table)->where($column, '<', 0)->count();
                if ($negative > 0) {
                    throw new RuntimeException(
                        "R2-P3-004/F-D-02-02: cannot widen {$table}.{$column} to bigint unsigned - "
                        . "{$negative} row(s) hold negative values. Resolve them operationally first; no DDL has been executed for this column."
                    );
                }
                Schema::table($table, function (Blueprint $blueprint) use ($column) {
                    $blueprint->unsignedBigInteger($column)->change();
                });
            }
        }
    }

    public function down(): void
    {
        foreach ($this->targets as $table => $columns) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            foreach ($columns as $column) {
                if (!Schema::hasColumn($table, $column)) {
                    continue;
                }
                $overflow = DB::table($table)->where($column, '>', 2147483647)->count();
                if ($overflow > 0) {
                    throw new RuntimeException(
                        "R2-P3-004/F-D-02-02: cannot roll {$table}.{$column} back to signed integer - "
                        . "{$overflow} row(s) exceed 2147483647. Handle those rows operationally first; no DDL has been executed for this column."
                    );
                }
                Schema::table($table, function (Blueprint $blueprint) use ($column) {
                    $blueprint->integer($column)->change();
                });
            }
        }
    }
};
