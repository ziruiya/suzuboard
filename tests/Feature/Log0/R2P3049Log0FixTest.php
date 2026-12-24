<?php

namespace Tests\Feature\Log0;

use App\Models\LogEntry;
use App\Models\LogEntryEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * R2-P3-049 (P-06 singles): Log0 F-P-06-13 (empty updateEvent body) and
 * the F-P-06-12 verification (entry_key unique-ignore column).
 */
class R2P3049Log0FixTest extends TestCase
{
    use RefreshDatabase;

    private string $admin;
    private LogEntry $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = '/api/v2/' . admin_setting('secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/log0';
        $user = User::forceCreate([
            'email' => 'r2p3049-log0-admin@example.test', 'password' => bcrypt('fixture'), 'is_admin' => 1,
            'uuid' => 'r2p3049-log0-admin', 'token' => 'r2p3049-log0-token',
        ]);
        $this->withToken($user->createToken('r2p3049')->plainTextToken);
        config(['cache.default' => 'array']);
        $this->entry = LogEntry::query()->create([
            'entry_key' => 'probe-entry', 'provider' => 'fixture', 'kind' => 'direct',
            'shared_flag' => 'dedicated', 'hostname' => null, 'note' => null,
        ]);
    }

    private function makeEvent(): LogEntryEvent
    {
        return LogEntryEvent::forceCreate([
            'incident_id' => 'INC-R2P3049',
            'entry_id' => $this->entry->getKey(),
            'opened_at' => '2026-11-28 03:00:00',
            'error_class' => 'FIXTURE',
            'status' => 'open',
            'historical_backfill' => false,
        ]);
    }

    // F-P-06-13: an empty body must not pass as a successful no-op update.
    public function test_update_event_with_empty_body_is_rejected(): void
    {
        $event = $this->makeEvent();
        $this->patchJson($this->admin . '/events/' . $event->getKey(), [])->assertUnprocessable();
        $this->assertSame('open', $event->fresh()->status);
    }

    public function test_update_event_with_a_real_field_still_works(): void
    {
        $event = $this->makeEvent();
        $this->patchJson($this->admin . '/events/' . $event->getKey(), [
            'status' => 'monitoring',
        ])->assertOk()->assertJsonPath('status', 'monitoring');
    }

    // F-P-06-12 verification: LogEntry's primary key really is entry_id
    // (model $primaryKey + migration bigIncrements), so the unique rule's
    // ignore($entry->getKey(), 'entry_id') is correct: re-saving an entry
    // with its own unchanged entry_key must be accepted.
    public function test_update_entry_keeping_own_entry_key_is_accepted(): void
    {
        $this->assertSame('entry_id', (new LogEntry)->getKeyName());
        $this->patchJson($this->admin . '/entries/' . $this->entry->getKey(), [
            'entry_key' => 'probe-entry', 'note' => 'unchanged key, new note',
        ])->assertOk()->assertJsonPath('entry_key', 'probe-entry')
            ->assertJsonPath('note', 'unchanged key, new note');
    }

    public function test_update_entry_stealing_another_entry_key_is_rejected(): void
    {
        $other = LogEntry::query()->create([
            'entry_key' => 'other-entry', 'provider' => 'fixture', 'kind' => 'direct',
            'shared_flag' => 'dedicated', 'hostname' => null, 'note' => null,
        ]);
        $this->patchJson($this->admin . '/entries/' . $other->getKey(), [
            'entry_key' => 'probe-entry',
        ])->assertUnprocessable();
    }
}
