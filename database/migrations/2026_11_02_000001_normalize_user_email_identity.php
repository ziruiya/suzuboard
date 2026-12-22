<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('v2_user') || !Schema::hasColumn('v2_user', 'email')) {
            return;
        }

        $this->assertNoEmailCollisions();

        // Use bytewise comparison for MySQL and PostgreSQL; SQLite defaults to BINARY.
        if (DB::getDriverName() === 'mysql') {
            Schema::table('v2_user', function (Blueprint $table) {
                $table->string('email', 64)
                    ->charset('utf8mb4')
                    ->collation('utf8mb4_bin')
                    ->change();
            });
        } elseif (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE "v2_user" ALTER COLUMN "email" TYPE varchar(64) COLLATE "C" USING "email"::varchar(64)');
        } elseif (DB::getDriverName() === 'sqlsrv') {
            Schema::table('v2_user', fn (Blueprint $table) => $table->dropUnique('email'));
            Schema::table('v2_user', function (Blueprint $table) {
                $table->string('email', 64)
                    ->collation('Latin1_General_100_BIN2')
                    ->change();
            });
            Schema::table('v2_user', fn (Blueprint $table) => $table->unique('email', 'email'));
        }

        DB::table('v2_user')
            ->select('id', 'email')
            ->orderBy('id')
            ->chunkById(500, function ($users) {
                foreach ($users as $user) {
                    $email = User::normalizeEmail((string) $user->email);

                    if ($email !== $user->email) {
                        DB::table('v2_user')
                            ->where('id', $user->id)
                            ->update(['email' => $email]);
                    }
                }
            });
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_user')) {
            return;
        }

        $driver = DB::getDriverName();
        if ($driver === 'mysql') {
            $hasLegacyCollisions = DB::table('v2_user')
                ->selectRaw('1')
                ->groupByRaw('email COLLATE utf8mb4_unicode_ci')
                ->havingRaw('COUNT(*) > 1')
                ->exists();

            if ($hasLegacyCollisions) {
                throw new RuntimeException(
                    'Cannot restore the legacy email collation while distinct email addresses collide under utf8mb4_unicode_ci.'
                );
            }

            Schema::table('v2_user', function (Blueprint $table) {
                $table->string('email', 64)
                    ->charset('utf8mb4')
                    ->collation('utf8mb4_unicode_ci')
                    ->change();
            });
        } elseif ($driver === 'pgsql') {
            $hasLegacyCollisions = DB::table('v2_user')
                ->selectRaw('1')
                ->groupByRaw('email COLLATE "default"')
                ->havingRaw('COUNT(*) > 1')
                ->exists();

            if ($hasLegacyCollisions) {
                throw new RuntimeException(
                    'Cannot restore the PostgreSQL database-default email collation while distinct addresses collide.'
                );
            }

            DB::statement('ALTER TABLE "v2_user" ALTER COLUMN "email" TYPE varchar(64) COLLATE "default" USING "email"::varchar(64)');
        } elseif ($driver === 'sqlsrv') {
            $hasLegacyCollisions = DB::table('v2_user')
                ->selectRaw('1')
                ->groupByRaw('email COLLATE DATABASE_DEFAULT')
                ->havingRaw('COUNT(*) > 1')
                ->exists();

            if ($hasLegacyCollisions) {
                throw new RuntimeException(
                    'Cannot restore the default email collation while distinct email addresses collide under DATABASE_DEFAULT.'
                );
            }

            Schema::table('v2_user', fn (Blueprint $table) => $table->dropUnique('email'));
            Schema::table('v2_user', function (Blueprint $table) {
                $table->string('email', 64)
                    ->collation('DATABASE_DEFAULT')
                    ->change();
            });
            Schema::table('v2_user', fn (Blueprint $table) => $table->unique('email', 'email'));
        }
    }

    private function assertNoEmailCollisions(): void
    {
        // R2-P2-003 (F-D-02-40): the original implementation accumulated
        // every normalized email in a PHP array, so memory grew without
        // bound with the user count and a large table could OOM the
        // deployment mid-migration. The seen-set now lives in a TEMPORARY
        // table on the same connection (chunkById and the temp table share
        // the default connection), keeping memory flat per chunk; the
        // table disappears with the connection and is also dropped
        // explicitly in the finally block.
        $connection = DB::connection();
        // SQLite has no DROP TEMPORARY TABLE syntax; its DROP TABLE drops
        // the temp table of the same name on this connection.
        $dropTemp = DB::getDriverName() === 'sqlite'
            ? 'DROP TABLE IF EXISTS email_collision_check'
            : 'DROP TEMPORARY TABLE IF EXISTS email_collision_check';
        $connection->statement($dropTemp);
        $connection->statement('CREATE TEMPORARY TABLE email_collision_check (email VARCHAR(191) NOT NULL PRIMARY KEY, user_id BIGINT NOT NULL)');

        try {
            DB::table('v2_user')
                ->select('id', 'email')
                ->orderBy('id')
                ->chunkById(500, function ($users) use ($connection) {
                    foreach ($users as $user) {
                        $email = User::normalizeEmail((string) $user->email);

                        if (mb_strlen($email, 'UTF-8') > 64) {
                            throw new RuntimeException(
                                "Normalized email exceeds the 64-character column limit for user ID {$user->id}."
                            );
                        }

                        $existing = $connection->table('email_collision_check')
                            ->where('email', $email)
                            ->value('user_id');

                        if ($existing !== null) {
                            throw new RuntimeException(
                                "Email normalization collision between user IDs {$existing} and {$user->id}. Resolve these accounts before rerunning the migration."
                            );
                        }

                        $connection->table('email_collision_check')->insert([
                            'email' => $email,
                            'user_id' => $user->id,
                        ]);
                    }
                });
        } finally {
            $connection->statement($dropTemp);
        }
    }
};
