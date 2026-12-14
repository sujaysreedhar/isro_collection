<?php
// modules/postmark_atlas/admin_locations.php
if (!defined('SITE_URL'))
    exit;

global $pdo;

$error = '';
$success = '';

// Handle Actions (Add, Delete, Toggle, Bulk)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $error = 'Invalid CSRF token.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'add') {
            $pin = trim($_POST['pin_code'] ?? '');
            $po = trim($_POST['post_office'] ?? '');
            $dist = trim($_POST['district'] ?? '');
            $state = trim($_POST['state'] ?? '');
            $lat = (float) ($_POST['latitude'] ?? 0);
            $lng = (float) ($_POST['longitude'] ?? 0);

            if ($pin && $po && $lat && $lng) {
                $stmt = $pdo->prepare("INSERT INTO postmark_locations (pin_code, post_office, district, state, latitude, longitude, is_acquired) VALUES (?, ?, ?, ?, ?, ?, 0)");
                if ($stmt->execute([$pin, $po, $dist, $state, $lat, $lng])) {
                    $success = "Location added successfully.";
                } else {
                    $error = "Failed to add location.";
                }
            } else {
                $error = "PIN Code, Post Office Name, and Coordinates are required.";
            }
        } elseif ($action === 'delete') {
            $id = (int) $_POST['id'];
            $stmt = $pdo->prepare("DELETE FROM postmark_locations WHERE id = ?");
            if ($stmt->execute([$id])) {
                $success = "Location removed.";
            } else {
                $error = "Failed to remove location.";
            }
        } elseif ($action === 'toggle_acquired') {
            $id = (int) $_POST['id'];
            $val = (int) $_POST['is_acquired'] === 1 ? 1 : 0;
            $stmt = $pdo->prepare("UPDATE postmark_locations SET is_acquired = ? WHERE id = ?");
            if ($stmt->execute([$val, $id])) {
                $success = "Acquisition status updated.";
            }
        } elseif ($action === 'bulk_acquire') {
            $ids = $_POST['selected_ids'] ?? [];
            if (!empty($ids)) {
                $ids = array_map('intval', $ids);
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $stmt = $pdo->prepare("UPDATE postmark_locations SET is_acquired = 1 WHERE id IN ($placeholders)");
                if ($stmt->execute($ids)) {
                    $count = $stmt->rowCount();
                    $success = "{$count} location(s) marked as acquired.";
                } else {
                    $error = "Failed to update locations.";
                }
            } else {
                $error = "No locations selected.";
            }
        } elseif ($action === 'bulk_unacquire') {
            $ids = $_POST['selected_ids'] ?? [];
            if (!empty($ids)) {
                $ids = array_map('intval', $ids);
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $stmt = $pdo->prepare("UPDATE postmark_locations SET is_acquired = 0 WHERE id IN ($placeholders)");
                if ($stmt->execute($ids)) {
                    $count = $stmt->rowCount();
                    $success = "{$count} location(s) marked as not acquired.";
                } else {
                    $error = "Failed to update locations.";
                }
            } else {
                $error = "No locations selected.";
            }
        } elseif ($action === 'link_item') {
            $id = (int) $_POST['id'];
            $itemId = (int) $_POST['item_id'];
            $stmt = $pdo->prepare("UPDATE postmark_locations SET linked_item_id = ? WHERE id = ?");
            $stmt->execute([$itemId ?: null, $id]);
            $success = $itemId ? "Item linked." : "Item link removed.";
        } elseif ($action === 'bulk_delete') {
            $ids = $_POST['selected_ids'] ?? [];
            if (!empty($ids)) {
                $ids = array_map('intval', $ids);
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $stmt = $pdo->prepare("DELETE FROM postmark_locations WHERE id IN ($placeholders)");
                if ($stmt->execute($ids)) {
                    $count = $stmt->rowCount();
                    $success = "{$count} location(s) deleted.";
                } else {
                    $error = "Failed to delete locations.";
                }
            } else {
                $error = "No locations selected.";
            }
        } elseif ($action === 'edit') {
            $id = (int)$_POST['id'];
            $pin = trim($_POST['pin_code'] ?? '');
            $po = trim($_POST['post_office'] ?? '');
            $ppc = trim($_POST['ppc_name'] ?? '');
            $dist = trim($_POST['district'] ?? '');
            $state = trim($_POST['state'] ?? '');
            $lat = (float)($_POST['latitude'] ?? 0);
            $lng = (float)($_POST['longitude'] ?? 0);
            $acquired = (int)($_POST['is_acquired'] ?? 0);
            $locked = (int)($_POST['is_locked'] ?? 0);

            if ($id && $pin && $po) {
                $stmt = $pdo->prepare("UPDATE postmark_locations SET pin_code=?, post_office=?, ppc_name=?, district=?, state=?, latitude=?, longitude=?, is_acquired=?, is_locked=? WHERE id=?");
                if ($stmt->execute([$pin, $po, $ppc, $dist, $state, $lat, $lng, $acquired, $locked, $id])) {
                    $success = "Location updated.";
                } else {
                    $error = "Failed to update location.";
                }
            } else {
                $error = "PIN, Post Office and ID are required.";
            }
        } elseif ($action === 'toggle_lock') {
            $id = (int)$_POST['id'];
            $val = (int)$_POST['is_locked'] === 1 ? 1 : 0;
            $stmt = $pdo->prepare("UPDATE postmark_locations SET is_locked = ? WHERE id = ?");
            if ($stmt->execute([$val, $id])) {
                $success = "Lock status updated.";
            }
        }
    }
}

