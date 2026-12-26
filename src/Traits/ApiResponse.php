<?php

namespace ElgiborSolution\Authentication\Traits;

use ElgiborSolution\Support\Http\ApiResponse as Envelope;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Legacy bodies {status, message, data} / {status, message, errors, data} (envelope off, byte-identical
 * to 2.x), or the laravel-support envelope when the app sets ELGIBOR_RESPONSE_ENVELOPE=true.
 */
trait ApiResponse
{
    /**
     * Return a success JSON response.
     *
     * @param  string|null  $message
     * @param  mixed  $data
     * @param  int  $code
     * @return JsonResponse
     */
    protected function successResponse($message = null, $data = null, $code = 200)
    {
        if (Envelope::enabled()) {
            return $data instanceof Paginator
                ? Envelope::paginated($data, $message)
                : Envelope::success($data, $message, $code);
        }

        return response()->json([
            'status' => $code,
            'message' => $message,
            'data' => $data,
        ], $code);
    }

    /**
     * Return an error JSON response.
     *
     * @param  mixed  $data  field errors, or (legacy) a plain error string
     * @param  int  $code
     * @param  string|null  $message
     * @return JsonResponse
     */
    protected function errorResponse($data, $code = 422, $message = null)
    {
        if (Envelope::enabled()) {
            // A plain string was passed as "errors" (e.g. 'Role not found'): it is the message.
            return is_string($data)
                ? Envelope::error($message ?? $data, $code)
                : Envelope::error($message ?? (Response::$statusTexts[$code] ?? 'Error'), $code, $data);
        }

        return response()->json([
            'status' => $code,
            'message' => $message,
            'errors' => $data,
            'data' => null,
        ], $code);
    }
}
