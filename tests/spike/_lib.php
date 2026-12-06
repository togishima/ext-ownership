<?php
// Shared helpers for the P0 spike scripts. Each check prints one line and the
// script exits non-zero if any check failed. No check is skipped silently.
declare(strict_types=1);

use Spike\Handle;

$GLOBALS['__fail'] = 0;
$GLOBALS['__pass'] = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    $GLOBALS[$ok ? '__pass' : '__fail']++;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $label, $detail === '' ? '' : "  [$detail]");
}

/** Runs $fn, expects a Throwable of $class; prints the actual class and message. */
function expect_throw(string $label, callable $fn, string $class): void
{
    try {
        $fn();
        check($label, false, 'no exception thrown');
    } catch (Throwable $e) {
        check($label, $e instanceof $class, get_class($e) . ': ' . $e->getMessage());
    }
}

function drops(): int
{
    return Spike\drop_count();
}

/** Spawns a child php with the spike extension; returns [exit, stdout, stderr]. */
function run_child(string $code, array $ini = []): array
{
    $so = getenv('SPIKE_SO') ?: throw new RuntimeException('SPIKE_SO not set; use tests/spike/run.sh');
    $cmd = [PHP_BINARY, '-d', "extension=$so"];
    foreach ($ini as $k => $v) {
        array_push($cmd, '-d', "$k=$v");
    }
    array_push($cmd, '-r', $code);
    $env = getenv() + ['SPIKE_TRACE' => '1'];
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($p), $out, $err];
}

function one_line(string $s): string
{
    return trim(preg_replace('/\s+/', ' ', $s));
}

function done(): never
{
    printf("-- %d passed, %d failed\n", $GLOBALS['__pass'], $GLOBALS['__fail']);
    exit($GLOBALS['__fail'] === 0 ? 0 : 1);
}
