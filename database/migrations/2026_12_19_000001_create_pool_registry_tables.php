<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Domain-pool registry (S2 of the council3 verdict 2026-12-19,
     * section 2.2 / section 5). Registry side only: this schema is the
     * single source the panel reads when rendering subscribe URLs per
     * cohort (S4 wires Helper::getSubscribeUrl() to it; not in S2).
     *
     * Tables:
     *  - pool_parent_domains    parent domains (in use / hot / cold spare)
     *  - pool_cohorts           user cohorts of 12-15 members
     *  - pool_cohort_members    cohort membership
     *  - pool_labels            pre-minted labels and their state machine
     *                           state: RESERVE / ACTIVE / QUARANTINED / RETIRED
     *  - pool_label_events      append-only audit trail of every transition
     *  - pool_sentinel_signals  ingested sentinel verdicts per label/round
     *  - pool_circuit_breakers  auto-retirement freeze records (breakers)
     *  - pool_work_orders       manual follow-ups (domain purchase, manual
     *                           retirement review while a breaker is frozen)
     *  - pool_mint_batches      replenishment batches (max 1 running per
     *                           parent domain)
     *
     * No wildcard DNS exists by design: every label gets its own DNS
     * record (dns_record_ref holds the provider-side record id) and an
     * unregistered label must resolve NXDOMAIN. Certificates are one
     * wildcard per parent domain with per-domain private keys; only the
     * certificate fingerprint and an opaque key reference are stored
     * here, never key material.
     */
    public function up(): void
    {
        // F-D-04-37: per-table guard - a mid-up() failure leaves earlier tables
        // committed (MySQL DDL auto-commits); re-running must skip existing
        // tables and create only the missing rest.
        if (!Schema::hasTable('pool_parent_domains')) {
        Schema::create('pool_parent_domains', function (Blueprint $table) {
            $table->increments('id');
            $table->string('domain', 191);
            $table->string('tld', 32);
            $table->string('registrar', 128);
            $table->string('dns_provider', 128);
            // IN_USE / HOT_SPARE / COLD_SPARE
            $table->string('role', 16);
            $table->boolean('enabled')->default(true);
            // Wildcard certificate for this domain only; key_ref is an
            // opaque identifier of the per-domain private key held by
            // the certificate store, never the key itself.
            $table->string('cert_fingerprint', 128)->nullable();
            $table->dateTime('cert_expires_at')->nullable();
            $table->string('key_ref', 128)->nullable();
            $table->string('notes', 512)->nullable();
            $table->timestamps();
            $table->unique('domain', 'pool_parent_domains_domain_unique');
            $table->index(['role', 'enabled'], 'pool_parent_domains_role_idx');
        });
        }

        // F-D-04-37: per-table guard - a mid-up() failure leaves earlier tables
        // committed (MySQL DDL auto-commits); re-running must skip existing
        // tables and create only the missing rest.
        if (!Schema::hasTable('pool_cohorts')) {
        Schema::create('pool_cohorts', function (Blueprint $table) {
            $table->increments('id');
            // ACTIVE / DISSOLVED
            $table->string('status', 16)->default('ACTIVE');
            $table->timestamps();
        });
        }

        // F-D-04-37: per-table guard - a mid-up() failure leaves earlier tables
        // committed (MySQL DDL auto-commits); re-running must skip existing
        // tables and create only the missing rest.
        if (!Schema::hasTable('pool_cohort_members')) {
        Schema::create('pool_cohort_members', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('cohort_id');
            $table->unsignedInteger('user_id');
            $table->dateTime('joined_at');
            $table->dateTime('left_at')->nullable();
            $table->timestamps();
            $table->index(['cohort_id', 'left_at'], 'pool_cohort_members_cohort_idx');
            $table->index(['user_id', 'left_at'], 'pool_cohort_members_user_idx');
        });
        }

        // F-D-04-37: per-table guard - a mid-up() failure leaves earlier tables
        // committed (MySQL DDL auto-commits); re-running must skip existing
        // tables and create only the missing rest.
        if (!Schema::hasTable('pool_labels')) {
        Schema::create('pool_labels', function (Blueprint $table) {
            $table->increments('id');
            // 12-char base32 label (a-z2-7), unique per parent domain.
            $table->string('label', 12);
            $table->unsignedInteger('parent_domain_id');
            $table->string('fqdn', 191);
            // RESERVE / ACTIVE / QUARANTINED / RETIRED
            $table->string('state', 16)->default('RESERVE');
            $table->unsignedInteger('cohort_id')->nullable();
            // PRIMARY / BACKUP1 / BACKUP2 when ACTIVE in a cohort.
            $table->string('slot_role', 16)->nullable();
            // Provider-side id of this label's individual DNS record.
            $table->string('dns_record_ref', 128)->nullable();
            $table->dateTime('minted_at');
            $table->dateTime('activated_at')->nullable();
            // Event-driven rotation deadline: activation + 30d +/- 5d jitter.
            $table->dateTime('rotation_due_at')->nullable();
            $table->dateTime('quarantined_at')->nullable();
            // SENTINEL_CONFIRMED / LEAK_FLAG / ROTATED_OUT / MANUAL
            $table->string('quarantine_reason', 32)->nullable();
            $table->dateTime('retired_at')->nullable();
            $table->timestamps();
            $table->unique(['parent_domain_id', 'label'], 'pool_labels_domain_label_unique');
            $table->unique('fqdn', 'pool_labels_fqdn_unique');
            $table->index(['parent_domain_id', 'state'], 'pool_labels_domain_state_idx');
            $table->index(['cohort_id', 'state'], 'pool_labels_cohort_state_idx');
            $table->index(['state', 'rotation_due_at'], 'pool_labels_rotation_idx');
        });
        }

        // F-D-04-37: per-table guard - a mid-up() failure leaves earlier tables
        // committed (MySQL DDL auto-commits); re-running must skip existing
        // tables and create only the missing rest.
        if (!Schema::hasTable('pool_label_events')) {
        Schema::create('pool_label_events', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('label_id');
            $table->string('event', 48);
            $table->string('from_state', 16)->nullable();
            $table->string('to_state', 16)->nullable();
            // SYSTEM / SENTINEL / ADMIN
            $table->string('actor_type', 16);
            $table->unsignedInteger('actor_id')->nullable();
            $table->json('payload')->nullable();
            $table->dateTime('created_at');
            $table->index(['label_id', 'created_at'], 'pool_label_events_label_idx');
            $table->index(['event', 'created_at'], 'pool_label_events_event_idx');
        });
        }

        // F-D-04-37: per-table guard - a mid-up() failure leaves earlier tables
        // committed (MySQL DDL auto-commits); re-running must skip existing
        // tables and create only the missing rest.
        if (!Schema::hasTable('pool_sentinel_signals')) {
        Schema::create('pool_sentinel_signals', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('label_id');
            $table->string('fqdn', 191);
            // CONFIRMED / ANOMALOUS / HEALTHY (sentinel verdict vocabulary)
            $table->string('verdict', 16);
            $table->string('round_key', 64);
            $table->dateTime('observed_at');
            $table->dateTime('created_at');
            $table->unique(['label_id', 'round_key'], 'pool_sentinel_signals_round_unique');
            $table->index(['label_id', 'observed_at'], 'pool_sentinel_signals_label_idx');
        });
        }

        // F-D-04-37: per-table guard - a mid-up() failure leaves earlier tables
        // committed (MySQL DDL auto-commits); re-running must skip existing
        // tables and create only the missing rest.
        if (!Schema::hasTable('pool_circuit_breakers')) {
        Schema::create('pool_circuit_breakers', function (Blueprint $table) {
            $table->increments('id');
            // GLOBAL / DOMAIN
            $table->string('scope_type', 16);
            $table->unsignedInteger('scope_id')->nullable();
            // DOMAIN_RETIRE_24H / CROSS_DOMAIN_DEAD_RATIO / DOMAIN_ANOMALY_10MIN / MANUAL
            $table->string('reason', 32);
            $table->json('detail')->nullable();
            $table->dateTime('tripped_at');
            $table->dateTime('released_at')->nullable();
            $table->unsignedInteger('released_by')->nullable();
            $table->timestamps();
            $table->index(['scope_type', 'scope_id', 'released_at'], 'pool_breakers_scope_idx');
        });
        }

        // F-D-04-37: per-table guard - a mid-up() failure leaves earlier tables
        // committed (MySQL DDL auto-commits); re-running must skip existing
        // tables and create only the missing rest.
        if (!Schema::hasTable('pool_work_orders')) {
        Schema::create('pool_work_orders', function (Blueprint $table) {
            $table->increments('id');
            // DOMAIN_PURCHASE / MANUAL_RETIREMENT_REVIEW / QUARANTINE_REVIEW
            $table->string('type', 32);
            $table->unsignedInteger('parent_domain_id')->nullable();
            $table->unsignedInteger('label_id')->nullable();
            // OPEN / DONE / CANCELLED
            $table->string('status', 16)->default('OPEN');
            $table->json('payload')->nullable();
            $table->unsignedInteger('resolved_by')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['type', 'status'], 'pool_work_orders_type_status_idx');
        });
        }

        // F-D-04-37: per-table guard - a mid-up() failure leaves earlier tables
        // committed (MySQL DDL auto-commits); re-running must skip existing
        // tables and create only the missing rest.
        if (!Schema::hasTable('pool_mint_batches')) {
        Schema::create('pool_mint_batches', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('parent_domain_id');
            $table->unsignedInteger('requested_count');
            $table->unsignedInteger('minted_count')->default(0);
            // RUNNING / COMPLETED / FAILED
            $table->string('status', 16)->default('RUNNING');
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();
            $table->index(['parent_domain_id', 'status'], 'pool_mint_batches_domain_status_idx');
        });
        }
    }

    public function down(): void
    {
        // Non-destructive rollback, same ruling as the LOG-3 / payment
        // batches: archive by rename instead of dropping. The registry
        // is the issuance source of truth; destroying it on rollback
        // would lose the label/cohort audit trail. Discarding an
        // archive is a separate, explicitly approved operation.
        foreach ([
            'pool_mint_batches',
            'pool_work_orders',
            'pool_circuit_breakers',
            'pool_sentinel_signals',
            'pool_label_events',
            'pool_labels',
            'pool_cohort_members',
            'pool_cohorts',
            'pool_parent_domains',
        ] as $table) {
            $this->archiveTable($table);
        }
    }

    private function archiveTable(string $table): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }

        [$archive, $ordinal] = $this->archiveNameFor($table);

        foreach (Schema::getIndexes($table) as $index) {
            if (($index['primary'] ?? false) || empty($index['name'])) {
                continue;
            }
            $from = $index['name'];
            Schema::table($table, function (Blueprint $blueprint) use ($from, $ordinal) {
                $blueprint->renameIndex($from, $from . '_arc' . $ordinal);
            });
        }

        Schema::rename($table, $archive);
    }

    /** @return array{0: string, 1: int} archive table name and its cycle ordinal */
    private function archiveNameFor(string $table): array
    {
        $base = $table . '_arc_20261219000001';
        if (!Schema::hasTable($base)) {
            return [$base, 1];
        }
        for ($ordinal = 2; ; $ordinal++) {
            if (!Schema::hasTable($base . '_' . $ordinal)) {
                return [$base . '_' . $ordinal, $ordinal];
            }
        }
    }
};
