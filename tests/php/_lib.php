<?php
// Shared helpers for the P2 integration tests. Each check prints one line;
// a script exits non-zero if any check failed. Nothing is skipped: a missing
// extension is a failure, not a skip (design §9.3).
declare(strict_types=1);

$GLOBALS['__fail'] = 0;
$GLOBALS['__pass'] = 0;

if (!extension_loaded('ownership')) {
    echo "FAIL  extension 'ownership' is not loaded (use tests/php/run.sh)\n";
    exit(2);
}

// PSR-4 autoload for the Composer package (php/src) without requiring Composer.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Ownership\\')) {
        $file = __DIR__ . '/../../php/src/' . str_replace('\\', '/', substr($class, 10)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

function check(string $label, bool $ok, string $detail = ''): void
{
    $GLOBALS[$ok ? '__pass' : '__fail']++;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $label, $detail === '' ? '' : "  [$detail]");
}

function same(string $label, mixed $expected, mixed $actual): void
{
    $ok = $expected === $actual;
    check($label, $ok, $ok ? '' : 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}

/**
 * Runs $fn and requires a Throwable whose class is EXACTLY $class (not a
 * subclass), so the error mapping is checked one-to-one. Returns the throwable.
 */
function throws(string $label, callable $fn, string $class, ?string $msgContains = null): ?Throwable
{
    try {
        $r = $fn();
        check($label, false, 'no exception; returned ' . var_export($r, true));
        return null;
    } catch (Throwable $e) {
        $ok = get_class($e) === ltrim($class, '\\')
            && ($msgContains === null || str_contains($e->getMessage(), $msgContains));
        check($label, $ok, get_class($e) . ': ' . $e->getMessage());
        return $e;
    }
}

function no_throw(string $label, callable $fn): mixed
{
    try {
        $r = $fn();
        check($label, true);
        return $r;
    } catch (Throwable $e) {
        check($label, false, get_class($e) . ': ' . $e->getMessage());
        return null;
    }
}

/** Spawns a child php with the extension; returns [exit, stdout, stderr]. */
function run_child(string $code, array $ini = []): array
{
    $so = getenv('OWNERSHIP_SO') ?: throw new RuntimeException('OWNERSHIP_SO not set; use tests/php/run.sh');
    $cmd = [PHP_BINARY, '-n', '-d', "extension=$so", '-d', 'display_errors=stderr', '-d', 'log_errors=0'];
    foreach ($ini as $k => $v) {
        array_push($cmd, '-d', "$k=$v");
    }
    array_push($cmd, '-r', $code);
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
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
