<?php
// Records the benchmark environment as JSON, from inside a PHP process
// started with exactly the ini flags the benchmark uses.
// Usage: php <same flags as bench.php> env.php <extension.so> <config> <pinning>
declare(strict_types=1);

function sh(string $cmd): string
{
    return trim((string) shell_exec($cmd . ' 2>/dev/null'));
}

[$so, $config, $pin] = [$argv[1], $argv[2], $argv[3]];
$opc = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
preg_match('/^MemTotal:\s+(\d+) kB/m', (string) file_get_contents('/proc/meminfo'), $mem);
preg_match('/^model name\s*:\s*(.+)$/m', (string) file_get_contents('/proc/cpuinfo'), $cpu);

echo json_encode([
    'config' => $config,
    'date_utc' => gmdate('Y-m-d\TH:i:s\Z'),
    'php_version' => PHP_VERSION,
    'php_binary' => PHP_BINARY,
    'php_zts' => PHP_ZTS === 1,
    'php_debug' => PHP_DEBUG === 1,
    'php_int_size' => PHP_INT_SIZE,
    'php_package' => sh("dpkg-query -W -f='\${Package} \${Version}' php8.4-cli"),
    'opcache_loaded' => extension_loaded('Zend OPcache'),
    'opcache_enabled' => is_array($opc) && $opc['opcache_enabled'],
    'jit_enabled' => is_array($opc) && !empty($opc['jit']['enabled']),
    'ini' => [
        'opcache.enable_cli' => ini_get('opcache.enable_cli'),
        'opcache.jit' => ini_get('opcache.jit'),
        'opcache.jit_buffer_size' => ini_get('opcache.jit_buffer_size'),
        'memory_limit' => ini_get('memory_limit'),
        'zend.assertions' => ini_get('zend.assertions'),
    ],
    'ownership_loaded' => extension_loaded('ownership'),
    'extension' => $so,
    'extension_sha256' => hash_file('sha256', $so),
    'cargo_profile' => 'release',
    'rustc' => sh('rustc --version'),
    'ext_php_rs' => sh("grep -A1 '^name = \"ext-php-rs\"' " . escapeshellarg(dirname($so, 3) . '/Cargo.lock') . " | sed -n 's/^version = \"\\(.*\\)\"/\\1/p'"),
    'cpu_model' => trim($cpu[1] ?? 'unknown'),
    'cpus_online' => (int) sh('nproc'),
    'mem_total_mib' => intdiv((int) ($mem[1] ?? 0), 1024),
    'kernel' => php_uname('r'),
    'os' => sh('. /etc/os-release && echo "$PRETTY_NAME"'),
    'cpu_pinning' => $pin,
    'loadavg_at_start' => trim((string) file_get_contents('/proc/loadavg')),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
