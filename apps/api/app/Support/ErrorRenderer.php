<?php

namespace App\Support;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Renders every failure with the specification's error envelope (section 23):
 *   { code, message, fieldErrors, requestId, retryable }
 * SQL, stack traces and internal storage details are never leaked to clients.
 */
final class ErrorRenderer
{
    public static function render(Throwable $e): JsonResponse
    {
        [$status, $code, $message, $extra, $headers] = self::describe($e);

        $body = [
            'code' => $code,
            'message' => $message,
            'requestId' => Ctx::requestId() ?: 'unknown',
            'retryable' => $extra['retryable'] ?? in_array($status, [429, 503], true),
        ];
        if (! empty($extra['fieldErrors'])) {
            $body['fieldErrors'] = $extra['fieldErrors'];
        }
        if (array_key_exists('latest', $extra) && $extra['latest'] !== null) {
            $body['latest'] = $extra['latest'];
        }
        if ($status >= 500 && config('app.debug') && ! app()->environment('production')) {
            $body['debug'] = class_basename($e).': '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine();
        }

        return response()->json($body, $status, $headers);
    }

    /** @return array{0:int,1:string,2:string,3:array,4:array} */
    private static function describe(Throwable $e): array
    {
        if ($e instanceof ApiException) {
            return [$e->status, $e->errorCode, $e->getMessage(), ['fieldErrors' => $e->fieldErrors, 'latest' => $e->latest, 'retryable' => $e->isRetryable()], $e->headers];
        }
        if ($e instanceof ValidationException) {
            $fields = [];
            foreach ($e->errors() as $field => $messages) {
                $fields[$field] = $messages[0] ?? 'Invalid value.';
            }

            return [400, 'VALIDATION_ERROR', 'Some fields need attention.', ['fieldErrors' => $fields], []];
        }
        if ($e instanceof AuthenticationException) {
            return [401, 'AUTH_REQUIRED', 'Please sign in.', [], []];
        }
        if ($e instanceof ModelNotFoundException || $e instanceof NotFoundHttpException) {
            return [404, 'NOT_FOUND', 'Not found.', [], []];
        }
        if ($e instanceof MethodNotAllowedHttpException) {
            return [405, 'NOT_FOUND', 'Method not allowed for this route.', [], []];
        }
        if ($e instanceof ThrottleRequestsException) {
            $headers = array_intersect_key($e->getHeaders(), ['Retry-After' => 1, 'X-RateLimit-Limit' => 1, 'X-RateLimit-Remaining' => 1]);

            return [429, 'RATE_LIMITED', 'Too many requests. Please retry shortly.', ['retryable' => true], $headers];
        }
        if ($e instanceof PostTooLargeException) {
            return [413, 'FILE_TOO_LARGE', 'The request body is too large.', [], []];
        }
        if ($e instanceof UniqueConstraintViolationException) {
            // A concurrent request won the race (duplicate approval, second custodian, ...).
            return [409, 'INVALID_TRANSITION', 'This conflicts with a change that was just made. Reload and try again.', [], []];
        }
        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            $code = match (true) {
                $status === 401 => 'AUTH_REQUIRED',
                $status === 403 => 'FORBIDDEN',
                $status === 404 => 'NOT_FOUND',
                $status === 413 => 'FILE_TOO_LARGE',
                $status === 429 => 'RATE_LIMITED',
                $status === 503 => 'DEPENDENCY_UNAVAILABLE',
                $status >= 500 => 'INTERNAL_ERROR',
                default => 'VALIDATION_ERROR',
            };

            return [$status, $code, $status >= 500 ? 'Unexpected server error.' : ($e->getMessage() ?: 'Request could not be processed.'), [], $e->getHeaders()];
        }

        return [500, 'INTERNAL_ERROR', 'Unexpected server error.', ['retryable' => true], []];
    }
}
