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
