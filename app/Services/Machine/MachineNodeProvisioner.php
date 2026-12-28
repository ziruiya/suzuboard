<?php

namespace App\Services\Machine;

use App\Models\MachineFulfillment;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\ServerMachine;
use App\Models\SuzuNodeProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Business plans batch 3: materialises a bought VPS on the panel side —
 * pre-registers the ServerMachine (admin pastes the pinned install
 * command on the VPS), creates the customer's dedicated group and exactly
 * three dedicated lines on that machine: Reality (VLESS), SS1
 * (Trojan+gRPC) and SW1 (VLESS+WS), three different ports, one IP.
 *
 * The machine name follows the owner's format: 「{邮箱前缀}用户VPS {ip}」,
 * falling back to U{user_id} when the email prefix is unusable.
 */
class MachineNodeProvisioner
{
    /**
     * Pinned agent installer (ziruiya/snode).
     * FIX-P11 (F-P-24-6): the install command previously piped a mutable
     * release-tag script straight into bash with no integrity check.
     * It now pins an immutable commit and verifies the downloaded
     * script's SHA-256 before execution — the same pin the admin
     * MachineController install command uses.
     */
    public const INSTALLER_COMMIT = '8de543c3a8c6cfa99306f832f28725bdaaea6498';
    public const INSTALLER_SHA256 = 'b84a89f703d17d76cd7a8d0c397af77ad82f2a1acabf3b90fd10695e2da63a82';
    // DB-13-X: the canonical URL now comes from config/machine_installer.php
    // (single source; repository renamed to ziruiya/snode on 2026-12-28);
    // INSTALLER_URL is kept only as the default-pins literal for BC.
    public const INSTALLER_URL = 'https://raw.githubusercontent.com/ziruiya/snode/' . self::INSTALLER_COMMIT . '/install.sh';

    public static function installerUrl(): string
    {
        return (string) config('machine_installer.url', self::INSTALLER_URL);
    }

    public static function installerCommit(): string
    {
        return (string) config('machine_installer.commit', self::INSTALLER_COMMIT);
    }

    public static function installerSha256(): string
    {
        return (string) config('machine_installer.sha256', self::INSTALLER_SHA256);
    }

    public const PORT_REALITY = 443;
    public const PORT_SS1 = 8443;
    public const PORT_SW1 = 8444;

    public const SORT_REALITY = 341;
    public const SORT_SS1 = 342;
    public const SORT_SW1 = 343;

    public static function machineNameFor(User $user, string $ip): string
    {
        $prefix = '';
        if ($user->email && str_contains($user->email, '@')) {
            $prefix = preg_replace('/[^A-Za-z0-9._-]/', '', explode('@', $user->email)[0]) ?? '';
        }
        if ($prefix === '') {
            $prefix = 'U' . $user->id;
        }
        return $prefix . '用户VPS ' . $ip;
    }

    /** The pinned, checksum-verified machine-mode install command for the admin page. */
    public static function installCommand(ServerMachine $machine, ?string $panelUrl = null): string
    {
        $panelUrl = rtrim((string) ($panelUrl ?: admin_setting('app_url')), '/');
        if (!preg_match('/^[a-f0-9]{40}$/D', self::installerCommit()) || !preg_match('/^[a-f0-9]{64}$/D', self::installerSha256())) {
            throw new \RuntimeException('Missing installer pin');
        }
        // Download, verify and execute the same private file under one
        // privilege boundary (mirrors MachineController::buildInstallCommand).
        // F-P-24-11: the machine token travels in the XBOARD_NODE_TOKEN
        // environment variable, never as a --token argv element of the
        // installer: the installer's process tree (bash ./install.sh
        // and its children, visible in the VPS process list for the
        // whole install) no longer carries the credential in argv.
        // Residual: the one-liner the admin pastes still contains the
        // token as the env assignment, so the admin's own shell history
        // on that box still sees it — removing that too would require
        // an out-of-band token channel, which a paste-to-install flow
        // does not have. The pinned installer reads XBOARD_NODE_TOKEN
        // (pin 8de543c, config/machine_installer.php);
        // MachineController's duplicate builder carries the same env
        // channel.
        $install = <<<'BASH'
set -eu
dir=$(mktemp -d)
trap 'rm -rf -- "$dir"' EXIT
curl -q -fsS --proto '=https' "$1" -o "$dir/install.sh"
cd "$dir"
printf '%s  install.sh\n' "$2" | sha256sum --check --status -
shift 2
bash ./install.sh "$@"
BASH;
        return sprintf(
            'sudo env XBOARD_NODE_TOKEN=%s bash -c %s -- %s %s --mode machine --panel %s --machine-id %d',
            escapeshellarg((string) $machine->token),
            escapeshellarg($install),
            escapeshellarg(self::installerUrl()),
            escapeshellarg(self::installerSha256()),
            escapeshellarg($panelUrl),
            $machine->id
        );
    }

