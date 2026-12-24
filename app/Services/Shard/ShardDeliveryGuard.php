<?php

namespace App\Services\Shard;

use App\Models\User;
use App\Services\ServerService;

/**
 * Shard B3 delivery-boundary closure (INV-01 / design §1.3
 * post-authorisation rewrite surface, 修-4; contract §3 B3 C10).
 *
 * getAvailableServers is the single authorisation point, but two
 * paths can still rewrite its result afterwards:
 *  - the HookManager filter 'client.subscribe.servers', applied in
 *    ClientController::doSubscribe after authorisation;
 *  - an explicit $servers argument injected into doSubscribe.
 *
 * While shard_boundary_enabled = 1 this guard constrains any such
 * post-authorisation set back to the authorised set:
 *  - entries whose server id is not in the authorised set are
 *    dropped (a filter/injection cannot add unauthorised nodes);
 *  - for retained entries every field is restored from the
 *    authorised snapshot — a filter cannot rewrite the connection
 *    configuration of an allowed node; the single exception is
 *    'name', a presentation field the serving layer itself rewrites
 *    (prefixes) before output;
 *  - duplicate ids collapse to the first occurrence.
 *
 * While the switch is off the input is returned untouched, so the
 * compatibility phase keeps byte-identical legacy behaviour
 * (contract §3 B3: boundary off = predicate fully short-circuited).
 *
 * The $user argument accepts the array form too: doSubscribe has
 * legacy callers (and tests) that pass user arrays; the guard must
 * not break them while the switch is off OR on.
 */
final class ShardDeliveryGuard
{
    /**
     * @param  array<int, array<string, mixed>>  $servers     candidate set (post-filter or injected)
     * @param  array<int, array<string, mixed>>|null  $authorised  precomputed authorised set, if the caller has it
     * @return array<int, array<string, mixed>>
     */
    public static function constrain(User|array $user, array $servers, ?array $authorised = null): array
    {
        if (!app(ShardPhaseService::class)->boundaryEnabled()) {
            return $servers;
        }

        if ($authorised === null) {
            // The authorised set must be computed from a trusted
            // user. A User model is trusted as-is. The array form
            // (legacy callers / tests) is NOT: F-P-30-32 — filling
            // it wholesale into a model let the array itself decide
            // plan_id / group_id / shard_id / shard_kind, so any
            // caller splicing request-side data into the array
            // could forge the attribution being authorised against
            // and void this guard's fail-closed premise. An array
            // now only IDENTIFIES the user: attribution is read
            // back from the database row for its id, every other
            // array field is ignored, and an array that cannot be
            // resolved to a stored user fails closed (empty set).
            if (!$user instanceof User) {
                $id = (int) (((array) $user)['id'] ?? 0);
                $user = $id > 0 ? User::query()->find($id) : null;
                if (!$user instanceof User) {
                    return [];
                }
            }
            $authorised = ServerService::getAvailableServers($user);
        }
        $byId = [];
        foreach ($authorised as $entry) {
            $byId[(int) ($entry['id'] ?? 0)] = $entry;
        }

        $out = [];
        $seen = [];
        foreach ($servers as $entry) {
            $id = (int) ($entry['id'] ?? 0);
            if (!isset($byId[$id]) || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $clean = $byId[$id];
            // F-P-30-33: the 'name' exception passes the candidate's
            // value through verbatim; a non-string name (array /
            // object) would enter the output set as-is and break or
            // pollute downstream string handling in subscription
            // generation. Only a string name may override.
            if (is_array($entry) && array_key_exists('name', $entry) && is_string($entry['name'])) {
                $clean['name'] = $entry['name'];
            }
            $out[] = $clean;
        }
        return $out;
    }
}
