<?php
// Checks that database backups restore TIMESTAMP values to the same moment in time.
// Works only in throwaway databases, which are dropped afterwards; site data is never touched.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../modules/auto_backup/AutoBackupService.php';
require_once __DIR__ . '/../modules/backup_manager/BackupManagerService.php';

$connect = static function (string $database) use ($host, $port, $user, $pass): PDO {
    $dsn = "mysql:host={$host}" . ($port ? ";port={$port}" : '') . ";dbname={$database};charset=utf8mb4";
    return new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
};

$failed = 0;
$check = static function (string $name, bool $ok) use (&$failed): void {
    $failed += $ok ? 0 : 1;
    echo ($ok ? 'PASS' : 'FAIL') . ": $name\n";
};

$suffix = bin2hex(random_bytes(5));
$source = "backup_tz_src_$suffix";
$target = "backup_tz_dst_$suffix";
$dump = tempnam(sys_get_temp_dir(), 'backup_tz_');

try {
    $pdo->exec("CREATE DATABASE `$source`");
    $from = $connect($source);
    $from->exec('CREATE TABLE moments (id INT PRIMARY KEY, ts TIMESTAMP NULL, dt DATETIME NULL, d DATE NULL)');

    foreach ([AutoBackupService::class, BackupManagerService::class] as $class) {
        foreach (['SYSTEM', '+05:30', '-08:00'] as $zone) {
            $from->exec("SET time_zone = '$zone'");
            $from->exec('DELETE FROM moments');
            $from->exec("INSERT INTO moments VALUES (1, '2026-03-24 19:43:06', '2026-03-24 19:43:06', '2026-03-24'), (2, NULL, NULL, NULL)");

            $export = new ReflectionMethod($class, 'exportDatabase');
            $export->invoke(new $class($from, sys_get_temp_dir(), sys_get_temp_dir()), $dump);
            $check("$class, $zone: connection time zone is put back", $from->query('SELECT @@session.time_zone')->fetchColumn() === $zone);

            $pdo->exec("DROP DATABASE IF EXISTS `$target`");
            $pdo->exec("CREATE DATABASE `$target`");
            $restore = $connect($target)->query((string)file_get_contents($dump));
            while ($restore->nextRowset());

            $to = $connect($target);
            $to->exec("SET time_zone = '$zone'");
            $read = 'SELECT * FROM moments ORDER BY id';
            $check("$class, $zone: restored values match", $to->query($read)->fetchAll(PDO::FETCH_ASSOC) === $from->query($read)->fetchAll(PDO::FETCH_ASSOC));
        }
    }
} finally {
    @unlink($dump);
    $pdo->exec("DROP DATABASE IF EXISTS `$source`");
    $pdo->exec("DROP DATABASE IF EXISTS `$target`");
}

exit($failed ? 1 : 0);