    /**
     * Create machine + dedicated group + the three nodes for a fulfilment
     * whose public IP has been backfilled. Idempotent per fulfilment:
     * a second call returns the already-provisioned artefacts.
     *
     * @return array{machine: ServerMachine, group: ServerGroup, servers: array<string, Server>}
     */
    public function provision(MachineFulfillment $fulfillment): array
    {
        return DB::transaction(function () use ($fulfillment) {
            $seed = MachineFulfillment::where('id', $fulfillment->id)->firstOrFail();
            $machine = null;
            if ($seed->machine_id) {
                $machine = ServerMachine::where('id', $seed->machine_id)->lockForUpdate()->first();
                if (!$machine) {
                    throw new \RuntimeException('fulfilment machine binding changed under lock; retry');
                }
            }
            $fulfillment = MachineFulfillment::where('id', $seed->id)->lockForUpdate()->firstOrFail();
            if ((int) ($seed->machine_id ?? 0) !== (int) ($fulfillment->machine_id ?? 0)) {
                throw new \RuntimeException('fulfilment machine binding changed under lock; retry');
            }
            if ($fulfillment->region_switch_pending) {
                throw new \InvalidArgumentException('region switch retirement is pending');
            }
            if ($fulfillment->machine_id) {
                $machine = ServerMachine::where('id', $fulfillment->machine_id)->lockForUpdate()->first();
                if (!$machine) {
                    throw new \RuntimeException('fulfilment machine binding changed under lock; retry');
                }
            }
            if ($fulfillment->machine_id) {
                $otherOwner = MachineFulfillment::where('machine_id', $machine->id)
                    ->where('id', '!=', $fulfillment->id)
                    ->exists();
                $nodeIds = $fulfillment->nodeIds();
                $machineNodeIds = Server::where('machine_id', $machine->id)->pluck('id')
                    ->map(fn($id) => (int) $id)->all();
                $nodeIds = array_values(array_unique($nodeIds));
                $machineNodeIds = array_values(array_unique($machineNodeIds));
                sort($nodeIds);
                sort($machineNodeIds);
                if ($otherOwner || count($nodeIds) !== 3 || $nodeIds !== $machineNodeIds) {
                    throw new \RuntimeException('refusing to adopt a machine not exclusively provisioned for fulfilment #' . $fulfillment->id);
                }

                $group = ServerGroup::findOrFail($fulfillment->group_id);
                $servers = [
                    'reality' => Server::find($fulfillment->reality_server_id),
                    'ss1' => Server::find($fulfillment->ss1_server_id),
                    'sw1' => Server::find($fulfillment->sw1_server_id),
                ];
                foreach ($servers as $server) {
                    if (!$server
                        || (int) $server->machine_id !== (int) $machine->id
                        || !is_array($server->group_ids)
                        || !in_array((string) $group->id, array_map('strval', $server->group_ids), true)) {
                        throw new \RuntimeException('refusing to adopt a machine not exclusively provisioned for fulfilment #' . $fulfillment->id);
                    }
                }

                return [
                    'machine' => $machine,
                    'group' => $group,
                    'servers' => $servers,
                ];
            }

            $user = User::findOrFail($fulfillment->user_id);
            $ip = (string) $fulfillment->public_ip;
            $machineName = self::machineNameFor($user, $ip);
            // F-01d: always constructing a fresh ServerMachine prevents
            // assignment of an existing fleet machine to a fulfilment.
            $machine = ServerMachine::create([
                'name' => $machineName,
                'token' => ServerMachine::generateToken(),
                'notes' => '独享整机履约 #' . $fulfillment->id . '（订单 ' . $fulfillment->order_id . '）',
                'is_active' => true,
            ]);

            // ServerGroup is fully guarded in this codebase: build it the
            // same way GroupController does.
            $group = new ServerGroup();
            $group->name = $machineName . ' 专属组';
            $group->save();

            $servers = [
                'reality' => $this->createRealityNode($machine, $group, $ip, $machineName),
                'ss1' => $this->createSs1Node($machine, $group, $ip, $machineName),
                'sw1' => $this->createSw1Node($machine, $group, $ip, $machineName),
            ];

            $fulfillment->machine_id = $machine->id;
            $fulfillment->group_id = $group->id;
            $fulfillment->reality_server_id = $servers['reality']->id;
            $fulfillment->ss1_server_id = $servers['ss1']->id;
            $fulfillment->sw1_server_id = $servers['sw1']->id;
            $fulfillment->provisioned_at = now();
            $fulfillment->save();

            return ['machine' => $machine, 'group' => $group, 'servers' => $servers];
        });
    }

