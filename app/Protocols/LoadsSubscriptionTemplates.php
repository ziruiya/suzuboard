<?php

namespace App\Protocols;

use Illuminate\Support\Facades\Log;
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

        return Yaml::parse(file_get_contents(base_path(self::DEFAULT_TEMPLATE_FILE)));
    }

    private function loadTextTemplate(string $key): string
    {
        $content = subscribe_template($key);
        if ($content !== null && trim($content) === '') {
            $this->warnInvalidTemplate($key, 'Template is empty after trimming');
            $content = null;
        }

        return $content ?? file_get_contents(base_path(self::DEFAULT_TEMPLATE_FILE));
    }

    private function warnInvalidTemplate(string $key, string $reason): void
    {
        Log::warning('Invalid subscription template; using built-in default', [
            'template' => $key,
            'reason' => $reason,
        ]);
    }
}
