<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ServerSave;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\SuzuNodeProfile;
use App\Services\Relay\MachineRoleService;
use App\Services\Relay\RelayValidationException;
use App\Services\ServerService;
use App\Services\Shard\EnterpriseDependencyException;
use App\Services\Shard\ShardEnterpriseGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ManageController extends Controller
{
    public function getNodes(Request $request)
    {
        $profiles = SuzuNodeProfile::all()->keyBy('server_id');
        // F-P-08-01: batch-load groups and parents for the whole list
        // (one query each) instead of one query per node in the map.
        $allServers = ServerService::getAllServers();
        $groupIds = $allServers->flatMap(fn ($s) => $s['group_ids'] ?? [])->unique()->values();
        $groupsById = ServerGroup::whereIn('id', $groupIds)->get(['name', 'id'])->keyBy('id');
        $parentsById = Server::whereIn('id', $allServers->pluck('parent_id')->filter()->unique()->values())
            ->get()->keyBy('id');
        $servers = $allServers->map(function ($item) use ($profiles, $groupsById, $parentsById) {
            $item['suzu_profile'] = $profiles->get($item->id);
            $item['groups'] = collect($item['group_ids'] ?? [])
                ->map(fn ($gid) => $groupsById->get($gid))->filter()->values();
            $item['parent'] = $item->parent_id ? $parentsById->get($item->parent_id) : null;
            return $item;
        });
        return $this->success($servers);
    }

    public function sort(Request $request)
    {
        // F-P-08-02: the former runtime post-size override here was
        // a no-op (that setting is PHP_INI_PERDIR and the request body
        // is already parsed by the time this runs) - removed.
        $params = $request->validate([
            '*.id' => 'numeric',
            '*.order' => 'numeric'
        ]);

        try {
            DB::beginTransaction();
            collect($params)->each(function ($item) {
                if (isset($item['id']) && isset($item['order'])) {
                    Server::where('id', $item['id'])->update(['sort' => $item['order']]);
                }
            });
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e);
            return $this->fail([500, '保存失败']);

        }
        return $this->success(true);
    }

    public function save(ServerSave $request)
    {
        $params = $request->validated();
        $profile = $params['suzu_profile'] ?? null;
        unset($params['suzu_profile']);
        if (!empty($params['machine_id'])) {
            $assignError = MachineRoleService::nodeAssignmentError((int) $params['machine_id']);
            if ($assignError) {
                return $this->fail([400210, $assignError]);
            }
        }
        // F-P-08-04: a profile payload without a code is malformed;
        // reject it up front instead of writing a null profile_code.
        if ($profile !== null && empty($profile['code'])) {
            return $this->fail([422, 'suzu_profile.code 不能为空']);
        }
        try {
            DB::transaction(function () use ($request, $params, $profile) {
                // R05: re-check under the machine row lock, inside the
                // transaction — the unlocked pre-check above can race a
                // concurrent role switch; the locked gate cannot.
                if (!empty($params['machine_id'])) {
                    MachineRoleService::assertAssignableLocked((int) $params['machine_id']);
                }
                if ($request->input('id')) {
                    $server = Server::query()->lockForUpdate()->findOrFail($request->input('id'));
                    // Shard B4 (design §8.2): disabling an enterprise-
                    // carrying node through the full save form is
                    // refused with the dependency list, before any
                    // field is written.
                    if (array_key_exists('enabled', $params) && !$params['enabled'] && $server->enabled) {
                        app(ShardEnterpriseGuard::class)->assertServerOperationAllowed(
                            $server, ShardEnterpriseGuard::OP_DISABLE);
                    }
                    if (isset($params['protocol_settings']) && ($params['type'] ?? null) === $server->type) {
                        // List responses omit these fields. Keep them when an edit does too.
                        $storedSettings = $server->protocol_settings;
                        foreach (Server::PRIVATE_PROTOCOL_FIELDS as $field) {
                            $stored = data_get($storedSettings, $field);
                            $parent = substr($field, 0, strrpos($field, '.'));
                            if ($stored !== null && is_array(data_get($params['protocol_settings'], $parent))
                                && !Arr::has($params['protocol_settings'], $field)) {
                                Arr::set($params['protocol_settings'], $field, $stored);
                            }
                        }
                    }
                    $server->update($params);
                } else {
                    $server = Server::create($params);
                }
                if ($profile !== null) {
                    SuzuNodeProfile::updateOrCreate(
                        ['server_id' => $server->id],
                        [
                            'profile_code' => $profile['code'],
                            'schema_version' => 1,
                            'relay_policy' => $profile['relay_policy'] ?? 'required',
                            'rollout_stage' => $profile['rollout_stage'] ?? 'draft',
                            'client_policy' => 'standard',
                            'udp_enabled' => (bool) ($profile['udp_enabled'] ?? false),
                        ]
                    );
                }
            });
            return $this->success(true);
        } catch (RelayValidationException $e) {
            return $this->fail([400210, $e->getMessage()]);
        } catch (EnterpriseDependencyException $e) {
            return $this->fail([422, $e->getMessage()], ['dependencies' => $e->dependencies]);
        } catch (\Throwable $e) {
            // Database exceptions can interpolate the submitted protocol settings.
            Log::error('Server settings save failed', ['id' => $request->input('id'), 'exception_type' => $e::class]);
            return $this->fail([500, '保存失败']);
        }
    }

    public function update(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|integer',
            'show' => 'nullable|integer',
            'machine_id' => 'nullable|integer',
            'enabled' => 'nullable|boolean',
        ]);

        $server = Server::find($request->id);
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }

        try {
            DB::transaction(function () use (&$server, $params) {
                // F-P-08-05: re-read under lockForUpdate inside the
                // transaction (same discipline as save()) - the guard
                // decisions and field writes below must run on the
                // locked, current row, not the unlocked snapshot read
                // before the transaction.
                $locked = Server::query()->lockForUpdate()->find($server->id);
                if (!$locked) {
                    throw new \RuntimeException("server vanished before update");
                }
                $server = $locked;
                // Shard B4 (design §8.2): disabling or re-homing an
                // enterprise-carrying node is refused with the
                // dependency list, before any field is written.
                $guard = app(ShardEnterpriseGuard::class);
                if (array_key_exists('enabled', $params) && !$params['enabled'] && $server->enabled) {
                    $guard->assertServerOperationAllowed($server, ShardEnterpriseGuard::OP_DISABLE);
                }
                if (array_key_exists('machine_id', $params)
                    && ($params['machine_id'] ?: null) !== ($server->machine_id ?: null)) {
                    $guard->assertServerOperationAllowed($server, ShardEnterpriseGuard::OP_REASSIGN);
                }
                if (array_key_exists('show', $params)) {
                    $server->show = (int) $params['show'];
                }
                if (array_key_exists('machine_id', $params)) {
                    if (!empty($params['machine_id'])) {
                        // R05: locked gate inside the transaction (the
                        // unlocked pre-check pattern used before raced
                        // concurrent role switches).
                        MachineRoleService::assertAssignableLocked((int) $params['machine_id']);
                    }
                    $server->machine_id = $params['machine_id'] ?: null;
                }
                if (array_key_exists('enabled', $params)) {
                    $server->enabled = (bool) $params['enabled'];
                }
                if (!$server->save()) {
                    throw new \RuntimeException('save failed');
                }
            });
        } catch (RelayValidationException $e) {
            return $this->fail([400210, $e->getMessage()]);
        } catch (EnterpriseDependencyException $e) {
            return $this->fail([422, $e->getMessage()], ['dependencies' => $e->dependencies]);
        } catch (\Throwable $e) {
            Log::error($e);
            return $this->fail([500, '保存失败']);
        }

        return $this->success(true);
    }

    /**
     * 删除
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function drop(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
        ]);
        $server = Server::find($request->id);
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }
        // Shard B4 (design §8.2): deleting an enterprise-carrying
        // node is refused with the dependency list.
        // F-P-08-06: guard check and delete now run in one transaction
        // on a lockForUpdate re-read, so ownership cannot change
        // between the guard passing and the delete landing.
        try {
            return DB::transaction(function () use ($request) {
                $server = Server::query()->lockForUpdate()->find($request->id);
                if (!$server) {
                    return $this->fail([400202, '服务器不存在']);
                }
                app(ShardEnterpriseGuard::class)->assertServerOperationAllowed(
                    $server, ShardEnterpriseGuard::OP_DELETE);
                if ($server->delete() === false) {
                    return $this->fail([500, '删除失败']);
                }
                return $this->success(true);
            });
        } catch (EnterpriseDependencyException $e) {
            return $this->fail([422, $e->getMessage()], ['dependencies' => $e->dependencies]);
        }
    }

    /**
     * 批量删除节点
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function batchDelete(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
        ]);

        $ids = $request->input('ids');
        if (empty($ids)) {
            return $this->fail([400, '请选择要删除的节点']);
        }

        // Shard B4 (design §8.2): a batch delete containing any
        // enterprise-carrying node is refused as a whole, with the
        // dependency list — never partially applied.
        // F-P-08-06: guard + delete in one transaction over locked
        // rows; whereIn()->delete() returns an int row count (never
        // false), so the old === false failure branch was dead - a
        // zero-row delete is now reported as a failure.
        try {
            return DB::transaction(function () use ($ids) {
                $guard = app(ShardEnterpriseGuard::class);
                foreach (Server::whereIn('id', $ids)->lockForUpdate()->get() as $server) {
                    $guard->assertServerOperationAllowed($server, ShardEnterpriseGuard::OP_DELETE);
                }
                $deleted = Server::whereIn('id', $ids)->delete();
                if ($deleted === 0) {
                    return $this->fail([500, '批量删除失败']);
                }
                return $this->success(true);
            });
        } catch (EnterpriseDependencyException $e) {
            return $this->fail([422, $e->getMessage()], ['dependencies' => $e->dependencies]);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '批量删除失败']);
        }
    }

    /**
     * 重置节点流量
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function resetTraffic(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
        ]);

        $server = Server::find($request->id);
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }

        try {
            $server->u = 0;
            $server->d = 0;
            $server->save();
            
            Log::info("Server {$server->id} ({$server->name}) traffic reset by admin");
            return $this->success(true);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '重置失败']);
        }
    }

    /**
     * 批量重置节点流量
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function batchResetTraffic(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
        ]);

        $ids = $request->input('ids');
        if (empty($ids)) {
            return $this->fail([400, '请选择要重置的节点']);
        }

        try {
            Server::whereIn('id', $ids)->update([
                'u' => 0,
                'd' => 0,
            ]);
            
            Log::info("Servers " . implode(',', $ids) . " traffic reset by admin");
            return $this->success(true);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '批量重置失败']);
        }
    }

    /**
     * 批量更新节点属性（show等）
     */
    public function batchUpdate(Request $request)
    {
        $params = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
            'show' => 'nullable|integer|in:0,1',
            'enabled' => 'nullable|boolean',
            'machine_id' => 'nullable|integer',
        ]);

        $ids = $params['ids'];
        if (empty($ids)) {
            return $this->fail([400, '请选择要更新的节点']);
        }

        $update = [];
        if (array_key_exists('show', $params) && $params['show'] !== null) {
            $update['show'] = (int) $params['show'];
        }
        if (array_key_exists('enabled', $params) && $params['enabled'] !== null) {
            $update['enabled'] = (bool) $params['enabled'];
        }
        if (array_key_exists('machine_id', $params)) {
            if (!empty($params['machine_id'])) {
                $assignError = MachineRoleService::nodeAssignmentError((int) $params['machine_id']);
                if ($assignError) {
                    return $this->fail([400210, $assignError]);
                }
            }
            $update['machine_id'] = $params['machine_id'] ?: null;
        }

        if (empty($update)) {
            return $this->fail([400, '没有可更新的字段']);
        }

        try {
            $servers = Server::whereIn('id', $ids)->get();
            // Shard B4 (design §8.2): batch disable / re-home of an
            // enterprise-carrying node is refused with the list,
            // before the transaction writes anything.
            $guard = app(ShardEnterpriseGuard::class);
            foreach ($servers as $server) {
                if (array_key_exists('enabled', $update) && !$update['enabled'] && $server->enabled) {
                    $guard->assertServerOperationAllowed($server, ShardEnterpriseGuard::OP_DISABLE);
                }
                if (array_key_exists('machine_id', $update)
                    && ($update['machine_id'] ?: null) !== ($server->machine_id ?: null)) {
                    $guard->assertServerOperationAllowed($server, ShardEnterpriseGuard::OP_REASSIGN);
                }
            }
            DB::transaction(function () use ($servers, $update) {
                // R05: locked gate inside the transaction, before any row
                // is written (see update()).
                if (!empty($update['machine_id'])) {
                    MachineRoleService::assertAssignableLocked((int) $update['machine_id']);
                }
                /** @var Server $server */
                foreach ($servers as $server) {
                    $server->update($update);
                }
            });
            return $this->success(true);
        } catch (RelayValidationException $e) {
            return $this->fail([400210, $e->getMessage()]);
        } catch (EnterpriseDependencyException $e) {
            return $this->fail([422, $e->getMessage()], ['dependencies' => $e->dependencies]);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '批量更新失败']);
        }
    }

    /**
     * 复制节点
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function copy(Request $request)
    {
        // F-P-08-07: validate id, run in a transaction, check save()
        // results and copy the SuzuNodeProfile alongside the server
        // row so the copy behaves like its source.
        $request->validate(['id' => 'required|integer']);
        $server = Server::find($request->input('id'));
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }

        // R05: replicate() carries machine_id over verbatim — it is a
        // node-assignment write path and must pass the same role gate
        // (the source machine may have become a relay machine since the
        // node was created).
        if (!empty($server->machine_id)) {
            $assignError = MachineRoleService::nodeAssignmentError((int) $server->machine_id);
            if ($assignError) {
                return $this->fail([400210, $assignError]);
            }
        }

        try {
            DB::transaction(function () use ($server) {
                $copiedServer = $server->replicate();
                $copiedServer->show = 0;
                $copiedServer->code = null;
                $copiedServer->u = 0;
                $copiedServer->d = 0;
                if (!$copiedServer->save()) {
                    throw new \RuntimeException('copy save failed');
                }
                $srcProfile = SuzuNodeProfile::where('server_id', $server->id)->first();
                if ($srcProfile) {
                    $newProfile = $srcProfile->replicate();
                    $newProfile->server_id = $copiedServer->id;
                    if (!$newProfile->save()) {
                        throw new \RuntimeException('profile copy save failed');
                    }
                }
            });
        } catch (\Throwable $e) {
            Log::error($e);
            return $this->fail([500, '复制失败']);
        }

        return $this->success(true);
    }

    /**
     * Generate ECH (Encrypted Client Hello) key pair.
     * Returns PEM-encoded ECH key (server-side) and ECH config (client-side).
     */
    public function generateEchKey(Request $request)
    {
        // F-P-08-08/09: public_name is now required (the former
        // 'ech.example.com' default was a deployable fingerprint) and
        // must be a syntactically valid hostname - ASCII labels only,
        // no spaces/control characters - before it is packed into the
        // ECHConfig.
        $publicName = $request->input('public_name');
        $label = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?';
        if (!is_string($publicName) || strlen($publicName) < 1 || strlen($publicName) > 253
            || !preg_match('/^' . $label . '(\.' . $label . ')*$/', $publicName)) {
            throw new ApiException('public_name must be a valid domain (1-253 bytes)');
        }

        // Generate X25519 key pair
        $privateKey = random_bytes(32);
        $publicKey = sodium_crypto_scalarmult_base($privateKey);

        $configId = random_int(0, 255);

        // Build ECHConfigContents (draft-ietf-tls-esni-18)
        $contents = '';
        $contents .= pack('C', $configId);                // config_id
        $contents .= pack('n', 0x0020);                   // kem_id: DHKEM(X25519)
        $contents .= pack('n', 32) . $publicKey;          // public_key (length-prefixed)
        // cipher_suites: 2 suites × 4 bytes = 8 bytes
        $contents .= pack('n', 8);                        // cipher_suites byte length
        $contents .= pack('nn', 0x0001, 0x0001);          // HKDF-SHA256 + AES-128-GCM
        $contents .= pack('nn', 0x0001, 0x0003);          // HKDF-SHA256 + ChaCha20Poly1305
        $contents .= pack('C', 0);                        // max_name_length
        $contents .= pack('C', strlen($publicName)) . $publicName;
        $contents .= pack('n', 0);                        // extensions: empty

        // ECHConfig = version(2) + length(2) + contents
        $echConfig = pack('n', 0xfe0d) . pack('n', strlen($contents)) . $contents;

        // ECHConfigList = total_length(2) + configs
        $echConfigList = pack('n', strlen($echConfig)) . $echConfig;

        // ECH Keys = private_key_len(2) + key(32) + config_len(2) + config
        $echKeysPayload = pack('n', 32) . $privateKey . pack('n', strlen($echConfig)) . $echConfig;

        $keyPem = "-----BEGIN ECH KEYS-----\n"
            . chunk_split(base64_encode($echKeysPayload), 64, "\n")
            . "-----END ECH KEYS-----";

        $configPem = "-----BEGIN ECH CONFIGS-----\n"
            . chunk_split(base64_encode($echConfigList), 64, "\n")
            . "-----END ECH CONFIGS-----";

        return $this->success([
            'key' => $keyPem,
            'config' => $configPem,
        ]);
    }
}
