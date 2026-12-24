<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Transport reconciliation for machine/node credentials.
 *
 * F-P-34-04 / F-P-34-05: resolve() only reconciles the *same* credential
 * arriving over two transports (dedicated headers vs legacy body/query
 * fields). It is NOT an authentication check: a non-null return value
 * means "the transports agree", never "the credential is valid".
 * Callers MUST still verify the returned credential against the stored
 * secret (e.g. TokenMatcher against the machine/node token). Two
 * deliberate legacy behaviours follow from that contract:
 *  - with no transport headers at all, the legacy fields are returned
 *    as-is (the pre-header channel, kept for old nodes);
 *  - with allowPartial, legacy fields that have no header counterpart
 *    are carried through uncrosschecked.
 * Both are safe only because verification happens downstream.
 */
final class AuthTransport
{
    public const HEADERS = [
        'machine_id' => 'x-machine-id',
        'token' => 'x-machine-token',
        'node_id' => 'x-node-id',
    ];

    public static function apply(Request $request, bool $allowPartial = false): bool
    {
        $headers = [];
        foreach (self::HEADERS as $field => $name) {
            if ($request->headers->has($name)) {
                $values = $request->headers->all($name);
                $headers[$field] = count($values) === 1 ? $values[0] : null;
            }
        }

        $credentials = self::resolve(
            $headers,
            array_intersect_key($request->input(), self::HEADERS),
            $allowPartial,
            $request->query()
        );
        if ($credentials === null) {
            return false;
        }

        if ($headers !== []) {
            $request->merge($credentials);
        }

        return true;
    }

    public static function resolve(
        #[\SensitiveParameter] array $headers,
        #[\SensitiveParameter] array $legacy,
        bool $allowPartial = false,
        #[\SensitiveParameter] array $query = []
    ): ?array {
        if ($headers === []) {
            return $legacy;
        }

        foreach ($headers as $field => $value) {
            if (!is_string($value) || $value === '') {
                return null;
            }

            foreach ([$legacy, $query] as $input) {
                if (!array_key_exists($field, $input)) {
                    continue;
                }

                $previous = $input[$field];
                $matches = $field === 'token'
                    ? TokenMatcher::matches($value, $previous)
                    : (is_string($previous) || is_int($previous)) && $value === (string) $previous;
                if (!$matches) {
                    return null;
                }
            }
        }

        if (!$allowPartial && (!isset($headers['token']) || array_diff_key($legacy, $headers))) {
            return null;
        }

        return $headers + $legacy;
    }
}
