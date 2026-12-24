<?php

namespace App\Services\Autoheal;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Seven-type object registry + dependency graph (design 1.1 / M-01).
 * Reads source tables (machines, nodes, relay rules, LOG-0 entries) and
 * writes ONLY autoheal_objects / autoheal_object_edges / autoheal_health_states.
 */
class ObjectRegistry
{
    /**
     * IPs whose machines are retired (deployment-injected via
     * config('autoheal.retired_ips'), env AUTOHEAL_RETIRED_IPS). The
     * repository carries no machine IPs. When the injection is absent
     * the list is empty: no machine is marked RETIRED by seed and no
     * seed objects are created (fail-closed: nothing is falsely
     * retired, live objects are untouched).
     */
    public static function retiredIps(): array
    {
        return array_values(array_filter((array) config('autoheal.retired_ips', [])));
    }

    /**
     * F-P-16-05: the stock-node name marker is a deployment naming
     * convention, not source code - it lives in config
     * (autoheal.stock_name_marker, env AUTOHEAL_STOCK_NAME_MARKER) so a
     * naming-convention change is a config change, and the previous
     * hard-coded marker no longer silently misclassifies nodes.
     */
    public static function stockNameMarker(): string
    {
        $marker = (string) config('autoheal.stock_name_marker', '[STOCK]');
        return $marker !== '' ? $marker : '[STOCK]';
    }

    public function upsertObject(string $type, string $key, array $attrs = []): int
    {
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $existing = AutohealDb::table('autoheal_objects')->where('object_type', $type)->where('object_key', $key)->first();
        $row = array_merge([
            'display_name' => null, 'parent_object_id' => null, 'machine_id' => null,
            'node_id' => null, 'relay_rule_id' => null, 'lifecycle_state' => 'ACTIVE',
            'fixed_exit_dependency' => false, 'metadata' => null,
        ], $attrs);
        if ($row['metadata'] !== null && !is_string($row['metadata'])) {
            $row['metadata'] = json_encode($row['metadata']);
        }
        if ($existing) {
            // Sync NEVER changes lifecycle on update (M-05): RETIRED,
            // DISABLED and MAINTENANCE are all preserved; lifecycle moves
            // only via setLifecycle().
            unset($row['lifecycle_state'], $row['lifecycle_effective_at']);
            if (!self::isActionable($existing) && $existing->lifecycle_effective_at === null) {
                $row['lifecycle_effective_at'] = $existing->updated_at;
            }
            // Metadata MERGES (M-05-R1): a sync that carries no metadata
            // must not erase collector-written keys (last_recursive,
            // authoritative expectations), and a partial metadata update
            // preserves keys it does not mention.
            if ($row['metadata'] === null) {
                unset($row['metadata']);
            } else {
                // F-P-16-06: pre-existing metadata that is not valid
                // JSON must not be silently treated as an empty array -
                // collector-written keys would vanish in this merge
                // without a trace. The merge still proceeds (availability
                // of the sync beats preserving corrupt data), but the
                // loss is logged with the object identity.
                $old = [];
                if ($existing->metadata !== null && trim((string) $existing->metadata) !== '') {
                    $decoded = json_decode((string) $existing->metadata, true);
                    if (is_array($decoded)) {
                        $old = $decoded;
                    } else {
                        Log::warning('autoheal.registry.metadata_invalid_json', [
                            'object_id' => (int) $existing->id,
                            'object_type' => $existing->object_type,
                            'object_key' => $existing->object_key,
                        ]);
                    }
                }
                $new = json_decode($row['metadata'], true) ?: [];
                $row['metadata'] = json_encode(array_merge($old, $new));
            }
            ShadowAudit::update('autoheal_objects', (int) $existing->id, $row + ['updated_at' => $now], 'registry');
            return (int) $existing->id;
        }
        $row['lifecycle_effective_at'] = in_array($row['lifecycle_state'], ['RETIRED', 'DISABLED'], true) ? $now : null;
        $id = ShadowAudit::insert('autoheal_objects', $row + [
            'object_type' => $type, 'object_key' => $key,
            'created_at' => $now, 'updated_at' => $now,
        ], 'registry');
        ShadowAudit::insert('autoheal_health_states', [
            'object_id' => $id, 'health_state' => 'UNKNOWN', 'fault_domain' => null,
            'remediation_state' => 'IDLE', 'root_event_id' => null,
            'last_evidence_at' => null, 'state_since' => $now, 'version' => 1, 'updated_at' => $now,
        ], 'registry');
        return $id;
    }

