<?php

namespace App\Http\Middleware;

use App\Support\Api;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Generic list paging (specification section 23): when a GET request passes `limit` (max 100) and the
 * handler returned a plain JSON list — or an object with an `items` list — the response becomes
 * { ...object, items, nextCursor } with an opaque cursor. Handlers that paginate in SQL use Api::page(),
 * which marks the response so it is left untouched.
 */
class PaginateLists
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        if ($request->getMethod() !== 'GET' || ! $request->query->has('limit') || ! $response instanceof JsonResponse
            || $response->getStatusCode() !== 200 || $response->headers->has('X-Paginated')) {
            $response->headers->remove('X-Paginated');

            return $response;
        }

        $data = $response->getData(true);
        $isList = is_array($data) && array_is_list($data);
        $hasItems = is_array($data) && ! $isList && isset($data['items']) && is_array($data['items']) && array_is_list($data['items']);
        if (! $isList && ! $hasItems) {
            return $response;
        }

        $limit = max(1, min((int) ($request->query('limit') ?: 50), 100));
        $offset = 0;
        if ($cursor = $request->query('cursor')) {
            $decoded = base64_decode((string) $cursor, true);
            if ($decoded === false || ! ctype_digit($decoded)) {
                Api::fail(400, 'VALIDATION_ERROR', 'Invalid cursor.');
            }
            $offset = (int) $decoded;
        }

        $rows = $isList ? $data : $data['items'];
        $page = ['items' => array_slice($rows, $offset, $limit)];
        if ($offset + $limit < count($rows)) {
            $page['nextCursor'] = base64_encode((string) ($offset + $limit));
        }
        if ($hasItems) {
            unset($data['nextCursor']);
            $page = array_merge($data, $page);
        }
        $response->setData($page);

        return $response;
    }
}
