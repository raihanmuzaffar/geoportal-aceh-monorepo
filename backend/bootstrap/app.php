<?php

use App\Console\Commands\RecoverUndispatchedMlTrainingJobsCommand;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\EnsureUserHasRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        RecoverUndispatchedMlTrainingJobsCommand::class,
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );

        $middleware->prependToGroup('api', AssignRequestId::class);

        $middleware->alias([
            'role' => EnsureUserHasRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $resolveRequestId = static function (Request $request): string {
            $id = $request->attributes->get(AssignRequestId::ATTRIBUTE_KEY)
                ?? $request->header('X-Request-Id')
                ?? $request->header('X-Correlation-ID');

            return is_string($id) && preg_match('/^[A-Za-z0-9._:-]{1,128}$/', trim($id)) === 1
                ? trim($id)
                : (string) Str::uuid();
        };

        $exceptions->render(function (\Throwable $exception, Request $request) use ($resolveRequestId) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            $requestId = $resolveRequestId($request);
            $headers = [
                'X-Request-Id' => $requestId,
                'X-Correlation-ID' => $requestId,
            ];

            if ($exception instanceof ValidationException) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'VALIDATION_ERROR',
                    'message' => $exception->getMessage() ?: 'Data yang dikirim tidak valid.',
                    'errors' => $exception->errors(),
                    'data' => null,
                    'meta' => ['request_id' => $requestId],
                ], $exception->status, $headers);
            }

            if ($exception instanceof AuthenticationException) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'AUTHENTICATION_REQUIRED',
                    'message' => 'Autentikasi diperlukan untuk mengakses sumber daya ini.',
                    'data' => null,
                    'meta' => ['request_id' => $requestId],
                ], 401, $headers);
            }

            if ($exception instanceof AuthorizationException) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'FORBIDDEN',
                    'message' => $exception->getMessage() !== '' && ! str_contains($exception->getMessage(), 'App\\')
                        ? $exception->getMessage()
                        : 'Anda tidak memiliki hak akses untuk melakukan tindakan ini.',
                    'data' => null,
                    'meta' => ['request_id' => $requestId],
                ], 403, $headers);
            }

            if ($exception instanceof ModelNotFoundException || $exception instanceof NotFoundHttpException) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'RESOURCE_NOT_FOUND',
                    'message' => 'Sumber daya yang diminta tidak ditemukan.',
                    'data' => null,
                    'meta' => ['request_id' => $requestId],
                ], 404, $headers);
            }

            if ($exception instanceof MethodNotAllowedHttpException) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'METHOD_NOT_ALLOWED',
                    'message' => 'Metode HTTP tidak didukung untuk endpoint ini.',
                    'data' => null,
                    'meta' => ['request_id' => $requestId],
                ], 405, $headers);
            }

            if ($exception instanceof ThrottleRequestsException) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'RATE_LIMITED',
                    'message' => 'Terlalu banyak permintaan. Silakan coba beberapa saat lagi.',
                    'data' => null,
                    'meta' => ['request_id' => $requestId],
                ], 429, array_merge($headers, $exception->getHeaders()));
            }

            if ($exception instanceof HttpExceptionInterface) {
                $status = $exception->getStatusCode();
                $code = match ($status) {
                    400 => 'BAD_REQUEST',
                    401 => 'AUTHENTICATION_REQUIRED',
                    403 => 'FORBIDDEN',
                    404 => 'RESOURCE_NOT_FOUND',
                    409 => 'CONFLICT',
                    410 => 'GONE',
                    413 => 'PAYLOAD_TOO_LARGE',
                    422 => 'VALIDATION_ERROR',
                    429 => 'RATE_LIMITED',
                    502 => 'BAD_GATEWAY',
                    503 => 'UPSTREAM_UNAVAILABLE',
                    default => $status >= 500 ? 'INTERNAL_ERROR' : 'HTTP_ERROR',
                };
                $rawMessage = trim($exception->getMessage());
                $safeMessage = ($rawMessage !== '' && $status < 500 && ! preg_match('/(SQLSTATE|App\\\\|vendor\/|Stack trace)/i', $rawMessage))
                    ? $rawMessage
                    : match ($status) {
                        400 => 'Permintaan tidak valid. Periksa kembali parameter yang dikirim.',
                        403 => 'Anda tidak memiliki hak akses untuk melakukan tindakan ini.',
                        410 => 'Fitur atau endpoint legacy ini sudah tidak didukung.',
                        413 => 'Ukuran berkas atau payload melebihi batas maksimum yang diizinkan.',
                        502 => 'Layanan hulu sedang tidak dapat dijangkau sementara.',
                        503 => 'Layanan sedang tidak tersedia sementara.',
                        default => 'Permintaan tidak dapat diproses saat ini.',
                    };

                return response()->json([
                    'status' => 'error',
                    'code' => $code,
                    'message' => $safeMessage,
                    'data' => null,
                    'meta' => ['request_id' => $requestId],
                ], $status, array_merge($headers, $exception->getHeaders()));
            }

            Log::error('Unhandled API exception.', [
                'request_id' => $requestId,
                'path' => $request->path(),
                'method' => $request->method(),
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'code' => 'INTERNAL_ERROR',
                'message' => 'Terjadi kesalahan internal pada server. Gunakan request_id untuk penelusuran.',
                'data' => null,
                'meta' => ['request_id' => $requestId],
            ], 500, $headers);
        });
    })->create();

$customEnvPath = getenv('LARAVEL_LOAD_ENV_PATH');
if (is_string($customEnvPath) && trim($customEnvPath) !== '') {
    $app->useEnvironmentPath(trim($customEnvPath));
}

$customEnvFile = getenv('LARAVEL_LOAD_ENV_FILE');
if (is_string($customEnvFile) && trim($customEnvFile) !== '') {
    $app->loadEnvironmentFrom(trim($customEnvFile));
}

return $app;
