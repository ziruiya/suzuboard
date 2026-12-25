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
 * Rollback: down() decrypts every row back to its original plaintext value
 * and restores the original string(64) column, so the migration is fully
 * reversible. Deploy note (🔴): this migration ships with the code that
 * adds the `encrypted` cast to ServerMachine; the deploy window must be
 * labelled "includes machine token storage migration" and install-command
 * generation must be spot-checked per machine after deployment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_server_machine', function (Blueprint $table) {
            $table->text('token')->change();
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