    public function addEdge(int $from, int $to, string $type = 'depends_on'): void
    {
        $exists = AutohealDb::table('autoheal_object_edges')
            ->where('from_object_id', $from)->where('to_object_id', $to)->where('edge_type', $type)->exists();
        if (!$exists) {
            ShadowAudit::insert('autoheal_object_edges', [
                'from_object_id' => $from, 'to_object_id' => $to, 'edge_type' => $type,
                'created_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
            ], 'registry');
        }
    }

    /**
     * Reconcile one object's outgoing edges to exactly the desired set
     * (M-05-R1): edges are not append-only - when a node is re-pointed or
     * a mapping changes, the stale dependency is removed in the same sync
     * that learns the new one, so the graph never keeps dead topology.
     * @param array $desired list of [to_object_id, edge_type]
     */
    public function syncEdges(int $from, array $desired): void
    {
        $want = [];
        foreach ($desired as [$to, $type]) {
            $want[$to . '|' . $type] = [$to, $type];
        }
        foreach (AutohealDb::table('autoheal_object_edges')->where('from_object_id', $from)->get() as $edge) {
            if (!isset($want[$edge->to_object_id . '|' . $edge->edge_type])) {
                ShadowAudit::deleteWhere('autoheal_object_edges',
                    fn ($q) => $q->where('id', $edge->id), 'registry');
            }
        }
        foreach ($want as [$to, $type]) {
            $this->addEdge($from, $to, $type);
        }
    }

    public function setLifecycle(int $objectId, string $lifecycle, string $actor = 'manual'): void
    {
        if (!in_array($lifecycle, ['ACTIVE', 'MAINTENANCE', 'RETIRED', 'DISABLED'], true)) {
            throw new \InvalidArgumentException("bad lifecycle {$lifecycle}");
        }
        $existing = AutohealDb::table('autoheal_objects')->find($objectId);
        if ($existing === null) {
            return;
        }
        if ($existing->lifecycle_state === $lifecycle) {
            if ($existing->lifecycle_effective_at === null) {
                ShadowAudit::update('autoheal_objects', $objectId, [
                    'lifecycle_effective_at' => $existing->updated_at,
                ], $actor);
            }
            return;
        }
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        ShadowAudit::update('autoheal_objects', $objectId, [
            'lifecycle_state' => $lifecycle,
            'lifecycle_effective_at' => $now,
            'updated_at' => $now,
        ], $actor);
    }

