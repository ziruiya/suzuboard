<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Services\UpdateService;

class UpdateController extends Controller
{
    protected $updateService;

    public function __construct(UpdateService $updateService)
    {
        $this->updateService = $updateService;
    }

    public function checkUpdate()
    {
        return $this->success($this->updateService->checkForUpdates());
    }

    public function executeUpdate(\Illuminate\Http\Request $request)
    {
        // F-P-09-10: whole-site self-update is high-impact; require an
        // authenticated actor and leave an audit record of who fired it.
        $actor = $request->user();
        if (!$actor) {
            return $this->fail([401, 'Unauthenticated']);
        }
        \Illuminate\Support\Facades\Log::info('admin.update.execute', [
            'actor_id' => (int) $actor->id,
            'actor_email' => $actor->email,
            'ip' => $request->ip(),
        ]);
        $result = $this->updateService->executeUpdate();
        return $result['success'] ? $this->success($result) : $this->fail([500, $result['message']]);
    }
}