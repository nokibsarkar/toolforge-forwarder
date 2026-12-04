<?php
// Pure helpers of the forwarder (no I/O), so tests/run.php can check them.
// api.php is the entry point; Procfile runs it with PHP's built-in server.

declare(strict_types=1);

// Sites the forwarder relays to: "commons", "meta", or a Wikipedia language
// code (bn, hi, zh-yue ...). The site becomes part of the upstream host name,
// so only these shapes are accepted: nothing that could change the host.
// \z, not $: $ also matches before a trailing newline.
const SITE_PATTERN = '/^(?:meta|commons|[a-z]{2,3}(?:-[a-z0-9]{1,8})*)\z/';

// Largest request body relayed (bytes). Edits are small; this stops abuse.
const MAX_BODY_BYTES = 8 * 1024 * 1024;

// The header callers send with the shared secret (never relayed upstream).
const AUTH_HEADER = 'X-Nokib-Auth';

/**
 * The wiki a request path asks for, or null when the path is not served.
 *   /<site>/api.php  -> <site>   (the form callers should use)
 *   /api.php         -> commons  (older callers, before sites were added)
 */
function routeSite(string $path): ?string
{
    if ($path === '/api.php') {
        return 'commons';
    }
    if (preg_match('#^/([^/]+)/api\.php\z#', $path, $m) === 1 && preg_match(SITE_PATTERN, $m[1]) === 1) {
        return $m[1];
    }
    return null;
}

/** The host of a site's MediaWiki API. */
function upstreamHost(string $site): string
{
    return match ($site) {
        'commons' => 'commons.wikimedia.org',
        'meta' => 'meta.wikimedia.org',
        default => $site . '.wikipedia.org',
    };
}

/**
 * HTTP status for the shared-secret check: 200 when the caller may pass, 401
 * for a missing or wrong key, 503 when the forwarder itself has no key set
 * (it then refuses everyone rather than act as an open proxy).
 */
function authStatus(string $expectedKey, ?string $givenKey): int
{
    if ($expectedKey === '') {
        return 503;
    }
    if ($givenKey === null || !hash_equals($expectedKey, $givenKey)) {
        return 401;
    }
    return 200;
}

/** Request headers that must not reach Wikimedia. */
function shouldDropRequestHeader(string $name): bool
{
    return in_array(strtolower($name), [
        // The forwarder's own auth header. Never send this to Wikimedia.
        'x-nokib-auth',

        // Hop-by-hop headers.
        'connection',
        'keep-alive',
        'proxy-authenticate',
        'proxy-authorization',
        'te',
        'trailer',
        'transfer-encoding',
        'upgrade',

        // Headers that reveal the caller's address or the proxy chain.
        'x-forwarded-for',
        'x-real-ip',
        'forwarded',
        'x-client-ip',
        'client-ip',
        'true-client-ip',
        'cf-connecting-ip',
        'fastly-client-ip',
        'x-cluster-client-ip',
        'x-original-forwarded-for',
        'x-forwarded',
        'x-forwarded-host',
        'x-forwarded-proto',
        'x-forwarded-server',
        'via',
    ], true);
}

/** Response headers that must not be passed back to the caller. */
function shouldDropResponseHeader(string $name): bool
{
    return in_array(strtolower($name), [
        'connection',
        'keep-alive',
        'proxy-authenticate',
        'proxy-authorization',
        'te',
        'trailer',
        'transfer-encoding',
        'upgrade',
    ], true);
}

/** Header names are case-insensitive: normalise so one is never added twice. */
function canonicalHeaderName(string $name): string
{
    return implode('-', array_map('ucfirst', explode('-', strtolower($name))));
}

/** Methods that carry a request body. */
function requestMayHaveBody(string $method): bool
{
    return !in_array($method, ['GET', 'HEAD'], true);
}
