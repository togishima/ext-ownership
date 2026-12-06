<?php
// Minimal FastCGI client (responder role, one request per connection) used by
// the php-fpm smoke test, so no web server or cgi-fcgi binary is needed.
declare(strict_types=1);

const FCGI_BEGIN_REQUEST = 1;
const FCGI_END_REQUEST = 3;
const FCGI_PARAMS = 4;
const FCGI_STDIN = 5;
const FCGI_STDOUT = 6;
const FCGI_STDERR = 7;

function fcgi_record(int $type, string $content, int $id = 1): string
{
    return pack('CCnnCx', 1, $type, $id, strlen($content), 0) . $content;
}

function fcgi_pair(string $k, string $v): string
{
    $len = static fn (int $n): string => $n < 128 ? chr($n) : pack('N', $n | 0x80000000);
    return $len(strlen($k)) . $len(strlen($v)) . $k . $v;
}

/** Opens a connection and sends a complete GET request; returns the socket. */
function fcgi_send(string $socket, string $script, string $query)
{
    $s = @stream_socket_client("unix://$socket", $errno, $errstr, 10);
    if ($s === false) {
        throw new RuntimeException("connect $socket: $errstr");
    }
    stream_set_timeout($s, 60);
    $params = '';
    foreach ([
        'GATEWAY_INTERFACE' => 'FastCGI/1.0',
        'REQUEST_METHOD' => 'GET',
        'SCRIPT_FILENAME' => $script,
        'SCRIPT_NAME' => '/' . basename($script),
        'REQUEST_URI' => '/' . basename($script) . '?' . $query,
        'QUERY_STRING' => $query,
        'SERVER_PROTOCOL' => 'HTTP/1.1',
        'SERVER_NAME' => 'localhost',
        'REMOTE_ADDR' => '127.0.0.1',
    ] as $k => $v) {
        $params .= fcgi_pair($k, $v);
    }
    fwrite($s, fcgi_record(FCGI_BEGIN_REQUEST, pack('nCx5', 1, 0))
        . fcgi_record(FCGI_PARAMS, $params) . fcgi_record(FCGI_PARAMS, '')
        . fcgi_record(FCGI_STDIN, ''));
    return $s;
}

/**
 * Reads the response. Returns ['complete' => bool (END_REQUEST seen),
 * 'status' => int HTTP status, 'headers' => string, 'body' => string,
 * 'stderr' => string].
 */
function fcgi_read($s): array
{
    $out = $err = '';
    $complete = false;
    while (!$complete && ($h = fread_exact($s, 8)) !== null) {
        $r = unpack('Cver/Ctype/nid/nlen/Cpad', $h);
        $content = $r['len'] > 0 ? fread_exact($s, $r['len']) : '';
        if ($r['pad'] > 0) {
            fread_exact($s, $r['pad']);
        }
        if ($content === null) {
            break;
        }
        match ($r['type']) {
            FCGI_STDOUT => $out .= $content,
            FCGI_STDERR => $err .= $content,
            FCGI_END_REQUEST => $complete = true,
            default => null,
        };
    }
    fclose($s);
    [$headers, $body] = array_pad(explode("\r\n\r\n", $out, 2), 2, '');
    $status = preg_match('/^Status: (\d+)/mi', $headers, $m) ? (int) $m[1] : ($out === '' ? 0 : 200);
    return ['complete' => $complete, 'status' => $status, 'headers' => $headers, 'body' => $body, 'stderr' => $err];
}

function fread_exact($s, int $n): ?string
{
    $buf = '';
    while (strlen($buf) < $n) {
        $chunk = fread($s, $n - strlen($buf));
        if ($chunk === false || $chunk === '') {
            return null;   // EOF (e.g. the worker died) or timeout
        }
        $buf .= $chunk;
    }
    return $buf;
}

function fcgi_get(string $socket, string $script, string $query): array
{
    return fcgi_read(fcgi_send($socket, $script, $query));
}
