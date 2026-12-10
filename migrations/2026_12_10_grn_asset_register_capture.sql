-- ============================================================================
-- Migration 2026_12_10: GRN Asset Register Capture
-- ============================================================================
-- Purpose:
--   1. Link asset item type groups / types to the approved Asset
--      Classifications (asset_types) so item-type pickers can be filtered
--      by classification.
--   2. Let the Property Management Officer tag procurement request items with
--      an asset classification / asset item type during quote review so the
--      GRN can pull it when goods are received.
--   3. Capture Asset Register Details on each GRN line and link the GRN back
--      to the originating procurement request / RFQ / vendor.
--   4. Auto-generated asset codes (LOCATION/TYPE/SEQ, e.g. GC.7B/OM34/3) are
--      stored on inv_asset_details with the GRN line that created them.
--   5. Category / subcategory are no longer captured when adding inventory
--      items, so inv_items.category_id becomes optional.
-- ============================================================================

SET FOREIGN_KEY_CHECKS = 0;

-- ─── 1. Asset item types ↔ Asset classifications ─────────────────────────────

ALTER TABLE `inv_asset_item_type_groups`
  ADD COLUMN IF NOT EXISTS `asset_type_id` int(11) DEFAULT NULL
    COMMENT 'Default classification (asset_types) for types in this group'
    AFTER `description`,
  ADD KEY IF NOT EXISTS `idx_aitg_asset_type` (`asset_type_id`);

ALTER TABLE `inv_asset_item_types`
  ADD COLUMN IF NOT EXISTS `asset_type_id` int(11) DEFAULT NULL
    COMMENT 'Classification override; NULL inherits the group default'
    AFTER `description`,
  ADD KEY IF NOT EXISTS `idx_ait_asset_type` (`asset_type_id`);

UPDATE `inv_asset_item_type_groups` g
  JOIN `asset_types` at ON at.type_code = 'FURNITURE_FIXTURES'
   SET g.asset_type_id = at.asset_type_id
 WHERE g.group_code = 'OF' AND g.asset_type_id IS NULL;

UPDATE `inv_asset_item_type_groups` g
  JOIN `asset_types` at ON at.type_code = 'COMPUTER_ELECTRONIC'
   SET g.asset_type_id = at.asset_type_id
 WHERE g.group_code = 'OM' AND g.asset_type_id IS NULL;

UPDATE `inv_asset_item_type_groups` g
  JOIN `asset_types` at ON at.type_code = 'MACHINERY_EQUIPMENT'
   SET g.asset_type_id = at.asset_type_id
 WHERE g.group_code IN ('E', 'ITEM') AND g.asset_type_id IS NULL;

-- ─── 2. PMO asset tagging on procurement request items ───────────────────────

ALTER TABLE `procurement_request_items`
  ADD COLUMN IF NOT EXISTS `asset_type_id`      int(11)  DEFAULT NULL COMMENT 'Asset classification set by Property Management during quote review',
  ADD COLUMN IF NOT EXISTS `asset_item_type_id` int(11)  DEFAULT NULL COMMENT 'Asset item type set by Property Management during quote review',
  ADD COLUMN IF NOT EXISTS `asset_type_set_by`  int(11)  DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `asset_type_set_at`  datetime DEFAULT NULL,
  ADD KEY IF NOT EXISTS `idx_pri_asset_item_type` (`asset_item_type_id`);

-- ─── 3. GRN header links back to procurement ─────────────────────────────────

ALTER TABLE `inv_goods_received`
  ADD COLUMN IF NOT EXISTS `procurement_request_id` int(11) DEFAULT NULL COMMENT 'FK → procurement_requests.request_id',
  ADD COLUMN IF NOT EXISTS `rfq_id`                 int(11) DEFAULT NULL COMMENT 'FK → rfqs.rfq_id',
  ADD KEY IF NOT EXISTS `idx_grn_request` (`procurement_request_id`);

-- ─── 4. GRN line asset register capture ──────────────────────────────────────

ALTER TABLE `inv_grn_items`
  MODIFY COLUMN `item_id` int(11) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `po_item_id`            int(11)       DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `request_item_id`       int(11)       DEFAULT NULL COMMENT 'FK → procurement_request_items.item_id',
  ADD COLUMN IF NOT EXISTS `line_description`      varchar(255)  DEFAULT NULL COMMENT 'PO / request description when no catalogue item matched',
  ADD COLUMN IF NOT EXISTS `register_as_asset`     tinyint(1)    NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS `asset_type_id`         int(11)       DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `asset_item_type_id`    int(11)       DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `asset_code`            varchar(50)   DEFAULT NULL COMMENT 'First asset code assigned to this line',
  ADD COLUMN IF NOT EXISTS `ar_condition`          varchar(100)  DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `ar_asset_status`       varchar(100)  DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `ar_custodian`          varchar(150)  DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `ar_custodian_role`     varchar(150)  DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `ar_secondary_custodian` varchar(150) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `ar_site`               varchar(150)  DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `ar_building`           varchar(150)  DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `ar_floor_room`         varchar(150)  DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `ar_address`            varchar(255)  DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `ar_location_id`        int(11)       DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `ar_warranty_provider`  varchar(150)  DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `ar_warranty_start_date` date         DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `ar_warranty_end_date`  date          DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `ar_warranty_period`    varchar(100)  DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `ar_warranty_reference` varchar(150)  DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `ar_warranty_status`    varchar(50)   DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `assets_registered_at`  datetime      DEFAULT NULL COMMENT 'Set once asset register records were created from this line';

-- ─── 5. Asset register provenance ────────────────────────────────────────────

ALTER TABLE `inv_asset_details`
  ADD COLUMN IF NOT EXISTS `asset_item_type_id` int(11) DEFAULT NULL COMMENT 'FK → inv_asset_item_types.item_type_id',
  ADD COLUMN IF NOT EXISTS `grn_id`             int(11) DEFAULT NULL COMMENT 'GRN that registered this asset',
  ADD COLUMN IF NOT EXISTS `grn_item_id`        int(11) DEFAULT NULL COMMENT 'GRN line that registered this asset',
  ADD COLUMN IF NOT EXISTS `source_item_id`     int(11) DEFAULT NULL COMMENT 'Catalogue inv_items row the asset was received against',
  ADD KEY IF NOT EXISTS `idx_asset_grn` (`grn_id`),
  ADD KEY IF NOT EXISTS `idx_asset_item_type` (`asset_item_type_id`);

-- ─── 6. Category / subcategory optional when adding items ────────────────────

ALTER TABLE `inv_items`
  MODIFY COLUMN `category_id` int(11) DEFAULT NULL;

SET FOREIGN_KEY_CHECKS = 1;

-- ─── 7. Verification ─────────────────────────────────────────────────────────
SELECT g.group_code, at.type_name AS classification
  FROM inv_asset_item_type_groups g
  LEFT JOIN asset_types at ON at.asset_type_id = g.asset_type_id
 ORDER BY g.sort_order;
