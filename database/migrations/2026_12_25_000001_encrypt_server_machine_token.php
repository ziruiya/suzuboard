<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * F-D-02-21 (wave7-t2a2-003, verdict 2026-12-25): machine tokens must not
 * sit in the database as plaintext.
 *
 * Verdict口径: encrypted cast + column widening + in-place encryption of
 * existing rows. Token VALUES are not rotated (zero fleet disruption:
 * already-installed nodes keep working); only the storage form changes.
 * Display semantics are unchanged (admin install command / getToken still
 * return the plaintext through the model's encrypted cast).
 *
 * MySQL 5.7 correction (fix-round2 deployment-blocker fix, 2026-12-28):
 * the widening target is varchar(512), NOT text. The token column
 * carries a UNIQUE index, and MySQL refuses to retype an indexed
 * column to TEXT without a key length (error 1170) - the original
 * text('token')->change() hard-fails the production engine
 * (MySQL 5.7.44) mid-chain; SQLite has no such rule, which is why
 * the test suite never saw it. Envelope sizing, measured with this
 * app's Crypt: a 32-char token (ServerMachine::generateToken)
 * encrypts to 256 chars; the longest plausible legacy plaintext
 * (the old string(64) column maximum, 64 chars) encrypts to 312
 * chars. varchar(512) leaves ~1.6x headroom over the worst case,
 * and at utf8mb4 the unique index needs 512*4 = 2048 bytes, inside
 * the 3072-byte InnoDB limit (proven on 5.7.44).
 *
 * Rollback: down() decrypts every row back to its original plaintext value
 * and restores the original string(64) column, so the migration is fully
 * reversible; it refuses loudly if a stored value no longer fits the
 * narrow column instead of truncating it. Deploy note (🔴): this migration ships with the code that
 * adds the `encrypted` cast to ServerMachine; the deploy window must be
 * labelled "includes machine token storage migration" and install-command
 * generation must be spot-checked per machine after deployment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_server_machine', function (Blueprint $table) {
            $table->string('token', 512)->change();
        });

        // In-place encryption of existing plaintext rows. Raw query-builder
        // access is deliberate: the model cast must not interfere (reading
        // a still-plaintext row through the cast would fail decryption).
        DB::table('v2_server_machine')->orderBy('id')->chunkById(200, function ($rows) {
            foreach ($rows as $row) {
                $raw = $row->token;
                if ($raw === null || $raw === '') {
                    continue;
                }
                if ($this->isEncrypted($raw)) {
                    continue; // idempotent re-run
                }
                DB::table('v2_server_machine')
                    ->where('id', $row->id)
                    ->update(['token' => Crypt::encryptString($raw)]);
            }
        });
    }

    public function down(): void
    {
        DB::table('v2_server_machine')->orderBy('id')->chunkById(200, function ($rows) {
            foreach ($rows as $row) {
                $raw = $row->token;
                if ($raw === null || $raw === '') {
                    continue;
                }
                try {
                    $plain = Crypt::decryptString($raw);
                } catch (\Throwable) {
                    continue; // already plaintext
                }
                DB::table('v2_server_machine')
                    ->where('id', $row->id)
                    ->update(['token' => $plain]);
            }
        });

        // Narrowing back to string(64) must never silently truncate:
        // refuse loudly while any stored value (decrypted above, or
        // still ciphertext because it did not decrypt) exceeds the
        // original column width.
        $oversized = DB::table('v2_server_machine')
            ->whereRaw('LENGTH(token) > 64')
            ->count();
        if ($oversized > 0) {
            throw new RuntimeException(
                "encrypt_server_machine_token rollback: {$oversized} v2_server_machine row(s) hold a token longer than 64 chars after decryption; "
                . 'narrowing the column would truncate them. No schema has been changed.'
            );
        }

        Schema::table('v2_server_machine', function (Blueprint $table) {
            $table->string('token', 64)->change();
        });
    }

    private function isEncrypted(string $value): bool
    {
        try {
            Crypt::decryptString($value);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }
};
