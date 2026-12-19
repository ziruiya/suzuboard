<?php

namespace App\Support;

final class TokenMatcher
{
    public static function matches(mixed $stored, mixed $submitted): bool
    {
        return is_string($submitted) && $submitted !== ''
            && is_string($stored) && $stored !== ''
            && hash_equals($stored, $submitted);
    }
}
