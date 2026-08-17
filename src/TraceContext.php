<?php

declare(strict_types=1);

namespace Kamori;

/**
 * Ambient trace context for the Kamori PHP SDK.
 *
 * Holds a request-scoped correlation id that {@see KamoriClient::log} (and the
 * Monolog handler that wraps it) auto-attaches to every event. Also bridges
 * OpenTelemetry when the API is installed — read behind {@see class_exists} so
 * OpenTelemetry stays an optional dependency.
 *
 * Usage (Laravel middleware, net/http, etc.):
 *   $traceId = TraceContext::parseTraceparent($request->header('traceparent'))
 *       ?? TraceContext::generate();
 *   TraceContext::set($traceId);
 *   // ... handle request; every Kamori log now carries this trace_id ...
 *   TraceContext::clear();
 */
final class TraceContext
{
    /** Explicit trace id set for the current request, or null. */
    private static ?string $traceId = null;

    /** Set the ambient trace id for the current request. */
    public static function set(string $traceId): void
    {
        self::$traceId = $traceId;
    }

    /** Clear the ambient trace id (call at end of request). */
    public static function clear(): void
    {
        self::$traceId = null;
    }

    /** The resolved ambient trace id (explicit first, then OTel span), or null. */
    public static function getTraceId(): ?string
    {
        return self::resolve()[0];
    }

    /**
     * Resolve [traceId, spanId] for the current request. An explicit set() value
     * wins; otherwise the active OpenTelemetry span is consulted when present.
     *
     * @return array{0: string|null, 1: string|null}
     */
    public static function resolve(): array
    {
        if (self::$traceId !== null) {
            return [self::$traceId, null];
        }

        // Optional OpenTelemetry bridge — only when the API classes exist.
        if (class_exists('\OpenTelemetry\API\Trace\Span')) {
            /** @var object $span */
            $span = \OpenTelemetry\API\Trace\Span::getCurrent();
            $ctx = $span->getContext();
            if ($ctx->isValid()) {
                return [$ctx->getTraceId(), $ctx->getSpanId()];
            }
        }

        return [null, null];
    }

    /** Generate a random 32-hex-char trace id. */
    public static function generate(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Extract the trace id from a W3C `traceparent` header, or null. */
    public static function parseTraceparent(?string $header): ?string
    {
        if ($header === null || trim($header) === '') {
            return null;
        }
        $parts = explode('-', trim($header));
        if (count($parts) < 4) {
            return null;
        }
        $traceId = $parts[1];
        if (strlen($traceId) !== 32 || $traceId === str_repeat('0', 32) || !ctype_xdigit($traceId)) {
            return null;
        }
        return $traceId;
    }

    /**
     * Return $event with trace_id/span_id from the ambient context attached,
     * unless the event already sets them.
     *
     * @param  array<string, mixed> $event
     * @return array<string, mixed>
     */
    public static function apply(array $event): array
    {
        if (array_key_exists('trace_id', $event)) {
            return $event;
        }
        [$traceId, $spanId] = self::resolve();
        if ($traceId === null) {
            return $event;
        }
        $event['trace_id'] = $traceId;
        if ($spanId !== null && !array_key_exists('span_id', $event)) {
            $event['span_id'] = $spanId;
        }
        return $event;
    }
}
