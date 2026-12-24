<?php

namespace App\Services\Auth;

use App\Models\AdminTotpCredential;
use App\Models\AdminTotpRecoveryCode;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class TotpService
{
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const RECOVERY = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function setup(User $user): array
    {
        // 160 bits divide evenly into 32 Base32 symbols.
        $secret = '';
        foreach (str_split($this->bits(random_bytes(20)), 5) as $chunk) {
            $secret .= self::BASE32[bindec($chunk)];
        }
        // R2-P3-056 (F-P-12-24): AdminTotpCredential is mass-assignment
        // closed, so the updateOrCreate() this replaces is spelled out
        // with forceFill on the server-built attribute set (user_id is
        // unique; setup() must stay an upsert).
        $credential = AdminTotpCredential::whereUserId($user->id)->first() ?? new AdminTotpCredential();
        $credential->forceFill(['user_id' => $user->id] + [
            'secret_encrypted' => Crypt::encryptString($secret),
            'enabled' => false,
            'confirmed_at' => null,
            'last_used_step' => null,
        ])->save();

        $issuer = rawurlencode(admin_setting('app_name') ?: 'Suzu');
        $account = rawurlencode($user->email);
        return [
            'secret' => $secret,
            'otpauth_url' => "otpauth://totp/{$issuer}:{$account}?secret={$secret}&issuer={$issuer}",
        ];
    }

    private function bits(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= sprintf('%08b', ord($byte));
        }
        return $bits;
    }

    public function verify(AdminTotpCredential $credential, string $code): bool
    {
        if (!preg_match('/^[0-9]{6}$/D', $code)) {
            return false;
        }
        $secret = Crypt::decryptString($credential->secret_encrypted);
        $bits = '';
        foreach (str_split($secret) as $symbol) {
            $bits .= sprintf('%05b', strpos(self::BASE32, $symbol));
        }
        $key = '';
        foreach (str_split($bits, 8) as $byte) {
            $key .= chr(bindec($byte));
        }

        $current = intdiv(now()->timestamp, 30);
        foreach ([$current, $current - 1, $current + 1] as $step) {
            $mac = hash_hmac('sha1', pack('J', $step), $key, true);
            $offset = ord($mac[19]) & 15;
            $number = unpack('N', substr($mac, $offset, 4))[1] & 0x7fffffff;
            if (hash_equals(sprintf('%06d', $number % 1000000), $code)) {
                // Compare and advance in one write, even across distinct challenges.
                return AdminTotpCredential::whereKey($credential->id)
                    ->where('secret_encrypted', $credential->secret_encrypted)
                    ->where(fn ($q) => $q->whereNull('last_used_step')->orWhere('last_used_step', '<', $step))
                    ->update(['last_used_step' => $step]) === 1;
            }
        }
        return false;
    }

    public function generateSet(User $user): array
    {
        return DB::transaction(function () use ($user) {
            AdminTotpRecoveryCode::whereUserId($user->id)->delete();
            $codes = [];
            while (count($codes) < 10) {
                $raw = '';
                for ($i = 0; $i < 10; $i++) {
                    $raw .= self::RECOVERY[random_int(0, strlen(self::RECOVERY) - 1)];
                }
                $codes[$raw] = substr($raw, 0, 5) . '-' . substr($raw, 5);
            }
            foreach ($codes as $raw => $formatted) {
                // R2-P3-056 (F-P-12-25): mass assignment closed on the model; forceCreate with a server-built set.
                AdminTotpRecoveryCode::forceCreate(['user_id' => $user->id, 'code_hash' => hash('sha256', (string) $raw)]);
            }
            return array_values($codes);
        });
    }

    public function consume(User $user, string $code): bool
    {
        $raw = strtoupper(str_replace(['-', ' '], '', $code));
        return strlen($raw) === 10 && AdminTotpRecoveryCode::whereUserId($user->id)
            ->where('code_hash', hash('sha256', $raw))->whereNull('used_at')
            ->update(['used_at' => now()->timestamp]) === 1;
    }
}
