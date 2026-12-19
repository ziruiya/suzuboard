<?php

namespace App\Services\Pool;

/**
 * Label minting: 12 characters from the base32 alphabet a-z + 2-7,
 * drawn from a CSPRNG. 32^12 = 2^60, i.e. ~60 bit of entropy per the
 * verdict. No semantics, no serial component, no relatable substrings:
 * the output is pure randomness, uniqueness is enforced by the
 * (parent_domain_id, label) unique index plus a caller-side retry.
 */
final class LabelGenerator
{
    public function generate(): string
    {
        $alphabet = PoolParams::LABEL_ALPHABET;
        $max = strlen($alphabet) - 1;
        $label = '';
        for ($i = 0; $i < PoolParams::LABEL_LENGTH; $i++) {
            $label .= $alphabet[random_int(0, $max)];
        }
        return $label;
    }

    public static function isValidLabel(string $label): bool
    {
        return (bool) preg_match(
            '/\A[' . PoolParams::LABEL_ALPHABET . ']{' . PoolParams::LABEL_LENGTH . '}\z/',
            $label
        );
    }
}
