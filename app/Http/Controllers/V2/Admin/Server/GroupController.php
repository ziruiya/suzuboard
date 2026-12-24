<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class GroupController extends Controller
{
    public function fetch(Request $request): JsonResponse
    {
        $serverGroups = ServerGroup::query()
            ->orderByDesc('id')
            ->withCount('users')
            ->get();

        // F-P-07-32: server_count used to fire one count query per
        // group through the model accessor. Load every server's
        // group_ids once and count membership in PHP (int-cast on
        // both sides, so JSON-stored ints and strings count alike).
        $counts = [];
        foreach (Server::query()->pluck('group_ids') as $groupIds) {
            if (is_string($groupIds)) {
                $groupIds = json_decode($groupIds, true);
            }
            foreach ((array) $groupIds as $gid) {
                $counts[(int) $gid] = ($counts[(int) $gid] ?? 0) + 1;
            }
        }
        // The model's server_count Attribute accessor would shadow a
        // setAttribute() value during serialization, so the batched
        // count is written into the plain response array instead.
        $data = $serverGroups->map(function ($group) use ($counts) {
            $row = $group->toArray();
            $row['server_count'] = $counts[(int) $group->id] ?? 0;
            return $row;
        });

        return $this->success($data);
    }

    public function save(Request $request)
    {
        // F-P-07-30: name gets a length cap and a duplicate check, and
        // updating a missing group is a structured 400202 instead of
        // an Error stack from assigning a property on null.
        $name = $request->input('name');
        if (!is_string($name) || trim($name) === '') {
            return $this->fail([422, '组名不能为空']);
        }
        if (mb_strlen($name) > 255) {
            return $this->fail([422, '组名过长']);
        }
        $duplicate = ServerGroup::where('name', $name)
            ->when($request->input('id'), fn ($q) => $q->where('id', '!=', (int) $request->input('id')))
            ->exists();
        if ($duplicate) {
            return $this->fail([422, '组名已存在']);
        }

        if ($request->input('id')) {
            $serverGroup = ServerGroup::find($request->input('id'));
            if (!$serverGroup) {
                return $this->fail([400202, '组不存在']);
            }
        } else {
            $serverGroup = new ServerGroup();
        }

        $serverGroup->name = $name;
        return $this->success($serverGroup->save());
    }

    public function drop(Request $request)
    {
        // FIX-P7 (F-P-07-31): normalize the id to int once, up front.
        // group_ids is a JSON array of integer ids; whereJsonContains
        // is type-sensitive, so the raw request string could miss
        // in-use servers and let a referenced group be deleted.
        $groupId = (int) $request->input('id');

        $serverGroup = ServerGroup::find($groupId);
        if (!$serverGroup) {
            return $this->fail([400202, '组不存在']);
        }
        if (Server::whereJsonContains('group_ids', $groupId)->exists()) {
            return $this->fail([400, '该组已被节点所使用，无法删除']);
        }

        if (Plan::where('group_id', $groupId)->exists()) {
            return $this->fail([400, '该组已被订阅所使用，无法删除']);
        }
        if (User::where('group_id', $groupId)->exists()) {
            return $this->fail([400, '该组已被用户所使用，无法删除']);
        }
        return $this->success($serverGroup->delete());
    }
}
