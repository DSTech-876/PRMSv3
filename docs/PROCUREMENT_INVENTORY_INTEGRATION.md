# Procurement–Inventory Integration Guide

This guide describes how the **Procurement** and **Inventory** modules of PRMS v3 interact, the data flows between them, and how to use the integration features day-to-day.

---

## Table of Contents

1. [Architecture Overview](#architecture-overview)
2. [Data Flow Diagrams](#data-flow-diagrams)
3. [Creating a GRN from a Purchase Order](#creating-a-grn-from-a-purchase-order)
4. [Escalating an Inventory Requisition to Procurement](#escalating-an-inventory-requisition-to-procurement)
5. [Stock Level Awareness in Procurement](#stock-level-awareness-in-procurement)
6. [Database Links](#database-links)
7. [Service Layer Reference](#service-layer-reference)

---

## Architecture Overview

```
┌─────────────────────────────────────────────────────────────────┐
│                         PRMS v3                                 │
│                                                                 │
│  ┌─────────────────────┐       ┌─────────────────────────────┐ │
│  │   PROCUREMENT        │       │        INVENTORY            │ │
│  │                      │       │                             │ │
│  │  procurement_requests│──────▶│  inv_procurement_escalations│ │
│  │  purchase_orders     │──────▶│  inv_goods_received         │ │
│  │  po_items            │       │  inv_grn_items              │ │
│  │  vendors             │       │  inv_items                  │ │
│  └─────────────────────┘       │  inv_stock                  │ │
│            ▲                   │  inv_transactions           │ │
│            │                   └─────────────────────────────┘ │
│  ┌─────────────────────┐                                        │
│  │  ProcurementInventory│                                        │
│  │  Bridge (service)   │                                        │
│  └─────────────────────┘                                        │
└─────────────────────────────────────────────────────────────────┘
```

The `ProcurementInventoryBridge` service (`services/ProcurementInventoryBridge.php`) is the single point of integration logic. Direct queries between modules should go through this class.

---

## Data Flow Diagrams

### Flow 1 — Purchase Order → Goods Receipt

```
Vendor delivers goods
        │
        ▼
Staff opens PO in PRMS
        │
        ▼
Click "Receive to Inventory"   (/po/receive_to_inventory.php)
        │
        ▼
System creates Draft GRN       (inv_goods_received + inv_grn_items)
  pre-filled from PO items
        │
        ▼
Store keeper completes GRN     (fills qty received, batches, expiry)
  sets status → RECEIVED
        │
        ▼
Stock levels updated            (inv_stock, inv_transactions)
        │
        ▼
GRN visible on PO view page    (linked via procurement_po_id FK)
```

### Flow 2 — Inventory Shortage → Procurement Request

```
Store detects low stock / unfulfillable requisition
        │
        ▼
Inventory officer reviews requisition
        │
        ▼
Clicks "Escalate to Procurement"
        │
        ▼
ProcurementInventoryBridge::escalateRequisition()
  creates Draft procurement_request
  links via inv_procurement_escalations
        │
        ▼
Procurement officer processes the request normally
  (approval chain, RFQ, PO, etc.)
```

---

## Creating a GRN from a Purchase Order

### Step-by-step

1. Navigate to **Procurement → Purchase Orders** and open the relevant PO.
2. In the **Actions** panel on the right, click **Receive to Inventory**.
   - *This button is only visible if the inventory module is set up and you have the `receive_goods` permission.*
3. The system:
   - Validates the PO exists and the inventory module is ready
   - Checks for an existing Draft GRN (redirects to it if found)
   - Creates a new Draft GRN pre-populated from the PO, the originating
     procurement request, the RFQ and the awarded vendor:
     - PO number as `po_reference`, plus `procurement_request_id` / `rfq_id` links
     - Supplier name, contact, email, phone and address from the awarded RFQ
       quote's vendor (falls back to the PO vendor)
     - **Every** PO line (`po_item_id`), matched to the procurement request line
       (`request_item_id`) and, where possible, to an inventory item by keyword;
       unmatched lines keep their description so they can still be received
     - Expected quantities, unit costs and the asset classification / asset
       item type tagged by the Property Management Officer during quote review
4. You are redirected to the GRN form. Verify and update:
   - Received / accepted quantities, lot / batch / serial numbers, expiry dates
   - Receiving location (defaults to the first active location)
   - For each line flagged **Asset?**, the **Asset Register Details** sub-row:
     classification, asset item type (filtered by classification), asset
     location, auto-generated asset code, condition, status, custodian(s),
     site / building / floor-room / address and warranty details
5. Set status to **COMPLETED** to update stock levels and register the assets,
   or **DRAFT** to save for later. Drafts may keep PO lines that have not been
   delivered yet (quantity `0`); positive quantities are required when sending
   for inspection or completing. The same completion rules (catalogue item or
   asset flag, asset item type, mandatory Asset Register fields, whole-number
   asset quantities) are enforced by `validateGrnLinesForCompletion()` on the
   GRN form, when inspection results are recorded (the GRN leaves the editable
   `DRAFT` / `INSPECTION` states at that point, so missing details must be
   corrected first) and again on the **Accept Goods** path.

### Item matching

The bridge matches PO line item descriptions to inventory items using a keyword search (first 3 words of the description against `inv_items.item_name`). Lines with no match are still inserted (with `item_id = NULL` and `line_description`) so the receiving officer can pick the item or receive the line as an asset only.

For reliable matching, ensure inventory item names reflect the standard descriptions used on POs.

### Asset codes

Asset codes are generated on the GRN form (and by `inventory/receiving/next_asset_code.php`)
in the form **`LOCATION/TYPE/SEQ`**, e.g. `GC.7B/OM34/3`:

| Segment | Source |
|---------|--------|
| `GC.7B` | `inv_locations.location_code` of the asset location |
| `OM34`  | `inv_asset_item_types.type_code` with spaces removed |
| `3`     | Next sequence for that location + type across `inv_asset_details.asset_code` and `inv_items.item_code` (`nextAssetCodeSequence()`) |

When a GRN line is completed/accepted, `registerGrnLineAssets()` creates one
asset record (`inv_items` + `inv_asset_details`) per accepted unit, each with
its own consecutive code, linked back to the GRN via `grn_id` / `grn_item_id`.

Inside a transaction, allocation for one `LOCATION/TYPE/` prefix is serialised
on a per-prefix `number_sequences` row (`lockAssetCodePrefix()`), so concurrent
GRN completions queue instead of taking compatible gap locks and deadlocking on
insert. Deadlocks / lock-wait timeouts (`isTransactionConflictException()`) are
never swallowed by the lookup helpers; the GRN form and view run the whole
unit of work through `runWithTransactionConflictRetry()`, which retries the
entire transaction because InnoDB rolls back the whole transaction on a deadlock.

### Asset classification during quote review

The **Property Management Officer** sees an *Asset Classification for Receiving*
panel on the RFQ page (`rfq/view.php` → `rfq/set_asset_item_types.php`) where
each request line can be tagged with an asset classification and item type.
This is stored on `procurement_request_items` and pulled into the GRN; it does
not participate in — or block — the quote review/approval workflow for other roles.

Asset item types are mapped to classifications either per type or via a group
default (**Inventory → Asset Item Types**), and the item/GRN forms filter the
item-type list by the selected classification.

Requires migration `migrations/2026_12_10_grn_asset_register_capture.sql`.
Follow it with `migrations/2026_12_11_asset_item_type_fk_constraints.sql`, which
adds `ON DELETE RESTRICT` foreign keys from `procurement_request_items`,
`inv_grn_items` and `inv_asset_details` to `inv_asset_item_types`, so a
referenced item type can never be deleted (the UI usage check is advisory only).

---

## Escalating an Inventory Requisition to Procurement

When a departmental stock requisition cannot be fulfilled from existing inventory:

1. Open the requisition in **Inventory → Requisitions**.
2. Click **Escalate to Procurement** (visible when status is `SUBMITTED` and stock is insufficient).
3. Add escalation notes (optional).
4. The system creates a Draft **procurement_request** and links it via `inv_procurement_escalations`.
5. The requisition status changes to `ESCALATED_TO_PROCUREMENT`.
6. The Procurement Officer receives the draft request and processes it through the standard workflow.

The link between the requisition and the procurement request is visible on both records.

---

## Stock Level Awareness in Procurement

When a procurement request is being created, officers can search inventory stock levels to check whether the item is already in stock before committing to a purchase.

**API:**
```php
// In procurement/add.php — AJAX endpoint example:
$stockHits = ProcurementInventoryBridge::getStockForDescription($pdo, $searchKeyword);
// Returns items matching the keyword with current qty_on_hand
```

This prevents duplicate procurement of items that are already adequately stocked.

---

## Database Links

### `inv_goods_received.procurement_po_id`

Added by migration `020_procurement_inventory_link.sql`.

```sql
ALTER TABLE inv_goods_received
    ADD COLUMN procurement_po_id int(11) DEFAULT NULL,
    ADD CONSTRAINT fk_grn_procurement_po
        FOREIGN KEY (procurement_po_id)
        REFERENCES purchase_orders (po_id)
        ON DELETE SET NULL ON UPDATE CASCADE;
```

- Populated by `ProcurementInventoryBridge::createGrnFromPo()`
- `ON DELETE SET NULL` — if a PO is deleted the GRN is not deleted; the FK is nulled

### `inv_procurement_escalations`

Added by migration `020_procurement_inventory_link.sql`.

```sql
CREATE TABLE inv_procurement_escalations (
    escalation_id         INT AUTO_INCREMENT PRIMARY KEY,
    inv_requisition_id    INT NOT NULL,
    procurement_request_id INT DEFAULT NULL,
    escalated_by          INT NOT NULL,
    escalated_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    escalation_notes      TEXT,
    status                ENUM('OPEN','LINKED','CANCELLED') DEFAULT 'OPEN',
    resolved_at           TIMESTAMP DEFAULT NULL,
    FOREIGN KEY (inv_requisition_id) REFERENCES inv_requisitions(requisition_id),
    FOREIGN KEY (procurement_request_id) REFERENCES procurement_requests(request_id)
);
```

---

## Service Layer Reference

**File:** `services/ProcurementInventoryBridge.php`

### `getPOForGrn(PDO $pdo, int $poId): ?array`

Returns PO header and line items for use in the GRN pre-fill form.

### `createGrnFromPo(PDO $pdo, int $poId, int $receivingLocationId, int $receivedByUserId): int`

Creates a Draft GRN populated from the given PO. Returns the `grn_id`.
Throws `RuntimeException` if the PO is not found or has no line items.

### `getStockForDescription(PDO $pdo, string $keyword): array`

Searches inventory for items matching `$keyword`. Returns up to 10 rows with `qty_on_hand` and `reorder_level`.

### `getGrnsForPo(PDO $pdo, int $poId): array`

Returns all GRNs linked to the given PO via `procurement_po_id`.

### `escalateRequisition(PDO $pdo, int $invRequisitionId, int $requestingBranchId, int $createdByUserId, string $notes = ''): int`

Escalates an inventory requisition to a procurement request. Returns the `escalation_id`.

### `getProcurementForEscalation(PDO $pdo, int $invRequisitionId): ?array`

Returns the linked procurement request for an escalated requisition.
