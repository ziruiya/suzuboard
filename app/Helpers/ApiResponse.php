<?php

namespace App\Helpers;

use App\Helpers\ResponseEnum;
use App\Exceptions\BusinessException;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

trait ApiResponse
{
    /**
     * 成功
     * @param mixed $data
     * @param array $codeResponse
     * @return JsonResponse
     */
    public function success($data = null, $codeResponse = ResponseEnum::HTTP_OK): JsonResponse
    {
        return $this->jsonResponse('success', $codeResponse, $data, null);
    }

    /**
     * 失败
     * @param array $codeResponse
     * @param mixed $data
     * @param mixed $error
     * @return JsonResponse
     */
    public function fail($codeResponse = ResponseEnum::HTTP_ERROR, $data = null, $error = null): JsonResponse
    {
        return $this->jsonResponse('fail', $codeResponse, $data, $error);
    }

    /**
     * json响应
     * @param $status
     * @param $codeResponse
     * @param $data
     * @param $error
     * @return JsonResponse
     */
    private function jsonResponse($status, $codeResponse, $data, $error): JsonResponse
    {
        list($code, $message) = $codeResponse;
        return response()
            ->json([
                'status' => $status,
                // 'code'    => $code,
                'message' => $message,
                'data' => $data ?? null,
                'error' => $error,
            ], $this->httpStatusFor((int) $code, $status));
    }

    /**
     * F-P-03-44: the HTTP status used to be derived by taking the
     * first three decimal digits of the business code. That made the
     * default failure code HTTP_ERROR=[200002] answer HTTP 200 — a
     * failure indistinguishable from success for any monitor, gateway
     * or client keying on the status code — and produced non-standard
     * statuses for codes that do not start with a valid HTTP status
     * (e.g. the five-digit 23001 became HTTP 230). Derive the status
     * from the business code only when its first three digits are a
     * real HTTP status (100-599); otherwise fall back by outcome:
     * success -> 200, failure -> 500. A failure must never answer 2xx.
     */
    private function httpStatusFor(int $code, string $status): int
    {
        $prefix = (int) substr((string) $code, 0, 3);
        if ($prefix >= 100 && $prefix <= 599) {
            if ($status === 'fail' && $prefix < 400) {
                return 500;
            }
            return $prefix;
        }
        return $status === 'fail' ? 500 : 200;
    }


    public function paginate(LengthAwarePaginator $page)
    {
        return response()->json([
            'total' => $page->total(),
            'current_page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'last_page' => $page->lastPage(),
            'data' => $page->items()
        ]);
    }

    /**
     * 业务异常返回
     * @param array $codeResponse
     * @param string $info
     * @throws BusinessException
     */
    public function throwBusinessException(array $codeResponse = ResponseEnum::HTTP_ERROR, string $info = '')
    {
        throw new BusinessException($codeResponse, $info);
    }
}