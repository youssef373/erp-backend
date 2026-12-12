<?php

namespace App\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Response;

/**
 * Builds the API's single response envelope.
 *
 * Every success returns { data, error: null, meta }.
 * Every error returns { data: null, error: { code, message, errors? }, meta: null }.
 *
 * Error codes are stable application identifiers clients can branch on rather
 * than parsing human-readable messages.
 */
class ApiResponse
{
    /**
     * Successful response envelope.
     *
     * @param  mixed  $data  The response payload, or null.
     * @param  array<string, mixed>|null  $meta  Optional pagination or response metadata.
     */
    public static function ok(mixed $data = null, ?array $meta = null): JsonResponse
    {
        return Response::json([
            'data' => $data,
            'error' => null,
            'meta' => $meta,
        ], 200);
    }

    /**
     * Created response envelope.
     *
     * @param  mixed  $data  The created resource, or null.
     * @param  array<string, mixed>|null  $meta  Optional response metadata.
     */
    public static function created(mixed $data = null, ?array $meta = null): JsonResponse
    {
        return Response::json([
            'data' => $data,
            'error' => null,
            'meta' => $meta,
        ], 201);
    }

    /**
     * Error response envelope.
     *
     * @param  string  $code  Stable application error identifier.
     * @param  string  $message  Human-readable message.
     * @param  array<string, list<string>>|null  $errors  Field-level validation errors keyed by field name, or null.
     * @param  int  $status  HTTP status code.
     */
    public static function error(string $code, string $message, ?array $errors = null, int $status = 500): JsonResponse
    {
        return Response::json([
            'data' => null,
            'error' => [
                'code' => $code,
                'message' => $message,
                'errors' => $errors,
            ],
            'meta' => null,
        ], $status);
    }

    /**
     * Validation failure envelope (HTTP 422).
     *
     * @param  array<string, list<string>>|null  $errors  Field-level validation errors keyed by field name.
     * @param  string  $message  Human-readable message.
     */
    public static function validation(?array $errors, string $message = 'The given data was invalid.'): JsonResponse
    {
        return self::error('validation.invalid', $message, $errors, 422);
    }
}