    /**
     * Sync objects from live source tables. Idempotent.
     * Machines -> machine objects; nodes -> inbound objects (child of machine);
     * relay rules -> relay_rule + leg objects; LOG-0 entries -> entry objects.
     */
    public function syncFromSources(): array
    {
        // F-P-16-03: every source table is consumed in bounded chunks
        // (never an unbounded get() of a whole table), and the
        // log_entries loop resolves its mappings and backend nodes with
        // bulk queries per chunk instead of one query per entry. The
        // sync result is unchanged; only its memory/query profile is
        // bounded as the source tables grow.
        $counts = ['machine' => 0, 'inbound' => 0, 'relay_rule' => 0, 'leg' => 0, 'entry' => 0];
        $machineObject = [];
        DB::table('v2_server_machine')->chunkById(500, function ($machines) use (&$machineObject, &$counts) {
            foreach ($machines as $m) {
                $ip = $m->ip ?? $m->host ?? null;
                $id = $this->upsertObject('machine', 'machine:' . $m->id, [
                    'display_name' => $m->name ?? ('machine ' . $m->id),
                    'machine_id' => (int) $m->id,
                    'metadata' => ['ip' => $ip],
                ]);
                // A source machine whose IP is a known retired box is marked
                // RETIRED on its OWN object (M-05: no duplicate IP identity).
                if ($ip && in_array($ip, self::retiredIps(), true)) {
                    $this->setLifecycle($id, 'RETIRED', 'registry-seed');
                }
                $machineObject[(int) $m->id] = $id;
                $counts['machine']++;
            }
        });
        DB::table('v2_server')->chunkById(500, function ($nodes) use ($machineObject, &$counts) {
            foreach ($nodes as $n) {
                $parent = isset($n->machine_id) && isset($machineObject[(int) $n->machine_id])
                    ? $machineObject[(int) $n->machine_id] : null;
                $name = $n->name ?? ('node ' . $n->id);
                $metadata = ['host' => $n->host ?? null, 'port' => $n->port ?? null, 'type' => $n->type ?? null];
                if (stripos($name, self::stockNameMarker()) !== false) {
                    $metadata += ['stock' => true, 'instance_expected' => false, 'monitoring_profile' => 'stock_no_instance'];
                }
                $id = $this->upsertObject('inbound', 'inbound:' . $n->id, [
                    'display_name' => $name,
                    'parent_object_id' => $parent,
                    'machine_id' => $n->machine_id ? (int) $n->machine_id : null,
                    'node_id' => (int) $n->id,
                    'metadata' => $metadata,
                ]);
                $this->syncEdges($id, $parent ? [[$parent, 'depends_on']] : []);
                $counts['inbound']++;
            }
        });
        if (\Illuminate\Support\Facades\Schema::hasTable('suzu_relay_rules')) {
            DB::table('suzu_relay_rules')->chunkById(500, function ($rules) use ($machineObject, &$counts) {
                foreach ($rules as $r) {
                    $rid = (string) ($r->rule_id ?? $r->id);
                    $ruleObj = $this->upsertObject('relay_rule', 'relay_rule:' . $rid, [
                        'relay_rule_id' => $rid,
                        'machine_id' => isset($r->machine_id) ? (int) $r->machine_id : null,
                        'parent_object_id' => isset($r->machine_id, $machineObject[(int) $r->machine_id]) ? $machineObject[(int) $r->machine_id] : null,
                    ]);
                    $counts['relay_rule']++;
                    $legObj = $this->upsertObject('leg', 'leg:' . $rid, [
                        'relay_rule_id' => $rid, 'parent_object_id' => $ruleObj,
                        // M-05-R1/M-07-R1: the leg belongs to the rule's
                        // machine; ingest ownership checks rely on this.
                        'machine_id' => isset($r->machine_id) ? (int) $r->machine_id : null,
                        'metadata' => ['target_port' => $r->target_port ?? null],
                    ]);
                    $this->syncEdges($legObj, [[$ruleObj, 'depends_on']]);
                    $counts['leg']++;
                }
            });
        }
        $inboundByNode = [];
        AutohealDb::table('autoheal_objects')->where('object_type', 'inbound')->whereNotNull('node_id')
            ->chunkById(500, function ($objects) use (&$inboundByNode) {
                foreach ($objects as $o) {
                    $inboundByNode[(int) $o->node_id] = (int) $o->id;
                }
            });
        if (\Illuminate\Support\Facades\Schema::hasTable('log_entries')) {
            // F-P-16-04: the mappings table gets the same hasTable guard
            // as the other optional source tables. Previously a schema
            // with log_entries but no log_entry_mappings threw mid-sync,
            // after part of the objects were already written.
            $hasMappings = \Illuminate\Support\Facades\Schema::hasTable('log_entry_mappings');
            DB::table('log_entries')->chunkById(500, function ($entries) use ($inboundByNode, $hasMappings, &$counts) {
                // Bulk per chunk (F-P-16-03): current mapping per entry
                // (latest valid_from among open-ended rows) and every
                // referenced backend node are fetched with two queries
                // for the whole chunk, not two queries per entry.
                $mappings = [];
                if ($hasMappings) {
                    $entryIds = $entries->map(fn ($e) => $e->entry_id)->all();
                    foreach (DB::table('log_entry_mappings')->whereIn('entry_id', $entryIds)
                        ->whereNull('valid_to')->orderByDesc('valid_from')->get() as $mrow) {
                        $mappings[(int) $mrow->entry_id] ??= $mrow;
                    }
                }
                $backendIds = [];
                foreach ($mappings as $mrow) {
                    if (isset($mrow->backend_node_id)) {
                        $backendIds[(int) $mrow->backend_node_id] = true;
                    }
                }
                $backends = $backendIds === [] ? collect()
                    : DB::table('v2_server')->whereIn('id', array_keys($backendIds))->get()->keyBy('id');
                foreach ($entries as $e) {
                    // Current mapping drives both the dependency edge and the
                    // mapping_confidence the engine reads (M-05).
                    $mapping = $mappings[(int) $e->entry_id] ?? null;
                    $entryId = $this->upsertObject('entry', 'entry:' . $e->entry_id, [
                        'display_name' => $e->hostname ?? ('entry ' . $e->entry_id),
                        'metadata' => [
                            'provider' => $e->provider ?? null, 'kind' => $e->kind ?? null,
                            'mapping_confidence' => $mapping->mapping_confidence ?? null,
                            // M-04-R1: the identity probe evidence must match.
                            'target_identity' => !empty($e->hostname)
                                ? $e->hostname . ':' . ($e->port ?? '') : null,
                        ],
                    ]);
                    $desired = [];
                    if ($mapping && isset($inboundByNode[(int) $mapping->backend_node_id])) {
                        $desired[] = [$inboundByNode[(int) $mapping->backend_node_id], 'depends_on'];
                    }
                    // External resources (M-05-R1): identity is the PROVIDER
                    // dependency itself (provider + kind), shared by every
                    // entry that forwards through it - never per-entry, so a
                    // vendor fault aggregates onto ONE object.
                    if (in_array($e->kind ?? '', ['third_party_forward', 'vx_forward'], true)) {
                        $extId = $this->upsertObject('external_resource', 'external:' . ($e->provider ?? 'unknown') . ':' . ($e->kind ?? ''), [
                            'display_name' => 'external ' . ($e->provider ?? '') . ' (' . ($e->kind ?? '') . ')',
                            'metadata' => ['provider' => $e->provider ?? null, 'kind' => $e->kind ?? null],
                        ]);
                        $desired[] = [$extId, 'depends_on_external'];
                        $counts['external_resource'] = ($counts['external_resource'] ?? 0) + 1;
                    }
                    if (!empty($e->hostname)) {
                        $aliasAttrs = ['display_name' => $e->hostname];
                        // Registered expectation (M-06-R2): what the panel
                        // itself assigned this name to point at - the mapped
                        // backend node's host when it is an IP literal. This
                        // is CONFIGURATION, kept strictly separate from the
                        // authoritative/recursive measurements.
                        if ($mapping && isset($inboundByNode[(int) $mapping->backend_node_id])) {
                            $backend = $backends[(int) $mapping->backend_node_id] ?? null;
                            if ($backend && filter_var($backend->host ?? '', FILTER_VALIDATE_IP)) {
                                $aliasAttrs['metadata'] = ['registered_expectation' => $backend->host];
                            }
                        }
                        $aliasId = $this->upsertObject('dns_alias', 'dns_alias:' . $e->hostname, $aliasAttrs);
                        $desired[] = [$aliasId, 'resolves_via'];
                        $counts['dns_alias'] = ($counts['dns_alias'] ?? 0) + 1;
                    }
                    $this->syncEdges($entryId, $desired);
                }
            }, 'entry_id');
        }
        // dns_alias objects for node hosts + the subscription domains.
        foreach (DB::table('v2_server')->whereNotNull('host')->distinct()->pluck('host') as $host) {
            $this->upsertObject('dns_alias', 'dns_alias:' . $host, ['display_name' => $host]);
            $counts['dns_alias'] = ($counts['dns_alias'] ?? 0) + 1;
        }
        foreach ((array) config('autoheal.subscription_domains') as $domain) {
            $this->upsertObject('dns_alias', 'dns_alias:' . $domain, ['display_name' => $domain]);
            $counts['dns_alias'] = ($counts['dns_alias'] ?? 0) + 1;
        }
        $this->seedRetired();
        return $counts;
    }

