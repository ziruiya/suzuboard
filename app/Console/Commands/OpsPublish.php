<?php

namespace App\Console\Commands;

use App\Exceptions\OpsRegistryException;
use App\Services\OpsRegistryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * BRC Phase 1 (spec A3): ops:publish
 * Validate a candidate -> generate artifacts -> write the immutable
 * snapshot -> sync v2_settings app_url/logo (single writer) -> advance
 * the publish state machine to VERIFIED only when the key consumers
 * confirm the same version.
 */
class OpsPublish extends Command
{
    protected $signature = 'ops:publish {--from= : candidate JSON file} {--force : explicit force channel (required to change callback hosts; audit logged)}';
    protected $description = 'Validate and publish the ops registry, generating runtime-config.js and the autoheal domain list';

    public function handle(OpsRegistryService $service): int
    {
        try {
            $fingerprint = $service->sourceFingerprint();
            $candidate = $this->loadCandidate($service);
        } catch (OpsRegistryException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $result = $service->publish($candidate, (bool) $this->option('force'), $fingerprint, 'ops:publish');
        if (!$result['ok']) {
            foreach ($result['errors'] as $error) {
                $this->error('publish rejected: ' . $error);
            }
            $this->warn('Previous valid configuration keeps serving.');
            return self::FAILURE;
        }
        $version = $result['version'];

        // GENERATED -> write artifacts.
        try {
            $service->generateArtifacts([
                'runtime' => public_path('runtime-config.js'),
                'autoheal' => config_path('autoheal_subscription_domains.generated.php'),
            ], $candidate);
        } catch (OpsRegistryException $e) {
            $this->error('artifact generation failed: ' . $e->getMessage());
            Log::error('[ops-registry] artifact generation failed after snapshot', ['version' => $version, 'error' => $e->getMessage()]);
            // F-P-02-08: the snapshot above is immutable and the publish
            // state stays at GENERATED (never VERIFIED), so consumers
            // keep serving the last verified snapshot. Restore the two
            // artifact files from that verified snapshot so the files
            // on disk cannot drift away from the version consumers
            // actually serve, and leave the publish retryable: a
            // same-version re-run is an idempotent re-publish.
            $previous = $service->latestVerifiedSnapshot();
            if ($previous !== null) {
                try {
                    $service->generateArtifacts([
                        'runtime' => public_path('runtime-config.js'),
                        'autoheal' => config_path('autoheal_subscription_domains.generated.php'),
                    ], $previous);
                    $this->warn('artifacts restored from the last verified snapshot v' . ($previous['version'] ?? '?') . '; publish state remains GENERATED and can be retried.');
                } catch (\Throwable $restoreError) {
                    Log::error('[ops-registry] artifact restore after failed generation also failed', ['version' => $version, 'error' => $restoreError->getMessage()]);
                    $this->error('artifact restore from the last verified snapshot also failed: ' . $restoreError->getMessage());
                }
            }
            return self::FAILURE;
        }

        // DISTRIBUTED -> single-writer sync of the two v2_settings keys.
        try {
            admin_setting([
                'app_url' => $candidate['app_url'],
                'logo' => $candidate['brand']['logo_url'],
            ]);
            $readback = [
                'app_url' => admin_setting('app_url'),
                'logo' => admin_setting('logo'),
            ];
            if ($readback['app_url'] !== $candidate['app_url'] || $readback['logo'] !== $candidate['brand']['logo_url']) {
                $this->error('settings read-back mismatch after sync');
                return self::FAILURE;
            }
        } catch (\Throwable $e) {
            $this->error('settings sync failed: ' . $e->getMessage());
            return self::FAILURE;
        }
        $service->setStage(OpsRegistryService::STAGE_DISTRIBUTED);

        // Consumer version registration: each key consumer must confirm it
        // now serves this version before the publish may be VERIFIED.
        $service->registerConsumerLoad('settings', $version);
        $runtime = (string) @file_get_contents(public_path('runtime-config.js'));
        if (str_contains($runtime, '"version":' . $version)) {
            $service->registerConsumerLoad('runtime-config', $version);
        }
        $domains = @include config_path('autoheal_subscription_domains.generated.php');
        if (is_array($domains) && $domains === $service->activeSubscriptionDomains()) {
            $service->registerConsumerLoad('autoheal', $version);
        }

        $state = $service->publishState();
        $this->info("ops-registry v{$version} published; stage: " . ($state['stage'] ?? 'UNKNOWN'));
        $this->line('Effective values and source layers:');
        foreach ($service->sources() as $key => $layer) {
            $this->line("  {$key} <= {$layer}");
        }
        $this->line('  app_url = ' . $candidate['app_url']);
        $this->line('  logo = ' . $candidate['brand']['logo_url']);
        return ($state['stage'] ?? null) === OpsRegistryService::STAGE_VERIFIED ? self::SUCCESS : self::FAILURE;
    }

    private function loadCandidate(OpsRegistryService $service): array
    {
        $from = $this->option('from');
        if ($from) {
            if (!is_file($from)) {
                throw new OpsRegistryException("candidate file not found: {$from}");
            }
            // F-P-02-09: only JSON candidates are accepted. The former
            // include path executed any non-.json file as PHP with the
            // panel process's privileges; that code-execution surface is
            // removed rather than allow-listed.
            if (!str_ends_with($from, '.json')) {
                throw new OpsRegistryException('candidate file must be a .json file (PHP candidate files are no longer executed)');
            }
            $data = json_decode((string) file_get_contents($from), true);
            if (!is_array($data)) {
                throw new OpsRegistryException('candidate file did not produce an array');
            }
            return $data;
        }
        $defaults = $service->loadDefaults();
        [$overrides, $localPresent] = $service->loadProductionOverrides();
        if (!$localPresent) {
            // FIX-F1 fail-safe: without the deployment-time registry source
            // the only candidate would be the structure-only repository
            // template; refuse to publish it in place of the real registry.
            throw new OpsRegistryException('ops-registry deployment source not loaded: storage/ops-registry.local.json is missing; refusing to publish the repository template');
        }
        [$effective] = $service->mergeLayers($defaults, $overrides);
        return $effective;
    }
}
