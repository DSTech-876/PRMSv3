<?php
/**
 * Inventory → Asset Item Types
 * Manage the four group registries (OF, OM, E, ITEM) and their specific types.
 * Supports inline add, deactivate/reactivate, and permission-gated edit
 * (edit_asset_item_types) / delete (delete_asset_item_types).
 */
$REQUIRE_PERMISSION = 'manage_inventory_items';
require_once $_SERVER['DOCUMENT_ROOT'] . '/config/page_guard.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/config/db.php';
require_once __DIR__ . '/../check_setup.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/services/InventoryService.php';

/* ── Table existence guard ──────────────────────────────────────────────── */
function aitTableExists(PDO $pdo): bool
{
    $s = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inv_asset_item_types'"
    );
    $s->execute();
    return (int) $s->fetchColumn() > 0;
}

if (!aitTableExists($pdo)) {
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/header.php';
    ?>
    <div class="container py-5">
        <div class="card border-warning shadow">
            <div class="card-header bg-warning text-dark fw-bold">
                <i class="bi bi-exclamation-triangle"></i> Migration Required
            </div>
            <div class="card-body">
                <p>The asset item type tables have not been created yet. Run the migration:</p>
                <pre class="bg-light p-2 rounded">mysql -u USERNAME -p DATABASE_NAME &lt; migrations/2026_07_24_asset_item_types.sql</pre>
                <a href="/inventory/dashboard.php" class="btn btn-primary mt-2">
                    <i class="bi bi-arrow-left"></i> Back to Dashboard
                </a>
            </div>
        </div>
    </div>
    <?php
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/footer.php';
    exit;
}

$errors   = [];
$success  = '';

/* Edit / delete are permission-gated (migration 2026_12_11). Admin & SuperAdmin always pass hasPermission(). */
$canEdit   = hasPermission('edit_asset_item_types');
$canDelete = hasPermission('delete_asset_item_types');

/* Schema column limits (migrations/2026_07_24_asset_item_types.sql) */
const AIT_CODE_MAX_LEN       = 20;
const AIT_TYPE_NAME_MAX_LEN  = 200;
const AIT_GROUP_NAME_MAX_LEN = 100;

/**
 * Count rows in other tables that reference an asset item type.
 * Columns only exist after certain migrations, so each is checked first
 * (a missing table/column is legitimately "no references"). Any query
 * failure is propagated so callers never mistake "unknown" for "unused".
 *
 * @throws RuntimeException when usage could not be verified
 */
function aitUsageCounts(PDO $pdo, int $typeId): array
{
    $refs = [
        'inv_items'                  => 'inventory items',
        'inv_asset_details'          => 'registered assets',
        'inv_grn_items'              => 'GRN lines',
        'procurement_request_items'  => 'procurement request items',
    ];
    $usage = [];
    foreach ($refs as $table => $label) {
        try {
            $c = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'asset_item_type_id'");
            $c->execute([$table]);
            if ((int) $c->fetchColumn() === 0) continue;
            $n = $pdo->prepare("SELECT COUNT(*) FROM `$table` WHERE asset_item_type_id = ?");
            $n->execute([$typeId]);
            $cnt = (int) $n->fetchColumn();
            if ($cnt > 0) $usage[$label] = $cnt;
        } catch (Throwable $e) {
            error_log("Asset item type usage check failed for $table: " . $e->getMessage());
            throw new RuntimeException("Could not verify references in $label.", 0, $e);
        }
    }
    return $usage;
}

/* Classification mapping columns (migration 2026_12_10) */
$hasClassificationColumns = (function (PDO $pdo): bool {
    try {
        $s = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inv_asset_item_types' AND COLUMN_NAME = 'asset_type_id'");
        $s->execute();
        return (int) $s->fetchColumn() > 0;
    } catch (Throwable $e) {
        return false;
    }
})($pdo);
$assetClassifications = $hasClassificationColumns ? getAssetTypes($pdo) : [];
$classificationById   = [];
foreach ($assetClassifications as $ac) $classificationById[(int) $ac['asset_type_id']] = $ac;

