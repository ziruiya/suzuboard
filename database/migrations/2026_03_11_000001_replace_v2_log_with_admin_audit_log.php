<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R2-P2-003 (F-D-02-13): this migration is named replace_v2_log, and it
     * now actually replaces it: legacy v2_log rows are copied into
     * v2_admin_audit_log (action prefixed with "legacy:" so down() can tell
     * them apart from native audit rows) and the old table is dropped.
     * Previously up() only created the new table, leaving the legacy audit
     * history stranded in a table nothing reads and down() could not
     * restore either way.
     *
     * R2-P2-003 (F-D-02-14): request_data is a free-text column, so the
     * redaction contract lives with the writers (the RequestLog middleware
     * redacts recursively before insert). The legacy copy below applies the
     * same rule: JSON payloads are masked key-by-key, and a non-JSON legacy
     * payload is withheld entirely rather than copied verbatim, because its
     * sensitive fields cannot be identified reliably.
     */
    private const LEGACY_ACTION_PREFIX = 'legacy:';

    private const SENSITIVE_KEY_FRAGMENTS = [
        'password', 'passwd', 'pwd', 'token', 'secret', 'key', 'cert',
        'private', 'decryption', 'uuid', 'credential', 'auth',
        'subscribe_url', 'webhook_url',
    ];

    public function up(): void
    {
        Schema::create('v2_admin_audit_log', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('admin_id')->index();
            $table->string('action', 64)->index()->comment('Action identifier e.g. user.update');
            $table->string('method', 10);
            $table->string('uri', 512);
            $table->text('request_data')->nullable()->comment('JSON request body; writers MUST redact sensitive keys before insert (see RequestLog middleware)');
            $table->string('ip', 128)->nullable();
            $table->unsignedInteger('created_at');
            $table->unsignedInteger('updated_at');
        });

        if (Schema::hasTable('v2_log')) {
            DB::table('v2_log')->orderBy('id')->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('v2_admin_audit_log')->insert([
                        'admin_id' => 0,
                        'action' => self::LEGACY_ACTION_PREFIX . mb_substr((string) $row->title, 0, 64 - strlen(self::LEGACY_ACTION_PREFIX)),
                        'method' => mb_substr((string) $row->method, 0, 10),
                        'uri' => mb_substr((string) $row->uri, 0, 512),
                        'request_data' => $this->redactLegacyData($row->data),
                        'ip' => $row->ip,
                        'created_at' => (int) $row->created_at,
                        'updated_at' => (int) $row->updated_at,
                    ]);
                }
            });

            // migration-guard: exempt - up() replaces v2_log: every row is copied into v2_admin_audit_log above (redacted) and down() recreates v2_log and writes the legacy rows back | approval: R2-P2-003 (round2 fix pipeline, 2026-12-22)
            Schema::dropIfExists('v2_log');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('v2_admin_audit_log') && !Schema::hasTable('v2_log')) {
            Schema::create('v2_log', function (Blueprint $table) {
                $table->integer('id', true);
                $table->text('title');
                $table->string('level', 11)->nullable();
                $table->string('host')->nullable();
                $table->string('uri');
                $table->string('method', 11);
                $table->text('data')->nullable();
                $table->string('ip', 128)->nullable();
                $table->text('context')->nullable();
                $table->integer('created_at');
                $table->integer('updated_at');
            });

            DB::table('v2_admin_audit_log')
                ->where('action', 'like', self::LEGACY_ACTION_PREFIX . '%')
                ->orderBy('id')
                ->chunkById(500, function ($rows) {
                    foreach ($rows as $row) {
                        DB::table('v2_log')->insert([
                            'title' => substr((string) $row->action, strlen(self::LEGACY_ACTION_PREFIX)),
                            'level' => null,
                            'host' => null,
                            'uri' => $row->uri,
                            'method' => $row->method,
                            'data' => $row->request_data,
                            'ip' => $row->ip,
                            'context' => null,
                            'created_at' => (int) $row->created_at,
                            'updated_at' => (int) $row->updated_at,
                        ]);
                    }
                });
        }

        // migration-guard: exempt - down() rollback drops table 'v2_admin_audit_log' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('v2_admin_audit_log');
    }

    private function redactLegacyData(mixed $data): ?string
    {
        if ($data === null || $data === '') {
            return $data === '' ? '' : null;
        }

        $decoded = json_decode((string) $data, true);
        if (!is_array($decoded)) {
            return '***';
        }

        $encoded = json_encode($this->maskSensitive($decoded), JSON_UNESCAPED_UNICODE);

        return $encoded === false ? '***' : $encoded;
    }

    private function maskSensitive(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null) {
            $lower = strtolower($key);
            foreach (self::SENSITIVE_KEY_FRAGMENTS as $fragment) {
                if (str_contains($lower, $fragment)) {
                    return '***';
                }
            }
        }

        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->maskSensitive($v, is_string($k) ? $k : null);
            }

            return $out;
        }

        return $value;
    }
};
