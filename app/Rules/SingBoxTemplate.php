<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use stdClass;

class SingBoxTemplate implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($reason = self::invalidReason($value)) {
            $fail("The {$attribute} field is invalid: {$reason}.");
        }
    }

    public static function invalidReason(mixed $content): ?string
    {
        if (!is_string($content)) {
            return 'expected a JSON object';
        }

        $template = json_decode($content);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return json_last_error_msg();
        }
        if (!$template instanceof stdClass) {
            return 'expected a JSON object';
        }
        if (!is_array($template->outbounds ?? null)) {
            return 'outbounds must be an array';
        }

        foreach ($template->outbounds as $index => $outbound) {
            $path = "outbounds.{$index}";
            if (!$outbound instanceof stdClass || !is_string($outbound->type ?? null)) {
                return "{$path} must be an object with a string type";
            }
            if ((property_exists($outbound, 'tag') || in_array($outbound->type, ['block', 'dns'], true))
                && !is_string($outbound->tag ?? null)) {
                return "{$path}.tag must be a string";
            }
            if (in_array($outbound->type, ['selector', 'urltest'], true)) {
                if (property_exists($outbound, 'outbounds') && !is_array($outbound->outbounds)) {
                    return "{$path}.outbounds must be an array";
                }
                foreach (['include', 'exclude'] as $pattern) {
                    if (isset($outbound->$pattern) && !is_string($outbound->$pattern)) {
                        return "{$path}.{$pattern} must be a string";
                    }
                }
            }
        }

        if (property_exists($template, 'route')) {
            if (!$template->route instanceof stdClass) {
                return 'route must be an object';
            }
            if (property_exists($template->route, 'rules')) {
                if (!is_array($template->route->rules)) {
                    return 'route.rules must be an array';
                }
                foreach ($template->route->rules as $index => $rule) {
                    if (!$rule instanceof stdClass || (isset($rule->outbound) && !is_string($rule->outbound))) {
                        return "route.rules.{$index} must be an object with a string outbound if supplied";
                    }
                }
            }
        }

        return null;
    }
}
