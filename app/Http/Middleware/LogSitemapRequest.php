<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class LogSitemapRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = hrtime(true);
        $timestamp = now()->toIso8601String();

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $this->record($request, null, false, $timestamp, $startedAt);
            throw $exception;
        }

        $contentType = $response->headers->get('Content-Type', '');
        $generatedSuccessfully = $response->isSuccessful()
            && str_starts_with(strtolower($contentType), 'application/xml');

        $this->record($request, $response, $generatedSuccessfully, $timestamp, $startedAt);

        return $response;
    }

    private function record(Request $request, ?Response $response, bool $generatedSuccessfully, string $timestamp, int $startedAt): void
    {
        try {
            $content = $response?->getContent();
            $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

            Log::channel('sitemap')->info('Sitemap request diagnostic', [
                'timestamp' => $timestamp,
                'method' => $this->safeValue($request->method(), 16),
                'hostname' => $this->safeValue($request->getHost(), 253),
                'uri_path' => $this->safeValue($request->getPathInfo(), 2048),
                'response_status' => $response?->getStatusCode() ?? 500,
                'response_duration_ms' => $durationMs,
                'response_content_type' => $this->safeValue((string) ($response?->headers->get('Content-Type') ?? ''), 256),
                'response_byte_length' => is_string($content) ? strlen($content) : 0,
                'client_ip' => $this->safeValue($request->ip() ?? '', 45),
                'user_agent' => $this->safeValue($request->userAgent() ?? '', 512),
                'cf_ray' => $this->safeValue($request->header('CF-Ray', ''), 128),
                'cf_connecting_ip' => $this->safeValue($request->header('CF-Connecting-IP', ''), 45),
                'upstream_response_status' => null,
                'upstream_response_duration_ms' => null,
                'generated_successfully' => $generatedSuccessfully,
            ]);
        } catch (Throwable) {
            // Diagnostics must never interfere with sitemap delivery.
        }
    }

    private function safeValue(string $value, int $maxLength): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]/', '', $value) ?? '';

        return mb_substr($value, 0, $maxLength, 'UTF-8');
    }
}
