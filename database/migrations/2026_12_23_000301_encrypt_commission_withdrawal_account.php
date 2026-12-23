<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-006 / F-D-03-04: forward compensation for
 * 2026_11_26_000013_create_suzu_commission_withdrawals (executed
 * migration, never edited).
 *
 * Defect: suzu_commission_withdrawals.account stored the payout
 * account identifier (bank / payment account) as plaintext
 * string(255); a database leak exposes every user's payout account.
 *
 * Compensation: the column is widened to TEXT (a Laravel encrypted
 * payload is longer than the plaintext), every existing plaintext
 * value is encrypted in place with the application key, and the
 * CommissionWithdrawal model gains the `encrypted` cast so all new
 * writes are encrypted and all model reads decrypt transparently.
 * The only production readers/writers of this column go through the
 * model (WithdrawController create; admin settle/reject never read
 * the account), so the cast covers the whole live surface.
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no copy and no column drop - the
 *    single `account` column is transformed in place
 *    (plaintext -> ciphertext of the same value, per row, chunked
 *    by id). Row counts are asserted unchanged after the pass.
 * 2. Assertions before drop: up() drops nothing. The backfill is
 *    idempotent: a value that already decrypts is left untouched,
 *    so a half-applied run converges on re-run.
 * 3. down() backfill: down() decrypts every value back to plaintext
 *    BEFORE shrinking the column, and aborts before any DDL if a
 *    decrypted value would not fit the restored string(255).
 * 4. Deployment note: this migration and the model cast must ship
 *    in the same release, and APP_KEY must not rotate without a
 *    decrypt/re-encrypt pass (standard Laravel encrypted-cast
 *    contract).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('suzu_commission_withdrawals')
            || !Schema::hasColumn('suzu_commission_withdrawals', 'account')) {
            return;
        }

        Schema::table('suzu_commission_withdrawals', function (Blueprint $table) {
            $table->text('account')->change();
        });

        $before = DB::table('suzu_commission_withdrawals')->count();
        DB::table('suzu_commission_withdrawals')
            ->select('id', 'account')
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    if ($row->account === null || $row->account === '' || $this->isCiphertext((string) $row->account)) {
                        continue;
                    }
                    DB::table('suzu_commission_withdrawals')
                        ->where('id', $row->id)
                        ->update(['account' => Crypt::encryptString((string) $row->account)]);
                }
            });
        $after = DB::table('suzu_commission_withdrawals')->count();
        if ($after !== $before) {
            throw new RuntimeException(
                "R2-P3-006/F-D-03-04: row count changed during account encryption ({$before} -> {$after}); aborting."
            );
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('suzu_commission_withdrawals')
            || !Schema::hasColumn('suzu_commission_withdrawals', 'account')) {
            return;
        }

        $tooLong = 0;
        DB::table('suzu_commission_withdrawals')
            ->select('id', 'account')
            ->chunkById(200, function ($rows) use (&$tooLong) {
                foreach ($rows as $row) {
                    if ($row->account === null || $row->account === '') {
                        continue;
                    }
                    $plain = $this->tryDecrypt((string) $row->account);
                    if ($plain !== null && strlen($plain) > 255) {
                        $tooLong++;
                    }
                }
            });
        if ($tooLong > 0) {
            throw new RuntimeException(
                "R2-P3-006/F-D-03-04: rollback aborted - {$tooLong} decrypted account value(s) exceed the restored string(255); "
                . 'shorten them operationally before rolling back. No data has been modified.'
            );
        }

        DB::table('suzu_commission_withdrawals')
            ->select('id', 'account')
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    if ($row->account === null || $row->account === '') {
                        continue;
                    }
                    $plain = $this->tryDecrypt((string) $row->account);
                    if ($plain !== null) {
                        DB::table('suzu_commission_withdrawals')
                            ->where('id', $row->id)
                            ->update(['account' => $plain]);
                    }
                }
            });

        Schema::table('suzu_commission_withdrawals', function (Blueprint $table) {
            $table->string('account', 255)->change();
        });
    }

    private function isCiphertext(string $value): bool
    {
        return $this->tryDecrypt($value) !== null;
    }

    private function tryDecrypt(string $value): ?string
    {
        try {
            return Crypt::decryptString($value);
        } catch (Throwable) {
            return null;
        }
    }
};
