<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * F-D-01-06: this factory previously used the removed legacy
 * $factory->define() API, referenced the non-existent App\User class,
 * and produced the old stock `users` table shape (name,
 * email_verified_at, remember_token) - none of which exist on this
 * application's v2_user table, so it could only fail or write to
 * non-existent columns. It is now a class-based factory for
 * App\Models\User whose definition only writes real v2_user columns
 * (see 2023_03_19_000000_create_v2_tables.php): the non-nullable
 * columns email / password / uuid / token; everything else has a
 * database default or is nullable.
 *
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected $model = User::class;

    public function definition(): array
    {
        return [
            'email' => fake()->unique()->safeEmail(),
            // Random per-instance credential, never a known plaintext
            // (keeps the FIX-G1 M-0331 property of the legacy factory).
            'password' => password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT),
            'uuid' => (string) Str::uuid(),
            'token' => Str::random(32),
        ];
    }
}
