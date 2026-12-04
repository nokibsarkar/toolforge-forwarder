<?php
// Toolforge forwarder: relays MediaWiki Action API calls to Wikimedia for
// callers whose own IP addresses Wikimedia blocks (for example cloud hosts).
//
//   /<site>/api.php?...   site = commons, meta, or a Wikipedia language code
//   /api.php?...          same as /commons/api.php (older callers)
//
// Every call must carry the shared secret in the X-Nokib-Auth header (the
// FORWARDER_KEY environment variable of this tool). The secret and the
// caller's address headers are removed before the call goes upstream; the
// Authorization header (OAuth bearer token) is passed through unchanged.

declare(strict_types=1);

require __DIR__ . '/lib.php';

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = is_string($path) ? $path : '/';
$queryString = $_SERVER['QUERY_STRING'] ?? '';

$site = routeSite($path);
if ($site === null) {
    fail(404, 'Not found. Use /<site>/api.php with site commons, meta or a Wikipedia language code.');
}

// Check the secret first: nothing below runs for an unauthorised caller.
$expectedKey = (string) (getenv('FORWARDER_KEY') ?: '');
$status = authStatus($expectedKey, $_SERVER['HTTP_X_NOKIB_AUTH'] ?? null);
if ($status === 503) {
    fail(503, 'The forwarder has no FORWARDER_KEY set.');
}
if ($status !== 200) {
    fail(401, 'Missing or wrong ' . AUTH_HEADER . '.');
}

if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    fail(405, 'Method not allowed.');
}

if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX_BODY_BYTES) {
    fail(413, 'Request body too large.');
}
$requestBody = file_get_contents('php://input');
if ($requestBody === false) {
    $requestBody = '';
}
if (strlen($requestBody) > MAX_BODY_BYTES) {
    fail(413, 'Request body too large.');
}

$host = upstreamHost($site);
$upstreamUrl = 'https://' . $host . '/w/api.php';
if ($queryString !== '') {
    $upstreamUrl .= '?' . $queryString;
}

$curl = curl_init($upstreamUrl);
if ($curl === false) {
    fail(500, 'Failed to initialize cURL');
}

curl_setopt_array($curl, [
    CURLOPT_CUSTOMREQUEST => $method,
    CURLOPT_HTTPHEADER => buildForwardHeaders($host),

    // Keep upstream redirects transparent.
    CURLOPT_FOLLOWLOCATION => false,

    // Stream the response body directly.
    CURLOPT_RETURNTRANSFER => false,

    // Verify Wikimedia HTTPS normally.
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,

    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 120,

    CURLOPT_HEADERFUNCTION => function ($curl, string $headerLine): int {
        $length = strlen($headerLine);
        $line = trim($headerLine);

        if ($line === '') {
            return $length;
        }

        if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $line, $matches)) {
            http_response_code((int) $matches[1]);
            return $length;
        }

        $parts = explode(':', $line, 2);
        if (count($parts) !== 2) {
            return $length;
        }

        $name = trim($parts[0]);
        if (shouldDropResponseHeader($name)) {
            return $length;
        }

        header($name . ': ' . trim($parts[1]), false);

        return $length;
    },

    CURLOPT_WRITEFUNCTION => function ($curl, string $data): int {
        echo $data;
        return strlen($data);
    },
]);

if ($method === 'HEAD') {
    curl_setopt($curl, CURLOPT_NOBODY, true);
} elseif (requestMayHaveBody($method)) {
    curl_setopt($curl, CURLOPT_POSTFIELDS, $requestBody);
}

if (curl_exec($curl) === false && !headers_sent()) {
    http_response_code(502);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Upstream request failed: ' . curl_error($curl);
}

curl_close($curl);

/** Answer with a short plain-text error and stop. */
function fail(int $code, string $message): never
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
}

/** The headers sent upstream: the caller's, minus the dropped ones, for $host. */
function buildForwardHeaders(string $host): array
{
    $forwardHeaders = [];

    foreach (getRequestHeadersCompat() as $name => $value) {
        if (shouldDropRequestHeader($name)) {
            continue;
        }

        // The upstream host is forced below.
        if (strcasecmp($name, 'Host') === 0) {
            continue;
        }

        // cURL calculates this after CURLOPT_POSTFIELDS.
        if (strcasecmp($name, 'Content-Length') === 0) {
            continue;
        }

        $forwardHeaders[] = $name . ': ' . $value;
    }

    $forwardHeaders[] = 'Host: ' . $host;

    return $forwardHeaders;
}

/** The request headers as name => value, from whichever source PHP offers. */
function getRequestHeadersCompat(): array
{
    $headers = [];

    if (function_exists('getallheaders')) {
        $all = getallheaders();

        if (is_array($all)) {
            foreach ($all as $name => $value) {
                if (is_string($name) && is_string($value)) {
                    $headers[canonicalHeaderName($name)] = $value;
                }
            }
        }
    }

    foreach ($_SERVER as $key => $value) {
        if (!is_string($value)) {
            continue;
        }

        if (str_starts_with($key, 'HTTP_')) {
            $name = canonicalHeaderName(str_replace('_', '-', substr($key, 5)));

            if (!isset($headers[$name])) {
                $headers[$name] = $value;
            }
        }
    }

    if (isset($_SERVER['CONTENT_TYPE']) && !isset($headers['Content-Type'])) {
        $headers['Content-Type'] = (string) $_SERVER['CONTENT_TYPE'];
    }

    if (isset($_SERVER['CONTENT_LENGTH']) && !isset($headers['Content-Length'])) {
        $headers['Content-Length'] = (string) $_SERVER['CONTENT_LENGTH'];
    }

    // Important for OAuth/Bearer forwarding.
    if (isset($_SERVER['HTTP_AUTHORIZATION']) && !isset($headers['Authorization'])) {
        $headers['Authorization'] = (string) $_SERVER['HTTP_AUTHORIZATION'];
    } elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && !isset($headers['Authorization'])) {
        $headers['Authorization'] = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    }

    return $headers;
}
