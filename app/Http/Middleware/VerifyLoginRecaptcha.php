<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

class VerifyLoginRecaptcha
{
    private const INVALID_MESSAGE = 'Verificación reCAPTCHA no válida. Inténtalo de nuevo';

    private const SERVICE_MESSAGE = 'No pudimos validar el reCAPTCHA. Inténtalo en unos minutos';

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->input('recaptchaToken');

        if (! is_string($token) || trim($token) === '') {
            return $this->invalid();
        }

        $secret = config('services.recaptcha.secret_key');

        if (! is_string($secret) || trim($secret) === '') {
            return $this->unavailable();
        }

        try {
            $response = Http::asForm()->connectTimeout(2)->timeout(5)->post(
                'https://www.google.com/recaptcha/api/siteverify',
                ['secret' => $secret, 'response' => $token],
            );
        } catch (ConnectionException) {
            return $this->unavailable();
        }

        if (! $response->successful()) {
            return $this->unavailable();
        }

        $result = $response->json();

        if (! is_array($result) || ! isset($result['success']) || ! is_bool($result['success'])) {
            return $this->unavailable();
        }

        $errors = $result['error-codes'] ?? [];

        if (! is_array($errors) || count(array_filter($errors, 'is_string')) !== count($errors)) {
            return $this->unavailable();
        }

        if (array_intersect($errors, ['missing-input-secret', 'invalid-input-secret'])) {
            return $this->unavailable();
        }

        if ($result['success'] === false) {
            return $this->invalid();
        }

        if ($errors !== [] || ! isset($result['hostname'], $result['challenge_ts'])
            || ! is_string($result['hostname']) || trim($result['hostname']) === ''
            || ! is_string($result['challenge_ts']) || trim($result['challenge_ts']) === '') {
            return $this->unavailable();
        }

        return $next($request);
    }

    private function invalid(): JsonResponse
    {
        return response()->json(['message' => self::INVALID_MESSAGE], 400);
    }

    private function unavailable(): JsonResponse
    {
        return response()->json(['message' => self::SERVICE_MESSAGE], 503);
    }
}
