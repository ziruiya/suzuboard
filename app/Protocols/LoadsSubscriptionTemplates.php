<?php

namespace App\Protocols;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

trait LoadsSubscriptionTemplates
{
    private function loadYamlTemplate(string $key): array
    {
        $content = subscribe_template($key);
        if ($content !== null) {
            try {
                $config = Yaml::parse($content);
                if (is_array($config)) {
                    return $config;
                }

                $reason = 'YAML template must decode to an array';
            } catch (ParseException $exception) {
                $reason = $exception->getMessage();
            }

            $this->warnInvalidTemplate($key, $reason);
        }

        // F-F-01-14: the built-in default is the last resort; validate it the
        // same way as the primary path instead of letting a missing file or a
        // scalar decode surface as a bare TypeError from the return type.
        $path = base_path(self::DEFAULT_TEMPLATE_FILE);
        $raw = is_file($path) ? file_get_contents($path) : false;
        if ($raw === false) {
            throw new RuntimeException("Built-in subscription template is missing or unreadable: {$path}");
        }
        try {
            $config = Yaml::parse($raw);
        } catch (ParseException $exception) {
            throw new RuntimeException("Built-in subscription template is not valid YAML: {$path}", 0, $exception);
        }
        if (!is_array($config)) {
            throw new RuntimeException("Built-in subscription template must decode to an array: {$path}");
        }

        return $config;
    }

    private function loadTextTemplate(string $key): string
    {
        $content = subscribe_template($key);
        if ($content !== null && trim($content) === '') {
            $this->warnInvalidTemplate($key, 'Template is empty after trimming');
            $content = null;
        }

        if ($content !== null) {
            return $content;
        }

        // F-F-01-14: same last-resort validation as loadYamlTemplate().
        $path = base_path(self::DEFAULT_TEMPLATE_FILE);
        $raw = is_file($path) ? file_get_contents($path) : false;
        if ($raw === false) {
            throw new RuntimeException("Built-in subscription template is missing or unreadable: {$path}");
        }

        return $raw;
    }

    private function warnInvalidTemplate(string $key, string $reason): void
    {
        Log::warning('Invalid subscription template; using built-in default', [
            'template' => $key,
            'reason' => $reason,
        ]);
    }
}
