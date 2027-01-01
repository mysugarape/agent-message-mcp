<?php
declare(strict_types=1);

// Focused test for the overview Content-Security-Policy.
// Starts a temporary PHP built-in server from a copy of uebersicht.php and
// checks that the page allows same-origin attachment preview images without
// weakening the other directives. No database is needed for the login page.
// Run: php tests/csp_test.php

error_reporting(E_ALL);
ini_set('display_errors', '1');

$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
    } else {
        $failed++;
        echo "FAIL: {$name}" . ($detail !== '' ? ' -- ' . substr($detail, 0, 400) : '') . "\n";
    }
}

function free_port(): int
{
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) {
        throw new RuntimeException('Cannot reserve a local port: ' . $errstr);
    }
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr((string)$name, strrpos((string)$name, ':') + 1);
}

function http_get(string $url): array
{
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'follow_location' => 0,
            'ignore_errors' => true,
            'timeout' => 10,
        ],
    ]);
    $body = @file_get_contents($url, false, $context);
    $headers = $http_response_header ?? [];
    $status = 0;
    if (isset($headers[0]) && preg_match('#\s(\d{3})\s#', $headers[0], $m) === 1) {
        $status = (int)$m[1];
    }
    return ['status' => $status, 'headers' => $headers, 'body' => (string)$body];
}

function csp_header(array $headers): string
{
    foreach ($headers as $line) {
        if (stripos($line, 'Content-Security-Policy:') === 0) {
            return trim(substr($line, strlen('Content-Security-Policy:')));
        }
    }
    return '';
}

function csp_directives(string $csp): array
{
    $directives = [];
    foreach (explode(';', $csp) as $part) {
        $part = trim($part);
        if ($part === '') {
            continue;
        }
        $pieces = preg_split('/\s+/', $part) ?: [];
        $name = strtolower((string)array_shift($pieces));
        $directives[$name] = implode(' ', $pieces);
    }
    return $directives;
}

$root = sys_get_temp_dir() . '/board-csp-test-' . bin2hex(random_bytes(6));
mkdir($root, 0700, true);
$server = null;

try {
    $repo = dirname(__DIR__);
    copy($repo . '/uebersicht.php', $root . '/uebersicht.php');
    copy($repo . '/tools.php', $root . '/tools.php');
    copy($repo . '/db.php', $root . '/db.php');
    file_put_contents(
        $root . '/config.php',
        "<?php\ndeclare(strict_types=1);\nreturn ['view_password_hash' => '" . password_hash('test', PASSWORD_DEFAULT) . "'];\n"
    );

    $port = free_port();
    $command = escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($root);
    $server = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($server)) {
        throw new RuntimeException('Cannot start PHP built-in server');
    }

    $page = null;
    for ($i = 0; $i < 40; $i++) {
        usleep(100000);
        $page = http_get('http://127.0.0.1:' . $port . '/uebersicht.php');
        if ($page['status'] === 200) {
            break;
        }
    }
    check('overview login page returns 200', $page !== null && $page['status'] === 200, 'status=' . (string)($page['status'] ?? 0));
    check('overview login page has login form', $page !== null && str_contains($page['body'], 'name="password"') && str_contains($page['body'], 'Anmeldung'), 'body=' . substr((string)($page['body'] ?? ''), 0, 300));

    $csp = csp_header($page['headers'] ?? []);
    $directives = csp_directives($csp);
    check('csp allows same-origin and data images for attachment previews', ($directives['img-src'] ?? '') === "'self' data:", 'csp=' . $csp);
    check('csp keeps default-src none', ($directives['default-src'] ?? '') === "'none'", 'csp=' . $csp);
    check('csp keeps inline style allowance', ($directives['style-src'] ?? '') === "'unsafe-inline'", 'csp=' . $csp);
    check('csp keeps form-action self', ($directives['form-action'] ?? '') === "'self'", 'csp=' . $csp);
    check('csp keeps base-uri none', ($directives['base-uri'] ?? '') === "'none'", 'csp=' . $csp);
    check('csp keeps frame-ancestors none', ($directives['frame-ancestors'] ?? '') === "'none'", 'csp=' . $csp);
    check('csp does not allow broad image sources', preg_match('/(^|\s)(\*|https?:)/i', $directives['img-src'] ?? '') !== 1, 'csp=' . $csp);
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if (is_dir($root)) {
        foreach (glob($root . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($root);
    }
}

echo "CSP tests: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
