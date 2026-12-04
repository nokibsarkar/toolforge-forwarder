<?php
// Checks of lib.php: php tests/run.php (exit code 1 on any failure).

declare(strict_types=1);

require __DIR__ . '/../lib.php';

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    if (!$ok) {
        $failures++;
        fwrite(STDERR, "FAIL: $name\n");
    }
}

// Routing: the sites callers use, the older path, and everything else refused.
foreach ([
    '/commons/api.php' => 'commons', '/meta/api.php' => 'meta', '/bn/api.php' => 'bn',
    '/zh-yue/api.php' => 'zh-yue', '/api.php' => 'commons',
] as $path => $site) {
    check("route $path", routeSite($path) === $site);
}
foreach ([
    '/', '/index.php', '/evil.com/api.php', '/en.evil.com/api.php', '/EN/api.php', '/a/api.php',
    '/en/../api.php', '/commons/api.php/x', '/commons/x/api.php', '//api.php', '/m%65ta/api.php',
    "/en\n/api.php", '/en@evil.com/api.php', '/commons/api.php.bak',
] as $path) {
    check("refuse $path", routeSite($path) === null);
}

// Upstream hosts.
check('commons host', upstreamHost('commons') === 'commons.wikimedia.org');
check('meta host', upstreamHost('meta') === 'meta.wikimedia.org');
check('lang host', upstreamHost('bn') === 'bn.wikipedia.org');

// Shared secret: right key passes; wrong, missing or empty-prefix keys do not;
// a forwarder with no key set refuses everyone.
check('auth ok', authStatus('s3cret', 's3cret') === 200);
check('auth wrong', authStatus('s3cret', 's3cre') === 401);
check('auth longer', authStatus('s3cret', 's3cret!') === 401);
check('auth missing', authStatus('s3cret', null) === 401);
check('auth empty given', authStatus('s3cret', '') === 401);
check('no key configured', authStatus('', 'anything') === 503);
check('no key configured, none given', authStatus('', null) === 503);

// Headers: the secret and caller-identifying headers never go upstream.
foreach (['X-Nokib-Auth', 'x-nokib-auth', 'X-Forwarded-For', 'Via', 'CF-Connecting-IP', 'Connection'] as $h) {
    check("drop request header $h", shouldDropRequestHeader($h));
}
foreach (['Authorization', 'User-Agent', 'Content-Type', 'Accept'] as $h) {
    check("keep request header $h", !shouldDropRequestHeader($h));
}
check('drop response hop-by-hop', shouldDropResponseHeader('Transfer-Encoding'));
check('keep response header', !shouldDropResponseHeader('Content-Type'));
check('canonical header name', canonicalHeaderName('x-NOKIB-auth') === 'X-Nokib-Auth');
check('GET has no body', !requestMayHaveBody('GET') && requestMayHaveBody('POST'));

if ($failures > 0) {
    fwrite(STDERR, "$failures check(s) failed\n");
    exit(1);
}
echo "all checks passed\n";
