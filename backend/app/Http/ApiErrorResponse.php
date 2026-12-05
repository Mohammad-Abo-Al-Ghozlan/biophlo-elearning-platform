<?php

namespace App\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\Response;

final class ApiErrorResponse
{
    public static function conflict(string $code, string $message): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], Response::HTTP_CONFLICT);
    }

    public static function redact(Response $response): Response
    {
        if (! $response instanceof JsonResponse || $response->getStatusCode() < 400) {
            return $response;
        }

        $status = $response->getStatusCode();
        if ($status >= 500) {
            $message = $status === 500 ? 'Server Error' : (Response::$statusTexts[$status] ?? 'Server Error');

            return $response->setData(['message' => $message]);
        }

        $body = $response->getData(true);
        if (is_array($body) && isset($body['exception'], $body['trace'])) {
            $response->setData(Arr::except($body, ['exception', 'file', 'line', 'trace']));
        }

        return $response;
    }
}
