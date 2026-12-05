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
        $bindings = Binding::whereIn('kit_id', $purpose->kits()
            ->where('status', '!=', Kit::STATUS_RETIRED)->select('id'))->get();
        $template = [];
        foreach ($bindings as $binding) {
            $role = $binding->node_role;
            $dot = strpos($binding->legacy_dns_alias, '.');
            if (!in_array($role, [Node::ROLE_PRIMARY, Node::ROLE_BACKUP], true)
                || !$dot || $binding->relay_machine_id <= 0) {
                return null;
            }
            $stem = substr($binding->legacy_dns_alias, 0, $dot);
            $suffix = substr($binding->legacy_dns_alias, $dot);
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
