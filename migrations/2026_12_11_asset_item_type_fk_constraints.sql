-- ============================================================================
-- Migration: Restrictive foreign keys for asset item type references
-- ============================================================================
-- Purpose:
--   Migration 2026_12_10 added asset_item_type_id to procurement_request_items,
--   inv_grn_items and inv_asset_details without foreign keys. The delete action
--   on /inventory/asset-item-types/list.php therefore relied solely on an
--   application-level usage check, which can race with concurrent writers
--   (e.g. RFQ asset tagging) and leave dangling type IDs.
--
--   This adds ON DELETE RESTRICT constraints so the database itself refuses to
--   delete a type that is still referenced. inv_items already has
--   fk_items_asset_item_type (2026_07_24).
--
--   Dangling references that already exist are cleared to NULL first so the
--   constraints can be added.
-- Date: 2026-12-11
-- ============================================================================

-- ─── 1. Clear dangling references ────────────────────────────────────────────

UPDATE `procurement_request_items` pri
  LEFT JOIN `inv_asset_item_types` ait ON ait.item_type_id = pri.asset_item_type_id
   SET pri.asset_item_type_id = NULL
 WHERE pri.asset_item_type_id IS NOT NULL AND ait.item_type_id IS NULL;

UPDATE `inv_grn_items` gi
  LEFT JOIN `inv_asset_item_types` ait ON ait.item_type_id = gi.asset_item_type_id
   SET gi.asset_item_type_id = NULL
 WHERE gi.asset_item_type_id IS NOT NULL AND ait.item_type_id IS NULL;

UPDATE `inv_asset_details` ad
  LEFT JOIN `inv_asset_item_types` ait ON ait.item_type_id = ad.asset_item_type_id
   SET ad.asset_item_type_id = NULL
 WHERE ad.asset_item_type_id IS NOT NULL AND ait.item_type_id IS NULL;

-- ─── 2. Add restrictive foreign keys ─────────────────────────────────────────

ALTER TABLE `procurement_request_items`
  ADD CONSTRAINT IF NOT EXISTS `fk_pri_asset_item_type`
    FOREIGN KEY (`asset_item_type_id`) REFERENCES `inv_asset_item_types` (`item_type_id`)
    ON DELETE RESTRICT ON UPDATE CASCADE;

ALTER TABLE `inv_grn_items`
  ADD CONSTRAINT IF NOT EXISTS `fk_grn_items_asset_item_type`
    FOREIGN KEY (`asset_item_type_id`) REFERENCES `inv_asset_item_types` (`item_type_id`)
    ON DELETE RESTRICT ON UPDATE CASCADE;

ALTER TABLE `inv_asset_details`
  ADD CONSTRAINT IF NOT EXISTS `fk_asset_details_asset_item_type`
    FOREIGN KEY (`asset_item_type_id`) REFERENCES `inv_asset_item_types` (`item_type_id`)
    ON DELETE RESTRICT ON UPDATE CASCADE;

-- ─── Verification ────────────────────────────────────────────────────────────
-- SELECT TABLE_NAME, CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS
--  WHERE CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'inv_asset_item_types';