    private function baseNode(ServerMachine $machine, ServerGroup $group, string $ip, string $name, int $port, int $sort): array
    {
        return [
            'name' => $name,
            'host' => $ip,
            'port' => (string) $port,
            'server_port' => $port,
            'group_ids' => [(string) $group->id],
            'machine_id' => $machine->id,
            'show' => true,
            'enabled' => true,
            'rate' => 1,
            'sort' => $sort,
        ];
    }

    private function createRealityNode(ServerMachine $machine, ServerGroup $group, string $ip, string $machineName): Server
    {
        $keypair = sodium_crypto_box_keypair();
        $encode = fn(string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $server = Server::create(array_merge(
            $this->baseNode($machine, $group, $ip, $machineName . ' · Reality', self::PORT_REALITY, self::SORT_REALITY),
            [
                'type' => Server::TYPE_VLESS,
                'protocol_settings' => [
                    'tls' => 2,
                    'flow' => 'xtls-rprx-vision',
                    'network' => 'tcp',
                    'network_settings' => null,
                    'tls_settings' => ['server_name' => null, 'allow_insecure' => false],
                    'reality_settings' => [
                        'server_name' => 'www.icloud.com',
                        'server_port' => '443',
                        'public_key' => $encode(sodium_crypto_box_publickey($keypair)),
                        'private_key' => $encode(sodium_crypto_box_secretkey($keypair)),
                        'short_id' => bin2hex(random_bytes(8)),
                        'allow_insecure' => false,
                    ],
                    'utls' => ['enabled' => true, 'fingerprint' => 'chrome'],
                    'multiplex' => ['enabled' => false],
                    'encryption' => null,
                ],
                'cert_config' => null,
            ]
        ));
        return $server;
    }

    private function createSs1Node(ServerMachine $machine, ServerGroup $group, string $ip, string $machineName): Server
    {
        $server = Server::create(array_merge(
            $this->baseNode($machine, $group, $ip, $machineName . ' · SS1', self::PORT_SS1, self::SORT_SS1),
            [
                'type' => Server::TYPE_TROJAN,
                'protocol_settings' => [
                    'tls' => 1,
                    'flow' => null,
                    'network' => 'grpc',
                    'network_settings' => ['serviceName' => 'SuzuStream'],
                    'tls_settings' => ['server_name' => $ip, 'allow_insecure' => false],
                    'reality_settings' => null,
                    'utls' => ['enabled' => true, 'fingerprint' => 'chrome'],
                    'multiplex' => ['enabled' => false],
                    'encryption' => null,
                ],
                // Production-shaped cert config via
                // CertCredentialReference::newNodeCertConfig
                // (SB-ER-010; D-P1-03; BF-B: with central issuance
                // enabled the config is centrally managed content
                // mode and carries no DNS-01 credential at all —
                // the panel issues the certificate and delivers
                // cert+key; otherwise the D-P1-03 per-node minted
                // token shape applies). The domain is the machine's
                // public IP until ops binds a name to the box;
                // delivery verification refuses to deliver while
                // the cert source is incomplete.
                'cert_config' => \App\Services\CertCredentialReference::newNodeCertConfig($ip),
            ]
        ));
        SuzuNodeProfile::create([
            'server_id' => $server->id,
            'profile_code' => 'ss1',
            'schema_version' => 1,
            'relay_policy' => 'required',
            'rollout_stage' => 'production',
            'client_policy' => 'standard',
            'udp_enabled' => false,
        ]);
        return $server;
    }

    private function createSw1Node(ServerMachine $machine, ServerGroup $group, string $ip, string $machineName): Server
    {
        $server = Server::create(array_merge(
            $this->baseNode($machine, $group, $ip, $machineName . ' · SW1', self::PORT_SW1, self::SORT_SW1),
            [
                'type' => Server::TYPE_VLESS,
                'protocol_settings' => [
                    'tls' => 1,
                    'flow' => null,
                    'network' => 'ws',
                    'network_settings' => [
                        'path' => '/SuzuWebSocket',
                        'headers' => ['Host' => $ip],
                    ],
                    'tls_settings' => ['server_name' => $ip, 'allow_insecure' => false],
                    'reality_settings' => null,
                    'utls' => ['enabled' => true, 'fingerprint' => 'chrome'],
                    'multiplex' => ['enabled' => false],
                    'encryption' => null,
                ],
                // See createSs1Node: newNodeCertConfig picks the cert flow.
                'cert_config' => \App\Services\CertCredentialReference::newNodeCertConfig($ip),
            ]
        ));
        SuzuNodeProfile::create([
            'server_id' => $server->id,
            'profile_code' => 'sw1',
            'schema_version' => 1,
            'relay_policy' => 'required',
            'rollout_stage' => 'production',
            'client_policy' => 'standard',
            'udp_enabled' => false,
        ]);
        return $server;
    }
}
