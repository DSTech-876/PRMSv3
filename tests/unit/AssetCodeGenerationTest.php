<?php

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/services/InventoryService.php';

/**
 * Asset code generation for GRN receiving: LOCATION/TYPE/SEQ (e.g. GC.7B/OM34/3)
 * where SEQ is the next number for that location + asset item type across the
 * asset register and catalogue, plus the per-unit registration helper.
 */
final class AssetCodeGenerationTest extends PHPUnit\Framework\TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->pdo->exec("CREATE TABLE inv_items (
            item_id INTEGER PRIMARY KEY AUTOINCREMENT,
            item_code TEXT UNIQUE,
            item_name TEXT,
            description TEXT,
            category_id INTEGER NULL,
            subcategory_id INTEGER NULL,
            uom_id INTEGER,
            manufacturer TEXT,
            model TEXT,
            serial_number_flag INTEGER DEFAULT 0,
            item_status TEXT,
            item_domain TEXT,
            asset_type_id INTEGER NULL,
            asset_item_type_id INTEGER NULL,
            created_by INTEGER NULL
        )");
        $this->pdo->exec("CREATE TABLE inv_asset_details (
            asset_detail_id INTEGER PRIMARY KEY AUTOINCREMENT,
            item_id INTEGER UNIQUE,
            asset_code TEXT UNIQUE,
            serial_number TEXT, acquired_date TEXT, purchase_cost REAL,
            asset_condition TEXT, asset_status TEXT, custodian_name TEXT, custodian_role TEXT, secondary_custodian TEXT,
            site TEXT, building TEXT, floor_room TEXT, address TEXT, location_id INTEGER,
            warranty_provider TEXT, warranty_start_date TEXT, warranty_end_date TEXT, warranty_period TEXT,
            warranty_reference TEXT, warranty_status TEXT,
            asset_item_type_id INTEGER, grn_id INTEGER, grn_item_id INTEGER, source_item_id INTEGER
        )");
        $this->pdo->exec("CREATE TABLE inv_units_of_measure (uom_id INTEGER PRIMARY KEY, uom_code TEXT)");
        $this->pdo->exec("INSERT INTO inv_units_of_measure VALUES (1, 'EA')");
    }

    public function testFirstCodeForLocationAndTypeStartsAtOne(): void
    {
        $this->assertSame('GC.7B/OM34/1', generateAssetCode($this->pdo, 'GC.7B', 'OM 34'));
    }

    public function testSequenceContinuesFromHighestExistingSuffixAcrossRegisterAndCatalogue(): void
    {
        $this->pdo->exec("INSERT INTO inv_asset_details (item_id, asset_code) VALUES (1, 'GC.7B/OM34/2')");
        $this->pdo->exec("INSERT INTO inv_items (item_code, item_name) VALUES ('GC.7B/OM34/7', 'Laptop')");
        // Different type / location must not influence the sequence
        $this->pdo->exec("INSERT INTO inv_asset_details (item_id, asset_code) VALUES (2, 'GC.7B/OM3/40')");
        $this->pdo->exec("INSERT INTO inv_asset_details (item_id, asset_code) VALUES (3, 'GC.10A/OM34/99')");

        $this->assertSame(8, nextAssetCodeSequence($this->pdo, 'GC.7B', 'OM 34'));
        $this->assertSame('GC.7B/OM34/8', generateAssetCode($this->pdo, 'GC.7B', 'OM34'));
        $this->assertSame('GC.7B/OM34/10', generateAssetCode($this->pdo, 'GC.7B', 'OM 34', 2));
        $this->assertSame('GC.7B/OM3/41', generateAssetCode($this->pdo, 'GC.7B', 'OM 3'));
    }

    public function testRegisterAssetClonesCatalogueItemAndAssignsConsecutiveCodes(): void
    {
        $this->pdo->exec("INSERT INTO inv_items (item_code, item_name, manufacturer, uom_id, item_status, item_domain, asset_type_id)
                          VALUES ('ITM-001', 'DELL LAPTOP', 'Dell', 1, 'ACTIVE', 'ASSET', 6)");
        $catalogueId = (int) $this->pdo->lastInsertId();

        $base = [
            'location_code' => 'GC.7B', 'type_code' => 'OM 34', 'asset_item_type_id' => 34,
            'acquired_date' => '2026-12-10', 'purchase_cost' => 1500.5, 'condition' => 'New',
            'asset_status' => 'Active', 'custodian' => 'IT Unit', 'location_id' => 3, 'grn_id' => 9, 'grn_item_id' => 21,
        ];

        [$id1, $code1] = registerAssetFromGrnLine($this->pdo, $catalogueId, $base + ['asset_code' => 'GC.7B/OM34/5', 'serial_number' => 'SN-1'], 1);
        [$id2, $code2] = registerAssetFromGrnLine($this->pdo, $catalogueId, $base, 1);
        // A user-supplied code that is already taken falls back to the next free one
        [, $code3] = registerAssetFromGrnLine($this->pdo, $catalogueId, $base + ['asset_code' => 'GC.7B/OM34/5'], 1);

        $this->assertSame('GC.7B/OM34/5', $code1);
        $this->assertSame('GC.7B/OM34/6', $code2);
        $this->assertSame('GC.7B/OM34/7', $code3);
        $this->assertNotSame($id1, $id2);

        $asset = $this->pdo->query("SELECT * FROM inv_items WHERE item_id = $id1")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('GC.7B/OM34/5', $asset['item_code']);
        $this->assertSame('DELL LAPTOP', $asset['item_name']);
        $this->assertSame('Dell', $asset['manufacturer']);
        $this->assertSame('ASSET', $asset['item_domain']);
        $this->assertSame(6, (int) $asset['asset_type_id']);
        $this->assertSame(34, (int) $asset['asset_item_type_id']);

        $detail = $this->pdo->query("SELECT * FROM inv_asset_details WHERE item_id = $id1")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('SN-1', $detail['serial_number']);
        $this->assertSame('2026-12-10', $detail['acquired_date']);
        $this->assertEquals(1500.5, (float) $detail['purchase_cost']);
        $this->assertSame('IT Unit', $detail['custodian_name']);
        $this->assertSame(9, (int) $detail['grn_id']);
        $this->assertSame(21, (int) $detail['grn_item_id']);
        $this->assertSame($catalogueId, (int) $detail['source_item_id']);
    }

    public function testRegisterAssetWithoutCatalogueItemUsesLineDescription(): void
    {
        [$id, $code] = registerAssetFromGrnLine($this->pdo, null, [
            'location_code' => 'GC.10A', 'type_code' => 'OF 12', 'asset_item_type_id' => 12,
            'item_name' => 'Executive Desk', 'acquired_date' => '2026-12-10',
        ], 1);

        $this->assertSame('GC.10A/OF12/1', $code);
        $row = $this->pdo->query("SELECT item_name, uom_id, item_domain FROM inv_items WHERE item_id = $id")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('Executive Desk', $row['item_name']);
        $this->assertSame(1, (int) $row['uom_id']);
        $this->assertSame('ASSET', $row['item_domain']);
    }

    public function testLikeWildcardsInPrefixAreEscaped(): void
    {
        // A location code containing '_' must not match other single characters
        $this->pdo->exec("INSERT INTO inv_asset_details (item_id, asset_code) VALUES (1, 'GCX7/OM34/9')");
        $this->pdo->exec("INSERT INTO inv_asset_details (item_id, asset_code) VALUES (2, 'GC_7/OM34/2')");

        $this->assertSame(3, nextAssetCodeSequence($this->pdo, 'GC_7', 'OM 34'));
        $this->assertSame(10, nextAssetCodeSequence($this->pdo, 'GCX7', 'OM 34'));
    }

    public function testSequenceLookupToleratesMissingTableButRethrowsLockConflicts(): void
    {
        // Pre-migration schema (no inv_asset_details) is skipped silently
        $this->pdo->exec("DROP TABLE inv_asset_details");
        $this->pdo->exec("INSERT INTO inv_items (item_code, item_name) VALUES ('GC.7B/OM34/4', 'Laptop')");
        $this->assertSame(5, nextAssetCodeSequence($this->pdo, 'GC.7B', 'OM 34'));
        $this->assertFalse(assetCodeExists($this->pdo, 'GC.7B/OM34/9'));

        // A deadlock / lock-wait failure means InnoDB rolled the transaction
        // back; it must surface so the caller aborts instead of allocating.
        $this->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [DeadlockingStatement::class]);
        try {
            nextAssetCodeSequence($this->pdo, 'GC.7B', 'OM 34');
            $this->fail('Expected the deadlock to propagate from nextAssetCodeSequence()');
        } catch (PDOException $e) {
            $this->assertSame('40001', (string) $e->getCode());
        }
        try {
            assetCodeExists($this->pdo, 'GC.7B/OM34/9');
            $this->fail('Expected the deadlock to propagate from assetCodeExists()');
        } catch (PDOException $e) {
            $this->assertSame('40001', (string) $e->getCode());
        }
    }

    public function testTransactionConflictDetection(): void
    {
        $deadlock = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
        $deadlock->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];
        $this->assertTrue(isTransactionConflictException($deadlock));

        $timeout = new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
        $timeout->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
        $this->assertTrue(isTransactionConflictException($timeout));

        $duplicate = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'GC.7B/OM34/1'");
        $duplicate->errorInfo = ['23000', 1062, 'Duplicate entry'];
        $this->assertFalse(isTransactionConflictException($duplicate));
        $this->assertFalse(isTransactionConflictException(new PDOException('SQLSTATE[42S02]: Base table or view not found: 1146')));
    }

    public function testConflictRetryRerunsWholeUnitOfWorkAndRollsBackOtherFailures(): void
    {
        $calls = 0;
        $result = runWithTransactionConflictRetry($this->pdo, function (PDO $pdo) use (&$calls): string {
            $calls++;
            $pdo->exec("INSERT INTO inv_items (item_code, item_name) VALUES ('ATTEMPT-$calls', 'x')");
            if ($calls === 1) {
                $e = new PDOException('SQLSTATE[40001]: 1213 Deadlock found when trying to get lock');
                $e->errorInfo = ['40001', 1213, 'Deadlock found'];
                throw $e;
            }
            return 'done';
        });
        $this->assertSame('done', $result);
        $this->assertSame(2, $calls);
        $this->assertFalse($this->pdo->inTransaction());
        // Only the successful attempt's writes survive
        $this->assertSame(['ATTEMPT-2'], $this->pdo->query("SELECT item_code FROM inv_items")->fetchAll(PDO::FETCH_COLUMN));

        try {
            runWithTransactionConflictRetry($this->pdo, function (PDO $pdo): void {
                $pdo->exec("INSERT INTO inv_items (item_code, item_name) VALUES ('ROLLED-BACK', 'x')");
                throw new Exception('Validation failed');
            });
            $this->fail('Non-conflict exceptions must propagate');
        } catch (Exception $e) {
            $this->assertSame('Validation failed', $e->getMessage());
        }
        $this->assertFalse($this->pdo->inTransaction());
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM inv_items")->fetchColumn());
    }

    public function testRegistrationRetriesWithFreshSequenceOnDuplicateKey(): void
    {
        // Simulate a concurrent registration committing the chosen code just
        // before our insert runs, so the insert hits the unique key.
        $this->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RacingInsertStatement::class]);
        RacingInsertStatement::$pdo = $this->pdo;
        RacingInsertStatement::$raced = false;

        [, $code] = registerAssetFromGrnLine($this->pdo, null, [
            'location_code' => 'GC.7B', 'type_code' => 'OM 34', 'asset_item_type_id' => 34, 'item_name' => 'Laptop',
        ], 1);

        $this->assertTrue(RacingInsertStatement::$raced);
        $this->assertSame('GC.7B/OM34/2', $code);
        $this->assertSame(['GC.7B/OM34/1', 'GC.7B/OM34/2'], $this->pdo->query("SELECT item_code FROM inv_items ORDER BY item_code")->fetchAll(PDO::FETCH_COLUMN));
    }

    private function createGrnTables(): void
    {
        $this->pdo->exec("CREATE TABLE inv_grn_items (grn_item_id INTEGER PRIMARY KEY, grn_id INTEGER, item_id INTEGER NULL,
            line_description TEXT, quantity_received REAL, quantity_accepted REAL DEFAULT 0, unit_cost REAL DEFAULT 0,
            condition_on_receipt TEXT DEFAULT 'GOOD', register_as_asset INTEGER DEFAULT 0, asset_type_id INTEGER NULL,
            asset_item_type_id INTEGER NULL, asset_code TEXT NULL, ar_condition TEXT, ar_asset_status TEXT, ar_custodian TEXT,
            ar_custodian_role TEXT, ar_secondary_custodian TEXT, ar_site TEXT, ar_building TEXT, ar_floor_room TEXT, ar_address TEXT,
            ar_location_id INTEGER NULL, ar_warranty_provider TEXT, ar_warranty_start_date TEXT, ar_warranty_end_date TEXT,
            ar_warranty_period TEXT, ar_warranty_reference TEXT, ar_warranty_status TEXT, serial_number TEXT, assets_registered_at TEXT NULL)");
        $this->pdo->exec("CREATE TABLE inv_asset_item_types (item_type_id INTEGER PRIMARY KEY, type_code TEXT)");
        $this->pdo->exec("INSERT INTO inv_asset_item_types VALUES (34, 'OM 34')");
        $this->pdo->exec("CREATE TABLE inv_locations (location_id INTEGER PRIMARY KEY, location_code TEXT, site_campus TEXT, building TEXT, floor TEXT, room_storage_area TEXT)");
        $this->pdo->exec("INSERT INTO inv_locations VALUES (3, 'GC.7B', 'Hope Gardens', 'Block B', '1', 'Lab')");
        $this->pdo->exec("CREATE TABLE system_config (config_key TEXT PRIMARY KEY, config_value TEXT)");
    }

    public function testStaleCallerLineDoesNotRegisterAssetsTwice(): void
    {
        $this->createGrnTables();
        $this->pdo->exec("INSERT INTO inv_grn_items (grn_item_id, grn_id, line_description, quantity_received, unit_cost, register_as_asset, asset_item_type_id)
                          VALUES (21, 9, 'Laptop', 2, 1200, 1, 34)");
        $grn  = ['grn_id' => 9, 'received_date' => '2026-12-10', 'receiving_location_id' => 3, 'supplier_name' => 'Dell'];
        $line = $this->pdo->query("SELECT * FROM inv_grn_items WHERE grn_item_id = 21")->fetch(PDO::FETCH_ASSOC);

        // First request (its own cached copy of the line) registers both units
        $this->assertSame(['GC.7B/OM34/1', 'GC.7B/OM34/2'], registerGrnLineAssets($this->pdo, $grn, $line, 1));
        // Second request still holds the pre-registration copy of the same line
        $this->assertSame([], registerGrnLineAssets($this->pdo, $grn, $line, 1));
        $this->assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM inv_asset_details")->fetchColumn());
    }

    public function testCompletionValidatorSharedRules(): void
    {
        $this->createGrnTables();
        $grn = ['receiving_location_id' => 3];
        $ok  = ['line_description' => 'Laptop', 'item_id' => null, 'quantity_received' => 2, 'unit_cost' => 1200, 'condition_on_receipt' => 'GOOD',
                'register_as_asset' => 1, 'asset_item_type_id' => 34, 'ar_condition' => 'New', 'ar_asset_status' => 'Active', 'ar_custodian' => 'IT'];

        validateGrnLinesForCompletion($this->pdo, $grn, [$ok]);
        // Rejected lines are exempt from asset details; inspection only needs quantities
        validateGrnLinesForCompletion($this->pdo, $grn, [['line_description' => 'Broken', 'quantity_received' => 1, 'condition_on_receipt' => 'REJECTED', 'register_as_asset' => 1]]);
        validateGrnLinesForCompletion($this->pdo, $grn, [['line_description' => 'Pending', 'quantity_received' => 1]], false);

        $cases = [
            'greater than zero'          => ['quantity_received' => 0],
            'Select an inventory item'   => ['register_as_asset' => 0],
            'Asset Item Type is required'=> ['asset_item_type_id' => null],
            'Invalid asset item type'    => ['asset_item_type_id' => 77],
            'Custodian is required'      => ['ar_custodian' => ''],
            'whole-number quantity'      => ['quantity_received' => 1.5],
            'Asset location is required' => ['ar_location_id' => 99],
            'Unit cost'                  => ['unit_cost' => 0],
        ];
        foreach ($cases as $expected => $override) {
            $caught = null;
            try {
                validateGrnLinesForCompletion($this->pdo, $grn, [array_merge($ok, $override)]);
            } catch (Exception $e) {
                $caught = $e;
            }
            // fail() lives outside the try: its AssertionFailedError is an
            // Exception whose message would otherwise satisfy the assertion.
            if ($caught === null) $this->fail("Expected failure: $expected");
            $this->assertStringContainsString($expected, $caught->getMessage());
        }

        // Zero quantity is also rejected when only sending for inspection
        $this->expectExceptionMessage('greater than zero');
        validateGrnLinesForCompletion($this->pdo, $grn, [['line_description' => 'Undelivered', 'quantity_received' => 0]], false);
    }

    public function testClassificationFilterUsesTypeOverrideThenGroupDefault(): void
    {
        $this->pdo->exec("CREATE TABLE inv_asset_item_type_groups (group_id INTEGER PRIMARY KEY, group_code TEXT, group_name TEXT, sort_order INTEGER, is_active INTEGER DEFAULT 1, asset_type_id INTEGER NULL)");
        $this->pdo->exec("CREATE TABLE inv_asset_item_types (item_type_id INTEGER PRIMARY KEY, group_id INTEGER, type_code TEXT, type_name TEXT, description TEXT, sort_order INTEGER, is_active INTEGER DEFAULT 1, asset_type_id INTEGER NULL)");
        $this->pdo->exec("INSERT INTO inv_asset_item_type_groups VALUES (1, 'OM', 'Office Machines', 1, 1, 6), (2, 'OF', 'Office Furniture', 2, 1, 5)");
        $this->pdo->exec("INSERT INTO inv_asset_item_types VALUES
            (1, 1, 'OM 34', 'LAPTOP', NULL, 34, 1, NULL),
            (2, 1, 'OM 40', 'FRIDGE', NULL, 40, 1, 4),
            (3, 2, 'OF 1',  'DESK',   NULL, 1,  1, NULL)");

        $codes = static fn(array $rows) => array_column($rows, 'type_code');

        $this->assertSame(['OM 34'], $codes(getAssetItemTypesForClassification($this->pdo, 6)));
        $this->assertSame(['OM 40'], $codes(getAssetItemTypesForClassification($this->pdo, 4)));
        $this->assertSame(['OF 1'],  $codes(getAssetItemTypesForClassification($this->pdo, 5)));
        $this->assertCount(3, getAssetItemTypesForClassification($this->pdo, null));
    }
}

/** Fails every asset_code / item_code read the way InnoDB reports a deadlock. */
final class DeadlockingStatement extends PDOStatement
{
    protected function __construct() {}

    public function execute(?array $params = null): bool
    {
        if (str_contains($this->queryString, 'FROM inv_items') || str_contains($this->queryString, 'FROM inv_asset_details')) {
            $e = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', 40001);
            $e->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];
            throw $e;
        }
        return parent::execute($params);
    }
}

/** Injects a rival row with the same asset code right before the first inv_items insert. */
final class RacingInsertStatement extends PDOStatement
{
    public static ?PDO $pdo = null;
    public static bool $raced = false;

    protected function __construct() {}

    public function execute(?array $params = null): bool
    {
        if (!self::$raced && str_contains($this->queryString, 'INSERT INTO inv_items') && ($params[0] ?? '') === 'GC.7B/OM34/1') {
            self::$raced = true;
            self::$pdo->exec("INSERT INTO inv_items (item_code, item_name) VALUES ('GC.7B/OM34/1', 'Rival')");
            self::$pdo->exec("INSERT INTO inv_asset_details (item_id, asset_code) VALUES (999, 'GC.7B/OM34/1')");
        }
        return parent::execute($params);
    }
}
