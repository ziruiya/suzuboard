<?php

namespace Tests\Feature\Audit;

use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\ThemeService;
use App\Services\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * fix-round2 R2-P2-070 (audit P-32), the batch's two P2 findings:
 *
 * F-P-32-13 — ThemeService: the FIX-P11 assertValidThemeName() guard
 * only covered delete()/cleanupThemeFiles(). switch() and the shared
 * getThemePath() path builder accepted traversal names, so a theme
 * parameter like '../something' resolved outside the theme roots and
 * switch() copied that arbitrary directory into the public web root
 * and enabled it as the current theme.
 *
 * F-P-32-21 — TicketService::reply() had no caller-rights check of its
 * own: "is staff reply" was decided purely by $userId !== ticket owner,
 * so any non-owner user id passed straight to reply() was recorded as
 * a support reply and flipped the ticket to REPLY_STATUS_REPLIED. The
 * SB-ER-001 admin/staff check only existed in the replyByAdmin()
 * wrapper. reply() must itself allow only the ticket owner or an
 * admin/staff account.
 */
class P32Round2FixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Setting::flush() hard-codes Cache::store('redis') and this
        // environment has no ext-redis; use the array driver for the
        // 'redis' store (same pattern as CaptchaServiceTest).
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
    }

    // ---------- F-P-32-13: ThemeService ----------

    public function test_get_theme_path_rejects_traversal_names(): void
    {
        $service = new ThemeService();
        foreach (['../secret', '..', 'a/b', 'a\\b', '', '.hidden', 'a b'] as $name) {
            try {
                $service->getThemePath($name);
                $this->fail("getThemePath('{$name}') must be rejected");
            } catch (\Exception $e) {
                $this->assertSame('Invalid theme name', $e->getMessage());
            }
            try {
                $service->exists($name);
                $this->fail("exists('{$name}') must be rejected");
            } catch (\Exception $e) {
                $this->assertSame('Invalid theme name', $e->getMessage());
            }
        }
    }

    public function test_switch_rejects_traversal_name_and_publishes_nothing(): void
    {
        // A directory outside both theme roots, reachable from the
        // system theme root only via a '..' segment.
        $outside = base_path('p32-outside-fixture');
        File::ensureDirectoryExists($outside);
        File::put($outside . '/dashboard.blade.php', 'outside');
        $publicTarget = public_path('p32-outside-fixture');

        try {
            $service = new ThemeService();
            try {
                $service->switch('../p32-outside-fixture');
                $this->fail('switch() with a traversal name must be rejected');
            } catch (\Exception $e) {
                $this->assertSame('Invalid theme name', $e->getMessage());
            }
            $this->assertFalse(File::exists($publicTarget), 'nothing may be copied into the public root');
            $this->assertNotSame('../p32-outside-fixture', admin_setting('current_theme'));
        } finally {
            File::deleteDirectory($outside);
            File::deleteDirectory($publicTarget);
        }
    }

    public function test_switch_with_valid_user_theme_still_works(): void
    {
        $userTheme = base_path('storage/theme/p32valid');
        File::ensureDirectoryExists($userTheme);
        File::put($userTheme . '/dashboard.blade.php', 'valid');
        $publicTarget = public_path('theme/p32valid');

        try {
            $service = new ThemeService();
            $this->assertTrue($service->switch('p32valid'));
            $this->assertSame('p32valid', admin_setting('current_theme'));
            $this->assertTrue(File::exists($publicTarget . '/dashboard.blade.php'));
        } finally {
            File::deleteDirectory($userTheme);
            File::deleteDirectory($publicTarget);
        }
    }

    // ---------- F-P-32-21: TicketService::reply() ----------

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'p32-' . Str::random(8) . '@example.com',
            'password' => bcrypt('password'),
            'uuid' => Str::uuid()->toString(),
            'token' => Str::random(32),
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'expired_at' => 0,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function makeTicket(User $owner): Ticket
    {
        return Ticket::create([
            'user_id' => $owner->id,
            'subject' => 'help',
            'level' => 1,
            'status' => 0,
            'reply_status' => Ticket::REPLY_STATUS_WAITING,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    public function test_stranger_cannot_reply_via_reply_primitive(): void
    {
        $owner = $this->makeUser();
        $stranger = $this->makeUser();
        $ticket = $this->makeTicket($owner);

        $result = (new TicketService())->reply($ticket, 'impersonated support reply', $stranger->id);

        $this->assertFalse($result);
        $this->assertSame(0, TicketMessage::where('ticket_id', $ticket->id)->count());
        $this->assertSame(Ticket::REPLY_STATUS_WAITING, (int) $ticket->fresh()->reply_status);
    }

    public function test_nonexistent_user_cannot_reply_via_reply_primitive(): void
    {
        $owner = $this->makeUser();
        $ticket = $this->makeTicket($owner);

        $result = (new TicketService())->reply($ticket, 'ghost reply', 99999999);

        $this->assertFalse($result);
        $this->assertSame(0, TicketMessage::where('ticket_id', $ticket->id)->count());
    }

    public function test_owner_reply_via_reply_primitive_still_works(): void
    {
        $owner = $this->makeUser();
        $ticket = $this->makeTicket($owner);

        $message = (new TicketService())->reply($ticket, 'owner follow-up', $owner->id);

        $this->assertInstanceOf(TicketMessage::class, $message);
        $this->assertSame(1, TicketMessage::where('ticket_id', $ticket->id)->count());
        $fresh = $ticket->fresh();
        $this->assertSame(Ticket::REPLY_STATUS_WAITING, (int) $fresh->reply_status);
        $this->assertSame($owner->id, (int) $fresh->last_reply_user_id);
    }

    public function test_staff_reply_via_reply_primitive_marks_replied(): void
    {
        $owner = $this->makeUser();
        $staff = $this->makeUser(['is_staff' => 1]);
        $ticket = $this->makeTicket($owner);

        $message = (new TicketService())->reply($ticket, 'staff reply', $staff->id);

        $this->assertInstanceOf(TicketMessage::class, $message);
        $this->assertSame(Ticket::REPLY_STATUS_REPLIED, (int) $ticket->fresh()->reply_status);
    }
}
