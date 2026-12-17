<?php
// Checks that the Postmark Atlas import page refuses anyone who is not a logged-in admin.
// Never reaches the prepare/confirm steps as an admin, so no data is fetched or changed.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$page = __DIR__ . '/../modules/postmark_atlas/import_kml.php';

if (($argv[1] ?? '') === 'child') {
    [, , $siteUrl, $admin, $step] = $argv;
    if ($siteUrl === '1') define('SITE_URL', 'http://localhost/test');
    $_SESSION = $admin === '1' ? ['admin_id' => 1] : [];
    if ($step !== '') $_POST['step'] = $step;
    require_once __DIR__ . '/../includes/Csrf.php';
    register_shutdown_function(static function (): void {
        echo "\nSTATUS=" . (http_response_code() ?: 200);
    });
    require $page;
    exit;
}

$run = static function (string $siteUrl, string $admin, string $step): string {
    $process = proc_open(
        [PHP_BINARY, __FILE__, 'child', $siteUrl, $admin, $step],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $output = stream_get_contents($pipes[1]);
    proc_close($process);
    return (string)$output;
};

$failed = 0;
$check = static function (string $name, bool $ok) use (&$failed): void {
    $failed += $ok ? 0 : 1;
    echo ($ok ? 'PASS' : 'FAIL') . ": $name\n";
};

foreach (['' => 'start', 'prepare' => 'prepare', 'confirm' => 'confirm'] as $step => $label) {
    foreach (['0' => 'opened directly', '1' => 'inside the app without a login'] as $siteUrl => $how) {
        $output = $run((string)$siteUrl, '0', (string)$step);
        $check("$label refused when $how", trim($output) === "Access denied.\nSTATUS=403");
    }
}
$check('admin still sees the wizard', str_contains($run('1', '1', ''), 'Start Analysis'));
$source = (string)file_get_contents($page);
$check('certificate checks stay on', !preg_match('/VERIFY(PEER|HOST)\s*=>\s*(false|0)|verify_peer(_name)?\'\s*=>\s*false/', $source));

exit($failed ? 1 : 0);
