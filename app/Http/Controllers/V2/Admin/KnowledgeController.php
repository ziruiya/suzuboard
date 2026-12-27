<?php

namespace App\Http\Controllers\V2\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\KnowledgeSave;
use App\Models\Knowledge;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class KnowledgeController extends Controller
{
    public function fetch(Request $request)
    {
        if ($request->input('id')) {
            $knowledge = Knowledge::find($request->input('id'));
            if (!$knowledge)
                return $this->fail([400202, '知识不存在']);
            return $this->success($knowledge->toArray());
        }
        $data = Knowledge::select(['title', 'id', 'updated_at', 'category', 'show'])
            ->orderBy('sort', 'ASC')
            ->get();
        return $this->success($data);
    }

    public function getCategory(Request $request)
    {
        // F-P-06-10: only the distinct category names are needed; do not
        // load every column of the whole table just to group in memory.
        // A null category collapses to '' exactly as the old groupBy keys did.
        $categories = Knowledge::query()->distinct()->pluck('category')
            ->map(static fn ($category) => $category ?? '')
            ->unique()->values()->all();
        return $this->success($categories);
    }

    public function save(KnowledgeSave $request)
    {
        $params = $request->validated();

        if (!$request->input('id')) {
            if (!Knowledge::create($params)) {
                return $this->fail([500, '创建失败']);
            }
        } else {
            try {
                $knowledge = Knowledge::find($request->input('id'));
                if (!$knowledge) {
                    return $this->fail([400202, '知识不存在']);
                }
                $knowledge->update($params);
            } catch (\Exception $e) {
                \Log::error($e);
                // F-P-06-09: this is the update branch; the create wording
                // was a stale copy-paste and misleads both UI and triage.
                return $this->fail([500, '更新失败']);
            }
        }

        return $this->success(true);
    }

    public function show(Request $request)
    {
        $request->validate([
            'id' => 'required|numeric'
        ], [
            'id.required' => '知识库ID不能为空'
        ]);
        $knowledge = Knowledge::find($request->input('id'));
        if (!$knowledge) {
            throw new ApiException('知识不存在');
        }
        $knowledge->show = !$knowledge->show;
        if (!$knowledge->save()) {
            throw new ApiException('保存失败');
        }

        return $this->success(true);
    }

    public function sort(Request $request)
    {
        $params = $request->validate([
            'ids' => 'required|array'
        ], [
            'ids.required' => '参数有误',
            'ids.array' => '参数有误'
        ]);
        try {
            DB::transaction(function () use ($params): void {
                foreach ($params['ids'] as $position => $id) {
                    if (!is_int($position) || !(is_int($id) || (is_string($id) && ctype_digit($id)))) {
                        throw new ApiException('参数有误');
                    }
                    $record = Knowledge::query()->lockForUpdate()->find($id);
                    if (!$record) {
                        throw new ApiException('参数有误');
                    }
                    $record->timestamps = false;
                    if (!$record->update(['sort' => $position + 1])) {
                        throw new \RuntimeException('保存失败');
                    }
                }
            });
        } catch (ApiException $e) {
            throw $e;
        } catch (\Exception $e) {
            throw new ApiException('保存失败');
        }
        return $this->success(true);
    }

    public function drop(Request $request)
    {
        $request->validate([
            'id' => 'required|numeric'
        ], [
            'id.required' => '知识库ID不能为空'
        ]);
        $knowledge = Knowledge::find($request->input('id'));
        if (!$knowledge) {
            return $this->fail([400202, '知识不存在']);
        }
        if (!$knowledge->delete()) {
            return $this->fail([500, '删除失败']);
        }

        return $this->success(true);
    }
}
