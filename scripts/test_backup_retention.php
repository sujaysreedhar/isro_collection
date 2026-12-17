<?php
// Checks which backup folders cleanup keeps. Uses a throwaway folder, never the real backups.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../modules/auto_backup/AutoBackupService.php';

/** @param array<string, bool> $runs day => has media */
function remainingAfterCleanup(array $runs): array
{
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'backup_retention_' . bin2hex(random_bytes(6));
    mkdir($root);
    foreach ($runs as $day => $hasMedia) {
        $dir = $root . DIRECTORY_SEPARATOR . "run_202601{$day}_010000_aaaaaaaa";
        mkdir($dir);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'database.sql', '-- test');
        if ($hasMedia) file_put_contents($dir . DIRECTORY_SEPARATOR . 'media.zip', 'test');
    }

    (new AutoBackupService(new PDO('sqlite::memory:'), $root, $root))->cleanupOldBackups();

    $left = [];
    foreach (glob($root . DIRECTORY_SEPARATOR . 'run_*') as $dir) {
        $left[] = substr(basename($dir), 10, 2);
        array_map('unlink', glob($dir . DIRECTORY_SEPARATOR . '*'));
        rmdir($dir);
    }
    rmdir($root);
    return $left;
}

$cases = [
    'five or fewer are untouched' => [
        ['01' => false, '02' => true, '03' => false],
        ['01', '02', '03'],
    ],
    'weekly media survives daily database runs' => [
        ['01' => true, '02' => false, '03' => false, '04' => false, '05' => false, '06' => false, '07' => false],
        ['01', '03', '04', '05', '06', '07'],
    ],
    'older media goes once a newer one exists' => [
        ['01' => true, '02' => false, '03' => false, '04' => false, '05' => false, '06' => false, '08' => true],
        ['03', '04', '05', '06', '08'],
    ],
    'no media keeps only the newest five' => [
        ['01' => false, '02' => false, '03' => false, '04' => false, '05' => false, '06' => false],
        ['02', '03', '04', '05', '06'],
    ],
];

$failed = 0;
foreach ($cases as $name => [$runs, $expected]) {
    $actual = remainingAfterCleanup($runs);
    $ok = $actual === $expected;
    $failed += $ok ? 0 : 1;
    echo ($ok ? 'PASS' : 'FAIL') . ": $name" . ($ok ? '' : ' (kept ' . implode(',', $actual) . ')') . "\n";
}
exit($failed ? 1 : 0);
