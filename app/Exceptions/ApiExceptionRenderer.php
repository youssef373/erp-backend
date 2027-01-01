<?php

namespace App\Exceptions;

use App\Http\ApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Renders every exception thrown on a versioned API route (api/v1/*, api/v2/*,
 * and so on) in the ApiResponse envelope, so clients can always branch on
 * `error.code`.
 *
 * Each renderer returns null for requests outside a versioned API, which hands them
 * back to Laravel's default handling. Older endpoints such as POST /api/login
 * and all web pages are therefore unchanged.
 *
 * Rendering does not affect reporting: exceptions are still logged as before.
 */
final class ApiExceptionRenderer
{
    /**
     * Stable error codes for common HTTP status codes.
     *
     * @var array<int, string>
     */
    private const HTTP_ERROR_CODES = [
        400 => 'http.bad_request',
        401 => 'auth.unauthenticated',
        403 => 'auth.forbidden',
        404 => 'http.not_found',
        405 => 'http.method_not_allowed',
        419 => 'http.session_expired',
        429 => 'http.too_many_requests',
        503 => 'http.service_unavailable',
    ];

    /**
     * Registers the versioned API renderers.
     *
     * Laravel picks a renderer by the type of its first parameter and uses the
     * first one that returns a response, so specific exceptions come before the
     * Throwable catch-all.
     */
    public static function register(Exceptions $exceptions): void
    {
        $exceptions->render(function (InvalidTransition $e, Request $request): ?JsonResponse {
            return self::isVersionedApi($request) ? ApiResponse::error('document.invalid_transition', $e->getMessage(), null, 409) : null;
        });

        $exceptions->render(function (DocumentLocked $e, Request $request): ?JsonResponse {
            return self::isVersionedApi($request) ? ApiResponse::error('document.locked', $e->getMessage(), null, 409) : null;
        });

        $exceptions->render(function (DocumentNumberImmutable $e, Request $request): ?JsonResponse {
            return self::isVersionedApi($request) ? ApiResponse::error('document.number_immutable', $e->getMessage(), null, 422) : null;
        });

        $exceptions->render(function (LastActiveAdmin $e, Request $request): ?JsonResponse {
            return self::isVersionedApi($request) ? ApiResponse::error('user.last_admin', $e->getMessage(), null, 409) : null;
        });

        $exceptions->render(function (ValidationException $e, Request $request): ?JsonResponse {
            return self::isVersionedApi($request) ? ApiResponse::validation($e->errors(), $e->getMessage()) : null;
        });

        $exceptions->render(function (AuthenticationException $e, Request $request): ?JsonResponse {
            return self::isVersionedApi($request) ? ApiResponse::error('auth.unauthenticated', 'Unauthenticated.', null, 401) : null;
        });

        // By the time renderers run, Laravel has already turned
        // ModelNotFoundException into a 404 and AuthorizationException into a 403.
        $exceptions->render(function (HttpExceptionInterface $e, Request $request): ?JsonResponse {
            return self::isVersionedApi($request) ? self::renderHttpException($e) : null;
        });

        $exceptions->render(function (Throwable $e, Request $request): ?JsonResponse {
            return self::isVersionedApi($request) ? self::renderUnexpected($e) : null;
        });
    }

    /**
     * Whether the request targets a versioned API (api/v1, api/v2, and so on).
     *
     * Unversioned routes such as /api/login, and look-alikes such as /api/vendors,
     * do not match.
     */
    private static function isVersionedApi(Request $request): bool
    {
        return preg_match('#^api/v\d+(/|$)#', $request->path()) === 1;
    }

    /**
     * Renders an HTTP exception (401, 403, 404, 405, 429 and so on) with a stable code.
     *
     * A 404 always uses a generic message, so model class names from
     * ModelNotFoundException never reach the client.
     */
    private static function renderHttpException(HttpExceptionInterface $e): JsonResponse
    {
        $status = $e->getStatusCode();
        $statusText = (Response::$statusTexts[$status] ?? 'Error').'.';
        $message = $e instanceof NotFoundHttpException || $e->getMessage() === '' ? $statusText : $e->getMessage();

        return ApiResponse::error(self::HTTP_ERROR_CODES[$status] ?? 'http.error', $message, null, $status)
            ->withHeaders($e->getHeaders());
    }

    /**
     * Renders any other exception as a 500. The real message is shown only when
     * app.debug is on; otherwise it stays in the logs.
     *
     * HttpResponseException already carries its own response, so it is left to Laravel.
     */
    private static function renderUnexpected(Throwable $e): ?JsonResponse
    {
        if ($e instanceof HttpResponseException) {
            return null;
        }

        $message = config('app.debug') ? $e->getMessage() : 'Server Error.';

        return ApiResponse::error('server.error', $message, null, 500);
    }
}
