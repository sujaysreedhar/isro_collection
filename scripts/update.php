<?php
/**
 * scripts/update.php
 *
 * Database Update Runner and Schema Verifier for the Museum Collection application.
 * Executes pending migrations in update.sql and verifies database schema health.
 *
 * Usage:
 *   CLI:
 *     php scripts/update.php             (Runs migrations from update.sql then verifies)
 *     php scripts/update.php --verify    (Verification only, no execution)
 *   Browser:
 *     Open /update.php as an administrator. Only the confirmed POST runs migrations.
 */

declare(strict_types=1);

define('COLLECTION_DB_UPDATE', true);
$isCli = PHP_SAPI === 'cli';
$action = 'verify';
if ($isCli) {
    if ($argc > 2 || ($argc === 2 && !in_array($argv[1], ['--verify', '--verify-only', '-v'], true))) {
        fwrite(STDERR, "Usage: php update.php [--verify]\n");
        exit(2);
    }
    $action = $argc === 1 ? 'run' : 'verify';
}

$configFile = __DIR__ . '/../config/config.php';
if (!is_file($configFile)) {
    if ($isCli) {
        fwrite(STDERR, "Missing installation configuration: config/config.php\n");
    } else {
        http_response_code(503);
        echo 'Installation configuration is unavailable.';
    }
    exit(1);
}

/** @var PDO $pdo */
if ($isCli) {
    require_once $configFile;
} else {
    require_once __DIR__ . '/../admin/auth.php';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'run') {
        $token = $_POST['csrf_token'] ?? null;
        if (!is_string($token) || !verifyCsrfToken($token)) {
            http_response_code(403);
            exit('Invalid request token.');
        }
        $action = 'run';
    }
}

/**
 * Parses SQL text into individual executable statements,
 * stripping line comments and respecting quoted strings.
 */
function parseSqlStatements(string $sql): array {
    $lines = explode("\n", $sql);
    $cleanedLines = [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if (str_starts_with($trimmed, '--') || str_starts_with($trimmed, '#')) {
            continue;
        }
        $cleanedLines[] = $line;
    }
    $cleanSql = implode("\n", $cleanedLines);
    $len = strlen($cleanSql);

    $statements = [];
    $current = '';
    $inSingleQuote = false;
    $inDoubleQuote = false;
    $inBacktick = false;

    for ($i = 0; $i < $len; $i++) {
        $char = $cleanSql[$i];
        $prev = $i > 0 ? $cleanSql[$i - 1] : '';

        if ($char === "'" && $prev !== '\\' && !$inDoubleQuote && !$inBacktick) {
            $inSingleQuote = !$inSingleQuote;
        } elseif ($char === '"' && $prev !== '\\' && !$inSingleQuote && !$inBacktick) {
            $inDoubleQuote = !$inDoubleQuote;
        } elseif ($char === '`' && !$inSingleQuote && !$inDoubleQuote) {
            $inBacktick = !$inBacktick;
        }

        if ($char === ';' && !$inSingleQuote && !$inDoubleQuote && !$inBacktick) {
            $stmt = trim($current);
            if ($stmt !== '') {
                $statements[] = $stmt;
            }
            $current = '';
        } else {
            $current .= $char;
        }
    }
    $remainder = trim($current);
    if ($remainder !== '') {
        $statements[] = $remainder;
    }
    return $statements;
}

/**
 * Atlas and Museum base tables are created on module activation. Skip their
 * upgrades only when the whole module is absent. Partial installs must fail.
 */
function absentUpdateModules(PDO $pdo): array {
    $tables = $pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')
        ->fetchAll(PDO::FETCH_COLUMN);
    $active = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'active_modules'")->fetchColumn();
    $enabled = json_decode((string)$active, true);
    $absent = [];
    foreach ([
        'virtual_museum' => ['museum_exhibitions', 'museum_exhibition_items', 'museum_exhibition_sources'],
        'postmark_atlas' => ['postmark_locations'],
    ] as $module => $names) {
        if (!array_intersect($names, $tables) && !in_array($module, is_array($enabled) ? $enabled : [], true)) {
            $absent = array_merge($absent, $names);
        }
    }
    return $absent;
}

/**
 * Runs SQL statements found in update.sql.
 */
