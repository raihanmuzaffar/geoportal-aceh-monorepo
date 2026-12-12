<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AssignRequestId
{
    public const ATTRIBUTE_KEY = 'request_id';

    public function handle(Request $request, Closure $next): Response
    {
        $rawId = $request->header('X-Request-Id')
            ?? $request->header('X-Correlation-ID')
            ?? '';

        $requestId = $this->sanitizeRequestId($rawId);
        $request->attributes->set(self::ATTRIBUTE_KEY, $requestId);
        $request->headers->set('X-Request-Id', $requestId);
        $request->headers->set('X-Correlation-ID', $requestId);

        $response = $next($request);

        $response->headers->set('X-Request-Id', $requestId);
        $response->headers->set('X-Correlation-ID', $requestId);

        return $response;
    }

    private function sanitizeRequestId(?string $value): string
    {
        $trimmed = trim((string) $value);
        if ($trimmed !== '' && preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $trimmed) === 1) {
            return $trimmed;
        }

        return (string) Str::uuid();
    }
}