// Filter Logic
$filterSearch = trim($_GET['search'] ?? '');
$filterState = $_GET['state'] ?? '';
$filterStatus = $_GET['status'] ?? '';
$filterMissingCoords = $_GET['missing_coords'] ?? '';
$filterLinked = $_GET['linked'] ?? '';

$whereClauses = [];
$params = [];

if ($filterSearch !== '') {
    $whereClauses[] = "(post_office LIKE ? OR pin_code LIKE ?)";
    $params[] = '%' . $filterSearch . '%';
    $params[] = '%' . $filterSearch . '%';
}

if ($filterState !== '') {
    $whereClauses[] = "state = ?";
    $params[] = $filterState;
}

if ($filterStatus !== '') {
    $whereClauses[] = "is_acquired = ?";
    $params[] = (int) $filterStatus;
}

if ($filterMissingCoords === '1') {
    $whereClauses[] = "(latitude = 0 OR longitude = 0 OR latitude IS NULL OR longitude IS NULL)";
}

if ($filterLinked === '1') {
    $whereClauses[] = "linked_item_id IS NOT NULL";
} elseif ($filterLinked === '0') {
    $whereClauses[] = "linked_item_id IS NULL";
}

$whereSql = count($whereClauses) > 0 ? 'WHERE ' . implode(' AND ', $whereClauses) : '';

