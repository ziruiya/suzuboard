<?php

namespace Tests\Feature\Machine;

use App\Models\ServerMachine;
use App\Services\Machine\MachineNodeProvisioner;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

/**
 * F-D-02-21 (wave7-t2a2-003): machine token encrypted at rest.
 *
 * Verdict: encrypted cast + widened column + in-place encryption migration,
 * token values NOT rotated, display semantics unchanged.
 */
class MachineTokenEncryptionTest extends MachineTestCase
{
    private function migration()
    {
        return require database_path('migrations/2026_12_25_000001_encrypt_server_machine_token.php');
    }

    public function test_token_is_ciphertext_in_database_and_plaintext_through_model(): void
    {
        $plain = ServerMachine::generateToken();
        $machine = ServerMachine::create(['name' => 'enc-1', 'token' => $plain, 'is_active' => true]);

        $raw = DB::table('v2_server_machine')->where('id', $machine->id)->value('token');
        $this->assertNotSame($plain, $raw, 'stored token must not be plaintext');
        $this->assertSame($plain, Crypt::decryptString($raw), 'stored value must decrypt to the original token');
        $this->assertSame($plain, ServerMachine::find($machine->id)->token, 'model read must return the original plaintext (display semantics unchanged)');
        $this->assertGreaterThan(64, strlen($raw), 'ciphertext exceeds the old string(64) column, widening is load-bearing');
    }

    public function test_install_command_still_embeds_plaintext_token(): void
    {
        $plain = ServerMachine::generateToken();
        $machine = ServerMachine::create(['name' => 'enc-2', 'token' => $plain, 'is_active' => true]);

        $command = app(MachineNodeProvisioner::class)->installCommand($machine);
        $this->assertStringContainsString($plain, $command, 'install command must keep embedding the usable plaintext token');
        $raw = DB::table('v2_server_machine')->where('id', $machine->id)->value('token');
        $this->assertStringNotContainsString($raw, $command);
    }

    public function test_migration_encrypts_existing_plaintext_rows_in_place_and_rolls_back(): void
    {
        // Simulate a pre-migration database: narrow column + plaintext rows,
        // written raw (the model cast must not be involved).
        Schema::table('v2_server_machine', function (Blueprint $table) {
            $table->string('token', 64)->change();
        });
        $plainA = ServerMachine::generateToken();
        $plainB = ServerMachine::generateToken();
        $now = now()->timestamp;
        DB::table('v2_server_machine')->insert([
            ['name' => 'legacy-a', 'token' => $plainA, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'legacy-b', 'token' => $plainB, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now],
        ]);

        $this->migration()->up();

        $rows = DB::table('v2_server_machine')->whereIn('name', ['legacy-a', 'legacy-b'])->orderBy('id')->pluck('token')->all();
        $this->assertCount(2, $rows);
        $this->assertSame($plainA, Crypt::decryptString($rows[0]), 'row A value unchanged, only storage form encrypted');
        $this->assertSame($plainB, Crypt::decryptString($rows[1]), 'row B value unchanged, only storage form encrypted');
        $this->assertSame($plainA, ServerMachine::where('name', 'legacy-a')->first()->token, 'model read after migration returns original token');

        // Idempotent: a second up() must not double-encrypt.
        $this->migration()->up();
        $rowsAfter = DB::table('v2_server_machine')->whereIn('name', ['legacy-a', 'legacy-b'])->orderBy('id')->pluck('token')->all();
        $this->assertSame($rows, $rowsAfter, 're-running up() must leave already-encrypted rows untouched');

        // Rollback restores the exact original plaintext (migration is reversible).
        $this->migration()->down();
        $rolledBack = DB::table('v2_server_machine')->whereIn('name', ['legacy-a', 'legacy-b'])->orderBy('id')->pluck('token')->all();
        $this->assertSame([$plainA, $plainB], $rolledBack, 'down() must restore original plaintext values byte-for-byte');
    }
}
