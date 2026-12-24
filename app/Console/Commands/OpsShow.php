<?php

namespace App\Console\Commands;

use App\Services\OpsRegistryService;
use Illuminate\Console\Command;

/**
 * BRC Phase 1 (spec A3): ops:show
 * Print the effective config, the source layer of every key, the publish
 * state machine stage and each consumer's registered loaded version.
 */
class OpsShow extends Command
{
    protected $signature = 'ops:show';
    protected $description = 'Show the effective ops registry, source layers, publish stage and consumer versions';

    public function handle(OpsRegistryService $service): int
    {
        $effective = $service->resolveEffectiveConfig();
        // F-P-02-10: the effective config can carry credential-bearing
        // keys; never print those values to a terminal (scrollback and
        // captured logs are outside the registry's access control).
        $this->line(json_encode($this->redactSecrets($effective), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->line('Source layers:');
        foreach ($service->sources() as $key => $layer) {
            $this->line("  {$key} <= {$layer}");
        }
        $state = $service->publishState();
        $this->line('Publish state: ' . json_encode($state, JSON_UNESCAPED_SLASHES));
        $this->line('Derived views: portal=' . implode(',', $service->portalHosts())
            . ' issuance=' . implode(',', $service->issuanceHosts()));
        return self::SUCCESS;
    }

    /** Replace values of credential-shaped keys with a fixed marker, recursively. */
    private function redactSecrets(array $config): array
    {
        foreach ($config as $key => $value) {
            if (is_string($key) && preg_match('/secret|token|password|passwd|credential|private[_-]?key|api[_-]?key|access[_-]?key/i', $key)) {
                $config[$key] = '***redacted***';
            } elseif (is_array($value)) {
                $config[$key] = $this->redactSecrets($value);
            }
        }
        return $config;
    }
}