/* ── POST handling ──────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfToken('/inventory/asset-item-types/list.php');
    $action = $_POST['action'] ?? '';

    /* Add a new type to a group */
    if ($action === 'add_type') {
        $groupId  = (int) ($_POST['group_id'] ?? 0);
        $typeName = trim($_POST['type_name'] ?? '');
        $typeClassId = !empty($_POST['asset_type_id']) ? (int) $_POST['asset_type_id'] : null;

        if ($groupId <= 0) {
            $errors[] = 'Please select a group.';
        } elseif ($typeName === '') {
            $errors[] = 'Type name is required.';
        } elseif (mb_strlen($typeName) > AIT_TYPE_NAME_MAX_LEN) {
            $errors[] = 'Type name must be ' . AIT_TYPE_NAME_MAX_LEN . ' characters or fewer.';
        } else {
            try {
                $pdo->beginTransaction();

                /* Determine next code number within the group */
                $grpRow = $pdo->prepare(
                    "SELECT group_code FROM inv_asset_item_type_groups WHERE group_id = ? AND is_active = 1"
                );
                $grpRow->execute([$groupId]);
                $grpCode = $grpRow->fetchColumn();
                if (!$grpCode) throw new Exception('Invalid group selected.');

                /* Find the highest existing numeric suffix for this group */
                $maxStmt = $pdo->prepare(
                    "SELECT type_code FROM inv_asset_item_types WHERE group_id = ? ORDER BY sort_order DESC, item_type_id DESC LIMIT 1"
                );
                if (dbSupportsSelectForUpdate($pdo)) {
                    $maxStmt = $pdo->prepare(
                        "SELECT type_code FROM inv_asset_item_types WHERE group_id = ? ORDER BY sort_order DESC, item_type_id DESC LIMIT 1 FOR UPDATE"
                    );
                }
                $maxStmt->execute([$groupId]);
                $lastCode = $maxStmt->fetchColumn() ?: '';
                preg_match('/(\d+)$/', $lastCode, $m);
                $nextNum = (int) ($m[1] ?? 0) + 1;

                $newCode = $grpCode . ' ' . $nextNum;

                /* Ensure uniqueness (edge case) */
                $dupChk = $pdo->prepare(
                    "SELECT COUNT(*) FROM inv_asset_item_types WHERE type_code = ?"
                );
                $dupChk->execute([$newCode]);
                while ((int) $dupChk->fetchColumn() > 0) {
                    $newCode = $grpCode . ' ' . (++$nextNum);
                    $dupChk->execute([$newCode]);
                }

                if ($hasClassificationColumns) {
                    if ($typeClassId !== null && !isset($classificationById[$typeClassId])) throw new Exception('Invalid asset classification.');
                    $ins = $pdo->prepare(
                        "INSERT INTO inv_asset_item_types (group_id, type_code, type_name, sort_order, asset_type_id)
                         VALUES (?, ?, ?, ?, ?)"
                    );
                    $ins->execute([$groupId, $newCode, strtoupper($typeName), $nextNum, $typeClassId]);
                } else {
                    $ins = $pdo->prepare(
                        "INSERT INTO inv_asset_item_types (group_id, type_code, type_name, sort_order)
                         VALUES (?, ?, ?, ?)"
                    );
                    $ins->execute([$groupId, $newCode, strtoupper($typeName), $nextNum]);
                }
                $pdo->commit();
                $success = "Added <strong>" . htmlspecialchars($newCode) . " — " . htmlspecialchars(strtoupper($typeName)) . "</strong>.";
            } catch (Exception $e) {
                $pdo->rollBack();
                $errors[] = 'Error: ' . $e->getMessage();
            }
        }
    }

    /* Add a new group */
    if ($action === 'add_group') {
        $groupCode = strtoupper(trim($_POST['group_code'] ?? ''));
        $groupName = trim($_POST['group_name'] ?? '');
        $groupDesc = trim($_POST['group_description'] ?? '');
        $groupClassId = !empty($_POST['asset_type_id']) ? (int) $_POST['asset_type_id'] : null;

        if ($groupCode === '') {
            $errors[] = 'Group code is required.';
        } elseif ($groupName === '') {
            $errors[] = 'Group name is required.';
        } elseif (mb_strlen($groupCode) > AIT_CODE_MAX_LEN) {
            $errors[] = 'Group code must be ' . AIT_CODE_MAX_LEN . ' characters or fewer.';
        } elseif (mb_strlen($groupName) > AIT_GROUP_NAME_MAX_LEN) {
            $errors[] = 'Group name must be ' . AIT_GROUP_NAME_MAX_LEN . ' characters or fewer.';
        } else {
            try {
                $dupChk = $pdo->prepare(
                    "SELECT COUNT(*) FROM inv_asset_item_type_groups WHERE group_code = ?"
                );
                $dupChk->execute([$groupCode]);
                if ((int) $dupChk->fetchColumn() > 0) {
                    $errors[] = "Group code '$groupCode' already exists.";
                } else {
                    $pdo->beginTransaction();
                    $maxOrd = nextSortOrderValue($pdo, 'inv_asset_item_type_groups', 'group_id');
                    if ($hasClassificationColumns) {
                        if ($groupClassId !== null && !isset($classificationById[$groupClassId])) throw new Exception('Invalid asset classification.');
                        $ins = $pdo->prepare(
                            "INSERT INTO inv_asset_item_type_groups (group_code, group_name, description, sort_order, asset_type_id)
                             VALUES (?, ?, ?, ?, ?)"
                        );
                        $ins->execute([$groupCode, $groupName, $groupDesc ?: null, $maxOrd, $groupClassId]);
                    } else {
                        $ins = $pdo->prepare(
                            "INSERT INTO inv_asset_item_type_groups (group_code, group_name, description, sort_order)
                             VALUES (?, ?, ?, ?)"
                        );
                        $ins->execute([$groupCode, $groupName, $groupDesc ?: null, $maxOrd]);
                    }
                    $pdo->commit();
                    $success = "Group <strong>" . htmlspecialchars($groupCode) . " — " . htmlspecialchars($groupName) . "</strong> created.";
                }
            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = 'Error: ' . $e->getMessage();
            }
        }
    }

    /* Set classification on a type (NULL = inherit from group) */
    if ($action === 'set_type_class' && $hasClassificationColumns) {
        $typeId  = (int) ($_POST['item_type_id'] ?? 0);
        $classId = !empty($_POST['asset_type_id']) ? (int) $_POST['asset_type_id'] : null;
        if ($classId !== null && !isset($classificationById[$classId])) {
            $errors[] = 'Invalid asset classification.';
        } elseif ($typeId > 0) {
            $pdo->prepare("UPDATE inv_asset_item_types SET asset_type_id = ? WHERE item_type_id = ?")->execute([$classId, $typeId]);
            logInventoryAudit($pdo, 'inv_asset_item_types', $typeId, 'CLASSIFICATION_SET', $classId ? $classificationById[$classId]['type_name'] : 'Inherit from group');
            $success = 'Classification updated.';
        }
    }

    /* Set default classification on a group */
    if ($action === 'set_group_class' && $hasClassificationColumns) {
        $groupId = (int) ($_POST['group_id'] ?? 0);
        $classId = !empty($_POST['asset_type_id']) ? (int) $_POST['asset_type_id'] : null;
        if ($classId !== null && !isset($classificationById[$classId])) {
            $errors[] = 'Invalid asset classification.';
        } elseif ($groupId > 0) {
            $pdo->prepare("UPDATE inv_asset_item_type_groups SET asset_type_id = ? WHERE group_id = ?")->execute([$classId, $groupId]);
            logInventoryAudit($pdo, 'inv_asset_item_type_groups', $groupId, 'CLASSIFICATION_SET', $classId ? $classificationById[$classId]['type_name'] : 'None');
            $success = 'Group classification updated.';
        }
    }

    /* Toggle active status on a type */
    if ($action === 'toggle_type') {
        $typeId = (int) ($_POST['item_type_id'] ?? 0);
        if ($typeId > 0) {
            $pdo->prepare(
                "UPDATE inv_asset_item_types SET is_active = 1 - is_active WHERE item_type_id = ?"
            )->execute([$typeId]);
        }
    }

    /* Toggle active status on a group */
    if ($action === 'toggle_group') {
        $groupId = (int) ($_POST['group_id'] ?? 0);
        if ($groupId > 0) {
            $pdo->prepare(
                "UPDATE inv_asset_item_type_groups SET is_active = 1 - is_active WHERE group_id = ?"
            )->execute([$groupId]);
        }
    }

    /* Edit a type's code / name */
    if ($action === 'edit_type') {
        $typeId   = (int) ($_POST['item_type_id'] ?? 0);
        $typeCode = strtoupper(trim($_POST['type_code'] ?? ''));
        $typeName = strtoupper(trim($_POST['type_name'] ?? ''));
        if (!$canEdit) {
            $errors[] = 'You do not have permission to edit asset item types.';
        } elseif ($typeId <= 0) {
            $errors[] = 'Invalid type selected.';
        } elseif ($typeCode === '' || $typeName === '') {
            $errors[] = 'Type code and type name are required.';
        } elseif (mb_strlen($typeCode) > AIT_CODE_MAX_LEN) {
            $errors[] = 'Type code must be ' . AIT_CODE_MAX_LEN . ' characters or fewer.';
        } elseif (mb_strlen($typeName) > AIT_TYPE_NAME_MAX_LEN) {
            $errors[] = 'Type name must be ' . AIT_TYPE_NAME_MAX_LEN . ' characters or fewer.';
        } else {
            $row = $pdo->prepare("SELECT type_code, type_name FROM inv_asset_item_types WHERE item_type_id = ?");
            $row->execute([$typeId]);
            $old = $row->fetch(PDO::FETCH_ASSOC);
            $dup = $pdo->prepare("SELECT COUNT(*) FROM inv_asset_item_types WHERE type_code = ? AND item_type_id <> ?");
            $dup->execute([$typeCode, $typeId]);
            if (!$old) {
                $errors[] = 'Asset item type not found.';
            } elseif ((int) $dup->fetchColumn() > 0) {
                $errors[] = "Type code '$typeCode' is already in use.";
            } else {
                $pdo->prepare("UPDATE inv_asset_item_types SET type_code = ?, type_name = ? WHERE item_type_id = ?")
                    ->execute([$typeCode, $typeName, $typeId]);
                logInventoryAudit($pdo, 'inv_asset_item_types', $typeId, 'UPDATE',
                    "Type edited: {$old['type_code']} - {$old['type_name']} → $typeCode - $typeName");
                $success = 'Updated <strong>' . htmlspecialchars($typeCode) . ' — ' . htmlspecialchars($typeName) . '</strong>.';
            }
        }
    }

    /* Edit a group's code / name / description */
    if ($action === 'edit_group') {
        $groupId   = (int) ($_POST['group_id'] ?? 0);
        $groupCode = strtoupper(trim($_POST['group_code'] ?? ''));
        $groupName = trim($_POST['group_name'] ?? '');
        $groupDesc = trim($_POST['group_description'] ?? '');
        if (!$canEdit) {
            $errors[] = 'You do not have permission to edit asset item type groups.';
        } elseif ($groupId <= 0) {
            $errors[] = 'Invalid group selected.';
        } elseif ($groupCode === '' || $groupName === '') {
            $errors[] = 'Group code and group name are required.';
        } elseif (mb_strlen($groupCode) > AIT_CODE_MAX_LEN) {
            $errors[] = 'Group code must be ' . AIT_CODE_MAX_LEN . ' characters or fewer.';
        } elseif (mb_strlen($groupName) > AIT_GROUP_NAME_MAX_LEN) {
            $errors[] = 'Group name must be ' . AIT_GROUP_NAME_MAX_LEN . ' characters or fewer.';
        } else {
            $row = $pdo->prepare("SELECT group_code, group_name FROM inv_asset_item_type_groups WHERE group_id = ?");
            $row->execute([$groupId]);
            $old = $row->fetch(PDO::FETCH_ASSOC);
            $dup = $pdo->prepare("SELECT COUNT(*) FROM inv_asset_item_type_groups WHERE group_code = ? AND group_id <> ?");
            $dup->execute([$groupCode, $groupId]);
            if (!$old) {
                $errors[] = 'Group not found.';
            } elseif ((int) $dup->fetchColumn() > 0) {
                $errors[] = "Group code '$groupCode' already exists.";
            } else {
                $pdo->prepare("UPDATE inv_asset_item_type_groups SET group_code = ?, group_name = ?, description = ? WHERE group_id = ?")
                    ->execute([$groupCode, $groupName, $groupDesc ?: null, $groupId]);
                logInventoryAudit($pdo, 'inv_asset_item_type_groups', $groupId, 'UPDATE',
                    "Group edited: {$old['group_code']} - {$old['group_name']} → $groupCode - $groupName");
                $success = 'Updated group <strong>' . htmlspecialchars($groupCode) . ' — ' . htmlspecialchars($groupName) . '</strong>.';
            }
        }
    }

    /* Permanently delete a type (delete_asset_item_types, must be unused) */
    if ($action === 'delete_type') {
        $typeId = (int) ($_POST['item_type_id'] ?? 0);
        if (!$canDelete) {
            $errors[] = 'You do not have permission to delete asset item types.';
        } elseif ($typeId > 0) {
            $row = $pdo->prepare("SELECT type_code, type_name FROM inv_asset_item_types WHERE item_type_id = ?");
            $row->execute([$typeId]);
            $type = $row->fetch(PDO::FETCH_ASSOC);
            if (!$type) {
                $errors[] = 'Asset item type not found.';
            } else {
                try {
                    $pdo->beginTransaction();
                    /* Lock the type row so the usage check and DELETE are atomic; the
                       RESTRICT FKs (migration 2026_12_11) are the authoritative guard. */
                    if (dbSupportsSelectForUpdate($pdo)) {
                        $pdo->prepare("SELECT item_type_id FROM inv_asset_item_types WHERE item_type_id = ? FOR UPDATE")->execute([$typeId]);
                    }
                    try {
                        $usage = aitUsageCounts($pdo, $typeId);
                    } catch (RuntimeException $e) {
                        $pdo->rollBack();
                        $errors[] = "Cannot delete {$type['type_code']} — {$type['type_name']}: " . $e->getMessage() . ' Deletion was not performed; please try again or deactivate it instead.';
                        $usage = null;
                    }
                    if ($usage === null) {
                        // verification failed — error already recorded
                    } elseif ($usage) {
                        $pdo->rollBack();
                        $parts = [];
                        foreach ($usage as $label => $cnt) $parts[] = "$cnt $label";
                        $errors[] = "Cannot delete {$type['type_code']} — {$type['type_name']}: it is referenced by " . implode(', ', $parts) . '. Deactivate it instead.';
                    } else {
                        $pdo->prepare("DELETE FROM inv_asset_item_types WHERE item_type_id = ?")->execute([$typeId]);
                        logInventoryAudit($pdo, 'inv_asset_item_types', $typeId, 'DELETE', "Type deleted: {$type['type_code']} - {$type['type_name']}");
                        $pdo->commit();
                        $success = 'Deleted <strong>' . htmlspecialchars($type['type_code']) . ' — ' . htmlspecialchars($type['type_name']) . '</strong>.';
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('Asset item type delete failed: ' . $e->getMessage());
                    $errors[] = 'This type cannot be deleted because it is linked to other records. Deactivate it instead.';
                }
            }
        }
    }

    /* Permanently delete a group (delete_asset_item_types, must have no types) */
    if ($action === 'delete_group') {
        $groupId = (int) ($_POST['group_id'] ?? 0);
        if (!$canDelete) {
            $errors[] = 'You do not have permission to delete asset item type groups.';
        } elseif ($groupId > 0) {
            $row = $pdo->prepare("SELECT group_code, group_name FROM inv_asset_item_type_groups WHERE group_id = ?");
            $row->execute([$groupId]);
            $grp = $row->fetch(PDO::FETCH_ASSOC);
            if (!$grp) {
                $errors[] = 'Group not found.';
            } else {
                $cnt = $pdo->prepare("SELECT COUNT(*) FROM inv_asset_item_types WHERE group_id = ?");
                $cnt->execute([$groupId]);
                $typeCount = (int) $cnt->fetchColumn();
                if ($typeCount > 0) {
                    $errors[] = "Cannot delete group {$grp['group_code']}: it still contains $typeCount type(s). Delete or move them first.";
                } else {
                    try {
                        $pdo->beginTransaction();
                        $pdo->prepare("DELETE FROM inv_asset_item_type_groups WHERE group_id = ?")->execute([$groupId]);
                        logInventoryAudit($pdo, 'inv_asset_item_type_groups', $groupId, 'DELETE', "Group deleted: {$grp['group_code']} - {$grp['group_name']}");
                        $pdo->commit();
                        $success = 'Deleted group <strong>' . htmlspecialchars($grp['group_code']) . ' — ' . htmlspecialchars($grp['group_name']) . '</strong>.';
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) $pdo->rollBack();
                        error_log('Asset item type group delete failed: ' . $e->getMessage());
                        $errors[] = 'This group cannot be deleted because it is linked to other records.';
                    }
                }
            }
        }
    }

    /* Redirect-after-post to avoid duplicate submissions */
    if (empty($errors)) {
        $qs = $success ? '?success=' . urlencode($success) : '';
        header('Location: /inventory/asset-item-types/list.php' . $qs);
        exit;
    }
}

