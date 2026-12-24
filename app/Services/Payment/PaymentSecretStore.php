<?php

namespace App\Services\Payment;

use Illuminate\Support\Facades\Log;

// Keeps rotated keys out of database copies, admin responses and DB backups.
// Compromise of the runtime identity or root still requires G0 recovery.
final class PaymentSecretStore
{
    public static function config(mixed $config): array
    {
        if (is_string($config)) {
            $config = json_decode($config, true);
        }
        if (!is_array($config)) {
            throw new \InvalidArgumentException('Invalid payment config');
        }
        return $config;
    }

    private function path(mixed $ref): string
    {
        $refs = config('ops-registry.secret_refs', []) + config('payment-secrets', []);
        $relative = is_string($ref) ? ($refs[$ref] ?? null) : null;
        $base = storage_path('secrets');
        if (!is_string($ref) || trim($ref) === '' || !is_string($relative) || !preg_match('~^[a-zA-Z0-9_-][a-zA-Z0-9_.-]*(/[a-zA-Z0-9_-][a-zA-Z0-9_.-]*)*$~D', $relative)
            || is_link($base) || !is_dir($base)) {
            $this->fail();
        }
        $path = $base . '/' . $relative;
        $parent = realpath(dirname($path));
        if (!$parent || !str_starts_with($parent . '/', realpath($base) . '/') || is_link($path)) {
            $this->fail();
        }
        return $parent . '/' . basename($path);
    }

    public function read(mixed $ref): array
    {
        $path = $this->path($ref);
        $data = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;
        if (!is_string($data['key'] ?? null) || trim($data['key']) === ''
            || !is_int($data['version'] ?? null) || $data['version'] < 1
            || !is_int($data['rotated_at'] ?? null) || $data['rotated_at'] <= 0) {
            $this->fail();
        }
        return $data;
    }

    public function rotate(mixed $ref, #[\SensitiveParameter] string $key): void
    {
        $path = $this->path($ref);
        // R2-P3-070 (F-P-26-16): serialise rotations of the same ref
        // under an exclusive advisory lock on a sibling lock file, so
        // two concurrent rotations cannot both read version N and
        // have the later rename silently swallow the earlier key
        // while the version stands still. The version is read only
        // after the lock is held. fsync before rename orders the new
        // bytes to storage so a power loss cannot resurrect the old
        // file under the new name.
        $lockHandle = @fopen($path . '.lock', 'cb');
        if ($lockHandle === false || !@flock($lockHandle, LOCK_EX)) {
            if (is_resource($lockHandle)) {
                fclose($lockHandle);
            }
            $this->fail();
        }
        try {
            $version = is_file($path) ? $this->read($ref)['version'] + 1 : 1;
            $json = json_encode(['key' => $key, 'version' => $version, 'rotated_at' => time()]);
            $tmp = $path . '.' . bin2hex(random_bytes(12));
            try {
                if (trim($key) === '' || !$json || !($file = @fopen($tmp, 'xb'))) {
                    $this->fail();
                }
                if (!@chmod($tmp, 0600) || @fwrite($file, $json) !== strlen($json)
                    || !@fflush($file) || !@fsync($file) || !@rename($tmp, $path)) {
                    $this->fail();
                }
            } finally {
                if (isset($file) && is_resource($file)) {
                    fclose($file);
                    @unlink($tmp);
                }
            }
        } finally {
            @flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    private function fail(): never
    {
        Log::error('Payment secret unavailable');
        app(PaymentSecurityAlertService::class)->send('high', 'Payment secret unavailable');
        throw new PaymentSecretException('Payment secret unavailable');
    }
}
