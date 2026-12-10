<?php
/**
 * inventory/receiving/next_asset_code.php
 *
 * AJAX: next available asset code for a location + asset item type.
 *
 *   ?location_id=12&asset_item_type_id=34[&offset=N]
 *
 * Returns {"asset_code":"GC.7B/OM34/3","prefix":"GC.7B/OM34/","sequence":3}.
 * `offset` lets the GRN form reserve consecutive numbers for several lines of
 * the same location/type in one submission (it is advisory only; the server
 * re-checks uniqueness when the GRN is completed).
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/config/page_guard.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/config/db.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/services/InventoryService.php';

header('Content-Type: application/json; charset=utf-8');

$locationId = (int) ($_GET['location_id'] ?? 0);
$typeId     = (int) ($_GET['asset_item_type_id'] ?? 0);
$offset     = max(0, min(10000, (int) ($_GET['offset'] ?? 0)));

if ($locationId <= 0 || $typeId <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'location_id and asset_item_type_id are required.']);
    exit;
}

try {
    $loc = $pdo->prepare("SELECT location_code FROM inv_locations WHERE location_id = ?");
    $loc->execute([$locationId]);
    $locationCode = $loc->fetchColumn();

    $typ = $pdo->prepare("SELECT type_code FROM inv_asset_item_types WHERE item_type_id = ?");
    $typ->execute([$typeId]);
    $typeCode = $typ->fetchColumn();

    if (!$locationCode || !$typeCode) {
        http_response_code(404);
        echo json_encode(['error' => 'Unknown location or asset item type.']);
        exit;
    }

    $seq = nextAssetCodeSequence($pdo, $locationCode, $typeCode) + $offset;
    $prefix = trim($locationCode) . '/' . assetCodeTypeSegment($typeCode) . '/';
    echo json_encode([
        'asset_code' => $prefix . $seq,
        'prefix'     => $prefix,
        'sequence'   => $seq,
    ]);
} catch (Throwable $e) {
    error_log('next_asset_code.php error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Server error.']);
}
