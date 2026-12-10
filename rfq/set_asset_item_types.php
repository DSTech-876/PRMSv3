<?php
/**
 * rfq/set_asset_item_types.php
 *
 * Property Management Officer tags procurement request items with an Asset
 * Classification and Asset Item Type while quotes are under review. The tags
 * are later pulled into the Goods Received Note (and drive asset-code
 * generation) when the purchase order is received.
 *
 * This endpoint is independent of the quote review workflow: it does not
 * touch rfq_quotes / request status and is only available to Property
 * Management (plus Admin / SuperAdmin).
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/config/page_guard.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/config/db.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/config/helper.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/services/InventoryService.php';

$rfqId     = (int) ($_POST['rfq_id'] ?? 0);
$requestId = (int) ($_POST['request_id'] ?? 0);
$redirect  = $rfqId > 0 ? "/rfq/view.php?id=$rfqId" : '/rfq/list.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    pop('Invalid request.', $redirect, POP_DEFAULT_DELAY_MS, 'error');
    exit;
}
requireCsrfToken($redirect);

/* Role from DB (same approach as rfq/view.php) */
$stmt = $pdo->prepare("SELECT r.name FROM users u LEFT JOIN roles r ON u.role_id = r.id WHERE u.user_id = ?");
$stmt->execute([$_SESSION['user_id']]);
$userRoleName = $stmt->fetchColumn() ?: ($_SESSION['role_name'] ?? 'Unknown');

if (!in_array($userRoleName, ['Property Management Officer', 'Admin', 'SuperAdmin'], true)) {
    pop('Only the Property Management Officer can set asset item types.', $redirect, POP_DEFAULT_DELAY_MS, 'error');
    exit;
}

/* Validate RFQ ↔ request linkage */
$stmt = $pdo->prepare("SELECT r.rfq_id, r.rfq_number, r.request_id, pr.request_number FROM rfqs r JOIN procurement_requests pr ON pr.request_id = r.request_id WHERE r.rfq_id = ?");
$stmt->execute([$rfqId]);
$rfq = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$rfq || (int) $rfq['request_id'] !== $requestId) {
    pop('RFQ not found.', '/rfq/list.php', POP_DEFAULT_DELAY_MS, 'error');
    exit;
}

$classIds = $_POST['asset_type_id'] ?? [];
$typeIds  = $_POST['asset_item_type_id'] ?? [];
if (!is_array($classIds)) $classIds = [];
if (!is_array($typeIds))  $typeIds  = [];

$validClasses = array_column(getAssetTypes($pdo), 'asset_type_id', 'asset_type_id');
$validTypes   = [];
foreach (getAssetItemTypes($pdo, null, false) as $t) {
    $validTypes[(int) $t['item_type_id']] = $t;
}

try {
    $pdo->beginTransaction();

    $sel = $pdo->prepare("SELECT item_id, item_name, asset_type_id, asset_item_type_id FROM procurement_request_items WHERE request_id = ?");
    $sel->execute([$requestId]);
    $existing = [];
    foreach ($sel->fetchAll(PDO::FETCH_ASSOC) as $row) $existing[(int) $row['item_id']] = $row;

    $upd = $pdo->prepare("
        UPDATE procurement_request_items
           SET asset_type_id = ?, asset_item_type_id = ?, asset_type_set_by = ?, asset_type_set_at = NOW()
         WHERE item_id = ? AND request_id = ?
    ");

    $changes = [];
    foreach ($existing as $itemId => $row) {
        $classId = isset($classIds[$itemId]) && $classIds[$itemId] !== '' ? (int) $classIds[$itemId] : null;
        $typeId  = isset($typeIds[$itemId])  && $typeIds[$itemId]  !== '' ? (int) $typeIds[$itemId]  : null;

        if ($classId !== null && !isset($validClasses[$classId])) {
            throw new Exception("Invalid asset classification for '{$row['item_name']}'.");
        }
        if ($typeId !== null) {
            if (!isset($validTypes[$typeId])) {
                throw new Exception("Invalid asset item type for '{$row['item_name']}'.");
            }
            $typeClass = $validTypes[$typeId]['asset_type_id'] ?? null;
            if ($classId === null && $typeClass) {
                $classId = (int) $typeClass;
            } elseif ($classId !== null && $typeClass && (int) $typeClass !== $classId) {
                throw new Exception("Asset item type '{$validTypes[$typeId]['type_code']}' does not belong to the selected classification for '{$row['item_name']}'.");
            }
        }

        if ((int) ($row['asset_type_id'] ?? 0) === (int) $classId && (int) ($row['asset_item_type_id'] ?? 0) === (int) $typeId) {
            continue;
        }
        $upd->execute([$classId, $typeId, (int) $_SESSION['user_id'], $itemId, $requestId]);
        $changes[] = $row['item_name'] . ' → ' . ($typeId ? $validTypes[$typeId]['type_code'] . ' ' . $validTypes[$typeId]['type_name'] : 'cleared');
    }

    if ($changes) {
        logAudit($pdo, 'procurement_request_items', $requestId, 'ASSET_TYPES_SET',
            "Asset item types set on {$rfq['request_number']} (RFQ {$rfq['rfq_number']}): " . implode('; ', $changes));
    }

    $pdo->commit();
    pop($changes ? 'Asset item types saved.' : 'No changes to save.', $redirect, POP_DEFAULT_DELAY_MS, $changes ? 'success' : 'info');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    pop(extractDbMessage($e), $redirect, POP_DEFAULT_DELAY_MS, 'error');
}
exit;
