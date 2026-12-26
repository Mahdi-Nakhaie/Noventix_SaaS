<?php
declare(strict_types=1);

/* Server-side settings that PHP-FPM cannot hold in the pool file are read from
   a protected env file outside the web root (owned by root, group www-data,
   mode 0640). An empty value is kept as an empty string so an unset secret
   stays explicitly unconfigured. The file is the source of truth for the keys
   it contains (a persistent FPM worker never keeps a stale value), and it is
   never read by CLI tools or test suites. */
function config_load_env_file(string $path): void {
    if ((PHP_SAPI==='cli' && getenv('APP_ENV')!=='production') || !is_file($path) || !is_readable($path)) return;
    $lines=file($path,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES);
    if ($lines===false) return;
    foreach ($lines as $line) {
        $line=trim($line);
        if ($line==='' || $line[0]==='#') continue;
        $pair=explode('=',$line,2);
        if (count($pair)!==2) continue;
        $key=trim($pair[0]);
        if (preg_match('/^[A-Z][A-Z0-9_]*$/',$key)!==1) continue;
        putenv($key.'='.trim($pair[1]));
    }
}
config_load_env_file('/etc/noventix/payment.env');

function config_value(string $key, mixed $default = null): mixed {
    $value = getenv($key);
    return $value === false ? $default : $value;
}
