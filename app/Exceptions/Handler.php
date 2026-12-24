<?php

namespace App\Exceptions;

use App\Helpers\ApiResponse;
use App\Helpers\ResponseEnum;
use App\Services\Plugin\InterceptResponseException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\ViewException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class Handler extends ExceptionHandler
{
    use ApiResponse;

    /**
     * A list of the exception types that are not reported.
     *
     * @var array<int, class-string<Throwable>>
     */
    protected $dontReport = [
        ApiException::class,
        InterceptResponseException::class
    ];

    /**
     * A list of the inputs that are never flashed for validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
        'token',
        'secret',
        'api_key',
        'access_token',
    ];

    /**
     * Report or log an exception.
     *
     * @param  \Throwable  $exception
     * @return void
     *
     * @throws \Throwable
     */
    public function report(Throwable $exception)
    {
        if ($this->containsServerSettings($exception)) {
            // F-P-03-41: this branch used to log one line with only the
            // exception code and skip parent::report entirely, making
            // server-settings database failures undiagnosable (no
            // message, no SQL, no trace — including possible config
            // table corruption). Keep the dedicated marker line, but
            // with the full diagnostic context, and fall through to
            // the standard reporting path as well.
            Log::error('Server protocol settings database query failed', [
                'code' => $exception->getCode(),
                'message' => $exception->getMessage(),
                'sql' => $exception instanceof QueryException ? $exception->getSql() : null,
                'exception' => get_class($exception),
            ]);
        }

        parent::report($exception);
    }

    /**
     * Render an exception into an HTTP response.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Throwable  $exception
     * @return \Symfony\Component\HttpFoundation\Response
     *
     * @throws \Throwable
     */
    public function render($request, Throwable $exception)
    {
        if (config('app.debug') && $this->containsServerSettings($exception)) {
            return $this->fail([500, __("Uh-oh, we've had some problems, we're working on it.")]);
        }

        if ($exception instanceof ViewException) {
            return $this->fail([500, '主题渲染失败。如更新主题，参数可能发生变化请重新配置主题后再试。']);
        }
        // ApiException主动抛出错误
        if ($exception instanceof ApiException) {
            $code = $exception->getCode();
            $message = $exception->getMessage();
            $errors = $exception->errors();
            return $this->fail([$code, $message],null,$errors);
        }
        if ($this->isApiRequest($request)) {
            return $this->renderApiException($request, $exception);
        }
        return parent::render($request, $exception);
    }

    /**
     * Whether the request targets the API surface (any /api/* path,
     * matched route or not).
     */
    private function isApiRequest($request): bool
    {
        return $request->is('api') || $request->is('api/*');
    }

    /**
     * FP-07: converge framework-default API error responses onto the
     * application's own JSON envelope ({status, message, data, error}).
     *
     * - Validation errors are an existing client contract: the 422
     *   {message, errors} shape is returned by the framework renderer
     *   untouched. We only force JSON negotiation, because the ForceJson
     *   route middleware never runs for unmatched routes and the
     *   framework would otherwise answer with the HTML error page.
     * - HttpResponseException already carries its own response.
     * - With app.debug on, framework debug rendering is kept as-is.
     * - Otherwise the HTTP status code stays exactly what the framework
     *   would have produced and the body is the application envelope.
     *   Messages are neutral application texts, except deliberate
     *   abort(status, message) texts, which are existing API contract
     *   (machine face) and stay verbatim. Non-HTTP exceptions never
     *   expose their message, class, file, trace or SQL.
     */
    private function renderApiException($request, Throwable $exception)
    {
        if ($exception instanceof ValidationException || $exception instanceof HttpResponseException) {
            $request->headers->set('Accept', 'application/json');
            return parent::render($request, $exception);
        }

        if (config('app.debug')) {
            return parent::render($request, $exception);
        }

        $status = match (true) {
            $exception instanceof HttpExceptionInterface => $exception->getStatusCode(),
            $exception instanceof AuthenticationException => 401,
            $exception instanceof AuthorizationException => $exception->hasStatus() ? $exception->status() : 403,
            $exception instanceof ModelNotFoundException => 404,
            default => 500,
        };

        $codeResponse = match ($status) {
            400 => ResponseEnum::CLIENT_PARAMETER_ERROR,
            401 => ResponseEnum::CLIENT_HTTP_UNAUTHORIZED,
            403 => [403001, '没有权限访问'],
            404 => ResponseEnum::CLIENT_NOT_FOUND_ERROR,
            405 => ResponseEnum::CLIENT_METHOD_HTTP_TYPE_ERROR,
            419 => [419001, '页面已过期，请刷新后重试'],
            429 => [429001, '操作频繁'],
            503 => [503001, '服务器正在维护，暂不可用'],
            500 => ResponseEnum::SYSTEM_ERROR,
            default => [$status * 1000 + 1, '请求失败'],
        };

        // Deliberate abort(status, message) texts are part of the
        // existing API contract (e.g. the machine face answers
        // 403 "Machine not found or disabled") and were already exposed
        // verbatim by the framework renderer, so keep them. Only the
        // framework-generated messages are neutralized: the router's
        // NotFoundHttpException embeds the requested route, and
        // MethodNotAllowedHttpException embeds route/method detail.
        if ($exception instanceof HttpExceptionInterface
            && !$exception instanceof NotFoundHttpException
            && !$exception instanceof MethodNotAllowedHttpException
            && trim($exception->getMessage()) !== '') {
            $codeResponse = [$codeResponse[0], $exception->getMessage()];
        }

        return $this->fail($codeResponse);
    }

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->renderable(function (InterceptResponseException $e) {
            return $e->getResponse();
        });
    }

    protected function convertExceptionToArray(Throwable $e)
    {
        return config('app.debug') ? [
            'message' => $e->getMessage(),
            'exception' => get_class($e),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => collect($e->getTrace())->map(function ($trace) {
                return Arr::except($trace, ['args']);
            })->all(),
        ] : [
            'message' => $this->isHttpException($e) ? $e->getMessage() : __("Uh-oh, we've had some problems, we're working on it."),
        ];
    }

    private function containsServerSettings(Throwable $exception): bool
    {
        return $exception instanceof QueryException
            && str_contains(strtolower($exception->getSql()), 'v2_server')
            && str_contains(strtolower($exception->getSql()), 'protocol_settings');
    }
}