function runDatabaseUpdates(PDO $pdo, string $updateSqlPath, array $absent): array {
    if (!file_exists($updateSqlPath)) {
        return [
            'success' => false,
            'message' => "update.sql file not found at: {$updateSqlPath}",
            'results' => []
        ];
    }

    $rawSql = file_get_contents($updateSqlPath);
    if ($rawSql === false || trim($rawSql) === '') {
        return [
            'success' => false,
            'message' => "update.sql is empty or unreadable.",
            'results' => []
        ];
    }

    $statements = parseSqlStatements($rawSql);
    $results = [];
    $allSuccessful = true;

    foreach ($statements as $index => $sql) {
        if (preg_match('/^(?:ALTER TABLE|CREATE TABLE IF NOT EXISTS|INSERT IGNORE INTO)\s+`?(\w+)/i', $sql, $match)
            && in_array($match[1], $absent, true)) {
            continue;
        }
        $summary = preg_replace('/\s+/', ' ', trim($sql));
        if (strlen($summary) > 80) {
            $summary = substr($summary, 0, 77) . '...';
        }

        try {
            if ($pdo->exec($sql) === false) {
                throw new RuntimeException($pdo->errorInfo()[2] ?? 'SQL execution failed.');
            }
            $results[] = [
                'index' => $index + 1,
                'sql' => $sql,
                'summary' => $summary,
                'status' => 'OK',
                'error' => null
            ];
        } catch (Throwable $e) {
            $allSuccessful = false;
            $results[] = [
                'index' => $index + 1,
                'sql' => $sql,
                'summary' => $summary,
                'status' => 'ERROR',
                'error' => $e->getMessage()
            ];
        }
    }

    return [
        'success' => $allSuccessful,
        'message' => count($results) . " statement(s) processed.",
        'results' => $results
    ];
}

/**
 * Check each table touched by the cumulative SQL. Reading metadata avoids
 * creating (or deleting) rate-limit records on the installation under test.
 */
