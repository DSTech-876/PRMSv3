<?php
/**
 * inventory/receiving/add.php
 *
 * Create / edit a Goods Received Note.
 *
 * When the GRN originated from a Purchase Order (po/receive_to_inventory.php)
 * the header is pre-filled from the procurement request, RFQ and awarded
 * vendor, and each PO line is pre-filled with any asset classification /
 * asset item type that Property Management tagged on the request item.
 *
 * Each received line can be registered in the Asset Register. Asset codes are
 * generated as LOCATION/TYPE/SEQ (e.g. GC.7B/OM34/3) where SEQ is the next
 * sequence for that location + asset item type.
 */
$REQUIRE_PERMISSION = 'receive_goods';
require_once $_SERVER['DOCUMENT_ROOT'] . '/config/page_guard.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/config/db.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/config/helper.php';
require_once __DIR__ . '/../check_setup.php';

$editId   = (int) ($_GET['id'] ?? 0);
$isEdit   = $editId > 0;
$grn      = null;
$grnItems = [];
$procurementContext = null;

if ($isEdit) {
    $grn = $pdo->prepare("SELECT * FROM inv_goods_received WHERE grn_id = ?");
    $grn->execute([$editId]);
    $grn = $grn->fetch(PDO::FETCH_ASSOC);
    if (!$grn || !in_array($grn['status'], ['DRAFT','INSPECTION'])) {
        pop("Cannot edit completed/cancelled GRN.", "/inventory/receiving/list.php", 1800, 'warning');
        exit;
    }
    $gi = $pdo->prepare("SELECT * FROM inv_grn_items WHERE grn_id = ? ORDER BY grn_item_id");
    $gi->execute([$editId]);
    $grnItems = $gi->fetchAll(PDO::FETCH_ASSOC);

    // Procurement context (request / RFQ / vendor) for PO-originated GRNs
    if (!empty($grn['procurement_po_id'])) {
        try {
            $pc = $pdo->prepare("
                SELECT po.po_number, po.po_total, pr.request_id, pr.request_number, pr.description AS request_description,
                       b.branch_name, r.rfq_number, r.rfq_id
                FROM purchase_orders po
                LEFT JOIN commitments c           ON c.commitment_id = po.commitment_id
                LEFT JOIN procurement_requests pr ON pr.request_id = c.request_id
                LEFT JOIN branches b              ON b.branch_id = pr.branch_id
                LEFT JOIN rfqs r                  ON r.rfq_id = COALESCE(c.rfq_id, (SELECT MAX(rfq_id) FROM rfqs WHERE request_id = c.request_id))
                WHERE po.po_id = ?
            ");
            $pc->execute([(int) $grn['procurement_po_id']]);
            $procurementContext = $pc->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            $procurementContext = null;
        }
    }
}

/* Lookups */
$items = $pdo->query("
    SELECT item_id, item_code, item_name, item_domain, asset_type_id, asset_item_type_id
    FROM inv_items WHERE item_status='ACTIVE' ORDER BY item_name
")->fetchAll(PDO::FETCH_ASSOC);
$locations = $pdo->query("
    SELECT location_id, location_code, COALESCE(site_name, site_campus) AS site_name, building, floor, room_storage_area
    FROM inv_locations WHERE is_active=1 ORDER BY site_name, location_code
")->fetchAll(PDO::FETCH_ASSOC);
$locationsById = [];
foreach ($locations as $l) $locationsById[(int) $l['location_id']] = $l;

$assetTypes     = getAssetTypes($pdo);
$assetItemTypes = getAssetItemTypes($pdo);
$assetItemTypesById = [];
foreach ($assetItemTypes as $t) $assetItemTypesById[(int) $t['item_type_id']] = $t;

$jobTitlesForCustodian = [];
try {
    $jobTitlesForCustodian = $pdo->query("SELECT title_name FROM job_titles WHERE is_active = 1 ORDER BY sort_order, title_name")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) { /* optional table */ }
if (empty($jobTitlesForCustodian)) {
    $jobTitlesForCustodian = $pdo->query("SELECT name FROM roles ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
}

/* Admin-configured mandatory Asset Register fields */
$arFieldRequired = getAssetRegisterRequiredFields($pdo);

$conditionOptions = ['New','Good','Fair','Poor','Damaged'];
$statusOptions    = ['Active','In Use','In Storage','Under Repair','Not in Service'];
$warrantyStatuses = ['Active','Expired','Void','Pending','Unknown'];
$defaultCustodianRole = 'Property Management Officer';

/* Handle POST */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfToken($isEdit ? "/inventory/receiving/add.php?id=$editId" : "/inventory/receiving/add.php");
    try {
        $poNumber       = trim($_POST['po_number'] ?? '');
        $supplierName   = trim($_POST['supplier_name'] ?? '');
        $deliveryNote   = trim($_POST['delivery_note_number'] ?? '');
        $invoiceNo      = trim($_POST['invoice_number'] ?? '');
        $receivedDate   = $_POST['received_date'] ?? date('Y-m-d');
        $locationId     = (int) ($_POST['receiving_location_id'] ?? 0);
        $donorInfo      = trim($_POST['donor_info'] ?? '');
        $isNonExchange  = isset($_POST['is_non_exchange_transaction']) ? 1 : 0;
        $isDonation     = isset($_POST['is_donation']) ? 1 : 0;
        $acceptanceCert = trim($_POST['acceptance_certificate_number'] ?? '') ?: null;
        $fairValueAssessor = trim($_POST['fair_value_assessor'] ?? '') ?: null;
        $notes          = trim($_POST['notes'] ?? '');
        $statusAction   = $_POST['status_action'] ?? 'DRAFT';
        if (!in_array($statusAction, ['DRAFT','INSPECTION','COMPLETED'], true)) $statusAction = 'DRAFT';
        $completing     = $statusAction === 'COMPLETED';

        if (empty($supplierName)) throw new Exception("Supplier name is required.");
        if ($locationId <= 0 || !isset($locationsById[$locationId])) throw new Exception("Receiving location is required.");
        $receivingLocation = $locationsById[$locationId];

        $rows = $_POST['line'] ?? [];
        if (!is_array($rows)) $rows = [];

        // Normalise and validate lines
        $lines = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $qr = (float) ($row['qty_received'] ?? 0);
            $iid = (int) ($row['item_id'] ?? 0);
            $desc = trim((string) ($row['line_description'] ?? ''));
            if ($qr <= 0 && $iid <= 0 && $desc === '') continue; // blank row

            $cond = in_array($row['condition_on_receipt'] ?? '', ['GOOD','DAMAGED','QUARANTINE','REJECTED'], true) ? $row['condition_on_receipt'] : 'GOOD';
            $isAsset = !empty($row['register_as_asset']) ? 1 : 0;
            $assetTypeId     = !empty($row['asset_type_id']) ? (int) $row['asset_type_id'] : null;
            $assetItemTypeId = !empty($row['asset_item_type_id']) ? (int) $row['asset_item_type_id'] : null;
            $arLocationId    = !empty($row['ar_location_id']) ? (int) $row['ar_location_id'] : $locationId;

            if ($assetItemTypeId !== null && !isset($assetItemTypesById[$assetItemTypeId])) {
                throw new Exception("Invalid asset item type selected on line '" . ($desc ?: "#$iid") . "'.");
            }
            if ($assetItemTypeId !== null && $assetTypeId === null) {
                $assetTypeId = $assetItemTypesById[$assetItemTypeId]['asset_type_id'] ? (int) $assetItemTypesById[$assetItemTypeId]['asset_type_id'] : null;
            }

            $label = $desc !== '' ? $desc : ('item #' . $iid);

            // Drafts may hold PO lines not yet delivered (quantity 0); positive
            // quantities and completion rules are enforced by
            // validateGrnLinesForCompletion() once the lines are stored.
            if ($qr < 0) throw new Exception("Quantity received cannot be negative for '$label'.");

            $lines[] = [
                'item_id'          => $iid > 0 ? $iid : null,
                'po_item_id'       => !empty($row['po_item_id']) ? (int) $row['po_item_id'] : null,
                'request_item_id'  => !empty($row['request_item_id']) ? (int) $row['request_item_id'] : null,
                'line_description' => $desc !== '' ? mb_substr($desc, 0, 255) : null,
                'qty'              => $qr,
                'qty_expected'     => isset($row['qty_expected']) && $row['qty_expected'] !== '' ? (float) $row['qty_expected'] : $qr,
                'lot'              => trim($row['lot_number'] ?? '') ?: null,
                'batch'            => trim($row['batch_number'] ?? '') ?: null,
                'serial'           => trim($row['serial_number'] ?? '') ?: null,
                'expiry'           => !empty($row['expiry_date']) ? $row['expiry_date'] : null,
                'unit_cost'        => (float) ($row['unit_cost'] ?? 0),
                'condition'        => $cond,
                'register_as_asset'=> $isAsset,
                'asset_type_id'    => $assetTypeId,
                'asset_item_type_id' => $assetItemTypeId,
                'asset_code'       => trim($row['asset_code'] ?? '') ?: null,
                'ar_condition'     => trim($row['ar_condition'] ?? '') ?: null,
                'ar_asset_status'  => trim($row['ar_asset_status'] ?? '') ?: null,
                'ar_custodian'     => trim($row['ar_custodian'] ?? '') ?: null,
                'ar_custodian_role'=> trim($row['ar_custodian_role'] ?? '') ?: null,
                'ar_secondary_custodian' => trim($row['ar_secondary_custodian'] ?? '') ?: null,
                'ar_site'          => trim($row['ar_site'] ?? '') ?: null,
                'ar_building'      => trim($row['ar_building'] ?? '') ?: null,
                'ar_floor_room'    => trim($row['ar_floor_room'] ?? '') ?: null,
                'ar_address'       => trim($row['ar_address'] ?? '') ?: null,
                'ar_location_id'   => isset($locationsById[$arLocationId]) ? $arLocationId : null,
                'ar_warranty_provider'   => trim($row['ar_warranty_provider'] ?? '') ?: null,
                'ar_warranty_start_date' => !empty($row['ar_warranty_start_date']) ? $row['ar_warranty_start_date'] : null,
                'ar_warranty_end_date'   => !empty($row['ar_warranty_end_date']) ? $row['ar_warranty_end_date'] : null,
                'ar_warranty_period'     => trim($row['ar_warranty_period'] ?? '') ?: null,
                'ar_warranty_reference'  => trim($row['ar_warranty_reference'] ?? '') ?: null,
                'ar_warranty_status'     => trim($row['ar_warranty_status'] ?? '') ?: null,
            ];
        }

        if (empty($lines)) throw new Exception("At least one item must be added.");

        // The write phase is one unit of work that is retried when InnoDB aborts
        // it with a deadlock / lock-wait timeout (e.g. two GRNs allocating asset
        // codes for the same location + type at once).
        $grnId = 0;
        $registeredCodes = [];
        runWithTransactionConflictRetry($pdo, function (PDO $pdo) use (
            $isEdit, $editId, $poNumber, $supplierName, $deliveryNote, $invoiceNo, $receivedDate, $locationId,
            $donorInfo, $isNonExchange, $isDonation, $acceptanceCert, $fairValueAssessor, $notes, $statusAction,
            $completing, $arFieldRequired, &$lines, &$grnId, &$registeredCodes
        ): void {
            if ($isEdit) {
                // Re-check under lock: an inspection recorded since the form was
                // opened would have validated and frozen the lines, so an edit
                // must not silently drag the GRN back to DRAFT / INSPECTION.
                $cur = $pdo->prepare("SELECT status FROM inv_goods_received WHERE grn_id = ?" . (dbSupportsSelectForUpdate($pdo) ? ' FOR UPDATE' : ''));
                $cur->execute([$editId]);
                $curStatus = $cur->fetchColumn();
                if (!in_array($curStatus, ['DRAFT', 'INSPECTION'], true)) {
                    throw new Exception("GRN can no longer be edited (status: " . ($curStatus ?: 'unknown') . ").");
                }
                $pdo->prepare("UPDATE inv_goods_received SET
                    po_reference=?, supplier_name=?, delivery_note_number=?, invoice_number=?,
                    received_date=?, receiving_location_id=?, donor_source=?, is_non_exchange_transaction=?,
                    is_donation=?, acceptance_certificate_number=?, fair_value_assessor=?,
                    notes=?, status=?, updated_at=NOW()
                    WHERE grn_id=?")
                    ->execute([$poNumber, $supplierName, $deliveryNote, $invoiceNo,
                        $receivedDate, $locationId, $donorInfo, $isNonExchange,
                        $isDonation, $acceptanceCert, $fairValueAssessor,
                        $notes, $statusAction, $editId]);
                $grnId = $editId;
                $pdo->prepare("DELETE FROM inv_grn_items WHERE grn_id = ?")->execute([$grnId]);
            } else {
                $grnNumber = InventoryService::generateDocNumber($pdo, 'GRN', 'inv_goods_received', 'grn_number');
                $pdo->prepare("INSERT INTO inv_goods_received
                    (grn_number, po_reference, supplier_name, delivery_note_number, invoice_number,
                     received_date, received_by, receiving_location_id, donor_source,
                     is_non_exchange_transaction, is_donation, acceptance_certificate_number,
                     fair_value_assessor, notes, status, created_at)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())")
                    ->execute([$grnNumber, $poNumber, $supplierName, $deliveryNote, $invoiceNo,
                        $receivedDate, $_SESSION['user_id'], $locationId, $donorInfo,
                        $isNonExchange, $isDonation, $acceptanceCert, $fairValueAssessor,
                        $notes, $statusAction]);
                $grnId = (int) $pdo->lastInsertId();
            }

            $insertItem = $pdo->prepare("INSERT INTO inv_grn_items
                (grn_id, item_id, po_item_id, request_item_id, line_description,
                 quantity_ordered, quantity_received, quantity_accepted, quantity_rejected,
                 lot_number, batch_number, serial_number, expiry_date, unit_cost, condition_on_receipt,
                 destination_location_id, register_as_asset, asset_type_id, asset_item_type_id, asset_code,
                 ar_condition, ar_asset_status, ar_custodian, ar_custodian_role, ar_secondary_custodian,
                 ar_site, ar_building, ar_floor_room, ar_address, ar_location_id,
                 ar_warranty_provider, ar_warranty_start_date, ar_warranty_end_date, ar_warranty_period,
                 ar_warranty_reference, ar_warranty_status)
                VALUES (?,?,?,?,?, ?,?,?,?, ?,?,?,?,?,?, ?,?,?,?,?, ?,?,?,?,?, ?,?,?,?,?, ?,?,?,?,?,?)");

            $registeredCodes = [];
            foreach ($lines as &$ln) {
                $qa   = $ln['condition'] === 'GOOD' ? $ln['qty'] : 0;
                $qrej = $ln['condition'] === 'REJECTED' ? $ln['qty'] : 0;
                $insertItem->execute([
                    $grnId, $ln['item_id'], $ln['po_item_id'], $ln['request_item_id'], $ln['line_description'],
                    $ln['qty_expected'], $ln['qty'], $qa, $qrej,
                    $ln['lot'], $ln['batch'], $ln['serial'], $ln['expiry'], $ln['unit_cost'], $ln['condition'],
                    $ln['ar_location_id'] ?? $locationId, $ln['register_as_asset'], $ln['asset_type_id'], $ln['asset_item_type_id'], $ln['asset_code'],
                    $ln['ar_condition'], $ln['ar_asset_status'], $ln['ar_custodian'], $ln['ar_custodian_role'], $ln['ar_secondary_custodian'],
                    $ln['ar_site'], $ln['ar_building'], $ln['ar_floor_room'], $ln['ar_address'], $ln['ar_location_id'],
                    $ln['ar_warranty_provider'], $ln['ar_warranty_start_date'], $ln['ar_warranty_end_date'], $ln['ar_warranty_period'],
                    $ln['ar_warranty_reference'], $ln['ar_warranty_status'],
                ]);
                $ln['grn_item_id'] = (int) $pdo->lastInsertId();
            }
            unset($ln);

            // Shared completion checks (also used by the inspection -> acceptance path)
            if ($statusAction !== 'DRAFT') {
                $storedRows = $pdo->prepare("SELECT * FROM inv_grn_items WHERE grn_id = ? ORDER BY grn_item_id");
                $storedRows->execute([$grnId]);
                validateGrnLinesForCompletion($pdo, ['receiving_location_id' => $locationId], $storedRows->fetchAll(PDO::FETCH_ASSOC), $completing, $arFieldRequired);
            }

            if ($completing) {
                foreach ($lines as $ln) {
                    if ($ln['condition'] === 'REJECTED') continue;

                    // Stock receipt against the catalogue item
                    if ($ln['item_id']) {
                        InventoryService::updateStockLevel($pdo, $ln['item_id'], $locationId, $ln['qty'], 'add');
                        InventoryService::recordTransaction($pdo, $ln['item_id'], $locationId, 'RECEIPT', $ln['qty'], $grnId, 'inv_goods_received',
                            "GRN receipt from $supplierName", $_SESSION['user_id'],
                            $ln['lot'], $ln['batch'], $ln['serial'], $ln['expiry']);
                    }

                    // Asset Register: one record per unit received
                    if ($ln['register_as_asset'] && $ln['asset_item_type_id']) {
                        $stored = $pdo->prepare("SELECT * FROM inv_grn_items WHERE grn_item_id = ?");
                        $stored->execute([$ln['grn_item_id']]);
                        $storedLine = $stored->fetch(PDO::FETCH_ASSOC);
                        $grnRow = [
                            'grn_id' => $grnId, 'received_date' => $receivedDate, 'receiving_location_id' => $locationId,
                            'supplier_name' => $supplierName, 'invoice_number' => $invoiceNo,
                        ];
                        foreach (registerGrnLineAssets($pdo, $grnRow, $storedLine, (int) $_SESSION['user_id']) as $code) {
                            $registeredCodes[] = $code;
                        }
                    }
                }
            }

            $auditNote = "GRN $statusAction";
            if ($registeredCodes) $auditNote .= '; assets registered: ' . implode(', ', array_slice($registeredCodes, 0, 20)) . (count($registeredCodes) > 20 ? '…' : '');
            logInventoryAudit($pdo, 'inv_goods_received', $grnId, $isEdit ? 'UPDATED' : 'CREATED', $auditNote);
        });

        $msg = $isEdit ? "GRN updated." : "GRN created.";
        if ($registeredCodes) $msg .= ' ' . count($registeredCodes) . ' asset(s) registered.';
        pop($msg, "/inventory/receiving/view.php?id=$grnId", 1800, 'success');
        exit;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = extractDbMessage($e);
    }
}

/* Build line rows for rendering (existing GRN lines or one blank row) */
$renderLines = [];
if ($isEdit && !empty($grnItems)) {
    foreach ($grnItems as $gi) $renderLines[] = $gi;
}
if (empty($renderLines)) $renderLines[] = [];

$arCssReq = static fn(string $k) => !empty($arFieldRequired[$k]) ? ' ar-required' : '';
$arStar   = static fn(string $k) => !empty($arFieldRequired[$k]) ? ' <span class="text-danger">*</span>' : '';

require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/header.php';

/**
 * Render one GRN line (main row + collapsible asset register row).
 * $idx is '__IDX__' for the JS template.
 */
function renderGrnLine($idx, array $gi, array $ctx): void
{
    extract($ctx, EXTR_SKIP);
    $n = "line[$idx]";
    $isAsset = !empty($gi['register_as_asset']);
    $hasItem = !empty($gi['item_id']);

    // Site / building / floor default from the asset (or receiving) location and
    // are replaced when that location changes unless the user overrode them.
    // The "was auto-filled" state is not stored, so on reopen treat a saved
    // value that still equals the saved location's default as automatic.
    $effLocId = !empty($gi['ar_location_id']) ? (int) $gi['ar_location_id'] : (int) ($receivingLocationId ?? 0);
    $effLoc   = $locationsById[$effLocId] ?? null;
    $autoAttr = static function (string $field, ?string $locValue) use ($gi): string {
        $val = trim((string) ($gi[$field] ?? ''));
        if ($val === '' || $locValue === null || $val !== trim($locValue)) return '';
        return ' data-auto-value="' . htmlspecialchars($val) . '"';
    };
    $siteAuto     = $autoAttr('ar_site', $effLoc['site_name'] ?? null);
    $buildingAuto = $autoAttr('ar_building', $effLoc['building'] ?? null);
    $floorAuto    = $autoAttr('ar_floor_room', $effLoc ? trim(($effLoc['floor'] ?? '') . ' ' . ($effLoc['room_storage_area'] ?? '')) : null);
    ?>
    <tr class="grn-line" data-idx="<?= $idx ?>">
        <td style="min-width:260px">
            <input type="hidden" name="<?= $n ?>[po_item_id]" value="<?= htmlspecialchars($gi['po_item_id'] ?? '') ?>">
            <input type="hidden" name="<?= $n ?>[request_item_id]" value="<?= htmlspecialchars($gi['request_item_id'] ?? '') ?>">
            <input type="hidden" name="<?= $n ?>[qty_expected]" value="<?= htmlspecialchars($gi['quantity_ordered'] ?? '') ?>">
            <select name="<?= $n ?>[item_id]" class="form-select form-select-sm item-select">
                <option value="">-- Not in catalogue --</option>
                <?php foreach ($items as $it): ?>
                <option value="<?= $it['item_id'] ?>"
                        data-domain="<?= htmlspecialchars($it['item_domain'] ?? '') ?>"
                        data-asset-type-id="<?= (int) ($it['asset_type_id'] ?? 0) ?>"
                        data-asset-item-type-id="<?= (int) ($it['asset_item_type_id'] ?? 0) ?>"
                        <?= ($gi['item_id'] ?? '') == $it['item_id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($it['item_code'] . ' - ' . $it['item_name']) ?>
                </option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="<?= $n ?>[line_description]" class="form-control form-control-sm mt-1"
                   placeholder="Description (from PO / request)" value="<?= htmlspecialchars($gi['line_description'] ?? '') ?>">
            <?php if (!$hasItem && !empty($gi['line_description'])): ?>
            <small class="text-warning"><i class="bi bi-exclamation-triangle"></i> No catalogue match – select an item or register as asset</small>
            <?php endif; ?>
        </td>
        <td><input type="text" name="<?= $n ?>[lot_number]" class="form-control form-control-sm" value="<?= htmlspecialchars($gi['lot_number'] ?? '') ?>"></td>
        <td><input type="text" name="<?= $n ?>[batch_number]" class="form-control form-control-sm" value="<?= htmlspecialchars($gi['batch_number'] ?? '') ?>"></td>
        <td><input type="text" name="<?= $n ?>[serial_number]" class="form-control form-control-sm" value="<?= htmlspecialchars($gi['serial_number'] ?? '') ?>"></td>
        <td><input type="date" name="<?= $n ?>[expiry_date]" class="form-control form-control-sm" value="<?= htmlspecialchars($gi['expiry_date'] ?? '') ?>"></td>
        <td>
            <input type="number" step="0.01" min="0" name="<?= $n ?>[qty_received]" class="form-control form-control-sm text-end qty-input"
                   value="<?= htmlspecialchars($gi['quantity_received'] ?? ($gi['quantity_ordered'] ?? '')) ?>">
            <?php if (isset($gi['quantity_ordered']) && $gi['quantity_ordered'] !== null && $gi['quantity_ordered'] !== ''): ?>
            <small class="text-muted">Expected: <?= htmlspecialchars((string) (float) $gi['quantity_ordered']) ?></small>
            <?php endif; ?>
        </td>
        <td><input type="number" step="0.01" min="0" name="<?= $n ?>[unit_cost]" class="form-control form-control-sm text-end unit-cost-input" value="<?= htmlspecialchars($gi['unit_cost'] ?? '') ?>"></td>
        <td>
            <select name="<?= $n ?>[condition_on_receipt]" class="form-select form-select-sm">
                <?php foreach (['GOOD','DAMAGED','QUARANTINE','REJECTED'] as $c): ?>
                <option value="<?= $c ?>" <?= ($gi['condition_on_receipt'] ?? 'GOOD') === $c ? 'selected' : '' ?>><?= $c ?></option>
                <?php endforeach; ?>
            </select>
        </td>
        <td class="text-center">
            <div class="form-check form-switch d-inline-block">
                <input class="form-check-input asset-toggle" type="checkbox" name="<?= $n ?>[register_as_asset]" value="1" <?= $isAsset ? 'checked' : '' ?> title="Register in Asset Register">
            </div>
        </td>
        <td><button type="button" class="btn btn-sm btn-outline-danger" onclick="removeLine(this)"><i class="bi bi-trash"></i></button></td>
    </tr>
    <tr class="asset-row bg-light" data-idx="<?= $idx ?>" style="<?= $isAsset ? '' : 'display:none' ?>">
        <td colspan="10">
            <div class="border rounded p-3 bg-white">
                <div class="fw-semibold mb-2 text-primary"><i class="bi bi-tag"></i> Asset Register Details</div>
                <div class="row g-2">
                    <div class="col-md-3">
                        <label class="form-label small mb-0">Asset Classification</label>
                        <select name="<?= $n ?>[asset_type_id]" class="form-select form-select-sm asset-class-select">
                            <option value="">— All classifications —</option>
                            <?php foreach ($assetTypes as $at): ?>
                            <option value="<?= $at['asset_type_id'] ?>" <?= ($gi['asset_type_id'] ?? '') == $at['asset_type_id'] ? 'selected' : '' ?>><?= htmlspecialchars($at['type_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-0">Asset Item Type <span class="text-danger">*</span></label>
                        <select name="<?= $n ?>[asset_item_type_id]" class="form-select form-select-sm asset-type-select">
                            <option value="">— Select —</option>
                            <?php
                            $curGroup = null;
                            foreach ($assetItemTypes as $t):
                                if ($curGroup !== $t['group_code']) {
                                    if ($curGroup !== null) echo '</optgroup>';
                                    $curGroup = $t['group_code'];
                                    echo '<optgroup label="' . htmlspecialchars($t['group_code'] . ' – ' . $t['group_name']) . '">';
                                }
                            ?>
                            <option value="<?= $t['item_type_id'] ?>"
                                    data-type-code="<?= htmlspecialchars($t['type_code']) ?>"
                                    data-asset-type-id="<?= (int) ($t['asset_type_id'] ?? 0) ?>"
                                    <?= ($gi['asset_item_type_id'] ?? '') == $t['item_type_id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($t['type_code'] . ' – ' . $t['type_name']) ?>
                            </option>
                            <?php endforeach; if ($curGroup !== null) echo '</optgroup>'; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-0">Asset Location<?= $arStar('ar_require_location') ?></label>
                        <select name="<?= $n ?>[ar_location_id]" class="form-select form-select-sm ar-location-select<?= $arCssReq('ar_require_location') ?>">
                            <option value="">— Same as receiving location —</option>
                            <?php foreach ($locations as $loc): ?>
                            <option value="<?= $loc['location_id'] ?>" data-code="<?= htmlspecialchars($loc['location_code']) ?>"
                                    data-site="<?= htmlspecialchars($loc['site_name'] ?? '') ?>" data-building="<?= htmlspecialchars($loc['building'] ?? '') ?>"
                                    data-floor="<?= htmlspecialchars(trim(($loc['floor'] ?? '') . ' ' . ($loc['room_storage_area'] ?? ''))) ?>"
                                    <?= ($gi['ar_location_id'] ?? '') == $loc['location_id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($loc['location_code'] . ' - ' . ($loc['site_name'] ?? '')) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-0">Asset Code <small class="text-muted">(auto: Location/Type/Seq)</small></label>
                        <div class="input-group input-group-sm">
                            <input type="text" name="<?= $n ?>[asset_code]" class="form-control asset-code-input font-monospace" placeholder="GC.7B/OM34/3" value="<?= htmlspecialchars($gi['asset_code'] ?? '') ?>" data-manual="<?= !empty($gi['asset_code']) ? '1' : '0' ?>">
                            <button type="button" class="btn btn-outline-secondary regen-code" title="Regenerate"><i class="bi bi-arrow-repeat"></i></button>
                        </div>
                        <small class="text-muted asset-code-hint">Additional units receive the following sequence numbers.</small>
                    </div>

                    <div class="col-md-3">
                        <label class="form-label small mb-0">Asset Condition<?= $arStar('ar_require_condition') ?></label>
                        <select name="<?= $n ?>[ar_condition]" class="form-select form-select-sm<?= $arCssReq('ar_require_condition') ?>">
                            <option value="">— Select —</option>
                            <?php foreach ($conditionOptions as $c): ?>
                            <option value="<?= $c ?>" <?= ($gi['ar_condition'] ?? 'New') === $c ? 'selected' : '' ?>><?= $c ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-0">Asset Status<?= $arStar('ar_require_status') ?></label>
                        <select name="<?= $n ?>[ar_asset_status]" class="form-select form-select-sm<?= $arCssReq('ar_require_status') ?>">
                            <option value="">— Select —</option>
                            <?php foreach ($statusOptions as $s): ?>
                            <option value="<?= $s ?>" <?= ($gi['ar_asset_status'] ?? 'Active') === $s ? 'selected' : '' ?>><?= $s ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-0">Custodian<?= $arStar('ar_require_custodian') ?></label>
                        <input type="text" name="<?= $n ?>[ar_custodian]" class="form-control form-control-sm<?= $arCssReq('ar_require_custodian') ?>" placeholder="Person or department responsible" value="<?= htmlspecialchars($gi['ar_custodian'] ?? '') ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-0">Custodian Role</label>
                        <select name="<?= $n ?>[ar_custodian_role]" class="form-select form-select-sm">
                            <option value="">— Select Role —</option>
                            <?php $cr = $gi['ar_custodian_role'] ?? $defaultCustodianRole; foreach ($jobTitlesForCustodian as $jt): ?>
                            <option value="<?= htmlspecialchars($jt) ?>" <?= $cr === $jt ? 'selected' : '' ?>><?= htmlspecialchars($jt) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-0">Secondary Custodian</label>
                        <input type="text" name="<?= $n ?>[ar_secondary_custodian]" class="form-control form-control-sm" value="<?= htmlspecialchars($gi['ar_secondary_custodian'] ?? '') ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-0">Site / Campus</label>
                        <input type="text" name="<?= $n ?>[ar_site]" class="form-control form-control-sm ar-site" placeholder="Defaults from location" value="<?= htmlspecialchars($gi['ar_site'] ?? '') ?>"<?= $siteAuto ?>>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-0">Building</label>
                        <input type="text" name="<?= $n ?>[ar_building]" class="form-control form-control-sm ar-building" placeholder="Defaults from location" value="<?= htmlspecialchars($gi['ar_building'] ?? '') ?>"<?= $buildingAuto ?>>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-0">Floor / Room</label>
                        <input type="text" name="<?= $n ?>[ar_floor_room]" class="form-control form-control-sm ar-floor" placeholder="Defaults from location" value="<?= htmlspecialchars($gi['ar_floor_room'] ?? '') ?>"<?= $floorAuto ?>>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small mb-0">Address</label>
                        <input type="text" name="<?= $n ?>[ar_address]" class="form-control form-control-sm" value="<?= htmlspecialchars($gi['ar_address'] ?? '') ?>">
                    </div>

                    <div class="col-12"><hr class="my-1"><small class="text-muted fw-semibold">Warranty</small></div>
                    <div class="col-md-3">
                        <label class="form-label small mb-0">Provider</label>
                        <input type="text" name="<?= $n ?>[ar_warranty_provider]" class="form-control form-control-sm" placeholder="Defaults to supplier" value="<?= htmlspecialchars($gi['ar_warranty_provider'] ?? '') ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-0">Start</label>
                        <input type="date" name="<?= $n ?>[ar_warranty_start_date]" class="form-control form-control-sm" value="<?= htmlspecialchars($gi['ar_warranty_start_date'] ?? '') ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-0">End</label>
                        <input type="date" name="<?= $n ?>[ar_warranty_end_date]" class="form-control form-control-sm" value="<?= htmlspecialchars($gi['ar_warranty_end_date'] ?? '') ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-0">Period</label>
                        <input type="text" name="<?= $n ?>[ar_warranty_period]" class="form-control form-control-sm" placeholder="e.g. 12 months" value="<?= htmlspecialchars($gi['ar_warranty_period'] ?? '') ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-0">Reference</label>
                        <input type="text" name="<?= $n ?>[ar_warranty_reference]" class="form-control form-control-sm" placeholder="Defaults to invoice #" value="<?= htmlspecialchars($gi['ar_warranty_reference'] ?? '') ?>">
                    </div>
                    <div class="col-md-1">
                        <label class="form-label small mb-0">Status</label>
                        <select name="<?= $n ?>[ar_warranty_status]" class="form-select form-select-sm">
                            <option value="">—</option>
                            <?php foreach ($warrantyStatuses as $ws): ?>
                            <option value="<?= $ws ?>" <?= ($gi['ar_warranty_status'] ?? '') === $ws ? 'selected' : '' ?>><?= $ws ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <small class="text-muted d-block mt-2">
                    Acquired date = received date; purchase cost = unit cost. One Asset Register record is created per unit received when the GRN is completed.
                </small>
            </div>
        </td>
    </tr>
    <?php
}

$lineCtx = compact('items', 'assetTypes', 'assetItemTypes', 'locations', 'locationsById', 'jobTitlesForCustodian',
    'conditionOptions', 'statusOptions', 'warrantyStatuses', 'defaultCustodianRole', 'arCssReq', 'arStar');
$lineCtx['receivingLocationId'] = (int) ($grn['receiving_location_id'] ?? 0);
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h2><i class="bi bi-box-seam"></i> <?= $isEdit ? 'Edit' : 'New' ?> Goods Received Note</h2>
    <a href="/inventory/receiving/list.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left"></i> Back</a>
</div>

<?php if (!empty($error)): ?>
<div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<?php if ($procurementContext): ?>
<div class="alert alert-info d-flex flex-wrap gap-4 align-items-center">
    <div><i class="bi bi-link-45deg"></i> <strong>Procurement source</strong></div>
    <div>PO: <a href="/po/view.php?po_id=<?= (int) $grn['procurement_po_id'] ?>"><?= htmlspecialchars($procurementContext['po_number'] ?? '') ?></a></div>
    <?php if (!empty($procurementContext['request_number'])): ?>
    <div>Request: <a href="/procurement/view.php?id=<?= (int) $procurementContext['request_id'] ?>"><?= htmlspecialchars($procurementContext['request_number']) ?></a>
        <?php if (!empty($procurementContext['branch_name'])): ?><span class="text-muted">(<?= htmlspecialchars($procurementContext['branch_name']) ?>)</span><?php endif; ?></div>
    <?php endif; ?>
    <?php if (!empty($procurementContext['rfq_number'])): ?>
    <div>RFQ: <a href="/rfq/view.php?id=<?= (int) $procurementContext['rfq_id'] ?>"><?= htmlspecialchars($procurementContext['rfq_number']) ?></a></div>
    <?php endif; ?>
    <?php if (!empty($grn['supplier_name'])): ?>
    <div>Awarded vendor: <strong><?= htmlspecialchars($grn['supplier_name']) ?></strong></div>
    <?php endif; ?>
    <?php if (!empty($procurementContext['request_description'])): ?>
    <div class="w-100 small text-muted"><?= htmlspecialchars(mb_substr($procurementContext['request_description'], 0, 300)) ?></div>
    <?php endif; ?>
</div>
<?php endif; ?>

<form method="POST" id="grnForm">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ensureCsrfToken()) ?>">
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-dark text-white"><i class="bi bi-info-circle"></i> GRN Details</div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label">PO Number</label>
                    <input type="text" name="po_number" class="form-control" value="<?= htmlspecialchars($grn['po_reference'] ?? '') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label">Supplier / Vendor Name <span class="text-danger">*</span></label>
                    <input type="text" name="supplier_name" class="form-control" required value="<?= htmlspecialchars($grn['supplier_name'] ?? '') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label">Delivery Note #</label>
                    <input type="text" name="delivery_note_number" class="form-control" value="<?= htmlspecialchars($grn['delivery_note_number'] ?? '') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label">Invoice #</label>
                    <input type="text" name="invoice_number" class="form-control" value="<?= htmlspecialchars($grn['invoice_number'] ?? '') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label">Received Date <span class="text-danger">*</span></label>
                    <input type="date" name="received_date" class="form-control" required value="<?= htmlspecialchars($grn['received_date'] ?? date('Y-m-d')) ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label">Receiving Location <span class="text-danger">*</span></label>
                    <select name="receiving_location_id" id="receivingLocation" class="form-select" required>
                        <option value="">-- Select --</option>
                        <?php foreach ($locations as $loc): ?>
                        <option value="<?= $loc['location_id'] ?>" data-code="<?= htmlspecialchars($loc['location_code']) ?>"
                                data-site="<?= htmlspecialchars($loc['site_name'] ?? '') ?>" data-building="<?= htmlspecialchars($loc['building'] ?? '') ?>"
                                data-floor="<?= htmlspecialchars(trim(($loc['floor'] ?? '') . ' ' . ($loc['room_storage_area'] ?? ''))) ?>"
                                <?= ($grn['receiving_location_id'] ?? '') == $loc['location_id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($loc['location_code'] . ' - ' . ($loc['site_name'] ?? '')) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Donor Information (for non-exchange transactions)</label>
                    <input type="text" name="donor_info" class="form-control" value="<?= htmlspecialchars($grn['donor_source'] ?? '') ?>">
                </div>
                <div class="col-md-3 d-flex align-items-end">
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" name="is_non_exchange_transaction" id="nonExch" <?= ($grn['is_non_exchange_transaction'] ?? 0) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="nonExch">Non-Exchange Transaction</label>
                    </div>
                    <div class="form-check mb-2 ms-3">
                        <input class="form-check-input" type="checkbox" name="is_donation" id="isDonation" <?= ($grn['is_donation'] ?? 0) ? 'checked' : '' ?> onchange="toggleDonationFields()">
                        <label class="form-check-label" for="isDonation">Donation/Gift</label>
                    </div>
                </div>
                <div class="col-md-4 donation-fields" style="display:none">
                    <label class="form-label">Acceptance Certificate #</label>
                    <input type="text" name="acceptance_certificate_number" class="form-control" value="<?= htmlspecialchars($grn['acceptance_certificate_number'] ?? '') ?>" placeholder="GoJ acceptance certificate number">
                </div>
                <div class="col-md-4 donation-fields" style="display:none">
                    <label class="form-label">Fair Value Assessor</label>
                    <input type="text" name="fair_value_assessor" class="form-control" value="<?= htmlspecialchars($grn['fair_value_assessor'] ?? '') ?>" placeholder="Name of assessor">
                </div>
                <div class="col-12">
                    <label class="form-label">Notes</label>
                    <textarea name="notes" class="form-control" rows="2"><?= htmlspecialchars($grn['notes'] ?? '') ?></textarea>
                </div>
            </div>
        </div>
    </div>

    <!-- Line Items -->
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center">
            <span><i class="bi bi-list-ol"></i> Received Items</span>
            <button type="button" class="btn btn-sm btn-light" onclick="addRow()"><i class="bi bi-plus"></i> Add Row</button>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-bordered align-middle mb-0" id="itemsTable">
                    <thead class="table-dark">
                        <tr>
                            <th>Item / Description</th>
                            <th>Lot #</th>
                            <th>Batch #</th>
                            <th>Serial #</th>
                            <th>Expiry</th>
                            <th>Qty Received <span class="text-danger">*</span></th>
                            <th>Unit Cost</th>
                            <th>Condition</th>
                            <th title="Register in Asset Register">Asset?</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody id="itemsBody">
                        <?php foreach ($renderLines as $idx => $gi) renderGrnLine($idx, $gi, $lineCtx); ?>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="card-footer small text-muted">
            Toggle <strong>Asset?</strong> on a line to capture Asset Register details. Items without a catalogue match may still be received as assets.
        </div>
    </div>

    <div class="d-flex gap-2">
        <button type="submit" name="status_action" value="DRAFT" class="btn btn-secondary"><i class="bi bi-save"></i> Save as Draft</button>
        <button type="submit" name="status_action" value="INSPECTION" class="btn btn-warning"><i class="bi bi-search"></i> Save & Send for Inspection</button>
        <button type="submit" name="status_action" value="COMPLETED" class="btn btn-success"><i class="bi bi-check-circle"></i> Complete & Update Stock</button>
    </div>
</form>

<template id="lineTemplate">
<?php renderGrnLine('__IDX__', [], $lineCtx); ?>
</template>

<script>
(function () {
    let nextIdx = <?= count($renderLines) ?>;
    const tbody = document.getElementById('itemsBody');

    function lineRows(el) {
        const tr = el.closest('tr');
        const idx = tr.dataset.idx;
        return {
            main: tbody.querySelector('tr.grn-line[data-idx="' + idx + '"]'),
            asset: tbody.querySelector('tr.asset-row[data-idx="' + idx + '"]'),
            idx: idx
        };
    }

    window.addRow = function () {
        const tpl = document.getElementById('lineTemplate').innerHTML.replace(/__IDX__/g, nextIdx++);
        const wrap = document.createElement('table');
        wrap.innerHTML = '<tbody>' + tpl + '</tbody>';
        const frag = document.createDocumentFragment();
        Array.from(wrap.querySelectorAll('tr')).forEach(tr => frag.appendChild(tr));
        tbody.appendChild(frag);
        bindAll();
    };

    window.removeLine = function (btn) {
        const r = lineRows(btn);
        const last = tbody.querySelectorAll('tr.grn-line').length <= 1;
        r.asset && r.asset.remove();
        r.main.remove();
        // Always keep one line; a fresh template avoids half-cleared state
        if (last) window.addRow();
    };

    window.toggleDonationFields = function () {
        const show = document.getElementById('isDonation').checked;
        document.querySelectorAll('.donation-fields').forEach(el => el.style.display = show ? '' : 'none');
    };

    /* Filter asset item types by classification */
    function filterTypes(assetRow) {
        const cls = assetRow.querySelector('.asset-class-select');
        const typeSel = assetRow.querySelector('.asset-type-select');
        const clsId = cls.value;
        let selectedStillVisible = false;
        typeSel.querySelectorAll('option[value]').forEach(opt => {
            if (!opt.value) return;
            const show = !clsId || opt.dataset.assetTypeId === clsId;
            opt.hidden = !show;
            opt.disabled = !show;
            if (opt.selected && show) selectedStillVisible = true;
        });
        if (!selectedStillVisible && typeSel.value) typeSel.value = '';
        typeSel.querySelectorAll('optgroup').forEach(g => {
            const anyVisible = Array.from(g.querySelectorAll('option')).some(o => !o.hidden);
            g.hidden = !anyVisible;
        });
    }

    function effectiveLocation(assetRow) {
        const locSel = assetRow.querySelector('.ar-location-select');
        let opt = locSel.selectedOptions[0];
        if (!locSel.value) {
            const rec = document.getElementById('receivingLocation');
            opt = rec.selectedOptions[0];
            return rec.value ? { id: rec.value, opt: opt } : null;
        }
        return { id: locSel.value, opt: opt };
    }

    /* Offset = number of asset units already queued in earlier rows for the same location+type */
    function offsetFor(assetRow) {
        const loc = effectiveLocation(assetRow);
        const typeId = assetRow.querySelector('.asset-type-select').value;
        if (!loc || !typeId) return 0;
        let offset = 0;
        for (const other of tbody.querySelectorAll('tr.asset-row')) {
            if (other === assetRow) break;
            if (other.style.display === 'none') continue;
            const oLoc = effectiveLocation(other);
            if (!oLoc || oLoc.id !== loc.id) continue;
            if (other.querySelector('.asset-type-select').value !== typeId) continue;
            const main = tbody.querySelector('tr.grn-line[data-idx="' + other.dataset.idx + '"]');
            const qty = parseInt(main.querySelector('.qty-input').value || '0', 10);
            offset += isNaN(qty) ? 0 : Math.max(qty, 0);
        }
        return offset;
    }

    function refreshCode(assetRow, force) {
        const codeInput = assetRow.querySelector('.asset-code-input');
        if (!force && codeInput.dataset.manual === '1' && codeInput.value) return;
        const loc = effectiveLocation(assetRow);
        const typeId = assetRow.querySelector('.asset-type-select').value;
        if (!loc || !typeId) return;
        const params = new URLSearchParams({ location_id: loc.id, asset_item_type_id: typeId, offset: offsetFor(assetRow) });
        fetch('/inventory/receiving/next_asset_code.php?' + params.toString(), { credentials: 'same-origin' })
            .then(r => r.json())
            .then(j => {
                if (j && j.asset_code) {
                    codeInput.value = j.asset_code;
                    codeInput.dataset.manual = '0';
                }
            })
            .catch(() => {});
    }

    function applyLocationDefaults(assetRow) {
        const loc = effectiveLocation(assetRow);
        if (!loc || !loc.opt) return;
        // Fill empty fields, and replace earlier auto-filled values that the user
        // has not edited; leave genuine user overrides alone.
        const set = (sel, val) => {
            const el = assetRow.querySelector(sel);
            if (!el) return;
            val = val || '';
            const untouchedAuto = el.dataset.autoValue !== undefined && el.value === el.dataset.autoValue;
            if (!el.value || untouchedAuto) { el.value = val; el.dataset.autoValue = val; }
        };
        set('.ar-site', loc.opt.dataset.site);
        set('.ar-building', loc.opt.dataset.building);
        set('.ar-floor', loc.opt.dataset.floor);
    }

    function refreshAllCodes() {
        tbody.querySelectorAll('tr.asset-row').forEach(r => { if (r.style.display !== 'none') refreshCode(r, false); });
    }

    function bindRow(main) {
        if (main.dataset.bound) return;
        main.dataset.bound = '1';
        const idx = main.dataset.idx;
        const assetRow = tbody.querySelector('tr.asset-row[data-idx="' + idx + '"]');

        main.querySelector('.asset-toggle').addEventListener('change', function () {
            assetRow.style.display = this.checked ? '' : 'none';
            if (this.checked) { applyLocationDefaults(assetRow); refreshCode(assetRow, false); }
            refreshAllCodes();
        });

        main.querySelector('.item-select').addEventListener('change', function () {
            const opt = this.selectedOptions[0];
            if (!opt || !opt.value) return;
            const domain = opt.dataset.domain;
            const toggle = main.querySelector('.asset-toggle');
            if ((domain === 'ASSET' || domain === 'BOTH') && !toggle.checked) {
                toggle.checked = true;
                assetRow.style.display = '';
            }
            const cls = assetRow.querySelector('.asset-class-select');
            const typeSel = assetRow.querySelector('.asset-type-select');
            if (opt.dataset.assetTypeId !== '0' && !cls.value) cls.value = opt.dataset.assetTypeId;
            filterTypes(assetRow);
            if (opt.dataset.assetItemTypeId !== '0' && !typeSel.value) typeSel.value = opt.dataset.assetItemTypeId;
            if (toggle.checked) { applyLocationDefaults(assetRow); refreshCode(assetRow, false); }
        });

        main.querySelector('.qty-input').addEventListener('change', refreshAllCodes);

        assetRow.querySelector('.asset-class-select').addEventListener('change', function () {
            filterTypes(assetRow);
            refreshCode(assetRow, true);
        });
        assetRow.querySelector('.asset-type-select').addEventListener('change', function () {
            const opt = this.selectedOptions[0];
            const cls = assetRow.querySelector('.asset-class-select');
            if (opt && opt.dataset.assetTypeId !== '0' && !cls.value) { cls.value = opt.dataset.assetTypeId; filterTypes(assetRow); }
            refreshCode(assetRow, true);
            refreshAllCodes();
        });
        assetRow.querySelector('.ar-location-select').addEventListener('change', function () {
            applyLocationDefaults(assetRow);
            refreshCode(assetRow, true);
            refreshAllCodes();
        });
        assetRow.querySelector('.regen-code').addEventListener('click', () => refreshCode(assetRow, true));
        assetRow.querySelector('.asset-code-input').addEventListener('input', function () { this.dataset.manual = '1'; });

        filterTypes(assetRow);
    }

    function bindAll() {
        tbody.querySelectorAll('tr.grn-line').forEach(bindRow);
    }

    document.getElementById('receivingLocation').addEventListener('change', function () {
        tbody.querySelectorAll('tr.asset-row').forEach(r => { if (r.style.display !== 'none') { applyLocationDefaults(r); refreshCode(r, true); } });
    });

    document.getElementById('grnForm').addEventListener('submit', function (e) {
        const action = e.submitter ? e.submitter.value : 'DRAFT';
        if (action !== 'COMPLETED') return;
        let missing = null;
        tbody.querySelectorAll('tr.asset-row').forEach(r => {
            if (missing || r.style.display === 'none') return;
            // Rejected lines never create assets (matches server-side validation)
            const main = tbody.querySelector('tr.grn-line[data-idx="' + r.dataset.idx + '"]');
            const cond = main && main.querySelector('select[name$="[condition_on_receipt]"]');
            if (cond && cond.value === 'REJECTED') return;
            if (!r.querySelector('.asset-type-select').value) { missing = 'Asset Item Type'; return; }
            r.querySelectorAll('.ar-required').forEach(f => { if (!missing && !f.value && !f.classList.contains('ar-location-select')) missing = f.previousElementSibling ? f.previousElementSibling.textContent.replace('*','').trim() : 'required field'; });
        });
        if (missing) {
            e.preventDefault();
            alert('Please complete the Asset Register field: ' + missing);
        }
    });

    document.addEventListener('DOMContentLoaded', function () {
        toggleDonationFields();
        bindAll();
        // Pre-fill codes for asset lines that do not yet have one
        tbody.querySelectorAll('tr.asset-row').forEach(r => {
            if (r.style.display !== 'none') { applyLocationDefaults(r); refreshCode(r, false); }
        });
    });
})();
</script>

<?php require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/footer.php'; ?>
