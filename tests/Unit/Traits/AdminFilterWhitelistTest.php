<?php

namespace Tests\Unit\Traits;

use App\Traits\AdminFilterWhitelist;
use Tests\TestCase;

class AdminFilterWhitelistTest extends TestCase
{
    private object $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->subject = new class {
            use AdminFilterWhitelist;

            public function column(mixed $field, array $allowed): bool
            {
                return $this->isWhitelistedFilterColumn($field, $allowed);
            }

            public function relation(mixed $field, array $allowed): ?array
            {
                return $this->whitelistedRelationFilter($field, $allowed);
            }

            public function field(mixed $field, array $cols, array $rels = []): bool
            {
                return $this->isWhitelistedFilterField($field, $cols, $rels);
            }
        };
    }

    public function test_whitelisted_column_passes_and_others_are_rejected(): void
    {
        $allowed = ['id', 'email', 'created_at'];
        $this->assertTrue($this->subject->column('email', $allowed));
        $this->assertFalse($this->subject->column('password', $allowed));
        $this->assertFalse($this->subject->column('email; DROP TABLE', $allowed));
        $this->assertFalse($this->subject->column('', $allowed));
        $this->assertFalse($this->subject->column(null, $allowed));
        $this->assertFalse($this->subject->column(['email'], $allowed));
        $this->assertFalse($this->subject->column(123, $allowed));
    }

    public function test_case_whitespace_backtick_and_relation_variants_are_rejected(): void
    {
        // DB-08 (F-TP-26-31): the bypass-shaped variants the original
        // file never covered. The trait compares strictly, so every
        // non-canonical spelling must be rejected rather than
        // normalised into a match.
        $allowed = ['id', 'email', 'created_at'];
        foreach (['Email', 'EMAIL', 'eMail', ' email', 'email ', " \temail\n", '`email`', 'email`', 'EMAIL '] as $variant) {
            $this->assertFalse($this->subject->column($variant, $allowed), "variant must be rejected: " . json_encode($variant));
            $this->assertFalse($this->subject->field($variant, $allowed), "field variant must be rejected: " . json_encode($variant));
        }
        $rels = ['invite_user' => ['id', 'email'], 'plan' => ['id', 'name']];
        foreach (['Invite_User.email', 'INVITE_USER.email', 'invite_user.Email', 'invite_user.EMAIL', ' invite_user.email', 'invite_user.email ', 'invite_user.`email`', 'Plan.name', 'plan.Name'] as $variant) {
            $this->assertNull($this->subject->relation($variant, $rels), "relation variant must be rejected: " . json_encode($variant));
            $this->assertFalse($this->subject->field($variant, [], $rels), "relation field variant must be rejected: " . json_encode($variant));
        }
    }

    public function test_real_admin_user_controller_whitelist_is_the_minimal_open_set(): void
    {
        // DB-08: pin the whitelist a real admin controller actually
        // passes to the trait (Admin\UserController::fetch filter
        // surface), instead of only exercising the trait in isolation.
        $controller = new class {
            use \App\Traits\AdminFilterWhitelist;

            public function column(mixed $field, array $allowed): bool
            {
                return $this->isWhitelistedFilterColumn($field, $allowed);
            }

            public function relation(mixed $field, array $allowed): ?array
            {
                return $this->whitelistedRelationFilter($field, $allowed);
            }
        };
        // The constant is private; read the real controller's list
        // reflectively rather than copying it into the test (a copy
        // would drift and become a self-mirror oracle).
        $allowed = (new \ReflectionClass(\App\Http\Controllers\V2\Admin\UserController::class))
            ->getConstant('FILTERABLE_COLUMNS');
        $this->assertIsArray($allowed);
        $this->assertContains('email', $allowed);
        // Note: 'uuid' is intentionally present in the real list
        // (admins may filter by it); credential material is not.
        foreach (['password', 'token', 'password_salt', 'Email', ' email', '`email`'] as $forbidden) {
            $this->assertNotContains($forbidden, $allowed);
            $this->assertFalse($controller->column($forbidden, $allowed), "{$forbidden} must not be filterable on the real admin user list");
        }

        // DB-08 rework (F-TP-26-31): the delivery note claimed the
        // FILTERABLE_RELATIONS constant was also pinned reflectively;
        // it was not. Pin the real constant here too: read the
        // controller's own relation map reflectively (no copied list)
        // and assert no credential material is reachable through any
        // relation filter, while the legitimate relation fields pass
        // through the trait against that real map.
        $relations = (new \ReflectionClass(\App\Http\Controllers\V2\Admin\UserController::class))
            ->getConstant('FILTERABLE_RELATIONS');
        $this->assertIsArray($relations);
        $this->assertNotEmpty($relations);
        foreach ($relations as $relation => $fields) {
            $this->assertIsArray($fields);
            foreach (['password', 'token', 'password_salt'] as $forbidden) {
                $this->assertNotContains($forbidden, $fields, "{$relation} must not expose {$forbidden} to filtering");
                $this->assertNull(
                    $controller->relation("{$relation}.{$forbidden}", $relations),
                    "{$relation}.{$forbidden} must not be filterable on the real admin user list"
                );
            }
        }
        $this->assertSame(['invite_user', 'email'], $controller->relation('invite_user.email', $relations));
    }

    public function test_relation_filter_requires_whitelisted_relation_and_field(): void
    {
        $rels = ['invite_user' => ['id', 'email'], 'plan' => ['id', 'name']];
        $this->assertSame(['invite_user', 'email'], $this->subject->relation('invite_user.email', $rels));
        $this->assertNull($this->subject->relation('invite_user.password', $rels));
        $this->assertNull($this->subject->relation('orders.id', $rels));
        $this->assertNull($this->subject->relation('invite_user.email.extra', $rels));
        $this->assertNull($this->subject->relation('email', $rels));
        $this->assertNull($this->subject->relation(null, $rels));
    }

    public function test_combined_field_check_accepts_columns_and_relations_only(): void
    {
        $cols = ['id', 'email'];
        $rels = ['plan' => ['name']];
        $this->assertTrue($this->subject->field('email', $cols, $rels));
        $this->assertTrue($this->subject->field('plan.name', $cols, $rels));
        $this->assertFalse($this->subject->field('token', $cols, $rels));
        $this->assertFalse($this->subject->field('plan.transfer_enable', $cols, $rels));
    }
}