function verifyDatabaseSchema(PDO $pdo, array $absent): array {
    $required = [
        'request_rate_limits' => 'scope key_hash window_start attempts expires_at',
        'museum_exhibitions' => 'id source_type source_id layout centerpiece',
        'museum_exhibition_sources' => 'id exhibition_id source_type source_id sort_order',
        'museum_exhibition_items' => 'exhibition_id item_id selection_state sort_order',
        'postmark_locations' => 'ppc_name linked_item_id is_locked',
        'module_wishlist_items' => 'id theme_id name description image_url status priority item_type catalogue_ref target_price target_currency collection_item_id created_at',
        'module_wishlist_stores' => 'id wishlist_item_id store_name store_url price notes amount currency shipping availability last_checked archived created_at',
        'module_wishlist_price_history' => 'id store_id amount currency shipping availability checked_on recorded_at',
        'module_storage' => 'item_id album page_number box_id location_notes',
        'module_valuations' => 'item_id purchase_price current_value currency purchase_date',
        'collection_private_details' => 'item_id sleeve shelf private_notes',
        'collection_checklists' => 'id name dimension group_value created_at',
        'collection_checklist_entries' => 'id checklist_id label catalogue_reference item_id',
    ];
    $columns = [];
    $metadata = $pdo->query('SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, CHARACTER_MAXIMUM_LENGTH
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()');
    foreach ($metadata->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $columns[$row['TABLE_NAME']][$row['COLUMN_NAME']] = $row;
    }
    $checks = [];
    foreach ($required as $table => $names) {
        if (in_array($table, $absent, true)) {
            $checks[] = ['name' => $table, 'status' => 'SKIP', 'detail' => 'Optional module is not installed.'];
            continue;
        }
        $fields = $columns[$table] ?? [];
        $missing = array_diff(explode(' ', $names), array_keys($fields));
        $issues = [];
        if (!$fields) {
            $issues[] = 'Table missing';
        } elseif ($missing) {
            $issues[] = 'Missing columns: ' . implode(', ', $missing);
        } elseif ($table === 'museum_exhibition_items' && $fields['sort_order']['IS_NULLABLE'] !== 'YES') {
            $issues[] = 'sort_order must accept NULL';
        } elseif ($table === 'module_wishlist_stores' && (int)$fields['store_url']['CHARACTER_MAXIMUM_LENGTH'] < 2000) {
            $issues[] = 'store_url must support 2000 characters';
        } elseif ($table === 'module_wishlist_items') {
            foreach (['searching', 'shortlisted', 'ordered', 'acquired'] as $status) {
                if (!str_contains($fields['status']['COLUMN_TYPE'], "'$status'")) {
                    $issues[] = "Missing status '$status'";
                }
            }
            if ($pdo->query("SELECT 1 FROM module_wishlist_items WHERE status IN ('wanted','buying','collected') LIMIT 1")->fetchColumn()) {
                $issues[] = 'Legacy wishlist statuses still need conversion';
            }
        }
        $checks[] = [
            'name' => $table,
            'status' => $issues ? 'FAIL' : 'PASS',
            'detail' => $issues ? implode('. ', $issues) : 'Required columns present.',
        ];
    }
    $setting = $pdo->query("SELECT 1 FROM settings WHERE setting_key = 'auto_backup_last_failure_at'")->fetchColumn();
    $checks[] = [
        'name' => 'Setting auto_backup_last_failure_at',
        'status' => $setting ? 'PASS' : 'FAIL',
        'detail' => $setting ? 'Setting present.' : 'Setting missing.',
    ];
    return ['all_passed' => !in_array('FAIL', array_column($checks, 'status'), true), 'checks' => $checks];
}

$executionResult = null;
try {
    $absent = absentUpdateModules($pdo);
    if ($action === 'run') {
        $executionResult = runDatabaseUpdates($pdo, __DIR__ . '/../update.sql', $absent);
    }
    $verificationResult = verifyDatabaseSchema($pdo, $absent);
} catch (Throwable $e) {
    $verificationResult = [
        'all_passed' => false,
        'checks' => [['name' => 'Database verification', 'status' => 'FAIL', 'detail' => $e->getMessage()]],
    ];
}
$passed = ($executionResult['success'] ?? true) && $verificationResult['all_passed'];

// ── CLI Output ───────────────────────────────────────────────────────────────
if ($isCli) {
    echo "\n=======================================================\n";
    echo "  Museum Collection - Database Update & Verification\n";
    echo "=======================================================\n";

    $dbName = $pdo->query("SELECT DATABASE()")->fetchColumn();
    $serverVer = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
    echo "Database: {$dbName} | Server: {$serverVer}\n\n";

    if ($executionResult !== null) {
        echo "--- Migration Execution (update.sql) ---\n";
        echo $executionResult['message'] . "\n";
        foreach ($executionResult['results'] as $res) {
            $prefix = $res['status'] === 'OK' ? "[OK]   " : "[ERROR]";
            echo "{$prefix} Statement #{$res['index']}: {$res['summary']}\n";
            if ($res['error']) {
                echo "         -> Error: {$res['error']}\n";
            }
        }
        echo "\n";
    }

    echo "--- Schema Verification Checklist ---\n";
    foreach ($verificationResult['checks'] as $chk) {
        $badge = "[{$chk['status']}]";
        echo "{$badge} {$chk['name']}: {$chk['detail']}\n";
    }

    echo "\n";
    if ($passed) {
        echo ">>> OVERALL STATUS: ALL APPLICABLE CHECKS PASSED. <<<\n\n";
        exit(0);
    } else {
        echo ">>> OVERALL STATUS: SOME CHECKS FAILED. Please review the errors above. <<<\n\n";
        exit(1);
    }
}

// ── Web UI Output ────────────────────────────────────────────────────────────
$dbName = $pdo->query("SELECT DATABASE()")->fetchColumn();
$serverVer = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Database Updates - <?= htmlspecialchars(SITE_TITLE ?? 'Museum Collection') ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>body { font-family: 'Inter', sans-serif; }</style>
</head>
<body class="bg-slate-50 text-slate-800 min-h-screen p-6">
    <div class="max-w-4xl mx-auto">
        <!-- Header Card -->
        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6 mb-6">
            <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-bold text-slate-900">Database Update & Schema Verification</h1>
                    <p class="text-sm text-slate-500 mt-1">
                        Active Database: <span class="font-semibold text-slate-700"><?= htmlspecialchars((string)$dbName) ?></span>
                        &bull; Engine: <span class="font-semibold text-slate-700"><?= htmlspecialchars((string)$serverVer) ?></span>
                    </p>
                </div>
                <div class="flex gap-2">
                    <form method="post">
                        <input type="hidden" name="action" value="run">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
                        <button type="submit" class="inline-flex items-center px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium rounded-xl transition shadow-sm">
                            Run Updates &amp; Verify
                        </button>
                    </form>
                    <a href="?action=verify" class="inline-flex items-center px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 text-sm font-medium rounded-xl transition">
                        Verify Only
                    </a>
                    <a href="<?= htmlspecialchars(SITE_URL ?? '') ?>/admin/login.php" class="inline-flex items-center px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-xl transition shadow-sm">
                        Go to Login &rarr;
                    </a>
                </div>
            </div>
        </div>

        <!-- Overall Status Banner -->
        <?php if ($passed): ?>
            <div class="bg-emerald-50 border border-emerald-200 rounded-2xl p-5 mb-6 flex items-start gap-4">
                <div class="w-10 h-10 rounded-xl bg-emerald-500 text-white flex items-center justify-center shrink-0 font-bold text-xl">
                    &check;
                </div>
                <div>
                    <h2 class="text-lg font-bold text-emerald-900">All applicable checks passed</h2>
                    <p class="text-sm text-emerald-700 mt-0.5">Review the checklist below for any optional modules that were skipped.</p>
                </div>
            </div>
        <?php else: ?>
            <div class="bg-amber-50 border border-amber-200 rounded-2xl p-5 mb-6 flex items-start gap-4">
                <div class="w-10 h-10 rounded-xl bg-amber-500 text-white flex items-center justify-center shrink-0 font-bold text-xl">
                    !
                </div>
                <div>
                    <h2 class="text-lg font-bold text-amber-900">Database Schema Requires Attention</h2>
                    <p class="text-sm text-amber-700 mt-0.5">Review the migration and verification results below. Back up your database before running updates.</p>
                </div>
            </div>
        <?php endif; ?>

        <!-- Execution Results -->
        <?php if ($executionResult !== null): ?>
            <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6 mb-6">
                <h2 class="text-lg font-bold text-slate-900 mb-3">Migration Execution (update.sql)</h2>
                <p class="text-sm text-slate-500 mb-4"><?= htmlspecialchars($executionResult['message']) ?></p>
                <div class="space-y-2">
                    <?php foreach ($executionResult['results'] as $res): ?>
                        <div class="p-3 rounded-xl border flex items-start justify-between gap-3 text-sm <?= $res['status'] === 'OK' ? 'border-emerald-200 bg-emerald-50/50' : 'border-rose-200 bg-rose-50/50' ?>">
                            <div class="font-mono text-xs text-slate-700 overflow-x-auto">
                                <span class="font-bold text-slate-900 mr-2">#<?= $res['index'] ?></span>
                                <?= htmlspecialchars($res['summary']) ?>
                                <?php if ($res['error']): ?>
                                    <div class="text-rose-700 font-sans font-medium mt-1">Error: <?= htmlspecialchars($res['error']) ?></div>
                                <?php endif; ?>
                            </div>
                            <span class="shrink-0 px-2 py-0.5 rounded-full text-xs font-semibold <?= $res['status'] === 'OK' ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800' ?>">
                                <?= $res['status'] ?>
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <!-- Verification Checklist -->
        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6">
            <h2 class="text-lg font-bold text-slate-900 mb-3">Schema Verification Checklist</h2>
            <div class="divide-y divide-slate-100">
                <?php foreach ($verificationResult['checks'] as $chk): ?>
                    <div class="py-3 flex items-center justify-between gap-4 text-sm">
                        <div>
                            <div class="font-semibold text-slate-900"><?= htmlspecialchars($chk['name']) ?></div>
                            <div class="text-slate-500 text-xs mt-0.5"><?= htmlspecialchars($chk['detail']) ?></div>
                        </div>
                        <span class="shrink-0 px-2.5 py-1 rounded-full text-xs font-semibold <?= match ($chk['status']) {
                            'PASS' => 'bg-emerald-100 text-emerald-800',
                            'SKIP' => 'bg-slate-100 text-slate-700',
                            default => 'bg-rose-100 text-rose-800',
                        } ?>">
                            <?= $chk['status'] ?>
                        </span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="text-center text-xs text-slate-400 mt-8">
            Museum Collection System &bull; <?= date('Y-m-d H:i:s') ?>
        </div>
    </div>
</body>
</html>
