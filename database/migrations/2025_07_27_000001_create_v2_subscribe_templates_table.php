<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

return new class extends Migration
{
    public function up(): void
    {
        // R2-P2-003 (F-D-02-09): create + seed + settings cleanup used to run
        // as three unguarded steps. A failure mid-seed left the settings rows
        // deleted with no verified copy anywhere (down() can only write back
        // what the new table holds). The data steps now run in one
        // transaction so a failure rolls the delete back together with the
        // inserts, the create is re-runnable, and the seed inserts are
        // idempotent so a rerun after a failed attempt converges instead of
        // dying on the unique name. (MySQL DDL still implicit-commits the
        // CREATE itself; the transaction covers every data change.)
        if (!Schema::hasTable('v2_subscribe_templates')) {
            Schema::create('v2_subscribe_templates', function (Blueprint $table) {
                $table->id();
                $table->string('name')->unique()->comment('Template key, e.g. singbox, clash');
                $table->mediumText('content')->nullable()->comment('Template content');
                $table->timestamps();
            });
        }

        DB::transaction(fn () => $this->seedDefaults());
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_subscribe_templates')) {
            return;
        }

        DB::transaction(function () {
            $expected = [];
            foreach (DB::table('v2_subscribe_templates')->get(['name', 'content']) as $template) {
                $name = "subscribe_template_{$template->name}";
                $expected[$name] = $template->content;
                DB::table('v2_settings')->upsert(
                    [['name' => $name, 'value' => $template->content]],
                    ['name'],
                    ['name', 'value'],
                );
            }

            $written = DB::table('v2_settings')->whereIn('name', array_keys($expected))
                ->pluck('value', 'name')->all();
            ksort($expected);
            ksort($written);
            if ($written !== $expected) {
                throw new RuntimeException('Subscribe template rollback write-back failed verification.');
            }
        });

        // MySQL DDL implicitly commits. Drop only after the verified write-back commits.
        // migration-guard: exempt - down() rollback drops table 'v2_subscribe_templates' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('v2_subscribe_templates');
    }

    private function seedDefaults(): void
    {
        // Fallback order matches original protocol class behavior
        $protocols = [
            'singbox' => [
                'resources/rules/custom.sing-box.json',
                'resources/rules/default.sing-box.json',
            ],
            'clash' => [
                'resources/rules/custom.clash.yaml',
                'resources/rules/default.clash.yaml',
            ],
            'clashmeta' => [
                'resources/rules/custom.clashmeta.yaml',
                'resources/rules/custom.clash.yaml',
                'resources/rules/default.clash.yaml',
            ],
            'stash' => [
                'resources/rules/custom.stash.yaml',
                'resources/rules/custom.clash.yaml',
                'resources/rules/default.clash.yaml',
            ],
            'surge' => [
                'resources/rules/custom.surge.conf',
                'resources/rules/default.surge.conf',
            ],
            'surfboard' => [
                'resources/rules/custom.surfboard.conf',
                'resources/rules/default.surfboard.conf',
            ],
        ];

        $prefix = 'subscribe_template_';
        $settings = DB::table('v2_settings')->whereRaw("name LIKE ? ESCAPE '!'", ['subscribe!_template!_%'])
            ->get(['name', 'value']);
        $existing = [];
        foreach ($settings as $setting) {
            if (str_starts_with($setting->name, $prefix)) {
                $existing[substr($setting->name, strlen($prefix))] = $setting->value;
            }
        }

        foreach ($protocols + array_fill_keys(array_keys($existing), []) as $name => $fileFallbacks) {
            if (array_key_exists($name, $existing)) {
                $content = $existing[$name];
            } else {
                $content = '';
                foreach ($fileFallbacks as $file) {
                    $path = base_path($file);
                    if (File::exists($path)) {
                        $content = File::get($path);
                        break;
                    }
                }
            }

            DB::table('v2_subscribe_templates')->insertOrIgnore([
                'name' => $name,
                'content' => $content,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Clean up old entries from v2_settings
        DB::table('v2_settings')
            ->whereIn('name', array_map(fn ($name) => $prefix . $name, array_keys($existing)))
            ->delete();
    }
};