/* ── GET — success flash from redirect ──────────────────────────────────── */
if (!$success && isset($_GET['success'])) {
    $success = $_GET['success']; // already HTML from previous urlencode
}

/* ── Load data ──────────────────────────────────────────────────────────── */
$showInactive = isset($_GET['show_inactive']);

$groups = getAssetItemTypeGroups($pdo, !$showInactive);

// Load all types keyed by group_id
$allTypes = getAssetItemTypes($pdo, null, !$showInactive);
$typesByGroup = [];
foreach ($allTypes as $t) {
    $typesByGroup[$t['group_id']][] = $t;
}

// Active groups for the add-type dropdown (always active)
$activeGroups = getAssetItemTypeGroups($pdo, true);

// Total type count per group (active + inactive) — gates the group Delete button
$typeCountsByGroup = [];
foreach ($pdo->query("SELECT group_id, COUNT(*) AS n FROM inv_asset_item_types GROUP BY group_id") as $r) {
    $typeCountsByGroup[(int) $r['group_id']] = (int) $r['n'];
}

require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/header.php';
?>

<div class="container-fluid py-4">

    <!-- Page header -->
    <div class="d-flex align-items-center justify-content-between mb-3">
        <div>
            <h4 class="mb-0"><i class="bi bi-tags me-2"></i>Asset Item Types</h4>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-0 small">
                    <li class="breadcrumb-item"><a href="/inventory/dashboard.php">Inventory</a></li>
                    <li class="breadcrumb-item active">Asset Item Types</li>
                </ol>
            </nav>
        </div>
        <div class="d-flex gap-2">
            <a href="?<?= $showInactive ? '' : 'show_inactive=1' ?>" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-eye<?= $showInactive ? '-slash' : '' ?>"></i>
                <?= $showInactive ? 'Hide Inactive' : 'Show Inactive' ?>
            </a>
            <button class="btn btn-sm btn-success" data-bs-toggle="modal" data-bs-target="#addTypeModal">
                <i class="bi bi-plus-circle"></i> Add Type
            </button>
            <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#addGroupModal">
                <i class="bi bi-folder-plus"></i> New Group
            </button>
        </div>
    </div>

    <?php foreach ($errors as $err): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($err) ?></div>
    <?php endforeach; ?>
    <?php if ($success): ?>
        <div class="alert alert-success"><?= $success ?></div>
    <?php endif; ?>

    <!-- Groups and their types -->
    <?php if (empty($groups)): ?>
        <div class="alert alert-info">No groups found. Run the migration or add a new group above.</div>
    <?php else: ?>
        <?php foreach ($groups as $group): ?>
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header d-flex align-items-center justify-content-between
                <?= $group['is_active'] ? 'bg-dark text-white' : 'bg-secondary text-white' ?>">
                <span>
                    <i class="bi bi-folder me-1"></i>
                    <strong><?= htmlspecialchars($group['group_code']) ?></strong>
                    &mdash; <?= htmlspecialchars($group['group_name']) ?>
                    <?php if (!$group['is_active']): ?>
                        <span class="badge bg-warning text-dark ms-2">Inactive</span>
                    <?php endif; ?>
                </span>
                <div class="d-flex align-items-center gap-2">
                    <?php if ($hasClassificationColumns): ?>
                    <form method="post" class="d-flex align-items-center gap-1">
                        <input type="hidden" name="action" value="set_group_class">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
                        <input type="hidden" name="group_id" value="<?= $group['group_id'] ?>">
                        <label class="small mb-0 text-nowrap">Default classification:</label>
                        <select name="asset_type_id" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
                            <option value="">— None —</option>
                            <?php foreach ($assetClassifications as $ac): ?>
                            <option value="<?= (int) $ac['asset_type_id'] ?>" <?= (int) ($group['asset_type_id'] ?? 0) === (int) $ac['asset_type_id'] ? 'selected' : '' ?>><?= htmlspecialchars($ac['type_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                    <?php endif; ?>
                    <?php if ($canEdit): ?>
                    <button type="button" class="btn btn-sm btn-outline-light js-edit-group"
                            data-group-id="<?= (int) $group['group_id'] ?>"
                            data-group-code="<?= htmlspecialchars($group['group_code']) ?>"
                            data-group-name="<?= htmlspecialchars($group['group_name']) ?>"
                            data-group-desc="<?= htmlspecialchars($group['description'] ?? '') ?>"
                            title="Edit group">
                        <i class="bi bi-pencil"></i> Edit
                    </button>
                    <?php endif; ?>
                    <form method="post" class="d-inline">
                        <input type="hidden" name="action" value="toggle_group">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
                        <input type="hidden" name="group_id" value="<?= $group['group_id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline-light">
                            <?= $group['is_active'] ? '<i class="bi bi-toggle-on"></i> Deactivate' : '<i class="bi bi-toggle-off"></i> Activate' ?>
                        </button>
                    </form>
                    <?php if ($canDelete && empty($typeCountsByGroup[(int) $group['group_id']])): ?>
                    <form method="post" class="d-inline"
                          onsubmit="return confirm(<?= htmlspecialchars(json_encode('Permanently delete group ' . $group['group_code'] . ' — ' . $group['group_name'] . '? This cannot be undone.'), ENT_QUOTES) ?>);">
                        <input type="hidden" name="action" value="delete_group">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
                        <input type="hidden" name="group_id" value="<?= $group['group_id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete group">
                            <i class="bi bi-trash"></i> Delete
                        </button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
            <?php if ($group['description']): ?>
            <div class="card-body py-2 text-muted small border-bottom">
                <?= htmlspecialchars($group['description']) ?>
            </div>
            <?php endif; ?>
            <div class="card-body p-0">
                <?php $types = $typesByGroup[$group['group_id']] ?? []; ?>
                <?php if (empty($types)): ?>
                    <div class="p-3 text-muted small fst-italic">No types in this group yet.</div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0 align-middle">
                        <thead class="table-light">
                            <tr>
                                <th style="width:120px">Code</th>
                                <th>Type Name</th>
                                <?php if ($hasClassificationColumns): ?><th style="width:280px">Asset Classification</th><?php endif; ?>
                                <th style="width:100px" class="text-center">Status</th>
                                <th style="width:<?= 100 + ($canEdit ? 40 : 0) + ($canDelete ? 50 : 0) ?>px" class="text-end">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($types as $t): ?>
                            <tr class="<?= $t['is_active'] ? '' : 'text-muted' ?>">
                                <td><code><?= htmlspecialchars($t['type_code']) ?></code></td>
                                <td><?= htmlspecialchars($t['type_name']) ?></td>
                                <?php if ($hasClassificationColumns): ?>
                                <td>
                                    <form method="post" class="d-flex gap-1 align-items-center">
                                        <input type="hidden" name="action" value="set_type_class">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
                                        <input type="hidden" name="item_type_id" value="<?= $t['item_type_id'] ?>">
                                        <select name="asset_type_id" class="form-select form-select-sm" onchange="this.form.submit()">
                                            <option value="">— Inherit group<?= !empty($group['asset_type_id']) && isset($classificationById[(int) $group['asset_type_id']]) ? ' (' . htmlspecialchars($classificationById[(int) $group['asset_type_id']]['type_name']) . ')' : '' ?> —</option>
                                            <?php foreach ($assetClassifications as $ac): ?>
                                            <option value="<?= (int) $ac['asset_type_id'] ?>" <?= (int) ($t['own_asset_type_id'] ?? 0) === (int) $ac['asset_type_id'] ? 'selected' : '' ?>><?= htmlspecialchars($ac['type_name']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </form>
                                </td>
                                <?php endif; ?>
                                <td class="text-center">
                                    <?php if ($t['is_active']): ?>
                                        <span class="badge bg-success">Active</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">Inactive</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end text-nowrap">
                                    <?php if ($canEdit): ?>
                                    <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2 me-1 js-edit-type"
                                            data-type-id="<?= (int) $t['item_type_id'] ?>"
                                            data-type-code="<?= htmlspecialchars($t['type_code']) ?>"
                                            data-type-name="<?= htmlspecialchars($t['type_name']) ?>"
                                            title="Edit type">
                                        <i class="bi bi-pencil"></i>
                                    </button>
                                    <?php endif; ?>
                                    <form method="post" class="d-inline">
                                        <input type="hidden" name="action" value="toggle_type">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
                                        <input type="hidden" name="item_type_id" value="<?= $t['item_type_id'] ?>">
                                        <button type="submit" class="btn btn-xs btn-outline-<?= $t['is_active'] ? 'danger' : 'success' ?> btn-sm py-0 px-2">
                                            <?= $t['is_active'] ? 'Deactivate' : 'Activate' ?>
                                        </button>
                                    </form>
                                    <?php if ($canDelete): ?>
                                    <form method="post" class="d-inline ms-1"
                                          onsubmit="return confirm(<?= htmlspecialchars(json_encode('Permanently delete ' . $t['type_code'] . ' — ' . $t['type_name'] . '? This cannot be undone.'), ENT_QUOTES) ?>);">
                                        <input type="hidden" name="action" value="delete_type">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
                                        <input type="hidden" name="item_type_id" value="<?= $t['item_type_id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-danger py-0 px-2" title="Delete permanently">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    <?php endif; ?>

</div><!-- /container-fluid -->

<!-- ── Add Type Modal ─────────────────────────────────────────────────── -->
<div class="modal fade" id="addTypeModal" tabindex="-1" aria-labelledby="addTypeModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <form method="post" class="modal-content">
            <input type="hidden" name="action" value="add_type">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title" id="addTypeModalLabel"><i class="bi bi-plus-circle me-2"></i>Add Asset Item Type</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Group <span class="text-danger">*</span></label>
                    <select name="group_id" class="form-select" required>
                        <option value="">— Select group —</option>
                        <?php foreach ($activeGroups as $g): ?>
                        <option value="<?= $g['group_id'] ?>"
                            <?= ($_POST['group_id'] ?? '') == $g['group_id'] && !empty($errors) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($g['group_code']) ?> — <?= htmlspecialchars($g['group_name']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Type Name <span class="text-danger">*</span></label>
                    <input type="text" name="type_name" class="form-control"
                           placeholder="e.g. DESK (WOOD) CORNER UNIT" maxlength="<?= AIT_TYPE_NAME_MAX_LEN ?>"
                           value="<?= htmlspecialchars($_POST['type_name'] ?? '') ?>"
                           required>
                    <div class="form-text">The code will be auto-generated based on the group (e.g. OF 61).</div>
                </div>
                <?php if ($hasClassificationColumns): ?>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Asset Classification</label>
                    <select name="asset_type_id" class="form-select">
                        <option value="">— Inherit from group —</option>
                        <?php foreach ($assetClassifications as $ac): ?>
                        <option value="<?= (int) $ac['asset_type_id'] ?>" <?= ($_POST['asset_type_id'] ?? '') == $ac['asset_type_id'] && !empty($errors) ? 'selected' : '' ?>><?= htmlspecialchars($ac['type_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">Used to filter item types by classification when adding items / receiving goods.</div>
                </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-success"><i class="bi bi-check2"></i> Add Type</button>
            </div>
        </form>
    </div>
</div>

<!-- ── Add Group Modal ────────────────────────────────────────────────── -->
<div class="modal fade" id="addGroupModal" tabindex="-1" aria-labelledby="addGroupModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <form method="post" class="modal-content">
            <input type="hidden" name="action" value="add_group">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="addGroupModalLabel"><i class="bi bi-folder-plus me-2"></i>New Asset Item Type Group</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Group Code <span class="text-danger">*</span></label>
                    <input type="text" name="group_code" class="form-control text-uppercase"
                           placeholder="e.g. VE" maxlength="20"
                           value="<?= htmlspecialchars($_POST['group_code'] ?? '') ?>"
                           required>
                    <div class="form-text">Short uppercase prefix used for type codes (e.g. VE 1, VE 2…).</div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Group Name <span class="text-danger">*</span></label>
                    <input type="text" name="group_name" class="form-control"
                           placeholder="e.g. Vehicles" maxlength="<?= AIT_GROUP_NAME_MAX_LEN ?>"
                           value="<?= htmlspecialchars($_POST['group_name'] ?? '') ?>"
                           required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Description</label>
                    <textarea name="group_description" class="form-control" rows="2"
                              placeholder="Optional description of this group"><?= htmlspecialchars($_POST['group_description'] ?? '') ?></textarea>
                </div>
                <?php if ($hasClassificationColumns): ?>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Default Asset Classification</label>
                    <select name="asset_type_id" class="form-select">
                        <option value="">— None —</option>
                        <?php foreach ($assetClassifications as $ac): ?>
                        <option value="<?= (int) $ac['asset_type_id'] ?>"><?= htmlspecialchars($ac['type_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i> Create Group</button>
            </div>
        </form>
    </div>
</div>

<?php if ($canEdit): ?>
<!-- ── Edit Type Modal ────────────────────────────────────────────────── -->
<div class="modal fade" id="editTypeModal" tabindex="-1" aria-labelledby="editTypeModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <form method="post" class="modal-content">
            <input type="hidden" name="action" value="edit_type">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
            <input type="hidden" name="item_type_id" id="editTypeId" value="<?= (int) ($_POST['item_type_id'] ?? 0) ?>">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title" id="editTypeModalLabel"><i class="bi bi-pencil me-2"></i>Edit Asset Item Type</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Type Code <span class="text-danger">*</span></label>
                    <input type="text" name="type_code" id="editTypeCode" class="form-control text-uppercase" maxlength="20"
                           value="<?= htmlspecialchars($_POST['type_code'] ?? '') ?>" required>
                    <div class="form-text">Must be unique across all groups (e.g. OF 61).</div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Type Name <span class="text-danger">*</span></label>
                    <input type="text" name="type_name" id="editTypeName" class="form-control" maxlength="<?= AIT_TYPE_NAME_MAX_LEN ?>"
                           value="<?= htmlspecialchars($_POST['type_name'] ?? '') ?>" required>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i> Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- ── Edit Group Modal ───────────────────────────────────────────────── -->
<div class="modal fade" id="editGroupModal" tabindex="-1" aria-labelledby="editGroupModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <form method="post" class="modal-content">
            <input type="hidden" name="action" value="edit_group">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
            <input type="hidden" name="group_id" id="editGroupId" value="<?= (int) ($_POST['group_id'] ?? 0) ?>">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="editGroupModalLabel"><i class="bi bi-pencil me-2"></i>Edit Asset Item Type Group</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Group Code <span class="text-danger">*</span></label>
                    <input type="text" name="group_code" id="editGroupCode" class="form-control text-uppercase" maxlength="20"
                           value="<?= htmlspecialchars($_POST['group_code'] ?? '') ?>" required>
                    <div class="form-text">Changing the prefix does not rename existing type codes.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Group Name <span class="text-danger">*</span></label>
                    <input type="text" name="group_name" id="editGroupName" class="form-control" maxlength="<?= AIT_GROUP_NAME_MAX_LEN ?>"
                           value="<?= htmlspecialchars($_POST['group_name'] ?? '') ?>" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Description</label>
                    <textarea name="group_description" id="editGroupDesc" class="form-control" rows="2"><?= htmlspecialchars($_POST['group_description'] ?? '') ?></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i> Save Changes</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var typeModal  = bootstrap.Modal.getOrCreateInstance(document.getElementById('editTypeModal'));
    var groupModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('editGroupModal'));
    document.querySelectorAll('.js-edit-type').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('editTypeId').value   = btn.dataset.typeId;
            document.getElementById('editTypeCode').value = btn.dataset.typeCode;
            document.getElementById('editTypeName').value = btn.dataset.typeName;
            typeModal.show();
        });
    });
    document.querySelectorAll('.js-edit-group').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('editGroupId').value   = btn.dataset.groupId;
            document.getElementById('editGroupCode').value = btn.dataset.groupCode;
            document.getElementById('editGroupName').value = btn.dataset.groupName;
            document.getElementById('editGroupDesc').value = btn.dataset.groupDesc;
            groupModal.show();
        });
    });
});
</script>
<?php endif; ?>

<?php
/* Re-open the add/edit modal if its submission had validation errors */
$failedAction = $_POST['action'] ?? '';
$modalByAction = ['add_type' => 'addTypeModal', 'add_group' => 'addGroupModal'];
if ($canEdit) $modalByAction += ['edit_type' => 'editTypeModal', 'edit_group' => 'editGroupModal'];
if (!empty($errors) && isset($modalByAction[$failedAction])):
    $modal = $modalByAction[$failedAction];
?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var m = bootstrap.Modal.getOrCreateInstance(document.getElementById('<?= $modal ?>'));
    m.show();
});
</script>
<?php endif; ?>

<?php require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/footer.php'; ?>