    /**
     * First RETIRED batch: retired bridge/old machines (design 1.3, V01).
     * M-05-R1: a seed identity is created ONLY when no source machine
     * carries that IP - when one does, syncFromSources has already marked
     * that machine's own object RETIRED, and a second machine:ip: object
     * would be a duplicate identity for the same box.
     */
    public function seedRetired(): void
    {
        $sourceIps = [];
        DB::table('v2_server_machine')->chunkById(500, function ($machines) use (&$sourceIps) {
            foreach ($machines as $m) {
                $ip = $m->ip ?? $m->host ?? null;
                if ($ip) {
                    $sourceIps[$ip] = true;
                }
            }
        });
        // Also dedupe against machine objects already carrying the IP in
        // metadata (e.g. learned from another source table): one box,
        // one identity.
        AutohealDb::table('autoheal_objects')->where('object_type', 'machine')
            ->chunkById(500, function ($objects) use (&$sourceIps) {
                foreach ($objects as $o) {
                    $meta = json_decode($o->metadata ?? 'null', true) ?: [];
                    if (!empty($meta['ip'])) {
                        $sourceIps[$meta['ip']] = true;
                    }
                }
            });
        foreach (self::retiredIps() as $ip) {
            if (isset($sourceIps[$ip])) {
                continue;
            }
            $id = $this->upsertObject('machine', 'machine:ip:' . $ip, [
                'display_name' => 'retired ' . $ip,
                'metadata' => ['ip' => $ip, 'retired_seed' => true],
            ]);
            $this->setLifecycle($id, 'RETIRED', 'registry-seed');
        }
    }

    public static function instanceExpected(object $object): bool
    {
        $meta = json_decode($object->metadata ?? 'null', true) ?: [];
        return in_array($object->object_type, ['machine', 'inbound'], true)
            && ($meta['instance_expected'] ?? null) !== false
            && ($meta['stock'] ?? null) !== true
            && ($meta['monitoring_profile'] ?? null) !== 'stock_no_instance'
            && stripos($object->display_name ?? '', self::stockNameMarker()) === false;
    }

    /** RETIRED/DISABLED objects are excluded from availability + action candidates. */
    public static function isActionable(object $object): bool
    {
        return !in_array($object->lifecycle_state, ['RETIRED', 'DISABLED'], true);
    }
}
