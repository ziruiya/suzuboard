<?php

namespace App\Services\Enterprise;

use App\Models\EnterpriseEntryBinding as Binding;
use App\Models\EnterpriseInventoryKit as Kit;
use App\Models\EnterpriseInventoryNode as Node;
use App\Models\EnterprisePurpose;

/** Resolves the current relay roles from local binding identities. */
class EnterpriseRelayTemplateResolver
{
    public function forPurpose(EnterprisePurpose $purpose): ?array
    {
        // R2-P3-064 F-P-20-11 (conflict-adjusted, see build note):
        // FAILED bindings are excluded — a failed binding's identity
        // is known-bad and must not define the template. Non-COMPLETE
        // in-flight bindings (RULE_CREATED etc.) still participate:
        // the F-P-19-35 bootstrap contract pinned by
        // EnterpriseRelayKitBuilderTest derives the template from the
        // not-yet-COMPLETE template bindings when no COMPLETE
        // reference exists, so a COMPLETE-only filter would break
        // first-kit bootstrapping. Full COMPLETE-only filtering is
        // registered for chief-reviewer adjudication.
        $bindings = Binding::whereIn('kit_id', $purpose->kits()
            ->where('status', '!=', Kit::STATUS_RETIRED)->select('id'))
            ->where('status', '!=', Binding::STATUS_FAILED)->get();
        $template = [];
        foreach ($bindings as $binding) {
            $role = $binding->node_role;
            // R2-P3-064 F-P-20-12: a missing alias, or one with no dot
            // or a leading dot, is malformed input — reject it
            // explicitly instead of relying on null-deprecation
            // fallthrough that looks identical to a normal mismatch.
            $alias = $binding->legacy_dns_alias;
            if (!is_string($alias) || $alias === '') {
                return null;
            }
            $dot = strpos($alias, '.');
            if ($dot === false || $dot === 0) {
                return null;
            }
            if (!in_array($role, [Node::ROLE_PRIMARY, Node::ROLE_BACKUP], true)
                || !$dot || $binding->relay_machine_id <= 0) {
                return null;
            }
            $stem = substr($alias, 0, $dot);
            $suffix = substr($alias, $dot);
            $pattern = '/\A' . preg_quote($stem, '/') . '([a-z])' . preg_quote($suffix, '/') . '\z/';
            if (!preg_match($pattern, $binding->dns_alias, $match)) {
                return null;
            }
            $identity = ['machine_id' => $binding->relay_machine_id, 'alias_letter' => $match[1]];
            if (isset($template[$role]) && $template[$role] !== $identity) {
                return null;
            }
            $template[$role] = $identity;
        }

        $primary = $template[Node::ROLE_PRIMARY] ?? null;
        $backup = $template[Node::ROLE_BACKUP] ?? null;
        if (!$primary || !$backup || $primary['machine_id'] === $backup['machine_id']
            || $primary['alias_letter'] === $backup['alias_letter']) {
            return null;
        }

        return [Node::ROLE_PRIMARY => $primary, Node::ROLE_BACKUP => $backup];
    }
}
