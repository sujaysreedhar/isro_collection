<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/LocalStorage.php';
require_once __DIR__ . '/../includes/S3Storage.php';

$error = '';
$success = '';
$log = [];

// Load settings to configure S3 and Local instances
$settingsStmt = $pdo->query("SELECT setting_key, setting_value FROM settings");
$settings = [];
while ($row = $settingsStmt->fetch()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}

$localBase = realpath(__DIR__ . '/../uploads');
if (!$localBase) {
    @mkdir(__DIR__ . '/../uploads', 0755, true);
    $localBase = realpath(__DIR__ . '/../uploads');
}
$localStorage = new LocalStorage($localBase, SITE_URL . '/uploads');

$s3Configured = !empty($settings['s3_bucket']) && !empty($settings['s3_access_key']) && !empty($settings['s3_secret_key']);
$s3Storage = null;
if ($s3Configured) {
    $s3Storage = new S3Storage([
        'bucket'      => $settings['s3_bucket'],
        'region'      => $settings['s3_region'] ?? 'us-east-1',
        'access_key'  => $settings['s3_access_key'],
        'secret_key'  => $settings['s3_secret_key'],
        'endpoint'    => $settings['s3_endpoint'] ?? '',
        'path_prefix' => $settings['s3_path_prefix'] ?? 'collection/uploads',
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        die('Invalid CSRF token.');
    }

    $direction = $_POST['direction'] ?? ''; // 'local_to_s3' or 's3_to_local'

    if (!in_array($direction, ['local_to_s3', 's3_to_local'], true)) {
        $error = 'Invalid storage migration direction.';
    } elseif (!$s3Storage) {
        $error = 'Configure S3 before starting a migration.';
    } else {
        $migration = new StorageMigration($localBase, $localStorage, $s3Storage);
        $stmt = $pdo->query("SELECT DISTINCT file_path, media_type FROM media WHERE media_type IN ('image', 'pdf')");
        $count = $failed = 0;
        while ($media = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $filename = (string) $media['file_path'];
            try {
                ['copied' => $copied, 'complete' => $complete] = $migration->copyMedia($filename, $media['media_type'], $direction === 'local_to_s3');
                $count += $copied;
                $log[] = $complete ? "Copied $copied files for $filename" : "Incomplete copy for $filename ($copied files). Check the source files.";
                if (!$complete) $failed++;
            } catch (Throwable $e) {
                $failed++;
                $log[] = "Copy failed for $filename";
                error_log('Storage migration failed for ' . $filename . ': ' . $e->getMessage());
            }
        }
        if ($failed) $error = "Copied $count files. Review $failed missing or failed media entries before switching storage.";
        else $success = "Successfully copied $count files.";
    }
}

echo renderAdminHeader('Storage Migration');
?>

<div class="mb-6 border-b border-gray-200 pb-4">
    <h1 class="text-2xl font-bold text-gray-900">Storage Migration Tool</h1>
    <p class="text-sm text-gray-500 mt-1">Move your existing media files between Local Storage and Amazon S3.</p>
</div>

<?php if ($error): ?>
<div class="mb-5 bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded">
    <?= htmlspecialchars($error) ?>
</div>
<?php endif; ?>
<?php if ($success): ?>
<div class="mb-5 bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded">
    <?= htmlspecialchars($success) ?>
</div>
<?php endif; ?>

<div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-8">
    <!-- Local to S3 -->
    <div class="bg-white border border-gray-200 rounded-lg shadow-sm p-6 flex flex-col">
        <h3 class="font-bold text-lg mb-2">Local ➡️ S3</h3>
        <p class="text-sm text-gray-600 mb-6 flex-grow">
            Copies all media files (images and PDFs) from the local <code>uploads/</code> directory into your configured S3 bucket.
            This is useful if you are moving from a single-server setup to cloud storage.
        </p>
        <form method="POST" onsubmit="return confirm('Depending on the size of your collection, this may take a while. Continue?');">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
            <input type="hidden" name="direction" value="local_to_s3">
            <button type="submit" class="w-full justify-center px-4 py-2 border border-transparent rounded-md shadow-sm text-sm font-medium text-white bg-blue-600 hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-blue-500 <?= !$s3Configured ? 'opacity-50 cursor-not-allowed' : '' ?>" <?= !$s3Configured ? 'disabled' : '' ?>>
                Migrate to S3
            </button>
            <?php if (!$s3Configured): ?>
                <p class="text-xs text-red-500 mt-2 text-center">S3 is not configured in Settings.</p>
            <?php endif; ?>
        </form>
    </div>

    <!-- S3 to Local -->
    <div class="bg-white border border-gray-200 rounded-lg shadow-sm p-6 flex flex-col">
        <h3 class="font-bold text-lg mb-2">S3 ➡️ Local</h3>
        <p class="text-sm text-gray-600 mb-6 flex-grow">
            Downloads all media files from your configured S3 bucket and saves them to the local <code>uploads/</code> directory.
            Useful if you are moving away from S3 back to local hosting.
        </p>
        <form method="POST" onsubmit="return confirm('Depending on the size of your collection, this may take a while. Continue?');">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
            <input type="hidden" name="direction" value="s3_to_local">
            <button type="submit" class="w-full justify-center px-4 py-2 border border-transparent rounded-md shadow-sm text-sm font-medium text-white text-gray-700 bg-gray-100 hover:bg-gray-200 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-gray-500 <?= !$s3Configured ? 'opacity-50 cursor-not-allowed' : '' ?>" <?= !$s3Configured ? 'disabled' : '' ?>>
                Migrate to Local
            </button>
            <?php if (!$s3Configured): ?>
                <p class="text-xs text-red-500 mt-2 text-center">S3 is not configured in Settings.</p>
            <?php endif; ?>
        </form>
    </div>
</div>

<?php if (!empty($log)): ?>
<div class="bg-gray-900 text-gray-300 p-4 rounded-lg overflow-y-auto h-64 font-mono text-xs">
    <h4 class="text-white mb-2 font-bold uppercase tracking-wider">Migration Log</h4>
    <?php foreach ($log as $l): ?>
        <div class="mb-1">&gt; <?= htmlspecialchars($l) ?></div>
    <?php endforeach; ?>
    <?php if (!$error): ?><div class="text-green-400 mt-2">&gt; Verify your files before switching the Storage Driver in Settings.</div><?php endif; ?>
</div>
<?php endif; ?>

<?= renderAdminFooter() ?>
