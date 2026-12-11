-- ============================================================================
-- Migration: Asset item type edit/delete permissions
-- ============================================================================
-- Purpose:
--   Add explicit permissions for editing and deleting asset item type groups
--   and types on /inventory/asset-item-types/list.php. Viewing/adding remains
--   governed by manage_inventory_items. Admin / SuperAdmin always pass.
-- Date: 2026-12-11
-- ============================================================================

INSERT INTO `permissions` (`name`, `description`) VALUES
('edit_asset_item_types',   'Edit asset item type groups and types (codes, names, descriptions)'),
('delete_asset_item_types', 'Permanently delete unused asset item type groups and types')
ON DUPLICATE KEY UPDATE `description` = VALUES(`description`);

INSERT INTO `page_permissions` (`page_path`, `page_title`, `permission_name`, `module`, `is_active`) VALUES
('/inventory/asset-item-types/list.php', 'Asset Item Types', 'manage_inventory_items', 'Inventory', 1)
ON DUPLICATE KEY UPDATE
    `page_title` = VALUES(`page_title`),
    `permission_name` = VALUES(`permission_name`),
    `module` = VALUES(`module`),
    `is_active` = VALUES(`is_active`);
