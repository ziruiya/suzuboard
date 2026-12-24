<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\NodeSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class NodeUserSyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 2;
    public $timeout = 10;

    public function __construct(
        private readonly int $userId,
        private readonly string $action,
        private readonly ?int $oldGroupId = null,
        private readonly array $groupIds = [],
    ) {
        $this->onQueue('node_sync');
    }

    public static function refreshGroups(array $groupIds): void
    {
        self::dispatch(0, 'refresh_groups', groupIds: $groupIds);
    }

    public function handle(): void
    {
        if ($this->action === 'refresh_groups') {
            foreach ($this->groupIds as $groupId) {
                NodeSyncService::notifyUsersUpdatedByGroup($groupId);
            }
            return;
        }

        $user = User::find($this->userId);

        if ($this->action === 'updated' || $this->action === 'created') {
            if ($this->oldGroupId) {
                NodeSyncService::notifyUserRemovedFromGroup($this->userId, $this->oldGroupId);
            }
            if ($user) {
                NodeSyncService::notifyUserChanged($user);
            } elseif (!$this->oldGroupId) {
                // R2-P3-056 (F-P-12-10): the user is already gone and no
                // old group was recorded, so — exactly like the 'deleted'
                // branch below — the uuid may sit in any node group:
                // converge by removing it from all of them instead of
                // silently leaving stale node-side state behind.
                NodeSyncService::notifyUserRemovedFromAllGroups($this->userId);
            }
        } elseif ($this->action === 'deleted') {
            if ($this->oldGroupId) {
                NodeSyncService::notifyUserRemovedFromGroup($this->userId, $this->oldGroupId);
            } else {
                // D-P1-22: the deleted user had no group recorded, so its
                // uuid may sit in any node group: remove it from all of them.
                NodeSyncService::notifyUserRemovedFromAllGroups($this->userId);
            }
        } else {
            // R2-P3-056 (F-P-12-10): an action outside the known set must
            // never fall through silently — a producer typo would
            // otherwise drop the sync forever with no trace.
            Log::warning('NodeUserSyncJob: unknown action dropped', [
                'user_id' => $this->userId,
                'action' => $this->action,
            ]);
        }
    }
}
