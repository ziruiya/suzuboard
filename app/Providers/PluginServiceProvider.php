<?php

namespace App\Providers;

use App\Services\Plugin\PluginManager;
use Illuminate\Support\ServiceProvider;

class PluginServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(PluginManager::class, function ($app) {
            return new PluginManager();
        });
    }

    public function boot(): void
    {
        foreach (['plugins', 'plugins-core'] as $dir) {
            $path = base_path($dir);
            // F-P-15-06: race-safe creation - a concurrent first boot may
            // create the directory between the check and mkdir(); the
            // suppressed mkdir plus is_dir() recheck treats that as success
            // instead of leaking a warning/ValueError into every request.
            if (!is_dir($path) && !@mkdir($path, 0755, true) && !is_dir($path)) {
                throw new \RuntimeException("Cannot create plugin directory: {$path}");
            }
        }
    }
}