$stmt = $pdo->prepare("
    SELECT pl.*, i.title AS linked_item_title
    FROM postmark_locations pl
    LEFT JOIN items i ON i.id = pl.linked_item_id
    $whereSql ORDER BY pl.state ASC, pl.district ASC, pl.post_office ASC
");
$stmt->execute($params);
$locations = $stmt->fetchAll();

// Items for the link picker — exclude IDs linked anywhere in the FULL table
// (must query whole table, not the filtered $locations subset)
$allLinkedIds = $pdo->query(
    "SELECT linked_item_id FROM postmark_locations WHERE linked_item_id IS NOT NULL"
)->fetchAll(PDO::FETCH_COLUMN);

if (!empty($allLinkedIds)) {
    $ph = implode(',', array_fill(0, count($allLinkedIds), '?'));
    $aiStmt = $pdo->prepare("SELECT id, title FROM items WHERE id NOT IN ($ph) ORDER BY title ASC");
    $aiStmt->execute(array_values($allLinkedIds));
    $allItems = $aiStmt->fetchAll();
} else {
    $allItems = $pdo->query("SELECT id, title FROM items ORDER BY title ASC")->fetchAll();
}

// Get unique states for dropdown
$stateStmt = $pdo->query("SELECT DISTINCT state FROM postmark_locations WHERE state IS NOT NULL AND state != '' ORDER BY state ASC");
$states = $stateStmt->fetchAll(PDO::FETCH_COLUMN);

// Get counts
$totalCount = $pdo->query("SELECT COUNT(*) FROM postmark_locations")->fetchColumn();
$acquiredCount = $pdo->query("SELECT COUNT(*) FROM postmark_locations WHERE is_acquired = 1")->fetchColumn();
?>

<div class="flex justify-between items-center mb-6">
    <div>
        <h2 class="text-xl font-bold text-gray-900">Locations Tracker</h2>
        <p class="text-sm text-gray-500">Manage your post office acquisition targets.
            <strong><?= number_format($acquiredCount) ?></strong> / <strong><?= number_format($totalCount) ?></strong>
            acquired.</p>
    </div>
    <div>
        <button onclick="document.getElementById('add-location-modal').classList.remove('hidden')"
            class="inline-flex items-center px-4 py-2 border border-transparent text-sm font-medium rounded-md shadow-sm text-white bg-yellow-600 hover:bg-yellow-700">
            + Add Location
        </button>
    </div>
</div>

<?php if ($error): ?>
    <div class="mb-4 bg-red-50 border-l-4 border-red-400 p-4">
        <p class="text-sm text-red-700"><?= htmlspecialchars($error) ?></p>
    </div>
<?php endif; ?>
<?php if ($success): ?>
    <div class="mb-4 bg-green-50 border-l-4 border-green-400 p-4">
        <p class="text-sm text-green-700"><?= htmlspecialchars($success) ?></p>
    </div>
<?php endif; ?>

<!-- Filters -->
<div class="mb-4 bg-white p-4 rounded-md shadow-sm border border-gray-200">
    <form method="GET" class="flex flex-wrap gap-4 items-end">
        <input type="hidden" name="m" value="postmark_atlas">
        <input type="hidden" name="page" value="locations">

        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Search</label>
            <input type="text" name="search" value="<?= htmlspecialchars($filterSearch) ?>" placeholder="PO name or PIN..." class="block w-full border border-gray-300 rounded-md py-2 px-3 text-sm">
        </div>

        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">State</label>
            <select name="state" class="block w-full border border-gray-300 rounded-md py-2 px-3 text-sm">
                <option value="">All States</option>
                <?php foreach ($states as $st): ?>
                    <option value="<?= htmlspecialchars($st) ?>" <?= $filterState === $st ? 'selected' : '' ?>>
                        <?= htmlspecialchars($st) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Status</label>
            <select name="status" class="block w-full border border-gray-300 rounded-md py-2 px-3 text-sm">
                <option value="">All Statuses</option>
                <option value="1" <?= $filterStatus === '1' ? 'selected' : '' ?>>Acquired</option>
                <option value="0" <?= $filterStatus === '0' ? 'selected' : '' ?>>Not Acquired</option>
            </select>
        </div>
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Coordinates</label>
            <select name="missing_coords" class="block w-full border border-gray-300 rounded-md py-2 px-3 text-sm">
                <option value="">All</option>
                <option value="1" <?= $filterMissingCoords === '1' ? 'selected' : '' ?>>Missing (0,0)</option>
            </select>
        </div>
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Linking</label>
            <select name="linked" class="block w-full border border-gray-300 rounded-md py-2 px-3 text-sm">
                <option value="">All</option>
                <option value="1" <?= $filterLinked === '1' ? 'selected' : '' ?>>Linked</option>
                <option value="0" <?= $filterLinked === '0' ? 'selected' : '' ?>>Not Linked</option>
            </select>
        </div>
        <div>
            <button type="submit"
                class="inline-flex items-center px-4 py-2 border border-gray-300 shadow-sm text-sm font-medium rounded-md text-gray-700 bg-white hover:bg-gray-50">Filter</button>
            <a href="?m=postmark_atlas&page=locations"
                class="inline-flex items-center px-4 py-2 text-sm font-medium text-blue-600 hover:text-blue-500">Clear</a>
        </div>
    </form>
</div>

<!-- Bulk Actions Bar -->
<div id="bulk-bar"
    class="hidden mb-4 bg-yellow-50 border border-yellow-200 rounded-lg p-3 flex flex-wrap items-center gap-3 shadow-sm">
    <span class="text-sm font-semibold text-yellow-800"><span id="selected-count">0</span> selected</span>
    <div class="flex gap-2 ml-auto">
        <button type="button" onclick="submitBulkAction('bulk_acquire')"
            class="inline-flex items-center px-3 py-1.5 text-xs font-bold rounded-md bg-green-600 text-white hover:bg-green-700 transition-colors">
            <svg class="w-4 h-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
            </svg>
            Mark Acquired
        </button>
        <button type="button" onclick="submitBulkAction('bulk_unacquire')"
            class="inline-flex items-center px-3 py-1.5 text-xs font-bold rounded-md bg-gray-500 text-white hover:bg-gray-600 transition-colors">
            <svg class="w-4 h-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
            </svg>
            Unmark Acquired
        </button>
        <button type="button"
            onclick="if(confirm('Delete all selected locations? This cannot be undone.')){submitBulkAction('bulk_delete')}"
            class="inline-flex items-center px-3 py-1.5 text-xs font-bold rounded-md bg-red-600 text-white hover:bg-red-700 transition-colors">
            <svg class="w-4 h-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16">
                </path>
            </svg>
            Delete Selected
        </button>
    </div>
</div>

<!-- Hidden bulk form -->
<form id="bulk-form" method="POST" class="hidden">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
    <input type="hidden" name="action" id="bulk-action-input" value="">
</form>

<!-- Data Table -->
<div class="bg-white shadow overflow-hidden sm:rounded-md border border-gray-200 overflow-x-auto">
    <table class="min-w-full divide-y divide-gray-200 text-sm">
        <thead class="bg-gray-50">
            <tr>
                <th class="px-3 py-2 text-left w-8">
                    <input type="checkbox" id="select-all"
                        class="rounded border-gray-300 text-yellow-600 focus:ring-yellow-500 cursor-pointer"
                        onchange="toggleSelectAll(this)">
                </th>
                <th
                    class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider whitespace-nowrap">
                    PIN</th>
                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Name of PPC
                </th>
                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Post Office
                </th>
                <th
                    class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider whitespace-nowrap">
                    District / State</th>
                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Item</th>
                <th
                    class="px-3 py-2 text-center text-xs font-medium text-gray-500 uppercase tracking-wider whitespace-nowrap">
                    ✓</th>
                <th
                    class="px-3 py-2 text-center text-xs font-medium text-gray-500 uppercase tracking-wider whitespace-nowrap">
                    🔒</th>
                <th class="px-3 py-2 text-right text-xs font-medium text-gray-500 uppercase tracking-wider"></th>
            </tr>
        </thead>
        <tbody class="bg-white divide-y divide-gray-100">
            <?php if (empty($locations)): ?>
                <tr>
                    <td colspan="8" class="px-4 py-6 text-center text-gray-400 text-sm">No locations added yet.</td>
                </tr>
            <?php else: ?>
                <?php foreach ($locations as $loc): ?>
                    <tr class="hover:bg-gray-50 align-middle">
                        <td class="px-3 py-2">
                            <input type="checkbox"
                                class="row-checkbox rounded border-gray-300 text-yellow-600 focus:ring-yellow-500 cursor-pointer"
                                value="<?= $loc['id'] ?>" onchange="updateBulkBar()">
                        </td>

                        <!-- PIN -->
                        <td class="px-3 py-2 whitespace-nowrap font-mono text-xs text-gray-700">
                            <?= htmlspecialchars($loc['pin_code']) ?></td>

                        <!-- Name of PPC -->
                        <td class="px-3 py-2" style="max-width:180px;">
                            <div style="max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"
                                title="<?= htmlspecialchars($loc['ppc_name'] ?? '') ?>">
                                <span
                                    class="font-medium text-indigo-700"><?= htmlspecialchars($loc['ppc_name'] ?? '—') ?></span>
                            </div>
                        </td>

                        <!-- Post Office -->
                        <td class="px-3 py-2" style="max-width:160px;">
                            <div style="max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"
                                title="<?= htmlspecialchars($loc['post_office']) ?>">
                                <span class="text-gray-700"><?= htmlspecialchars($loc['post_office']) ?></span>
                            </div>
                        </td>

                        <!-- District / State (combined) -->
                        <td class="px-3 py-2 whitespace-nowrap">
                            <div class="text-xs text-gray-700"><?= htmlspecialchars($loc['district']) ?></div>
                            <div class="text-xs text-gray-400"><?= htmlspecialchars($loc['state']) ?></div>
                        </td>

                        <!-- Linked Item (compact) -->
                        <td class="px-3 py-2" style="min-width:120px;">
                            <?php if ($loc['linked_item_id'] && $loc['linked_item_title']): ?>
                                <div class="flex items-center gap-1">
                                    <a href="<?= SITE_URL ?>/item/<?= $loc['linked_item_id'] ?>" target="_blank"
                                        class="text-xs text-blue-600 hover:underline font-medium"
                                        style="max-width:100px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;display:inline-block;"
                                        title="<?= htmlspecialchars($loc['linked_item_title']) ?>">
                                        <?= htmlspecialchars($loc['linked_item_title']) ?>
                                    </a>
                                    <form method="POST" class="inline">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
                                        <input type="hidden" name="action" value="link_item">
                                        <input type="hidden" name="id" value="<?= $loc['id'] ?>">
                                        <input type="hidden" name="item_id" value="0">
                                        <button type="submit" class="text-red-300 hover:text-red-500 text-xs leading-none"
                                            title="Unlink">✕</button>
                                    </form>
                                </div>
                            <?php else: ?>
                                <form method="POST" class="item-link-form" data-loc="<?= $loc['id'] ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
                                    <input type="hidden" name="action" value="link_item">
                                    <input type="hidden" name="id" value="<?= $loc['id'] ?>">
                                    <input type="hidden" name="item_id" class="picker-val" value="">
                                    <div class="picker-wrap relative" style="width:140px;">
                                        <input type="text"
                                            class="picker-input text-xs border border-gray-200 rounded px-2 py-1 w-full text-gray-600 bg-white"
                                            placeholder="Search items…" autocomplete="off">
                                        <div class="picker-list hidden absolute left-0 mt-1 bg-white border border-gray-200 rounded-lg shadow-xl z-50 overflow-y-auto"
                                            style="width:220px;max-height:200px;"></div>
                                    </div>
                                </form>
                            <?php endif; ?>
                        </td>

                        <!-- Acquired toggle -->
                        <td class="px-3 py-2 text-center">
                            <form method="POST" class="inline">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
                                <input type="hidden" name="action" value="toggle_acquired">
                                <input type="hidden" name="id" value="<?= $loc['id'] ?>">
                                <input type="hidden" name="is_acquired" value="<?= $loc['is_acquired'] ? '0' : '1' ?>">
                                <button type="submit" class="focus:outline-none"
                                    style="color:<?= $loc['is_acquired'] ? '#eab308' : '#d1d5db' ?>;"
                                    title="<?= $loc['is_acquired'] ? 'Unmark' : 'Mark acquired' ?>">
                                    <?php if ($loc['is_acquired']): ?>
                                        <svg class="w-5 h-5" fill="currentColor" viewBox="0 0 20 20">
                                            <path fill-rule="evenodd"
                                                d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z"
                                                clip-rule="evenodd" />
                                        </svg>
                                    <?php else: ?>
                                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                                                d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                        </svg>
                                    <?php endif; ?>
                                </button>
                            </form>
                        </td>

                        <!-- Lock toggle -->
                        <td class="px-3 py-2 text-center">
                            <form method="POST" class="inline">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
                                <input type="hidden" name="action" value="toggle_lock">
                                <input type="hidden" name="id" value="<?= $loc['id'] ?>">
                                <input type="hidden" name="is_locked" value="<?= $loc['is_locked'] ? '0' : '1' ?>">
                                <button type="submit" class="focus:outline-none"
                                    style="color:<?= $loc['is_locked'] ? '#4b5563' : '#d1d5db' ?>;"
                                    title="<?= $loc['is_locked'] ? 'Unlock to allow sync updates' : 'Lock to prevent automated sync' ?>">
                                    <?php if ($loc['is_locked']): ?>
                                        <svg class="w-4 h-4" fill="currentColor" viewBox="0 0 20 20">
                                            <path fill-rule="evenodd" d="M5 9V7a5 5 0 0110 0v2a2 2 0 012 2v5a2 2 0 01-2 2H5a2 2 0 01-2-2v-5a2 2 0 012-2zm8-2v2H7V7a3 3 0 016 0z" clip-rule="evenodd" />
                                        </svg>
                                    <?php else: ?>
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 11V7a4 4 0 118 0m-4 8v2m-6 4h12a2 2 0 002-2v-5a2 2 0 00-2-2H5a2 2 0 00-2 2v5a2 2 0 002 2z" />
                                        </svg>
                                    <?php endif; ?>
                                </button>
                            </form>
                        </td>

                        <!-- Edit & Delete -->
                        <td class="px-3 py-2 text-right whitespace-nowrap">
                            <button type="button" 
                                onclick='openEditModal(<?= htmlspecialchars(json_encode($loc), ENT_QUOTES, 'UTF-8') ?>)'
                                class="text-gray-300 hover:text-blue-500 transition-colors mr-2" title="Edit">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                </svg>
                            </button>
                            <form method="POST" class="inline" onsubmit="return confirm('Delete this location?');">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= $loc['id'] ?>">
                                <button type="submit" class="text-gray-300 hover:text-red-500 transition-colors" title="Delete">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                    </svg>
                                </button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
    <div class="px-4 py-2 bg-gray-50 border-t border-gray-200 text-xs text-gray-400">
        Showing <strong class="text-gray-600"><?= number_format(count($locations)) ?></strong> location(s)
    </div>
</div>


<!-- Add Modal -->
<div id="add-location-modal" class="hidden fixed inset-0 bg-gray-600 bg-opacity-50 overflow-y-auto h-full w-full z-50">
    <div class="relative top-20 mx-auto p-5 border w-full max-w-md shadow-lg rounded-md bg-white">
        <div class="flex justify-between items-center mb-4">
            <h3 class="text-lg font-medium text-gray-900">Add New Location</h3>
            <button onclick="document.getElementById('add-location-modal').classList.add('hidden')"
                class="text-gray-400 hover:text-gray-500">
                <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>
        <form method="POST" class="space-y-4">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
            <input type="hidden" name="action" value="add">

            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700">PIN Code</label>
                    <input type="text" name="pin_code" required
                        class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-yellow-500 focus:border-yellow-500 sm:text-sm">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">Post Office</label>
                    <input type="text" name="post_office" required
                        class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-yellow-500 focus:border-yellow-500 sm:text-sm">
                </div>
                <div class="col-span-2">
                    <label class="block text-sm font-medium text-gray-700">Name of PPC</label>
                    <input type="text" name="ppc_name"
                        class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-yellow-500 focus:border-yellow-500 sm:text-sm">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">District / City</label>
                    <input type="text" name="district"
                        class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-yellow-500 focus:border-yellow-500 sm:text-sm">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">State</label>
                    <input type="text" name="state"
                        class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-yellow-500 focus:border-yellow-500 sm:text-sm">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">Latitude</label>
                    <input type="number" step="any" name="latitude" required
                        class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-yellow-500 focus:border-yellow-500 sm:text-sm"
                        placeholder="e.g. 12.9716">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">Longitude</label>
                    <input type="number" step="any" name="longitude" required
                        class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-yellow-500 focus:border-yellow-500 sm:text-sm"
                        placeholder="e.g. 77.5946">
                </div>
            </div>

            <div class="mt-5 sm:mt-6">
                <button type="submit"
                    class="inline-flex justify-center w-full rounded-md border border-transparent shadow-sm px-4 py-2 bg-yellow-600 text-base font-medium text-white hover:bg-yellow-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-yellow-500 sm:text-sm">
                    Save Location
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Modal -->
<div id="edit-location-modal" class="hidden fixed inset-0 bg-gray-600 bg-opacity-50 overflow-y-auto h-full w-full z-50">
    <div class="relative top-20 mx-auto p-5 border w-full max-w-md shadow-lg rounded-md bg-white">
        <div class="flex justify-between items-center mb-4">
            <h3 class="text-lg font-medium text-gray-900">Edit Location</h3>
            <button onclick="document.getElementById('edit-location-modal').classList.add('hidden')"
                class="text-gray-400 hover:text-gray-500">
                <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>
        <form method="POST" class="space-y-4" id="edit-location-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="id" id="edit-id">

            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700">PIN Code</label>
                    <input type="text" name="pin_code" id="edit-pin" required
                        class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-yellow-500 focus:border-yellow-500 sm:text-sm">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">Post Office</label>
                    <input type="text" name="post_office" id="edit-po" required
                        class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-yellow-500 focus:border-yellow-500 sm:text-sm">
                </div>
                <div class="col-span-2">
                    <label class="block text-sm font-medium text-gray-700">Name of PPC</label>
                    <input type="text" name="ppc_name" id="edit-ppc"
                        class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-yellow-500 focus:border-yellow-500 sm:text-sm">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">District / City</label>
                    <input type="text" name="district" id="edit-dist"
                        class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-yellow-500 focus:border-yellow-500 sm:text-sm">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">State</label>
                    <input type="text" name="state" id="edit-state"
                        class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-yellow-500 focus:border-yellow-500 sm:text-sm">
                </div>
                <div class="col-span-2">
                    <button type="button" id="edit-lookup-pin"
                        class="inline-flex items-center px-3 py-2 rounded-md text-sm font-medium bg-blue-50 text-blue-700 hover:bg-blue-100 disabled:opacity-50">
                        Get coordinates by PIN
                    </button>
                    <a href="https://thephilatelist.in/ppc/" target="_blank" rel="noopener noreferrer"
                        class="ml-2 text-xs text-gray-500 underline">The Philatelist PPC</a>
                    <p id="edit-lookup-status" role="status" class="mt-1 text-xs text-gray-600"></p>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">Latitude</label>
                    <input type="number" step="any" name="latitude" id="edit-lat" required
                        class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-yellow-500 focus:border-yellow-500 sm:text-sm">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">Longitude</label>
                    <input type="number" step="any" name="longitude" id="edit-lng" required
                        class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-yellow-500 focus:border-yellow-500 sm:text-sm">
                </div>
                <div class="flex items-center gap-4 col-span-2 pt-2">
                    <label class="flex items-center gap-2 cursor-pointer">
                        <input type="checkbox" name="is_acquired" value="1" id="edit-acquired" class="rounded border-gray-300 text-yellow-600">
                        <span class="text-sm font-medium text-gray-700">Mark as Acquired</span>
                    </label>
                    <label class="flex items-center gap-2 cursor-pointer">
                        <input type="checkbox" name="is_locked" value="1" id="edit-locked" class="rounded border-gray-300 text-gray-600">
                        <span class="text-sm font-medium text-gray-700">Lock for Manual Changes</span>
                    </label>
                </div>
            </div>

            <div class="mt-5 sm:mt-6">
                <button type="submit"
                    class="inline-flex justify-center w-full rounded-md border border-transparent shadow-sm px-4 py-2 bg-blue-600 text-base font-medium text-white hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-blue-500 sm:text-sm">
                    Update Location
                </button>
            </div>
        </form>
    </div>
</div>

<script>
    // ── Edit Modal handling ───────────────────────────────────────────────────────
    const editLocationFields = document.getElementById('edit-location-form').elements;
    const lookupPin = document.getElementById('edit-lookup-pin');
    const lookupStatus = document.getElementById('edit-lookup-status');
    let lookupVersion = 0;
    let beforeLookup = null;

    function resetPinLookup() {
        // Discard late responses and undo a preview if its identifying fields change.
        lookupVersion++;
        if (beforeLookup) {
            editLocationFields.latitude.value = beforeLookup.lat;
            editLocationFields.longitude.value = beforeLookup.lng;
            beforeLookup = null;
        }
        lookupPin.disabled = editLocationFields.is_locked.checked;
        lookupStatus.textContent = lookupPin.disabled ? 'Unlock this location to look up coordinates.' : '';
    }

    for (const key of ['pin_code', 'post_office', 'ppc_name', 'is_locked']) {
        editLocationFields[key].addEventListener('input', resetPinLookup);
    }
    for (const key of ['latitude', 'longitude']) {
        editLocationFields[key].addEventListener('input', () => {
            beforeLookup = null;
            resetPinLookup();
        });
    }

    lookupPin.addEventListener('click', async () => {
        const version = ++lookupVersion;
        const fields = editLocationFields;
        const body = new FormData();
        body.append('action', 'postmark_atlas_lookup_pin');
        for (const key of ['csrf_token', 'pin_code', 'post_office', 'ppc_name']) {
            body.append(key, fields[key].value);
        }
        lookupPin.disabled = true;
        lookupStatus.textContent = 'Looking up coordinates…';
        try {
            const response = await fetch('ajax.php', {method: 'POST', body});
            const match = await response.json();
            if (version !== lookupVersion) return;
            if (!match.success || !Number.isFinite(match.lat) || !Number.isFinite(match.lng)) {
                lookupStatus.textContent = match.error || 'No coordinates found for this PIN.';
                return;
            }
            beforeLookup ??= {lat: fields.latitude.value, lng: fields.longitude.value};
            fields.latitude.value = match.lat;
            fields.longitude.value = match.lng;
            lookupStatus.textContent = match.display_name + '. Review the coordinates, then click Update Location to save.';
        } catch {
            if (version === lookupVersion) lookupStatus.textContent = 'PIN lookup failed. Please try again.';
        } finally {
            if (version === lookupVersion) lookupPin.disabled = false;
        }
    });

    function openEditModal(loc) {
        beforeLookup = null;
        document.getElementById('edit-id').value = loc.id;
        document.getElementById('edit-pin').value = loc.pin_code;
        document.getElementById('edit-po').value = loc.post_office;
        document.getElementById('edit-ppc').value = loc.ppc_name || '';
        document.getElementById('edit-dist').value = loc.district || '';
        document.getElementById('edit-state').value = loc.state || '';
        document.getElementById('edit-lat').value = loc.latitude;
        document.getElementById('edit-lng').value = loc.longitude;
        document.getElementById('edit-acquired').checked = parseInt(loc.is_acquired) === 1;
        document.getElementById('edit-locked').checked = parseInt(loc.is_locked) === 1;
        resetPinLookup();
        
        document.getElementById('edit-location-modal').classList.remove('hidden');
    }

    // ── Item picker data (all linkable items, PHP-rendered once) ─────────────────
    const PICKER_ITEMS = <?= json_encode(array_map(fn($i) => ['id' => $i['id'], 'title' => $i['title']], $allItems)) ?>;

    // ── Searchable item picker ────────────────────────────────────────────────────
    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('.item-link-form').forEach(form => {
            const input = form.querySelector('.picker-input');
            const list = form.querySelector('.picker-list');
            const valIn = form.querySelector('.picker-val');

            function renderList(q) {
                const filtered = q
                    ? PICKER_ITEMS.filter(i => i.title.toLowerCase().includes(q.toLowerCase()))
                    : PICKER_ITEMS;
                list.innerHTML = filtered.length
                    ? filtered.map(i =>
                        `<div class="picker-opt px-3 py-2 text-xs text-gray-700 hover:bg-blue-50 hover:text-blue-700 cursor-pointer leading-snug"
                          data-id="${i.id}" data-title="${i.title.replace(/"/g, '&quot;')}">${i.title}</div>`
                    ).join('')
                    : '<div class="px-3 py-2 text-xs text-gray-400 italic">No items found</div>';

                list.querySelectorAll('.picker-opt').forEach(opt => {
                    opt.addEventListener('mousedown', e => {
                        e.preventDefault();
                        valIn.value = opt.dataset.id;
                        input.value = opt.dataset.title;
                        list.classList.add('hidden');
                        // auto-submit
                        form.submit();
                    });
                });
            }

            input.addEventListener('focus', () => {
                renderList(input.value);
                list.classList.remove('hidden');
            });
            input.addEventListener('input', () => {
                renderList(input.value);
                list.classList.remove('hidden');
            });
            input.addEventListener('blur', () => {
                setTimeout(() => list.classList.add('hidden'), 150);
            });
        });
    });

    // ── Bulk selection ────────────────────────────────────────────────────────────
    function toggleSelectAll(master) {
        document.querySelectorAll('.row-checkbox').forEach(cb => cb.checked = master.checked);
        updateBulkBar();
    }

    function updateBulkBar() {
        const checked = document.querySelectorAll('.row-checkbox:checked');
        const bar = document.getElementById('bulk-bar');
        const count = document.getElementById('selected-count');
        const all = document.querySelectorAll('.row-checkbox');
        const selectAll = document.getElementById('select-all');
        bar.classList.toggle('hidden', checked.length === 0);
        if (count) count.textContent = checked.length;
        selectAll.checked = all.length > 0 && checked.length === all.length;
        selectAll.indeterminate = checked.length > 0 && checked.length < all.length;
    }

    function submitBulkAction(action) {
        const form = document.getElementById('bulk-form');
        document.getElementById('bulk-action-input').value = action;
        form.querySelectorAll('input[name="selected_ids[]"]').forEach(el => el.remove());
        document.querySelectorAll('.row-checkbox:checked').forEach(cb => {
            const inp = document.createElement('input');
            inp.type = 'hidden'; inp.name = 'selected_ids[]'; inp.value = cb.value;
            form.appendChild(inp);
        });
        form.submit();
    }
</script>
