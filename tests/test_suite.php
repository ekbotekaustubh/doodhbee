<?php
declare(strict_types=1);

if (!defined('DOODHBEE_TEST_RUNNER')) {
    define('DOODHBEE_TEST_RUNNER', true);
}

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Database;
use App\Enums\DeliveryShift;
use App\Enums\DeliveryStatus;
use App\Services\BillingService;
use App\Services\DeliveryService;
use App\Services\QuotaService;

echo "========================================================\n";
echo "   DOODHBEE MULTI-TENANT SAAS AUTOMATED TEST SUITE    \n";
echo "========================================================\n\n";

$db = Database::getInstance();
$deliveryService = new DeliveryService();
$billingService = new BillingService();
$quotaService = new QuotaService();

$passed = 0;
$failed = 0;

function runTest(string $name, callable $testFn, int &$passed, int &$failed): void
{
    echo "• Running: {$name}... ";
    try {
        $testFn();
        echo "[\033[32mPASS\033[0m]\n";
        $passed++;
    } catch (\Throwable $e) {
        echo "[\033[31mFAIL\033[0m]\n";
        echo "  Error: " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine() . "\n";
        $failed++;
    }
}

// TEST 1: Tenant Data Isolation
runTest("Tenancy Data Isolation (Tenant 1 vs Tenant 2)", function() use ($db, $deliveryService, $billingService) {
    // Tenant 1 has 6 customers, Tenant 2 has 4 customers
    $t1Customers = $db->fetchAll("SELECT id FROM customers WHERE tenant_id = 1");
    $t2Customers = $db->fetchAll("SELECT id FROM customers WHERE tenant_id = 2");

    if (count($t1Customers) === 0 || count($t2Customers) === 0) {
        throw new \Exception("Customers missing for tenants");
    }

    $t1Ids = array_column($t1Customers, 'id');
    $t2Ids = array_column($t2Customers, 'id');

    // No overlap in customer IDs
    $overlap = array_intersect($t1Ids, $t2Ids);
    if (!empty($overlap)) {
        throw new \Exception("Data isolation breach: Customer IDs overlap between tenants!");
    }

    // Invoices isolation
    $t1Invoices = $db->fetchAll("SELECT id FROM invoices WHERE tenant_id = 1");
    $t2Invoices = $db->fetchAll("SELECT id FROM invoices WHERE tenant_id = 2");
    $invOverlap = array_intersect(array_column($t1Invoices, 'id'), array_column($t2Invoices, 'id'));
    if (!empty($invOverlap)) {
        throw new \Exception("Data isolation breach: Invoices overlap between tenants!");
    }

    // Service-level Tenant Isolation Guards:
    // 1. DeliveryService: Tenant 1 cannot record delivery for Tenant 2's customer
    $caughtDeliveryLeak = false;
    try {
        $deliveryService->recordDelivery(1, $t2Ids[0], date('Y-m-d'), 'morning', DeliveryStatus::Delivered->value, 2.0);
    } catch (\InvalidArgumentException $e) {
        $caughtDeliveryLeak = true;
    }
    if (!$caughtDeliveryLeak) {
        throw new \Exception("Data isolation breach: Tenant 1 was able to record delivery for Tenant 2 customer!");
    }

    // 2. BillingService: Tenant 1 cannot calculate or generate invoice for Tenant 2's customer
    $caughtBillingLeak = false;
    try {
        $billingService->calculateCustomerBill(1, $t2Ids[0], (int)date('Y'), (int)date('m'));
    } catch (\InvalidArgumentException $e) {
        $caughtBillingLeak = true;
    }
    if (!$caughtBillingLeak) {
        throw new \Exception("Data isolation breach: Tenant 1 was able to calculate bill for Tenant 2 customer!");
    }

    // 3. ProductService: Tenant 1 cannot subscribe to Tenant 2's product
    $t2Products = $db->fetchAll("SELECT id FROM products WHERE tenant_id = 2");
    if (!empty($t2Products)) {
        $productService = new \App\Services\ProductService();
        $t2ProdId = (int)$t2Products[0]['id'];
        $testCustId = 999999;
        $productService->saveCustomerSubscriptions(1, $testCustId, [
            ['product_id' => $t2ProdId, 'quantity' => 5.0, 'shift' => 'both', 'is_active' => true]
        ]);
        $check = $db->fetchOne("SELECT id FROM customer_subscriptions WHERE tenant_id = 1 AND product_id = ?", [$t2ProdId]);
        $db->execute("DELETE FROM customer_subscriptions WHERE customer_id = ?", [$testCustId]);
        if ($check) {
            throw new \Exception("Data isolation breach: Tenant 1 was able to subscribe customer to Tenant 2's product!");
        }
    }
}, $passed, $failed);

// TEST 2: Core Anti-Error Engine & Zero-Charge Rule
runTest("Zero-Charge Rule: Missed & Leave Days strictly record 0.00L", function() use ($deliveryService) {
    $today = date('Y-m-d');
    
    // Mark delivered with 3.5L
    $del = $deliveryService->recordDelivery(1, 1, $today, 'morning', DeliveryStatus::Delivered->value, 3.5);
    if ((float)$del['quantity'] !== 3.5) {
        throw new \Exception("Expected delivered qty 3.5, got " . $del['quantity']);
    }

    // Mark skipped (even if quantity is provided, must be forced to 0.00)
    $skip = $deliveryService->recordDelivery(1, 1, $today, 'morning', DeliveryStatus::Skipped->value, 3.5);
    if ((float)$skip['quantity'] !== 0.0) {
        throw new \Exception("Zero-charge rule violated on Skipped! Expected 0.00, got " . $skip['quantity']);
    }

    // Mark leave (must be forced to 0.00)
    $leave = $deliveryService->recordDelivery(1, 1, $today, 'morning', DeliveryStatus::Leave->value, 2.0);
    if ((float)$leave['quantity'] !== 0.0) {
        throw new \Exception("Zero-charge rule violated on Leave! Expected 0.00, got " . $leave['quantity']);
    }

    // Restore to default delivered
    $deliveryService->recordDelivery(1, 1, $today, 'morning', DeliveryStatus::Delivered->value, 2.0);
}, $passed, $failed);

// TEST 3: Scheduled Leave Auto-Detection
runTest("Vacation / Leave Auto-Detection in Daily Run-Sheet", function() use ($deliveryService, $db) {
    // Customer 2 (Priya Verma) has a scheduled leave in customer_leaves
    $today = date('Y-m-d');
    $tomorrow = date('Y-m-d', strtotime('+1 day'));

    $db->execute("INSERT INTO customer_leaves (tenant_id, customer_id, start_date, end_date, reason) VALUES (1, 2, ?, ?, 'Out of Town') ON DUPLICATE KEY UPDATE reason = VALUES(reason)", [$today, $tomorrow]);

    $runSheet = $deliveryService->getRunSheet(1, $today, 'morning');
    $found = false;
    foreach ($runSheet['items'] as $item) {
        if ($item['customer_id'] === 2) {
            $found = true;
            if (!$item['is_on_leave']) {
                throw new \Exception("Customer 2 should be detected as is_on_leave = true!");
            }
            break;
        }
    }
    if (!$found) {
        throw new \Exception("Customer 2 not found in run sheet");
    }
}, $passed, $failed);

// TEST 4: Customer Quota Guard & Paywall
runTest("Customer Quota Guard: Free Tier 5-Limit Enforcement", function() use ($quotaService, $db) {
    // Reset Tenant 2 to free tier
    $freePlanId = (int)$db->fetchValue("SELECT id FROM subscription_plans WHERE is_free = 1 LIMIT 1");
    $db->execute("UPDATE tenant_subscriptions SET plan_id = ?, purchased_blocks = 0, max_customers_allowed = 5, billing_cycle = NULL, valid_until = NULL, payment_status = 'free' WHERE tenant_id = 2", [$freePlanId ?: null]);

    $quota = $quotaService->getTenantQuota(2);
    if ($quota['max_allowed'] !== 5) {
        throw new \Exception("Expected max_allowed = 5 on free tier, got " . $quota['max_allowed']);
    }
    if ($quota['active_customers'] !== 4) {
        throw new \Exception("Expected 4 active customers, got " . $quota['active_customers']);
    }
    if (!$quota['can_add']) {
        throw new \Exception("Tenant 2 should be able to add 1 more customer (4/5)");
    }

    // Add 5th customer to fill quota
    $r2 = (int)$db->fetchValue("SELECT id FROM routes WHERE tenant_id = 2 LIMIT 1");
    $db->execute("INSERT INTO customers (tenant_id, route_id, name, phone, address, status) VALUES (2, ?, 'Fifth Test Customer', '9999900005', 'Test Address', 'active')", [$r2]);

    $quotaFull = $quotaService->getTenantQuota(2);
    if ($quotaFull['active_customers'] !== 5 || $quotaFull['can_add'] !== false) {
        throw new \Exception("Quota guard failed! Customer slots should be full (5/5), can_add should be false");
    }

    // Test Upgrade Simulation: purchase 1 block (+100 slots)
    $upgraded = $quotaService->upgradeCapacity(2, 1);
    if ($upgraded['max_allowed'] !== 105 || $upgraded['can_add'] !== true || $upgraded['payment_status'] !== 'active') {
        throw new \Exception("Upgrade capacity failed! Expected 105 max, active payment status.");
    }

    // Clean up test customer and reset
    $db->execute("DELETE FROM customers WHERE tenant_id = 2 AND phone = '9999900005'");
    $db->execute("UPDATE tenant_subscriptions SET plan_id = ?, purchased_blocks = 0, max_customers_allowed = 5, billing_cycle = NULL, valid_until = NULL, payment_status = 'free' WHERE tenant_id = 2", [$freePlanId ?: null]);
}, $passed, $failed);

// TEST 5: Exact 4-Step Invoice Billing Engine Formula
runTest("Billing Engine 4-Step Invoice Calculation Formula", function() use ($billingService) {
    $now = new DateTime('now');
    $prevMonthDate = (clone $now)->modify('-1 month');
    $py = (int)$prevMonthDate->format('Y');
    $pm = (int)$prevMonthDate->format('m');

    $bill = $billingService->calculateCustomerBill(1, 1, $py, $pm);

    // Formula Step 1: Base Milk Subtotal = sum(Product Subtotals) or (Delivered Liters * Customer Rate)
    $expectedSubtotal = !empty($bill['products'])
        ? round((float)array_sum(array_column($bill['products'], 'subtotal')), 2)
        : round($bill['total_units'] * $bill['customer_rate'], 2);
    if (abs($bill['milk_subtotal'] - $expectedSubtotal) > 0.01) {
        throw new \Exception("Step 1 failed! Milk subtotal mismatch");
    }

    // Formula Step 2: Custom Surcharges sum
    $chargesSum = 0.0;
    foreach ($bill['charges'] as $c) {
        $chargesSum += $c['amount'];
    }
    if (abs($bill['additional_charges_total'] - round($chargesSum, 2)) > 0.01) {
        throw new \Exception("Step 2 failed! Additional charges sum mismatch");
    }

    // Formula Step 3: Tax Amount = (Base Subtotal + Taxable Charges) * (Tax% / 100)
    $taxableBase = $bill['milk_subtotal'];
    foreach ($bill['charges'] as $c) {
        if ($c['is_taxable']) {
            $taxableBase += $c['amount'];
        }
    }
    $expectedTax = round($taxableBase * ($bill['tax_percentage'] / 100), 2);
    if (abs($bill['tax_amount'] - $expectedTax) > 0.01) {
        throw new \Exception("Step 3 failed! Tax amount mismatch");
    }

    // Formula Step 4: Total Payable = Base + Charges + Tax + Prev Balance - Payments
    $expectedFinal = round($bill['milk_subtotal'] + $bill['additional_charges_total'] + $bill['tax_amount'] + $bill['previous_balance'] - $bill['payments_received'], 2);
    if (abs($bill['final_amount'] - $expectedFinal) > 0.01) {
        throw new \Exception("Step 4 failed! Final payable amount mismatch");
    }
}, $passed, $failed);

// TEST 6: Super Admin Global SaaS Configuration
runTest("Super Admin Global Platform Settings (system_settings)", function() use ($quotaService, $db) {
    $sys = $quotaService->getSystemSettings();
    if (!isset($sys['free_customer_limit'], $sys['paid_tier_unit_size'], $sys['paid_tier_unit_price'])) {
        throw new \Exception("System settings missing core tier parameters!");
    }
}, $passed, $failed);

// TEST 7: Customer Milk Type Multiselect (Cow, Buffalo, and Both)
runTest("Customer Milk Type Multiselect: Cow Milk, Buffalo Milk, and Both", function() use ($db) {
    // 1. Verify Enum
    if (\App\Enums\MilkType::Cow->value !== 'cow' || \App\Enums\MilkType::Buffalo->value !== 'buffalo') {
        throw new \Exception("MilkType enum values mismatch");
    }

    // 2. Insert customer with Cow milk only
    $r1 = (int)$db->fetchValue("SELECT id FROM routes WHERE tenant_id = 1 LIMIT 1");
    $db->execute("INSERT INTO customers (tenant_id, route_id, name, phone, address, milk_types, status) 
                  VALUES (1, ?, 'Test Cow Only', '9999911111', 'Block A', 'cow', 'active')", [$r1]);
    $c1 = $db->fetchOne("SELECT * FROM customers WHERE phone = '9999911111'");
    if (!$c1 || $c1['milk_types'] !== 'cow') {
        throw new \Exception("Expected milk_types 'cow', got: " . ($c1['milk_types'] ?? 'null'));
    }
    $types1 = parseMilkTypes($c1['milk_types']);
    if ($types1 !== ['cow']) {
        throw new \Exception("parseMilkTypes mismatch for cow: " . json_encode($types1));
    }

    // 3. Insert customer with Buffalo milk only
    $db->execute("INSERT INTO customers (tenant_id, route_id, name, phone, address, milk_types, status) 
                  VALUES (1, ?, 'Test Buffalo Only', '9999922222', 'Block B', 'buffalo', 'active')", [$r1]);
    $c2 = $db->fetchOne("SELECT * FROM customers WHERE phone = '9999922222'");
    if (!$c2 || $c2['milk_types'] !== 'buffalo') {
        throw new \Exception("Expected milk_types 'buffalo', got: " . ($c2['milk_types'] ?? 'null'));
    }
    $types2 = parseMilkTypes($c2['milk_types']);
    if ($types2 !== ['buffalo']) {
        throw new \Exception("parseMilkTypes mismatch for buffalo: " . json_encode($types2));
    }

    // 4. Insert customer with BOTH Cow and Buffalo (Multiselect)
    $db->execute("INSERT INTO customers (tenant_id, route_id, name, phone, address, milk_types, status) 
                  VALUES (1, ?, 'Test Both Milks', '9999933333', 'Block C', 'cow,buffalo', 'active')", [$r1]);
    $c3 = $db->fetchOne("SELECT * FROM customers WHERE phone = '9999933333'");
    if (!$c3 || $c3['milk_types'] !== 'cow,buffalo') {
        throw new \Exception("Expected milk_types 'cow,buffalo', got: " . ($c3['milk_types'] ?? 'null'));
    }
    $types3 = parseMilkTypes($c3['milk_types']);
    if (count($types3) !== 2 || !in_array('cow', $types3) || !in_array('buffalo', $types3)) {
        throw new \Exception("parseMilkTypes mismatch for both: " . json_encode($types3));
    }

    // 5. Update customer from single milk to both milks
    $db->execute("UPDATE customers SET milk_types = ? WHERE id = ?", ['cow,buffalo', $c1['id']]);
    $c1Updated = $db->fetchOne("SELECT * FROM customers WHERE id = ?", [$c1['id']]);
    if ($c1Updated['milk_types'] !== 'cow,buffalo') {
        throw new \Exception("Updating customer milk types failed!");
    }

    // Clean up test rows
    $db->execute("DELETE FROM customers WHERE phone IN ('9999911111', '9999922222', '9999933333')");
}, $passed, $failed);

// TEST 8: Delivery Calendar Matrix & Milk Type on Invoices
runTest("Delivery Calendar Matrix & Milk Type on Invoices", function() use ($db, $billingService) {
    // 1. Check helper milk text formatting
    if (formatMilkTypeText('cow') !== 'Cow Milk') {
        throw new \Exception("formatMilkTypeText('cow') failed");
    }
    if (formatMilkTypeText('buffalo') !== 'Buffalo Milk') {
        throw new \Exception("formatMilkTypeText('buffalo') failed");
    }
    if (formatMilkTypeText('cow,buffalo') !== 'Cow Milk & Buffalo Milk') {
        throw new \Exception("formatMilkTypeText('cow,buffalo') failed: " . formatMilkTypeText('cow,buffalo'));
    }

    // 2. Test buildCalendarMatrix for October (31 days)
    $sampleItemized = [
        ['date' => '2026-10-01', 'shift' => 'morning', 'status' => 'delivered', 'quantity' => 2.0, 'notes' => ''],
        ['date' => '2026-10-02', 'shift' => 'morning', 'status' => 'skipped', 'quantity' => 0.0, 'notes' => 'Door locked'],
        ['date' => '2026-10-03', 'shift' => 'morning', 'status' => 'leave', 'quantity' => 0.0, 'notes' => 'Out of town'],
        ['date' => '2026-10-04', 'shift' => 'morning', 'status' => 'delivered', 'quantity' => 1.5, 'notes' => ''],
        ['date' => '2026-10-04', 'shift' => 'evening', 'status' => 'delivered', 'quantity' => 1.0, 'notes' => ''],
    ];

    $matrixData = buildCalendarMatrix([
        'itemized_deliveries' => $sampleItemized,
        'days_in_month' => 31,
    ], 2026, 10);

    if ($matrixData['days_in_month'] !== 31) {
        throw new \Exception("Expected 31 days in October, got " . $matrixData['days_in_month']);
    }
    if (count($matrixData['matrix']) !== 31) {
        throw new \Exception("Expected 31 matrix cells, got " . count($matrixData['matrix']));
    }

    // Oct 1 was Thursday (day_of_week = 4)
    if ($matrixData['first_day_of_week'] !== 4) {
        throw new \Exception("Expected first day of week 4 (Thu), got " . $matrixData['first_day_of_week']);
    }

    // Day 1: Delivered 2.0L
    $day1 = $matrixData['matrix'][1];
    if ($day1['status'] !== 'delivered' || (float)$day1['quantity'] !== 2.0) {
        throw new \Exception("Day 1 mismatch: status={$day1['status']}, qty={$day1['quantity']}");
    }

    // Day 2: Skipped 0.0L
    $day2 = $matrixData['matrix'][2];
    if ($day2['status'] !== 'skipped' || (float)$day2['quantity'] !== 0.0) {
        throw new \Exception("Day 2 mismatch: status={$day2['status']}, qty={$day2['quantity']}");
    }

    // Day 3: Leave 0.0L
    $day3 = $matrixData['matrix'][3];
    if ($day3['status'] !== 'leave' || (float)$day3['quantity'] !== 0.0) {
        throw new \Exception("Day 3 mismatch: status={$day3['status']}, qty={$day3['quantity']}");
    }

    // Day 4: Morning 1.5L + Evening 1.0L = 2.5L delivered
    $day4 = $matrixData['matrix'][4];
    if ($day4['status'] !== 'delivered' || (float)$day4['quantity'] !== 2.5) {
        throw new \Exception("Day 4 multi-shift mismatch: status={$day4['status']}, qty={$day4['quantity']}");
    }

    // 3. Test invoice query joins customer milk_types
    $inv = $db->fetchOne(
        "SELECT inv.*, c.name AS customer_name, c.phone AS customer_phone, r.name AS route_name, c.milk_types
         FROM invoices inv
         JOIN customers c ON c.id = inv.customer_id
         JOIN routes r ON r.id = c.route_id
         WHERE inv.tenant_id = 1
         LIMIT 1"
    );
    if (!$inv) {
        throw new \Exception("No invoices found for tenant 1");
    }
    if (!isset($inv['milk_types'])) {
        throw new \Exception("Invoice query does not contain milk_types field!");
    }

    // 4. Test BillingService calculation contains calendar_matrix
    $bill = $billingService->calculateCustomerBill(1, 1, 2026, 10);
    if (empty($bill['calendar_matrix']) || count($bill['calendar_matrix']) !== 31) {
        throw new \Exception("BillingService bill missing 31-day calendar_matrix");
    }
}, $passed, $failed);

// TEST 9: Customer CSV Import, Export, and Sample Template
runTest("Customer CSV Import, Export, and Sample Template", function() use ($db) {
    $prodSvc = new \App\Services\ProductService();
    $prodSvc->ensureDefaultProducts(1);
    $cowProd = $db->fetchOne("SELECT id, default_rate FROM products WHERE tenant_id = 1 AND code = 'cow'");
    $bufProd = $db->fetchOne("SELECT id, default_rate FROM products WHERE tenant_id = 1 AND code = 'buffalo'");

    // 1. Verify Sample CSV generation (Option A: Product-specific columns)
    $sampleFile = tempnam(sys_get_temp_dir(), "sample_csv_");
    $fp = fopen($sampleFile, 'w');
    fputcsv($fp, ['Name', 'Phone', 'Address', 'Route', 'Cow Qty (L)', 'Cow Rate', 'Buffalo Qty (L)', 'Buffalo Rate', 'Status'], ',', '"', "\\");
    fputcsv($fp, ['Import Test 1', '9666611111', 'Flat 1', 'Route A', '1.5', '65.0', '', '', 'active'], ',', '"', "\\");
    fputcsv($fp, ['Import Test 2', '9666622222', 'Flat 2', 'Route B', '', '', '2.0', '75.0', 'active'], ',', '"', "\\");
    fputcsv($fp, ['Import Test 3', '9666633333', 'Flat 3', 'Route A', '1.0', '60.0', '2.5', '80.0', 'active'], ',', '"', "\\");
    fclose($fp);

    // 2. Test CSV parsing & Option A ingestion logic
    $handle = fopen($sampleFile, 'r');
    $header = fgetcsv($handle, null, ',', '"', "\\");
    if (!in_array('Name', $header) || !in_array('Phone', $header) || !in_array('Cow Qty (L)', $header) || !in_array('Buffalo Qty (L)', $header)) {
        throw new \Exception("Sample CSV missing Option A product headers");
    }

    $imported = 0;
    while (($row = fgetcsv($handle, null, ',', '"', "\\")) !== false) {
        $name = $row[0];
        $phone = $row[1];
        $addr = $row[2];
        $route = $row[3];
        $cowQty = $row[4] !== '' ? (float)$row[4] : 0.0;
        $cowRate = $row[5] !== '' ? (float)$row[5] : null;
        $bufQty = $row[6] !== '' ? (float)$row[6] : 0.0;
        $bufRate = $row[7] !== '' ? (float)$row[7] : null;
        $status = $row[8];

        $subs = [];
        if ($cowQty > 0) {
            $subs[] = ['product_id' => (int)$cowProd['id'], 'quantity' => $cowQty, 'custom_rate' => $cowRate, 'shift' => 'both', 'is_active' => true];
        }
        if ($bufQty > 0) {
            $subs[] = ['product_id' => (int)$bufProd['id'], 'quantity' => $bufQty, 'custom_rate' => $bufRate, 'shift' => 'both', 'is_active' => true];
        }

        $milkTypes = count($subs) === 2 ? 'cow,buffalo' : ($cowQty > 0 ? 'cow' : 'buffalo');

        $routeRecord = $db->fetchOne("SELECT id FROM routes WHERE tenant_id = 1 AND name = ?", [$route]);
        if (!$routeRecord) {
            $db->execute("INSERT INTO routes (tenant_id, name, is_active) VALUES (1, ?, 1)", [$route]);
            $rId = (int)$db->lastInsertId();
        } else {
            $rId = (int)$routeRecord['id'];
        }

        $db->execute(
            "INSERT INTO customers (tenant_id, route_id, name, phone, address, milk_types, status)
             VALUES (1, ?, ?, ?, ?, ?, ?)",
            [$rId, $name, $phone, $addr, $milkTypes, $status]
        );
        $newId = (int)$db->lastInsertId();
        $prodSvc->saveCustomerSubscriptions(1, $newId, $subs);
        $imported++;
    }
    fclose($handle);
    @unlink($sampleFile);

    if ($imported !== 3) {
        throw new \Exception("Expected 3 imported customers, got {$imported}");
    }

    // Verify imported data in DB
    $c1 = $db->fetchOne("SELECT * FROM customers WHERE phone = '9666611111'");
    $s1 = $db->fetchOne("SELECT default_quantity, custom_rate FROM customer_subscriptions WHERE customer_id = ? AND product_id = ?", [$c1['id'], $cowProd['id']]);
    if (!$c1 || $c1['milk_types'] !== 'cow' || (float)$s1['default_quantity'] !== 1.5 || (float)$s1['custom_rate'] !== 65.0) {
        throw new \Exception("Imported customer 1 mismatch");
    }

    $c2 = $db->fetchOne("SELECT * FROM customers WHERE phone = '9666622222'");
    $s2 = $db->fetchOne("SELECT default_quantity, custom_rate FROM customer_subscriptions WHERE customer_id = ? AND product_id = ?", [$c2['id'], $bufProd['id']]);
    if (!$c2 || $c2['milk_types'] !== 'buffalo' || (float)$s2['default_quantity'] !== 2.0 || (float)$s2['custom_rate'] !== 75.0) {
        throw new \Exception("Imported customer 2 mismatch");
    }

    $c3 = $db->fetchOne("SELECT * FROM customers WHERE phone = '9666633333'");
    $s3Cow = $db->fetchOne("SELECT default_quantity, custom_rate FROM customer_subscriptions WHERE customer_id = ? AND product_id = ?", [$c3['id'], $cowProd['id']]);
    $s3Buf = $db->fetchOne("SELECT default_quantity, custom_rate FROM customer_subscriptions WHERE customer_id = ? AND product_id = ?", [$c3['id'], $bufProd['id']]);
    if (!$c3 || $c3['milk_types'] !== 'cow,buffalo' || (float)$s3Cow['default_quantity'] !== 1.0 || (float)$s3Cow['custom_rate'] !== 60.0 || (float)$s3Buf['default_quantity'] !== 2.5 || (float)$s3Buf['custom_rate'] !== 80.0) {
        throw new \Exception("Imported customer 3 mismatch (both milks)");
    }

    // 3. Test Export query
    $exportedRows = $db->fetchAll("SELECT * FROM customers WHERE tenant_id = 1 AND phone LIKE '96666%'");
    if (count($exportedRows) !== 3) {
        throw new \Exception("Export rows count mismatch: expected 3, got " . count($exportedRows));
    }

    // Cleanup
    $db->execute("DELETE FROM customers WHERE phone LIKE '96666%'");
}, $passed, $failed);

// TEST 10: Multi-Product Catalog Management (Approach A)
runTest("Product Catalog: Dynamic Tenant Products with Units & Rates", function() use ($db) {
    $productService = new \App\Services\ProductService();
    $tenantId = 1;

    // 1. Ensure default products exist (Cow Milk & Buffalo Milk)
    $productService->ensureDefaultProducts($tenantId);
    $products = $productService->getTenantProducts($tenantId);
    if (count($products) < 2) {
        throw new \Exception("Default products missing");
    }

    // 2. Create custom product: Fresh Paneer in kg
    $pId = $productService->createProduct($tenantId, 'Fresh Paneer', 'paneer', 'kg', 360.00);
    if ($pId <= 0) {
        throw new \Exception("Failed to create product");
    }

    $paneer = $db->fetchOne("SELECT * FROM products WHERE id = ? AND tenant_id = ?", [$pId, $tenantId]);
    if (!$paneer || $paneer['unit'] !== 'kg' || (float)$paneer['default_rate'] !== 360.00) {
        throw new \Exception("Product data mismatch for Paneer");
    }
}, $passed, $failed);

// TEST 11: Customer Multi-Product Subscriptions (Both Milks & New Products)
runTest("Customer Subscriptions: Independent Quantities & Rates for Both Milks", function() use ($db) {
    $productService = new \App\Services\ProductService();
    $tenantId = 1;

    // Create a customer
    $r1 = (int)$db->fetchValue("SELECT id FROM routes WHERE tenant_id = ? LIMIT 1", [$tenantId]);
    $db->execute("INSERT INTO customers (tenant_id, route_id, name, phone, address, milk_types, status) 
                  VALUES (?, ?, 'Dual Milk Test Cust', '9888800001', 'Flat 100', 'cow,buffalo', 'active')",
                  [$tenantId, $r1]);
    $custId = (int)$db->lastInsertId();

    $cowProd = $db->fetchOne("SELECT id FROM products WHERE tenant_id = ? AND code = 'cow'", [$tenantId]);
    $bufProd = $db->fetchOne("SELECT id FROM products WHERE tenant_id = ? AND code = 'buffalo'", [$tenantId]);

    // Save independent subscriptions: Cow 1.5L @ 60, Buffalo 1.0L @ 75
    $subscriptions = [
        ['product_id' => (int)$cowProd['id'], 'quantity' => 1.5, 'custom_rate' => 60.0, 'shift' => 'both', 'is_active' => true],
        ['product_id' => (int)$bufProd['id'], 'quantity' => 1.0, 'custom_rate' => 75.0, 'shift' => 'both', 'is_active' => true],
    ];
    $productService->saveCustomerSubscriptions($tenantId, $custId, $subscriptions);

    // Verify stored subscriptions
    $stored = $productService->getCustomerSubscriptions($tenantId, $custId);
    if (count($stored) !== 2) {
        throw new \Exception("Expected 2 subscriptions, got " . count($stored));
    }

    $cowSub = null;
    $bufSub = null;
    foreach ($stored as $s) {
        if ($s['product_code'] === 'cow') $cowSub = $s;
        if ($s['product_code'] === 'buffalo') $bufSub = $s;
    }

    if (!$cowSub || (float)$cowSub['default_quantity'] !== 1.5 || (float)$cowSub['custom_rate'] !== 60.0) {
        throw new \Exception("Cow subscription mismatch");
    }
    if (!$bufSub || (float)$bufSub['default_quantity'] !== 1.0 || (float)$bufSub['custom_rate'] !== 75.0) {
        throw new \Exception("Buffalo subscription mismatch");
    }

    // Verify total default quantity across subscriptions is 2.5L
    $totalSubQty = array_sum(array_column($stored, 'default_quantity'));
    if ((float)$totalSubQty !== 2.5) {
        throw new \Exception("Total subscription quantity mismatch (expected 2.5, got {$totalSubQty})");
    }

    // Clean up
    $db->execute("DELETE FROM customers WHERE id = ?", [$custId]);
}, $passed, $failed);

// TEST 12: Daily Delivery Itemized Tracking & Zero-Charge Rule
runTest("Daily Delivery Run-Sheet: Itemized Product Tracking & Zero-Charge Rule", function() use ($db, $deliveryService) {
    $tenantId = 1;
    $productService = new \App\Services\ProductService();

    // Create a customer
    $r1 = (int)$db->fetchValue("SELECT id FROM routes WHERE tenant_id = ? LIMIT 1", [$tenantId]);
    $db->execute("INSERT INTO customers (tenant_id, route_id, name, phone, address, milk_types, status) 
                  VALUES (?, ?, 'RunSheet Item Test Cust', '9888800002', 'Flat 200', 'cow,buffalo', 'active')",
                  [$tenantId, $r1]);
    $custId = (int)$db->lastInsertId();

    $cowProd = $db->fetchOne("SELECT id FROM products WHERE tenant_id = ? AND code = 'cow'", [$tenantId]);
    $bufProd = $db->fetchOne("SELECT id FROM products WHERE tenant_id = ? AND code = 'buffalo'", [$tenantId]);

    $subscriptions = [
        ['product_id' => (int)$cowProd['id'], 'quantity' => 1.5, 'custom_rate' => 60.0, 'shift' => 'both', 'is_active' => true],
        ['product_id' => (int)$bufProd['id'], 'quantity' => 0.5, 'custom_rate' => 70.0, 'shift' => 'both', 'is_active' => true],
    ];
    $productService->saveCustomerSubscriptions($tenantId, $custId, $subscriptions);

    $date = date('Y-m-d');

    // 1. Deliver default: should log 1.5L cow and 0.5L buffalo
    $deliveryService->recordDelivery($tenantId, $custId, $date, 'morning', 'delivered');
    $del = $db->fetchOne("SELECT id, quantity FROM daily_deliveries WHERE tenant_id = ? AND customer_id = ? AND delivery_date = ? AND shift = 'morning'", [$tenantId, $custId, $date]);
    if (!$del || (float)$del['quantity'] !== 2.0) {
        throw new \Exception("Expected total delivery qty 2.0, got " . ($del['quantity'] ?? 'null'));
    }

    $items = $db->fetchAll("SELECT * FROM daily_delivery_items WHERE delivery_id = ? ORDER BY product_id ASC", [$del['id']]);
    if (count($items) !== 2) {
        throw new \Exception("Expected 2 daily_delivery_items, got " . count($items));
    }

    // 2. Custom adjustment: Customer asks for extra 0.5L Buffalo milk today (1.5L Cow, 1.0L Buffalo = 2.5L total)
    $deliveryService->recordDelivery($tenantId, $custId, $date, 'morning', 'delivered', null, 'Extra buffalo milk', [
        (int)$cowProd['id'] => 1.5,
        (int)$bufProd['id'] => 1.0,
    ]);

    $delUpdated = $db->fetchOne("SELECT id, quantity FROM daily_deliveries WHERE id = ?", [$del['id']]);
    if ((float)$delUpdated['quantity'] !== 2.5) {
        throw new \Exception("Adjusted delivery total mismatch: expected 2.5, got " . $delUpdated['quantity']);
    }

    // 3. Zero-Charge Rule on skip: both items must become 0.00
    $deliveryService->recordDelivery($tenantId, $custId, $date, 'morning', 'skipped');
    $skipItems = $db->fetchAll("SELECT * FROM daily_delivery_items WHERE delivery_id = ?", [$del['id']]);
    foreach ($skipItems as $si) {
        if ((float)$si['quantity'] !== 0.0) {
            throw new \Exception("Zero-charge rule failed for product " . $si['product_id'] . " on skip!");
        }
    }

    // Clean up
    $db->execute("DELETE FROM customers WHERE id = ?", [$custId]);
}, $passed, $failed);

// TEST 13: Multi-Product Itemized Billing
runTest("Multi-Product Invoicing: Itemized Product Subtotals", function() use ($db, $billingService, $deliveryService) {
    $tenantId = 1;
    $productService = new \App\Services\ProductService();

    // Create a customer
    $r1 = (int)$db->fetchValue("SELECT id FROM routes WHERE tenant_id = ? LIMIT 1", [$tenantId]);
    $db->execute("INSERT INTO customers (tenant_id, route_id, name, phone, address, milk_types, status) 
                  VALUES (?, ?, 'Billing Item Test Cust', '9888800003', 'Flat 300', 'cow,buffalo', 'active')",
                  [$tenantId, $r1]);
    $custId = (int)$db->lastInsertId();

    $cowProd = $db->fetchOne("SELECT id FROM products WHERE tenant_id = ? AND code = 'cow'", [$tenantId]);
    $bufProd = $db->fetchOne("SELECT id FROM products WHERE tenant_id = ? AND code = 'buffalo'", [$tenantId]);

    $subscriptions = [
        ['product_id' => (int)$cowProd['id'], 'quantity' => 2.0, 'custom_rate' => 60.0, 'shift' => 'both', 'is_active' => true],
        ['product_id' => (int)$bufProd['id'], 'quantity' => 1.0, 'custom_rate' => 80.0, 'shift' => 'both', 'is_active' => true],
    ];
    $productService->saveCustomerSubscriptions($tenantId, $custId, $subscriptions);

    // Record deliveries for test month
    $year = 2026;
    $month = 9;
    // Deliver for 10 days
    for ($d = 1; $d <= 10; $d++) {
        $dStr = sprintf('%04d-%02d-%02d', $year, $month, $d);
        $deliveryService->recordDelivery($tenantId, $custId, $dStr, 'morning', 'delivered');
    }

    $bill = $billingService->calculateCustomerBill($tenantId, $custId, $year, $month);

    // 10 days * 2L Cow @ 60 = 20L * 60 = 1200
    // 10 days * 1L Buffalo @ 80 = 10L * 80 = 800
    // Milk subtotal should be 2000.00
    if ((float)$bill['milk_subtotal'] !== 2000.00) {
        throw new \Exception("Expected milk subtotal 2000.00, got " . $bill['milk_subtotal']);
    }

    if (empty($bill['products']) || count($bill['products']) !== 2) {
        throw new \Exception("Expected 2 itemized products in bill");
    }

    // Clean up
    $db->execute("DELETE FROM customers WHERE id = ?", [$custId]);
}, $passed, $failed);

// TEST 14: Route Entity Lifecycle, Tenant Scoping & Customer Assignment
runTest("Route Entity: Tenant Isolation, Default Route & Foreign Key Guard", function() use ($db) {
    $routeService = new \App\Services\RouteService();
    $tenantId = 1;
    
    // 1. Ensure default route exists
    $defaultRoute = $routeService->ensureDefaultRoute($tenantId);
    $defaultRouteId = (int)$defaultRoute['id'];
    if ($defaultRouteId <= 0) {
        throw new \Exception("Failed to ensure default route for tenant {$tenantId}");
    }
    
    $route = $routeService->getRouteById($defaultRouteId, $tenantId);
    if (!$route || $route['name'] !== 'Main Route') {
        throw new \Exception("Default route must be named 'Main Route'");
    }
    
    // 2. Prevent deleting default route
    $deleted = false;
    try {
        $routeService->deleteRoute($defaultRouteId, $tenantId);
        $deleted = true;
    } catch (\Exception $e) {
        // Expected
    }
    if ($deleted) {
        throw new \Exception("Security check failed: Default Main Route was deleted!");
    }
    
    // 3. Create a custom route
    $newRoute = $routeService->createRoute($tenantId, 'Express Route ' . uniqid(), 'Fast morning route', 10);
    $newRouteId = (int)$newRoute['id'];
    if ($newRouteId <= 0) {
        throw new \Exception("Failed to create custom route");
    }
    
    // 4. Verify tenant isolation: Tenant 2 cannot access or delete Tenant 1's route
    $tenant2Route = $routeService->getRouteById($newRouteId, 2);
    if ($tenant2Route !== null) {
        throw new \Exception("Tenant isolation failure: Tenant 2 accessed Tenant 1's route!");
    }
    
    // 5. Assign customer to new route
    $db->execute("INSERT INTO customers (tenant_id, route_id, name, phone, address, status) VALUES (?, ?, 'Route Cust', '9991112223', 'Sample', 'active')", [$tenantId, $newRouteId]);
    $custId = (int)$db->lastInsertId();
    
    // 6. Attempt to delete route with active customers - must throw exception
    $deletedWithCust = false;
    try {
        $routeService->deleteRoute($newRouteId, $tenantId);
        $deletedWithCust = true;
    } catch (\Exception $e) {
        // Expected
    }
    if ($deletedWithCust) {
        throw new \Exception("Foreign key safeguard failed: Deleted route with assigned customers!");
    }
    
    // Clean up
    $db->execute("DELETE FROM customers WHERE id = ?", [$custId]);
    $routeService->deleteRoute($newRouteId, $tenantId);
}, $passed, $failed);

// TEST 15: Runsheet Search, Route Scoping & Pagination
runTest("Daily Run-Sheet: Search Filter, Route Scoping & Pagination", function() use ($deliveryService) {
    $tenantId = 1;
    $date = date('Y-m-d');
    $shift = 'morning';

    // 1. Full runsheet (unpaginated)
    $sheet = $deliveryService->getRunSheet($tenantId, $date, $shift);
    $totalHouses = $sheet['stats']['total_houses'];
    if ($totalHouses === 0) {
        throw new \Exception("Expected active customers in Tenant 1 runsheet");
    }

    // 2. Search by customer name
    $sampleCustomer = $sheet['items'][0];
    $sampleName = $sampleCustomer['customer_name'];
    $searchResult = $deliveryService->getRunSheet($tenantId, $date, $shift, null, $sampleName);
    if (empty($searchResult['items'])) {
        throw new \Exception("Search by customer name '{$sampleName}' returned 0 results");
    }
    foreach ($searchResult['items'] as $it) {
        if (!str_contains(strtolower($it['customer_name']), strtolower($sampleName)) &&
            !str_contains(strtolower($it['phone']), strtolower($sampleName)) &&
            !str_contains(strtolower($it['address']), strtolower($sampleName))) {
            throw new \Exception("Search result item '{$it['customer_name']}' does not match query '{$sampleName}'");
        }
    }

    // 3. Search non-existent customer
    $emptySearch = $deliveryService->getRunSheet($tenantId, $date, $shift, null, 'NonExistentZXYZ9988');
    if (!empty($emptySearch['items'])) {
        throw new \Exception("Expected 0 results for non-existent search query");
    }

    // 4. Route Scoping: Filter by route
    $routeName = $sampleCustomer['route_name'];
    $routeSheet = $deliveryService->getRunSheet($tenantId, $date, $shift, $routeName);
    foreach ($routeSheet['items'] as $it) {
        if ($it['route_name'] !== $routeName) {
            throw new \Exception("Route scoping breached: expected route '{$routeName}', got '{$it['route_name']}'");
        }
    }

    // 5. Pagination
    $paged = $deliveryService->getRunSheet($tenantId, $date, $shift, null, null, 1, 2);
    if (!isset($paged['pagination'])) {
        throw new \Exception("Pagination metadata missing from getRunSheet response");
    }
    if ($paged['pagination']['current_page'] !== 1 || $paged['pagination']['per_page'] !== 2) {
        throw new \Exception("Pagination metadata mismatch");
    }
    if (count($paged['items']) > 2) {
        throw new \Exception("Items count exceeds per_page (2) limit: got " . count($paged['items']));
    }
    // Verify shift metrics remain accurate across all houses, not just the page slice
    if ($paged['stats']['total_houses'] !== $totalHouses) {
        throw new \Exception("Pagination broke shift metrics: expected total {$totalHouses}, got {$paged['stats']['total_houses']}");
    }
}, $passed, $failed);

// TEST 16: Staff Management & Delivery Rider RBAC Logic
runTest("Staff Management & Delivery Rider RBAC Logic", function() use ($db) {
    $staffService = new \App\Services\StaffService();
    $tenantId = 1;

    // 1. Create a new test staff member (delivery rider)
    $phone = '9876599999';
    $db->execute("DELETE FROM tenant_users WHERE phone = ? AND tenant_id = ?", [$phone, $tenantId]);

    $mainRoute = $db->fetchOne("SELECT id FROM routes WHERE tenant_id = ? LIMIT 1", [$tenantId]);
    $routeId = (int)$mainRoute['id'];

    $staff = $staffService->createStaff(
        $tenantId,
        'Test Rider Ramu',
        $phone,
        'riderpass123',
        $routeId,
        'delivery',
        'ramu@test.com'
    );

    if (empty($staff['id']) || $staff['role'] !== 'delivery' || $staff['assigned_route_id'] !== $routeId) {
        throw new \Exception("Failed to create staff member correctly");
    }

    // Verify password verification
    $userRow = $db->fetchOne("SELECT * FROM tenant_users WHERE id = ?", [$staff['id']]);
    if (!password_verify('riderpass123', (string)$userRow['password_hash'])) {
        throw new \Exception("Password hash verification failed for created staff");
    }

    // 2. Duplicate phone validation within tenant
    try {
        $staffService->createStaff($tenantId, 'Duplicate Ramu', $phone, 'pass456', null);
        throw new \Exception("Duplicate phone did not throw InvalidArgumentException");
    } catch (\InvalidArgumentException $e) {
        // Expected
    }

    // 3. Toggle active status
    $toggled = $staffService->toggleStaff((int)$staff['id'], $tenantId);
    if ($toggled['is_active'] !== 0) {
        throw new \Exception("Expected staff to be deactivated, got is_active=" . $toggled['is_active']);
    }

    // Toggle back
    $toggled2 = $staffService->toggleStaff((int)$staff['id'], $tenantId);
    if ($toggled2['is_active'] !== 1) {
        throw new \Exception("Expected staff to be reactivated, got is_active=" . $toggled2['is_active']);
    }

    // 4. Update staff
    $updated = $staffService->updateStaff(
        (int)$staff['id'],
        $tenantId,
        'Test Rider Ramu Updated',
        $phone,
        null,
        $routeId,
        'delivery',
        'ramu.updated@test.com'
    );
    if ($updated['name'] !== 'Test Rider Ramu Updated') {
        throw new \Exception("Staff name update failed");
    }

    // 5. Delete staff
    $staffService->deleteStaff((int)$staff['id'], $tenantId);
    $deletedCheck = $staffService->getStaffById((int)$staff['id'], $tenantId);
    if ($deletedCheck !== null) {
        throw new \Exception("Staff deletion failed");
    }
}, $passed, $failed);

// TEST 17: Full-Month Bulk Auto-Fill & Vacation/Zero-Charge Guard
runTest("Full-Month Bulk Auto-Fill: 1-Click Generation & Vacation Guard", function() use ($db) {
    $deliveryService = new \App\Services\DeliveryService();
    $tenantId = 1;
    $year = 2026;
    $month = 11; // November 2026 (30 days)

    // Create a dedicated test customer for full-month testing
    $route = $db->fetchOne("SELECT id, name FROM routes WHERE tenant_id = 1 LIMIT 1");
    $db->execute(
        "INSERT INTO customers (tenant_id, route_id, name, phone, address, status, milk_types)
         VALUES (1, ?, 'Month Test Customer', '9888800001', 'Flat 101, Star Apts', 'active', 'cow,buffalo')",
        [$route['id']]
    );
    $cId = (int)$db->fetchValue("SELECT LAST_INSERT_ID()");

    // Add Cow and Buffalo subscriptions
    $cowProd = $db->fetchOne("SELECT id FROM products WHERE tenant_id = 1 AND code = 'cow'");
    $bufProd = $db->fetchOne("SELECT id FROM products WHERE tenant_id = 1 AND code = 'buffalo'");

    $db->execute("INSERT INTO customer_subscriptions (tenant_id, customer_id, product_id, default_quantity, custom_rate, shift, is_active)
                  VALUES (1, ?, ?, 1.50, 65.00, 'both', 1)", [$cId, $cowProd['id']]);
    $db->execute("INSERT INTO customer_subscriptions (tenant_id, customer_id, product_id, default_quantity, custom_rate, shift, is_active)
                  VALUES (1, ?, ?, 1.00, 80.00, 'morning', 1)", [$cId, $bufProd['id']]);

    // Schedule vacation for days 10-12
    $db->execute(
        "INSERT INTO customer_leaves (tenant_id, customer_id, start_date, end_date, reason)
         VALUES (1, ?, '2026-11-10', '2026-11-12', 'Family Trip')",
        [$cId]
    );

    // 1. Run month fill with overwrite: true for this customer's route
    $res = $deliveryService->fillMonthDeliveries($tenantId, $year, $month, [
        'route_id' => (int)$route['id'],
        'shift' => 'both',
        'overwrite' => true,
    ]);

    if ($res['days_in_month'] !== 30 || $res['records_created'] < 30) {
        throw new \Exception("Month fill did not generate expected records: " . json_encode($res));
    }

    // 2. Verify normal day (Nov 5) morning shift
    $normDelivM = $db->fetchOne(
        "SELECT * FROM daily_deliveries WHERE tenant_id = 1 AND customer_id = ? AND delivery_date = '2026-11-05' AND shift = 'morning'",
        [$cId]
    );
    if (!$normDelivM || $normDelivM['status'] !== 'delivered' || (float)$normDelivM['quantity'] !== 2.50) {
        throw new \Exception("Normal morning delivery mismatch: expected 2.50L delivered, got " . json_encode($normDelivM));
    }

    // Verify itemized products for Nov 5 morning (1.5L cow + 1.0L buffalo)
    $itemsM = $db->fetchAll(
        "SELECT * FROM daily_delivery_items WHERE delivery_id = ? ORDER BY product_id ASC",
        [$normDelivM['id']]
    );
    if (count($itemsM) !== 2 || (float)$itemsM[0]['quantity'] !== 1.50 || (float)$itemsM[1]['quantity'] !== 1.00) {
        throw new \Exception("Itemized line items mismatch for Nov 5: " . json_encode($itemsM));
    }

    // 3. Verify vacation day (Nov 11) morning shift: MUST be leave and strictly 0.00L
    $leaveDeliv = $db->fetchOne(
        "SELECT * FROM daily_deliveries WHERE tenant_id = 1 AND customer_id = ? AND delivery_date = '2026-11-11' AND shift = 'morning'",
        [$cId]
    );
    if (!$leaveDeliv || $leaveDeliv['status'] !== 'leave' || (float)$leaveDeliv['quantity'] !== 0.00) {
        throw new \Exception("Vacation guard failed: expected status leave and 0.00L, got " . json_encode($leaveDeliv));
    }

    // 4. Test Preserve Existing: modify Nov 15 quantity to 5.0L
    $deliveryService->recordDelivery($tenantId, $cId, '2026-11-15', 'morning', 'delivered', 5.0, 'Custom party order');
    
    // Re-run month fill with overwrite: false
    $resPreserve = $deliveryService->fillMonthDeliveries($tenantId, $year, $month, [
        'route_id' => (int)$route['id'],
        'shift' => 'both',
        'overwrite' => false,
    ]);

    $checkNov15 = $db->fetchOne(
        "SELECT * FROM daily_deliveries WHERE tenant_id = 1 AND customer_id = ? AND delivery_date = '2026-11-15' AND shift = 'morning'",
        [$cId]
    );
    if ((float)$checkNov15['quantity'] !== 5.00) {
        throw new \Exception("Preserve existing failed: custom record was overwritten! Got " . $checkNov15['quantity']);
    }

    // 5. Test single-customer month fill (fill only this specific customer)
    $resSingle = $deliveryService->fillMonthDeliveries($tenantId, $year, $month, [
        'customer_id' => $cId,
        'shift' => 'both',
        'overwrite' => true,
    ]);
    if ($resSingle['customers_processed'] !== 1) {
        throw new \Exception("Expected exactly 1 customer processed, got " . $resSingle['customers_processed']);
    }

    // Cleanup
    $db->execute("DELETE FROM daily_deliveries WHERE customer_id = ?", [$cId]);
    $db->execute("DELETE FROM customer_leaves WHERE customer_id = ?", [$cId]);
    $db->execute("DELETE FROM customer_subscriptions WHERE customer_id = ?", [$cId]);
    $db->execute("DELETE FROM customers WHERE id = ?", [$cId]);
}, $passed, $failed);

// TEST 18: Customer Monthly Milk Card (1-31 Matrix)
runTest("Customer Monthly Milk Card: Interactive Matrix & Upsert", function() use ($db) {
    $deliveryService = new \App\Services\DeliveryService();
    $tenantId = 1;
    $year = 2026;
    $month = 11;

    // Use an existing seeded customer
    $cust = $db->fetchOne("SELECT id, name FROM customers WHERE tenant_id = 1 LIMIT 1");
    $cId = (int)$cust['id'];

    // 1. Fetch Month Sheet
    $sheet = $deliveryService->getCustomerMonthSheet($tenantId, $cId, $year, $month);
    if ($sheet['days_in_month'] !== 30 || count($sheet['days']) !== 30 || empty($sheet['summary'])) {
        throw new \Exception("Invalid customer month sheet returned: " . json_encode($sheet));
    }

    // 2. Save Milk Card changes for Days 1 and 2
    $updateData = [
        [
            'date' => '2026-11-01',
            'shift' => 'morning',
            'status' => 'delivered',
            'quantity' => 3.5,
            'notes' => 'Extra 1.5L requested'
        ],
        [
            'date' => '2026-11-02',
            'shift' => 'morning',
            'status' => 'skipped',
            'quantity' => 0.0,
            'notes' => 'Customer skipped'
        ]
    ];

    $updatedSheet = $deliveryService->saveCustomerMonthSheet($tenantId, $cId, $year, $month, $updateData);
    $day1 = $updatedSheet['days'][0];
    $day2 = $updatedSheet['days'][1];

    if ($day1['shifts']['morning']['status'] !== 'delivered' || (float)$day1['shifts']['morning']['quantity'] !== 3.5) {
        throw new \Exception("Day 1 update failed: " . json_encode($day1));
    }
    if ($day2['shifts']['morning']['status'] !== 'skipped' || (float)$day2['shifts']['morning']['quantity'] !== 0.0) {
        throw new \Exception("Day 2 zero-charge skip failed: " . json_encode($day2));
    }
}, $passed, $failed);

// TEST 19: Named Subscription Plans, Early Renewal, Mid-Cycle Upgrade, 7-Day Downgrade & Grace/Expiry
runTest("SaaS Plans: Named Packs, Early Renewal, Mid-Cycle Upgrade, Downgrade Window & Soft Downgrade", function() use ($quotaService, $db) {
    $origSub = $db->fetchOne("SELECT * FROM tenant_subscriptions WHERE tenant_id = 2");
    $starter = $quotaService->getPlanByCode('starter');
    $growth = $quotaService->getPlanByCode('growth');
    $pro = $quotaService->getPlanByCode('pro');
    if (!$starter || !$growth || !$pro) {
        throw new \Exception("Default subscription plans missing");
    }

    try {
        // 1. Subscribe Tenant 2 to Starter (Monthly) -> 100 max, expires +1 month
        $q1 = $quotaService->applyPlanSubscription(2, (int)$starter['id'], 'monthly');
        $exp1 = (new DateTimeImmutable('today'))->modify('+1 month')->format('Y-m-d');
        if ($q1['plan_code'] !== 'starter' || $q1['max_allowed'] !== 100 || $q1['valid_until'] !== $exp1) {
            throw new \Exception("Starter subscribe mismatch: " . json_encode($q1));
        }

        // 2. Early renewal of SAME pack (Starter Monthly): base 200.00 + 18% GST (36.00) = 236.00, new cycle starts after exp1
        $renewPreview = $quotaService->previewPlanSelection(2, (int)$starter['id'], 'monthly');
        $exp2 = (new DateTimeImmutable($exp1))->modify('+1 month')->format('Y-m-d');
        if (!$renewPreview['allowed'] || $renewPreview['action_type'] !== 'renew' || abs((float)$renewPreview['base_amount'] - 200.0) > 0.01 || abs((float)$renewPreview['gst_amount'] - 36.0) > 0.01 || abs((float)$renewPreview['amount'] - 236.0) > 0.01 || $renewPreview['new_valid_until'] !== $exp2) {
            throw new \Exception("Early same-pack renewal preview mismatch: " . json_encode($renewPreview));
        }
        $q2 = $quotaService->applyPlanSubscription(2, (int)$starter['id'], 'monthly');
        if ($q2['valid_until'] !== $exp2) {
            throw new \Exception("Early renewal valid_until mismatch: " . json_encode($q2));
        }

        // 3. Mid-cycle upgrade Starter -> Growth (same cycle, >7 days left): base diff 300.00 + 18% GST (54.00) = 354.00, keeps exp2
        $upgPreview = $quotaService->previewPlanSelection(2, (int)$growth['id'], 'monthly');
        if (!$upgPreview['allowed'] || $upgPreview['action_type'] !== 'upgrade' || abs((float)$upgPreview['base_amount'] - 300.0) > 0.01 || abs((float)$upgPreview['gst_amount'] - 54.0) > 0.01 || abs((float)$upgPreview['amount'] - 354.0) > 0.01 || $upgPreview['new_valid_until'] !== $exp2) {
            throw new \Exception("Mid-cycle upgrade preview mismatch: " . json_encode($upgPreview));
        }
        $q3 = $quotaService->applyPlanSubscription(2, (int)$growth['id'], 'monthly');
        if ($q3['plan_code'] !== 'growth' || $q3['max_allowed'] !== 300 || $q3['valid_until'] !== $exp2) {
            throw new \Exception("Growth upgrade failed: " . json_encode($q3));
        }

        // 4. Downgrade Growth -> Starter blocked outside 7-day renewal window
        $earlyDown = $quotaService->previewPlanSelection(2, (int)$starter['id'], 'monthly');
        if ($earlyDown['allowed'] !== false) {
            throw new \Exception("Downgrade should be blocked outside 7-day renewal window");
        }

        // 5. Within 7-day renewal window (valid_until 3 days from today): downgrade allowed, extends from valid_until
        $threeDaysLater = (new DateTimeImmutable('today'))->modify('+3 days')->format('Y-m-d');
        $db->execute("UPDATE tenant_subscriptions SET valid_until = ?, payment_status = 'active' WHERE tenant_id = 2", [$threeDaysLater]);
        $windowDown = $quotaService->previewPlanSelection(2, (int)$starter['id'], 'yearly');
        $expectedWindowEnd = (new DateTimeImmutable($threeDaysLater))->modify('+1 year')->format('Y-m-d');
        if (!$windowDown['allowed'] || $windowDown['action_type'] !== 'downgrade' || $windowDown['new_valid_until'] !== $expectedWindowEnd) {
            throw new \Exception("Downgrade within 7-day window failed: " . json_encode($windowDown));
        }
        $q4 = $quotaService->applyPlanSubscription(2, (int)$starter['id'], 'yearly');
        if ($q4['plan_code'] !== 'starter' || $q4['billing_cycle'] !== 'yearly' || $q4['max_allowed'] !== 100 || $q4['valid_until'] !== $expectedWindowEnd) {
            throw new \Exception("Applying downgrade within renewal window failed: " . json_encode($q4));
        }

        // 6. Grace period (valid_until 2 days ago) -> still active max_allowed, is_in_grace = true
        $twoDaysAgo = (new DateTimeImmutable('today'))->modify('-2 days')->format('Y-m-d');
        $db->execute("UPDATE tenant_subscriptions SET valid_until = ?, payment_status = 'active' WHERE tenant_id = 2", [$twoDaysAgo]);
        $graceQuota = $quotaService->getTenantQuota(2);
        if (!$graceQuota['is_in_grace'] || $graceQuota['is_expired'] || $graceQuota['max_allowed'] !== 100) {
            throw new \Exception("Grace period enforcement mismatch: " . json_encode($graceQuota));
        }

        // 7. Expired past grace (valid_until 15 days ago) -> soft downgrade to free_limit
        $fifteenDaysAgo = (new DateTimeImmutable('today'))->modify('-15 days')->format('Y-m-d');
        $db->execute("UPDATE tenant_subscriptions SET valid_until = ?, payment_status = 'active' WHERE tenant_id = 2", [$fifteenDaysAgo]);
        $expiredQuota = $quotaService->getTenantQuota(2);
        if (!$expiredQuota['is_expired'] || $expiredQuota['is_in_grace'] || $expiredQuota['max_allowed'] !== $expiredQuota['free_limit'] || $expiredQuota['payment_status'] !== 'expired') {
            throw new \Exception("Soft downgrade on expiry failed: " . json_encode($expiredQuota));
        }

        // 8. Yearly Pro activation (12000 + 18% GST = 14160) via Razorpay + Tax Invoice + Email/WA dispatch
        $q5 = $quotaService->applyPlanSubscription(2, (int)$pro['id'], 'yearly', [
            'payment_method' => 'razorpay',
            'utr_number' => 'pay_pro_' . time(),
        ]);
        if (($q5['plan_code'] ?? '') !== 'pro' || ($q5['max_allowed'] ?? 0) !== 1000) {
            throw new \Exception("Pro yearly activation mismatch: " . json_encode($q5));
        }
        $inv = $quotaService->getLastGeneratedInvoice();
        if (
            !$inv
            || ($inv['seller_name'] ?? '') !== 'Shri Ram Open Source Technologies'
            || ($inv['seller_gstin'] ?? '') !== '27AARPE1865G1ZJ'
            || ($inv['billing_cycle'] ?? '') !== 'yearly'
            || abs((float)$inv['base_amount'] - 12000.0) > 0.01
            || abs((float)$inv['gst_amount'] - 2160.0) > 0.01
            || abs((float)$inv['total_amount'] - 14160.0) > 0.01
            || ($inv['email_status'] ?? '') !== 'sent'
            || empty($inv['whatsapp_url'])
        ) {
            throw new \Exception("Subscription GST invoice or dispatch mismatch: " . json_encode($inv));
        }

        // Verify invoice HTML & PDF binary generation
        $invSvc = new \App\Services\SubscriptionInvoiceService($db);
        $html = $invSvc->renderInvoiceHtml($inv, true);
        if (strpos($html, '27AARPE1865G1ZJ') === false || strpos($html, 'Shri Ram Open Source Technologies') === false || strpos($html, 'All rights reserved') === false) {
            throw new \Exception("Subscription tax invoice HTML missing GSTIN/company/footer");
        }
        $pdfBytes = $invSvc->renderInvoicePdfBytes($inv);
        if (substr($pdfBytes, 0, 4) !== '%PDF') {
            throw new \Exception("Subscription tax invoice PDF generation failed");
        }
    } finally {
        $db->execute("DELETE FROM subscription_invoices WHERE tenant_id = 2");
        if ($origSub) {
            $db->execute(
                "UPDATE tenant_subscriptions SET plan_id = ?, purchased_blocks = ?, max_customers_allowed = ?, amount_paid = ?, billing_cycle = ?, started_at = ?, valid_until = ?, payment_status = ? WHERE tenant_id = 2",
                [
                    $origSub['plan_id'] ?? null,
                    $origSub['purchased_blocks'],
                    $origSub['max_customers_allowed'],
                    $origSub['amount_paid'],
                    $origSub['billing_cycle'] ?? null,
                    $origSub['started_at'] ?? null,
                    $origSub['valid_until'],
                    $origSub['payment_status'],
                ]
            );
        }
    }
}, $passed, $failed);

// TEST 20: Razorpay Order Creation, HMAC Signature Verification, Idempotency & Webhook
runTest("Razorpay Payment Gateway: Order, Signature Verify, Idempotent Fulfillment & Webhook", function() use ($quotaService, $db) {
    $origSub = $db->fetchOne("SELECT * FROM tenant_subscriptions WHERE tenant_id = 2");
    $origRzpSettings = $db->fetchAll("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'razorpay_%'");
    $starter = $quotaService->getPlanByCode('starter');
    $growth = $quotaService->getPlanByCode('growth');

    $testSecret = 'rzp_test_secret_unit_12345';
    $testWebhookSecret = 'rzp_wh_secret_unit_67890';

    try {
        // Configure Razorpay test keys
        $stmt = $db->getPdo()->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $stmt->execute(['razorpay_enabled', '1']);
        $stmt->execute(['razorpay_key_id', 'rzp_test_unit_key']);
        $stmt->execute(['razorpay_key_secret', $testSecret]);
        $stmt->execute(['razorpay_webhook_secret', $testWebhookSecret]);

        $rzp = new \App\Services\RazorpayService($db, $quotaService);
        if (!$rzp->isConfigured()) {
            throw new \Exception("Razorpay should report configured when enabled with test keys");
        }

        // 1. Create order for Starter Monthly (200 + 18% GST = 236 => 23600 paise)
        $order = $rzp->createSubscriptionOrder(2, (int)$starter['id'], 'monthly');
        if (empty($order['order_id']) || (int)$order['amount_paise'] !== 23600 || abs((float)$order['gst_amount'] - 36.0) > 0.01) {
            throw new \Exception("Razorpay order creation mismatch: " . json_encode($order));
        }

        // 2. Reject invalid signature
        $sigFailed = false;
        try {
            $rzp->verifyAndFulfillOrder(2, $order['order_id'], 'pay_bad_001', 'invalid_sig');
        } catch (\InvalidArgumentException $e) {
            $sigFailed = true;
        }
        if (!$sigFailed) {
            throw new \Exception("Invalid Razorpay signature was not rejected");
        }

        // Reset status back to created so valid signature test runs on same order or create fresh order
        $db->execute("UPDATE razorpay_orders SET status = 'created' WHERE razorpay_order_id = ?", [$order['order_id']]);

        // 3. Valid HMAC signature -> fulfills plan, creates GST invoice
        $paymentId = 'pay_test_' . time();
        $validSig = hash_hmac('sha256', $order['order_id'] . '|' . $paymentId, $testSecret);
        $fulfilled = $rzp->verifyAndFulfillOrder(2, $order['order_id'], $paymentId, $validSig);
        if (($fulfilled['quota']['plan_code'] ?? '') !== 'starter' || ($fulfilled['invoice']['payment_method'] ?? '') !== 'razorpay' || ($fulfilled['invoice']['utr_number'] ?? '') !== $paymentId) {
            throw new \Exception("Razorpay fulfillment mismatch: " . json_encode($fulfilled));
        }

        // 4. Second verification on same order must be idempotent
        $dup = $rzp->verifyAndFulfillOrder(2, $order['order_id'], $paymentId, $validSig);
        if (empty($dup['already_processed'])) {
            throw new \Exception("Duplicate Razorpay verification was not idempotent");
        }

        // 5. Webhook fulfillment on a Growth Monthly order
        $order2 = $rzp->createSubscriptionOrder(2, (int)$growth['id'], 'monthly');
        $pay2 = 'pay_wh_' . time();
        $whPayload = json_encode([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => $pay2,
                        'order_id' => $order2['order_id'],
                    ],
                ],
            ],
        ]);
        $whSig = hash_hmac('sha256', $whPayload, $testWebhookSecret);
        $whRes = $rzp->handleWebhook($whPayload, $whSig);
        if (empty($whRes['handled']) || empty($whRes['invoice_id'])) {
            throw new \Exception("Razorpay webhook fulfillment failed: " . json_encode($whRes));
        }

        $qAfter = $quotaService->getTenantQuota(2);
        if ($qAfter['plan_code'] !== 'growth' || $qAfter['max_allowed'] !== 300) {
            throw new \Exception("Quota not upgraded to Growth after webhook: " . json_encode($qAfter));
        }
    } finally {
        $db->execute("DELETE FROM razorpay_orders WHERE tenant_id = 2");
        $db->execute("DELETE FROM subscription_invoices WHERE tenant_id = 2");
        if ($origSub) {
            $db->execute(
                "UPDATE tenant_subscriptions SET plan_id = ?, purchased_blocks = ?, max_customers_allowed = ?, amount_paid = ?, billing_cycle = ?, started_at = ?, valid_until = ?, payment_status = ? WHERE tenant_id = 2",
                [
                    $origSub['plan_id'] ?? null,
                    $origSub['purchased_blocks'],
                    $origSub['max_customers_allowed'],
                    $origSub['amount_paid'],
                    $origSub['billing_cycle'] ?? null,
                    $origSub['started_at'] ?? null,
                    $origSub['valid_until'],
                    $origSub['payment_status'],
                ]
            );
        }
        $db->execute("UPDATE system_settings SET setting_value = '0' WHERE setting_key = 'razorpay_enabled'");
        $db->execute("UPDATE system_settings SET setting_value = '' WHERE setting_key IN ('razorpay_key_id', 'razorpay_key_secret', 'razorpay_webhook_secret')");
        foreach ($origRzpSettings as $rs) {
            $db->execute("UPDATE system_settings SET setting_value = ? WHERE setting_key = ?", [$rs['setting_value'], $rs['setting_key']]);
        }
    }
}, $passed, $failed);

// TEST: Partial Payments, Carry-Forward Unpaid Dues & Payment Deletion Reconciliation
runTest("Partial Payments, Carry-Forward Dues & Payment Void Reconciliation", function() use ($billingService, $db) {
    $routeId = (int)$db->fetchValue("SELECT id FROM routes WHERE tenant_id = 1 LIMIT 1");
    $prod = $db->fetchOne("SELECT id, default_rate FROM products WHERE tenant_id = 1 AND code = 'cow'");
    $prodId = (int)$prod['id'];

    $db->execute(
        "INSERT INTO customers (tenant_id, route_id, name, phone, address, milk_types, status) VALUES (1, ?, 'Partial Pay Test Customer', '9898989898', 'Test Lane', 'cow', 'active')",
        [$routeId]
    );
    $custId = (int)$db->lastInsertId();
    $db->execute(
        "INSERT INTO customer_subscriptions (tenant_id, customer_id, product_id, default_quantity, custom_rate, shift, is_active) VALUES (1, ?, ?, 2.00, 60.00, 'morning', 1)",
        [$custId, $prodId]
    );

    try {
        // Insert 5 days of deliveries in Jan 2025, 4 days in Feb 2025, 3 days in Mar 2025
        for ($d = 1; $d <= 5; $d++) {
            $dt = sprintf('2025-01-%02d', $d);
            $db->execute("INSERT INTO daily_deliveries (tenant_id, customer_id, delivery_date, shift, quantity, status) VALUES (1, ?, ?, 'morning', 2.00, 'delivered')", [$custId, $dt]);
            $delId = (int)$db->lastInsertId();
            $db->execute("INSERT INTO daily_delivery_items (tenant_id, delivery_id, product_id, quantity, unit_price, status) VALUES (1, ?, ?, 2.00, 60.00, 'delivered')", [$delId, $prodId]);
        }
        for ($d = 1; $d <= 4; $d++) {
            $dt = sprintf('2025-02-%02d', $d);
            $db->execute("INSERT INTO daily_deliveries (tenant_id, customer_id, delivery_date, shift, quantity, status) VALUES (1, ?, ?, 'morning', 2.00, 'delivered')", [$custId, $dt]);
            $delId = (int)$db->lastInsertId();
            $db->execute("INSERT INTO daily_delivery_items (tenant_id, delivery_id, product_id, quantity, unit_price, status) VALUES (1, ?, ?, 2.00, 60.00, 'delivered')", [$delId, $prodId]);
        }
        for ($d = 1; $d <= 3; $d++) {
            $dt = sprintf('2025-03-%02d', $d);
            $db->execute("INSERT INTO daily_deliveries (tenant_id, customer_id, delivery_date, shift, quantity, status) VALUES (1, ?, ?, 'morning', 2.00, 'delivered')", [$custId, $dt]);
            $delId = (int)$db->lastInsertId();
            $db->execute("INSERT INTO daily_delivery_items (tenant_id, delivery_id, product_id, quantity, unit_price, status) VALUES (1, ?, ?, 2.00, 60.00, 'delivered')", [$delId, $prodId]);
        }

        // 1. Generate Jan 2025 bill (unpaid) and Feb 2025 bill -> Jan full amount must carry forward
        $jan = $billingService->generateOrUpdateInvoice(1, $custId, 2025, 1);
        $janId = (int)$jan['invoice_id'];
        $feb = $billingService->generateOrUpdateInvoice(1, $custId, 2025, 2);
        $febId = (int)$feb['invoice_id'];

        if (abs((float)$feb['previous_balance'] - (float)$jan['final_amount']) > 0.01) {
            throw new \Exception("Unpaid Jan bill ({$jan['final_amount']}) did not carry forward to Feb ({$feb['previous_balance']})");
        }

        // 2. Record partial payment of 200 on Jan 2025 -> Feb previous_balance should drop by 200
        $db->execute(
            "INSERT INTO payments (tenant_id, customer_id, invoice_id, amount, payment_date, payment_method) VALUES (1, ?, ?, 200.00, '2025-02-02', 'cash')",
            [$custId, $janId]
        );
        $janPayId = (int)$db->lastInsertId();
        $billingService->reconcileCustomerInvoices(1, $custId);

        $janSummary = $billingService->getInvoicePaymentSummary(1, $janId);
        $febRow = $db->fetchOne("SELECT previous_balance, final_amount, payment_status FROM invoices WHERE id = ?", [$febId]);
        $expectedJanDue = round((float)$jan['final_amount'] - 200.00, 2);

        if ($janSummary['payment_status'] !== 'partial' || abs($janSummary['balance_due'] - $expectedJanDue) > 0.01) {
            throw new \Exception("Jan invoice partial status/balance mismatch: " . json_encode($janSummary));
        }
        if (abs((float)$febRow['previous_balance'] - $expectedJanDue) > 0.01) {
            throw new \Exception("Feb previous_balance should equal Jan remaining due ({$expectedJanDue}), got {$febRow['previous_balance']}");
        }

        // 3. Recalculating Jan invoice must NOT double-subtract the 200 payment
        $janRecalc = $billingService->generateOrUpdateInvoice(1, $custId, 2025, 1);
        if (abs((float)$janRecalc['final_amount'] - (float)$jan['final_amount']) > 0.01 || $janRecalc['payment_status'] !== 'partial') {
            throw new \Exception("Recalculating Jan invoice corrupted final_amount or status: " . json_encode($janRecalc));
        }

        // 4. Generate Mar 2025 bill -> previous_balance must equal Feb's final_amount (no double-counting Jan)
        $mar = $billingService->generateOrUpdateInvoice(1, $custId, 2025, 3);
        $marId = (int)$mar['invoice_id'];
        if (abs((float)$mar['previous_balance'] - (float)$febRow['final_amount']) > 0.01) {
            throw new \Exception("Mar previous_balance ({$mar['previous_balance']}) should equal Feb final_amount ({$febRow['final_amount']})");
        }

        // 5. Pay Feb's combined bill in full -> settles both Jan & Feb and zeroes Mar previous_balance
        $db->execute(
            "INSERT INTO payments (tenant_id, customer_id, invoice_id, amount, payment_date, payment_method) VALUES (1, ?, ?, ?, '2025-03-03', 'upi')",
            [$custId, $febId, (float)$febRow['final_amount']]
        );
        $febPayId = (int)$db->lastInsertId();
        $billingService->reconcileCustomerInvoices(1, $custId);

        $janAfterFebPay = $billingService->getInvoicePaymentSummary(1, $janId);
        $marAfterFebPay = $db->fetchOne("SELECT previous_balance FROM invoices WHERE id = ?", [$marId]);
        if ($janAfterFebPay['payment_status'] !== 'paid' || $janAfterFebPay['balance_due'] > 0.01) {
            throw new \Exception("Jan invoice should be marked paid after Feb combined bill was paid: " . json_encode($janAfterFebPay));
        }
        if ((float)$marAfterFebPay['previous_balance'] > 0.01) {
            throw new \Exception("Mar previous_balance should become 0 after Feb paid, got {$marAfterFebPay['previous_balance']}");
        }

        // 6. Void Feb payment -> Jan returns to partial and Mar previous_balance restores
        $db->execute("DELETE FROM payments WHERE id = ?", [$febPayId]);
        $billingService->reconcileCustomerInvoices(1, $custId);

        $janAfterVoid = $billingService->getInvoicePaymentSummary(1, $janId);
        $marAfterVoid = $db->fetchOne("SELECT previous_balance FROM invoices WHERE id = ?", [$marId]);
        if ($janAfterVoid['payment_status'] !== 'partial' || abs((float)$marAfterVoid['previous_balance'] - (float)$febRow['final_amount']) > 0.01) {
            throw new \Exception("Voiding Feb payment failed to restore Jan partial / Mar previous_balance");
        }
    } finally {
        $db->execute("DELETE FROM payments WHERE customer_id = ?", [$custId]);
        $db->execute("DELETE FROM invoices WHERE customer_id = ?", [$custId]);
        $db->execute("DELETE FROM daily_deliveries WHERE customer_id = ?", [$custId]);
        $db->execute("DELETE FROM customer_subscriptions WHERE customer_id = ?", [$custId]);
        $db->execute("DELETE FROM customers WHERE id = ?", [$custId]);
    }
}, $passed, $failed);

// TEST 22: All Domain Enums Coverage
runTest("Domain Enums (ChargeType, DeliveryShift, DeliveryStatus, MilkType, PaymentMethod, PaymentStatus)", function () {
    foreach (\App\Enums\ChargeType::cases() as $case) {
        if ($case->label() === '' || $case->shortLabel() === '' || $case->description() === '') {
            throw new \Exception("ChargeType metadata empty for {$case->value}");
        }
    }
    foreach (\App\Enums\DeliveryShift::cases() as $case) {
        if ($case->label() === '' || $case->icon() === '') {
            throw new \Exception("DeliveryShift metadata empty for {$case->value}");
        }
    }
    foreach (\App\Enums\DeliveryStatus::cases() as $case) {
        if ($case->label() === '' || $case->badgeClass() === '' || $case->icon() === '') {
            throw new \Exception("DeliveryStatus metadata empty for {$case->value}");
        }
    }
    foreach (\App\Enums\MilkType::cases() as $case) {
        if ($case->label() === '' || $case->icon() === '' || $case->badgeClass() === '') {
            throw new \Exception("MilkType metadata empty for {$case->value}");
        }
    }
    if (count(\App\Enums\MilkType::options()) !== 2) {
        throw new \Exception("MilkType::options() count mismatch");
    }
    foreach (\App\Enums\PaymentMethod::cases() as $case) {
        if ($case->label() === '') {
            throw new \Exception("PaymentMethod label empty for {$case->value}");
        }
    }
    foreach (\App\Enums\PaymentStatus::cases() as $case) {
        if ($case->label() === '' || $case->badgeClass() === '') {
            throw new \Exception("PaymentStatus metadata empty for {$case->value}");
        }
    }
}, $passed, $failed);

// TEST 23: Global Helpers & Calendar Matrix Coverage
runTest("Global Helpers (env, formatDate, url, asset, assetDataUri, milk helpers, buildCalendarMatrix)", function () {
    if (env('APP_NAME', 'DoodhBee') === '') {
        throw new \Exception("env() helper returned empty APP_NAME");
    }
    if (!is_bool(isDemoMode())) {
        throw new \Exception("isDemoMode() must return bool");
    }
    if (e('<script>') !== '&lt;script&gt;') {
        throw new \Exception("e() escaping failed");
    }
    if (formatMoney(1234.5) !== '₹1,234.50') {
        throw new \Exception("formatMoney failed");
    }
    if (formatDate(null) !== '-' || formatDate('not-a-date') !== '-' || formatDate('2026-11-05') !== '05 Nov 2026') {
        throw new \Exception("formatDate failed");
    }
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_SERVER['REQUEST_URI'] = '/customers';
    if (!str_contains(url('/'), '/') || !str_contains(url('/customers'), '/customers')) {
        throw new \Exception("url() helper failed");
    }
    if (!str_contains(asset('public/css/app.css'), 'css/app.css')) {
        throw new \Exception("asset() helper failed");
    }
    if (assetDataUri('nonexistent_asset_xyz.png') !== '') {
        throw new \Exception("assetDataUri() should return empty string for missing file");
    }
    // Find an existing asset in public/ if present
    $publicLogo = dirname(__DIR__) . '/public/images/doodhbee-logo.png';
    if (file_exists($publicLogo)) {
        $uri = assetDataUri('images/doodhbee-logo.png');
        $uri2 = assetDataUri('public/images/doodhbee-logo.png');
        if (!str_starts_with($uri, 'data:image/png;base64,') || $uri !== $uri2) {
            throw new \Exception("assetDataUri() failed for existing image");
        }
    }
    if (!isActiveRoute('/customers') || isActiveRoute('/invoices')) {
        throw new \Exception("isActiveRoute() mismatch");
    }
    if (parseMilkTypes('') !== ['cow'] || parseMilkTypes('cow, buffalo') !== ['cow', 'buffalo']) {
        throw new \Exception("parseMilkTypes() failed");
    }
    $badges = formatMilkTypesBadge('cow,buffalo,goat');
    if (!str_contains($badges, 'Cow') || !str_contains($badges, 'Buffalo') || !str_contains($badges, 'Goat')) {
        throw new \Exception("formatMilkTypesBadge() failed");
    }
    if (formatMilkTypeText('cow,buffalo,goat') !== 'Cow Milk & Buffalo Milk & Goat Milk') {
        throw new \Exception("formatMilkTypeText() failed");
    }

    // Dynamic calendar matrix
    $dyn = buildCalendarMatrix([
        'itemized_deliveries' => [
            ['date' => '2026-11-01', 'shift' => 'morning', 'status' => 'delivered', 'quantity' => 2.5, 'notes' => 'Extra'],
            ['date' => '2026-11-02', 'shift' => 'morning', 'status' => 'skipped', 'quantity' => 0, 'notes' => 'Away'],
            ['date' => '2026-11-03', 'shift' => 'morning', 'status' => 'leave', 'quantity' => 0, 'notes' => 'Vacation'],
        ],
    ], 2026, 11);
    if ($dyn['days_in_month'] !== 30 || $dyn['matrix'][1]['status'] !== 'delivered' || $dyn['matrix'][2]['status'] !== 'skipped' || $dyn['matrix'][3]['status'] !== 'leave' || $dyn['matrix'][4]['status'] !== 'unrecorded') {
        throw new \Exception("Dynamic buildCalendarMatrix failed");
    }
    // Precomputed calendar matrix passthrough
    $pre = buildCalendarMatrix([
        'calendar_matrix' => $dyn['matrix'],
        'first_day_of_week' => $dyn['first_day_of_week'],
        'days_in_month' => 30,
    ], 2026, 11);
    if ($pre['days_in_month'] !== 30 || count($pre['matrix']) !== 30) {
        throw new \Exception("Precomputed buildCalendarMatrix failed");
    }
}, $passed, $failed);

// TEST 24: CustomerCsvService (Sample, Export, Header Mapping & Import Validation)
runTest("CustomerCsvService: Sample, Export & Import Parsing/Validation", function () {
    $csvSvc = new \App\Services\CustomerCsvService();
    $products = [
        ['id' => 1, 'name' => 'Cow Milk', 'code' => 'cow', 'unit' => 'L', 'default_rate' => 60.0],
        ['id' => 2, 'name' => 'Buffalo Milk', 'code' => 'buffalo', 'unit' => 'L', 'default_rate' => 70.0],
        ['id' => 3, 'name' => 'Paneer', 'code' => 'paneer', 'unit' => 'kg', 'default_rate' => 400.0],
    ];

    if ($csvSvc->getProductCsvPrefix($products[0]) !== 'Cow' || $csvSvc->getProductCsvPrefix($products[1]) !== 'Buffalo' || $csvSvc->getProductCsvPrefix($products[2]) !== 'Paneer') {
        throw new \Exception("getProductCsvPrefix failed");
    }
    if ($csvSvc->normalizeShift('m') !== 'morning' || $csvSvc->normalizeShift('pm') !== 'evening' || $csvSvc->normalizeShift('both') !== 'both') {
        throw new \Exception("normalizeShift failed");
    }

    $sample = $csvSvc->buildSampleCsv($products, true);
    if (!str_starts_with($sample['csv'], "\xEF\xBB\xBF") || !str_contains($sample['csv'], 'Aarav Sharma')) {
        throw new \Exception("buildSampleCsv failed");
    }
    $singleSample = $csvSvc->buildSampleCsv([$products[0]], false);
    if (!str_contains($singleSample['csv'], '60.00')) {
        throw new \Exception("Single-product buildSampleCsv failed");
    }

    $export = $csvSvc->buildExportCsv([
        [
            'id' => 10,
            'name' => 'Test Export User',
            'phone' => '9822099999',
            'address' => 'Flat 1',
            'route_name' => 'Main Route',
            'status' => 'active',
            'created_at' => '2026-11-01 10:00:00',
            'subscriptions' => [
                ['product_id' => 1, 'product_code' => 'cow', 'default_quantity' => 2.0, 'effective_rate' => 65.0, 'shift' => 'morning'],
            ],
        ],
    ], $products, false);
    if (!str_contains($export['csv'], 'Test Export User') || !str_contains($export['csv'], '65.00')) {
        throw new \Exception("buildExportCsv failed");
    }

    // Error cases
    $emptyRes = $csvSvc->parseImportCsv('', $products, [], false);
    if (empty($emptyRes['error'])) {
        throw new \Exception("Empty CSV should return error");
    }
    $badHeaderRes = $csvSvc->parseImportCsv("ColA,ColB\n1,2\n", $products, [], false);
    if (empty($badHeaderRes['error'])) {
        throw new \Exception("Missing Name/Phone header should return error");
    }

    // Valid + skip + update cases
    $csvInput = "\xEF\xBB\xBFName,Phone,Address,Route,Cow Qty (L),Cow Rate,Cow Shift,Status\n"
        . ",9822000001,Addr,Route,1,60,morning,active\n"
        . "No Qty User,9822000002,Addr,Route,0,60,morning,active\n"
        . "Existing Inactive,9822000003,Addr,Route,1.5,65,am,active\n"
        . "Brand New User,9822000004,Addr,,2.0,68,pm,active\n";
    $existing = [
        ['id' => 55, 'phone' => '9822000003', 'status' => 'inactive'],
    ];

    $skipDupRes = $csvSvc->parseImportCsv($csvInput, $products, $existing, false);
    if ($skipDupRes['skipped'] !== 3 || count($skipDupRes['operations']) !== 1 || $skipDupRes['new_active_slots_needed'] !== 1) {
        throw new \Exception("parseImportCsv skip-dup failed: " . json_encode($skipDupRes));
    }

    $updateRes = $csvSvc->parseImportCsv($csvInput, $products, $existing, true);
    if ($updateRes['skipped'] !== 2 || count($updateRes['operations']) !== 2 || $updateRes['new_active_slots_needed'] !== 2) {
        throw new \Exception("parseImportCsv update-existing failed: " . json_encode($updateRes));
    }
}, $passed, $failed);

// TEST 25: QrCodeService, PdfExportService & MailService Coverage
runTest("QrCodeService, PdfExportService & MailService", function () {
    $upi = \App\Services\QrCodeService::buildUpiUri('dairy@upi', 'Krishna Dairy', 500.5, 'Nov Bill');
    if (!str_contains($upi, 'pa=dairy@upi') || !str_contains($upi, 'am=500.50')) {
        throw new \Exception("buildUpiUri failed");
    }
    $tagCustom = \App\Services\QrCodeService::renderQrTag('images/doodhbee-logo.png', null, 'Krishna', 100);
    $tagNative = \App\Services\QrCodeService::renderQrTag(null, 'dairy@upi', 'Krishna', 100);
    $tagEmpty = \App\Services\QrCodeService::renderQrTag(null, null, 'Krishna', 100);
    if (!str_contains($tagCustom, '<img') || !str_contains($tagNative, 'data:image/') || !str_contains($tagEmpty, 'No UPI QR Configured')) {
        throw new \Exception("renderQrTag branches failed");
    }

    // PdfExportService
    $html = '<html><body><h1>Invoice</h1><img src="/images/doodhbee-logo.png" /><img src="https://example.com/x.png" /></body></html>';
    $inlined = \App\Services\PdfExportService::inlineLocalImages($html, dirname(__DIR__));
    if (!str_contains($inlined, 'https://example.com/x.png')) {
        throw new \Exception("inlineLocalImages altered remote URL");
    }
    $a4Bytes = \App\Services\PdfExportService::renderPdfBytes('<html><body><p>A4 PDF</p></body></html>', 'A4');
    $t80Bytes = \App\Services\PdfExportService::renderPdfBytes('<html><body><p>80mm</p></body></html>', 'thermal80');
    $t58Bytes = \App\Services\PdfExportService::renderPdfBytes('<html><body><p>58mm</p></body></html>', 'thermal58');
    if (!str_starts_with($a4Bytes, '%PDF-') || !str_starts_with($t80Bytes, '%PDF-') || !str_starts_with($t58Bytes, '%PDF-')) {
        throw new \Exception("PdfExportService did not generate valid PDF bytes");
    }

    // MailService
    $mail = new \App\Services\MailService();
    $badMail = $mail->send('invalid-email', 'User', 'Subj', '<p>Hi</p>');
    if ($badMail['success'] !== false || $badMail['status'] !== 'skipped') {
        throw new \Exception("MailService should reject invalid email");
    }
    $okMail = $mail->send('test@example.com', 'User', 'Subj', '<p>Hi</p>');
    if ($okMail['success'] !== true) {
        throw new \Exception("MailService test mode send failed");
    }
    $refBuild = new \ReflectionMethod($mail, 'buildMimeMessage');
    $refBuild->setAccessible(true);
    $mime = $refBuild->invoke($mail, 'from@example.com', 'From', 'to@example.com', 'To', 'Subj', '<p>Body</p>', [
        ['filename' => 'bill.pdf', 'content' => '%PDF-1.4', 'mime' => 'application/pdf'],
    ]);
    if (empty($mime['headers']) || !str_contains($mime['body'], 'bill.pdf')) {
        throw new \Exception("MailService::buildMimeMessage failed");
    }
    $refSmtp = new \ReflectionMethod($mail, 'sendViaSmtp');
    $refSmtp->setAccessible(true);
    $smtpFail = $refSmtp->invoke($mail, '127.0.0.1', 59999, 'tls', 'u', 'p', 'a@b.com', 'c@d.com', $mime['headers'], $mime['body']);
    if ($smtpFail['success'] !== false || $smtpFail['status'] !== 'failed') {
        throw new \Exception("MailService::sendViaSmtp unreachable port should fail gracefully");
    }
}, $passed, $failed);

// TEST 26: ProductService, RouteService & StaffService Edge Cases
runTest("ProductService, RouteService & StaffService CRUD and Guard Coverage", function () use ($db) {
    $prodSvc = new \App\Services\ProductService();
    $routeSvc = new \App\Services\RouteService();
    $staffSvc = new \App\Services\StaffService();

    $pId1 = $prodSvc->createProduct(1, 'Unit Test Curd', 'ut_curd_' . time(), 'kg', 90.0, 99);
    $pId2 = $prodSvc->createProduct(1, 'Unit Test Ghee', '', 'L', 650.0, 100);
    $createdRouteId = 0;
    $createdStaffId = 0;
    $tmpCustId = 0;

    try {
        if (!$prodSvc->toggleProduct(1, $pId1) || $prodSvc->toggleProduct(1, 9999999)) {
            throw new \Exception("ProductService::toggleProduct failed");
        }
        // Hard delete product without subscriptions
        $prodSvc->deleteProduct(1, $pId2);

        // Create temporary customer and test legacy sync + soft-delete of subscribed product
        $mainRoute = $routeSvc->ensureDefaultRoute(1);
        $db->execute(
            "INSERT INTO customers (tenant_id, route_id, name, phone, milk_types, status)
             VALUES (1, ?, 'Legacy Sync Cust', '9800000123', 'cow,buffalo', 'active')",
            [(int)$mainRoute['id']]
        );
        $tmpCustId = (int)$db->lastInsertId();
        $legacySubs = $prodSvc->getCustomerSubscriptions(1, $tmpCustId);
        if (count($legacySubs) < 2) {
            throw new \Exception("Legacy cow,buffalo sync failed");
        }
        // Test buffalo-only legacy sync
        $db->execute("DELETE FROM customer_subscriptions WHERE customer_id = ?", [$tmpCustId]);
        $db->execute("UPDATE customers SET milk_types = 'buffalo' WHERE id = ?", [$tmpCustId]);
        $bufSubs = $prodSvc->getCustomerSubscriptions(1, $tmpCustId);
        if (count($bufSubs) !== 1 || $bufSubs[0]['product_code'] !== 'buffalo') {
            throw new \Exception("Legacy buffalo sync failed");
        }
        // Subscribe to pId1 then deleteProduct -> soft deactivate
        $prodSvc->saveCustomerSubscriptions(1, $tmpCustId, [
            ['product_id' => $pId1, 'quantity' => 1.0, 'shift' => 'morning', 'is_active' => true],
        ]);
        $prodSvc->deleteProduct(1, $pId1);
        $softDeleted = $db->fetchOne("SELECT is_active FROM products WHERE id = ?", [$pId1]);
        if ((int)$softDeleted['is_active'] !== 0) {
            throw new \Exception("Subscribed product delete should soft-deactivate");
        }

        // RouteService guards & CRUD
        $route = $routeSvc->createRoute(1, 'Unit Test Route ' . time(), 'Desc');
        $createdRouteId = (int)$route['id'];
        $fetched = $routeSvc->getRouteById($createdRouteId, 1);
        if (!$fetched || $routeSvc->getRouteById(9999999, 1) !== null) {
            throw new \Exception("RouteService::getRouteById mismatch");
        }
        $updated = $routeSvc->updateRoute($createdRouteId, 1, $route['name'] . ' Edited', 'New Desc', 5);
        if ($updated['sort_order'] != 5) {
            throw new \Exception("RouteService::updateRoute failed");
        }
        $toggled = $routeSvc->toggleRoute($createdRouteId, 1);
        if ($toggled['is_active'] !== false) {
            throw new \Exception("RouteService::toggleRoute failed");
        }
        foreach ([
            fn() => $routeSvc->createRoute(1, ''),
            fn() => $routeSvc->createRoute(1, 'Main Route'),
            fn() => $routeSvc->updateRoute(9999999, 1, 'X'),
            fn() => $routeSvc->updateRoute($createdRouteId, 1, ''),
            fn() => $routeSvc->updateRoute($createdRouteId, 1, 'Main Route'),
            fn() => $routeSvc->toggleRoute(9999999, 1),
            fn() => $routeSvc->deleteRoute(9999999, 1),
        ] as $badCall) {
            $threw = false;
            try { $badCall(); } catch (\Throwable) { $threw = true; }
            if (!$threw) throw new \Exception("Expected RouteService guard exception");
        }
        $mainRoute = $routeSvc->ensureDefaultRoute(1);
        $threwMain = false;
        try { $routeSvc->deleteRoute((int)$mainRoute['id'], 1); } catch (\InvalidArgumentException) { $threwMain = true; }
        if (!$threwMain) throw new \Exception("Main Route deletion must be blocked");

        $routeSvc->deleteRoute($createdRouteId, 1);
        $createdRouteId = 0;

        // StaffService guards & CRUD
        $staff = $staffSvc->createStaff(1, 'Unit Staff', '9811122233', 'pass1234', 9999999, 'invalid_role', 'staff@ut.test');
        $createdStaffId = (int)$staff['id'];
        $staffSvc->updateStaff($createdStaffId, 1, 'Unit Staff 2', '9811122233', 'pass5678', null, 'admin', 'staff2@ut.test');
        $staffSvc->toggleStaff($createdStaffId, 1);
        foreach ([
            fn() => $staffSvc->createStaff(1, '', '9811122234', 'pass1234'),
            fn() => $staffSvc->createStaff(1, 'A', '123', 'pass1234'),
            fn() => $staffSvc->createStaff(1, 'A', '9811122234', '12'),
            fn() => $staffSvc->updateStaff(9999999, 1, 'A', '9811122234'),
            fn() => $staffSvc->updateStaff($createdStaffId, 1, '', '9811122234'),
            fn() => $staffSvc->updateStaff($createdStaffId, 1, 'A', '123'),
            fn() => $staffSvc->updateStaff($createdStaffId, 1, 'A', '9811122234', '12'),
            fn() => $staffSvc->toggleStaff(9999999, 1),
            fn() => $staffSvc->deleteStaff(9999999, 1),
        ] as $badStaff) {
            $threw = false;
            try { $badStaff(); } catch (\Throwable) { $threw = true; }
            if (!$threw) throw new \Exception("Expected StaffService guard exception");
        }
        $staffSvc->deleteStaff($createdStaffId, 1);
        $createdStaffId = 0;
    } finally {
        if ($createdStaffId > 0) $db->execute("DELETE FROM tenant_users WHERE id = ?", [$createdStaffId]);
        if ($createdRouteId > 0) $db->execute("DELETE FROM routes WHERE id = ?", [$createdRouteId]);
        if ($tmpCustId > 0) {
            $db->execute("DELETE FROM customer_subscriptions WHERE customer_id = ?", [$tmpCustId]);
            $db->execute("DELETE FROM customers WHERE id = ?", [$tmpCustId]);
        }
        $db->execute("DELETE FROM customer_subscriptions WHERE product_id IN (?, ?)", [$pId1, $pId2]);
        $db->execute("DELETE FROM products WHERE id IN (?, ?)", [$pId1, $pId2]);
    }
}, $passed, $failed);

// TEST 27: QuotaService Plans, Capacity Blocks, Renewals & RazorpayService Signatures
runTest("QuotaService (Plans, Blocks, Renewals) & RazorpayService Signatures", function () use ($db, $quotaService) {
    $quotaService->ensureDefaultPlans();
    $plans = $quotaService->getPlans(false);
    $freePlan = $quotaService->getFreePlan();
    $starterPlan = $quotaService->getPlanByCode('starter');
    if (empty($plans) || !$freePlan || !$starterPlan || $quotaService->getPlanById(9999999) !== null) {
        throw new \Exception("QuotaService plan lookup failed");
    }

    // Create & toggle a temporary plan
    $tmpPlan = $quotaService->savePlan([
        'name' => 'Unit Test Plan',
        'code' => 'ut_plan_' . time(),
        'customer_limit' => 250,
        'monthly_price' => 350,
        'yearly_price' => 3500,
        'description' => 'Temp plan',
        'is_active' => 1,
    ]);
    $tmpPlanId = (int)$tmpPlan['id'];
    try {
        $quotaService->savePlan([
            'name' => 'Unit Test Plan Updated',
            'customer_limit' => 260,
            'monthly_price' => 360,
            'yearly_price' => 3600,
        ], $tmpPlanId);
        $toggled = $quotaService->togglePlan($tmpPlanId);
        if ($toggled['is_active'] !== false) {
            throw new \Exception("togglePlan failed");
        }
        $threwFree = false;
        try { $quotaService->togglePlan((int)$freePlan['id']); } catch (\InvalidArgumentException) { $threwFree = true; }
        if (!$threwFree) throw new \Exception("Free plan toggle should fail");

        // Temporary tenant for block purchases & renewals
        $db->execute(
            "INSERT INTO tenants (business_name, owner_name, phone, email, password_hash, status)
             VALUES ('Quota UT Dairy', 'UT Owner', '9800000999', 'quotaut@example.com', 'hash', 'active')"
        );
        $tmpTenantId = (int)$db->lastInsertId();
        try {
            $q1 = $quotaService->upgradeCapacity($tmpTenantId, 1, 'monthly');
            if ($q1['purchased_blocks'] !== 1) {
                throw new \Exception("First block purchase failed");
            }
            $q2 = $quotaService->upgradeCapacity($tmpTenantId, 1, 'yearly');
            if ($q2['purchased_blocks'] !== 2) {
                throw new \Exception("Additive block purchase failed");
            }
            $threwZero = false;
            try { $quotaService->upgradeCapacity($tmpTenantId, 0); } catch (\InvalidArgumentException) { $threwZero = true; }
            if (!$threwZero) throw new \Exception("Zero blocks should fail");
            $growthPlan = $quotaService->getPlanByCode('growth');
            $q3 = $quotaService->applyPlanSubscription($tmpTenantId, (int)$growthPlan['id'], 'monthly');
            $q4 = $quotaService->renewSubscription($tmpTenantId, 'monthly');
            if ($q3['payment_status'] !== 'active' || $q4['payment_status'] !== 'active') {
                throw new \Exception("renewSubscription failed");
            }
        } finally {
            $db->execute("DELETE FROM subscription_invoices WHERE tenant_id = ?", [$tmpTenantId]);
            $db->execute("DELETE FROM tenant_subscriptions WHERE tenant_id = ?", [$tmpTenantId]);
            $db->execute("DELETE FROM tenants WHERE id = ?", [$tmpTenantId]);
        }
    } finally {
        $db->execute("DELETE FROM subscription_plans WHERE id = ?", [$tmpPlanId]);
    }

    // RazorpayService signature & webhook validation
    $rzp = new \App\Services\RazorpayService($db, $quotaService);
    $pub = $rzp->getPublicConfig();
    if (!array_key_exists('configured', $pub)) {
        throw new \Exception("Razorpay getPublicConfig failed");
    }
    if ($rzp->verifyPaymentSignature('', 'p', 's') !== false || $rzp->verifyWebhookSignature('body', '') !== false) {
        throw new \Exception("Razorpay empty signature check should return false");
    }
}, $passed, $failed);

// TEST 28: Core Framework (Env, RateLimiter, Request, Response, Router, View, Bootstrap, Database)
runTest("Core Framework Components (Env, RateLimiter, Request, Response, Router, View, Bootstrap)", function () use ($db) {
    // Env custom temp .env file
    $tmpDir = sys_get_temp_dir() . '/doodhbee_env_test_' . getmypid();
    @mkdir($tmpDir, 0755, true);
    file_put_contents($tmpDir . '/.env', "# Comment\nMALFORMED_LINE\nUT_STR=\"hello world\"\nUT_INLINE=abc # inline\nUT_BOOL=true\nUT_NULL=null\nUT_EMPTY=empty\n");
    \App\Core\Env::load($tmpDir);
    if (\App\Core\Env::get('UT_STR') !== 'hello world' || \App\Core\Env::get('UT_BOOL') !== true || \App\Core\Env::get('UT_NULL') !== null || \App\Core\Env::get('UT_EMPTY') !== '') {
        throw new \Exception("Env parsing failed");
    }
    @unlink($tmpDir . '/.env');
    @rmdir($tmpDir);
    \App\Core\Env::load();

    // RateLimiter
    $rlKey = 'ut_rl_' . getmypid();
    \App\Core\RateLimiter::reset($rlKey);
    $c0 = \App\Core\RateLimiter::check($rlKey, 2, 60);
    if ($c0['limited'] !== false || $c0['remaining'] !== 2) {
        throw new \Exception("RateLimiter initial check failed");
    }
    \App\Core\RateLimiter::hit($rlKey, 60);
    \App\Core\RateLimiter::hit($rlKey, 60);
    $c2 = \App\Core\RateLimiter::check($rlKey, 2, 60);
    if ($c2['limited'] !== true || $c2['remaining'] !== 0) {
        throw new \Exception("RateLimiter limit trigger failed");
    }
    \App\Core\RateLimiter::reset($rlKey);

    // Response intercept mode (json, redirect, html, error)
    \App\Core\Response::beginIntercept();
    if (!\App\Core\Response::isIntercepting()) {
        throw new \Exception("Response should be in intercept mode");
    }
    try { \App\Core\Response::json(['ok' => true], 201, ['X-Test' => '1']); } catch (\App\Core\HttpResponseException) {}
    $dJson = \App\Core\Response::getInterceptedData();
    \App\Core\Response::redirect('/target', 301);
    $dRedir = \App\Core\Response::getInterceptedData();
    \App\Core\Response::html('<p>Hi</p>', 200, ['X-Html' => '1']);
    $dHtml = \App\Core\Response::getInterceptedData();
    \App\Core\Response::error('Bad input', 422);
    $dErr = \App\Core\Response::getInterceptedData();
    \App\Core\Response::endIntercept();
    if ($dJson['status'] !== 201 || $dRedir['redirect'] !== '/target' || $dHtml['html'] !== '<p>Hi</p>' || $dErr['status'] !== 422) {
        throw new \Exception("Response intercept mode failed");
    }

    // Request methods & path resolution
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/doodhbee/index.php/customers/42';
    $_SERVER['SCRIPT_NAME'] = '/doodhbee/index.php';
    $_SERVER['HTTP_HX_REQUEST'] = 'true';
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    $_POST = ['foo' => 'bar'];
    $_GET = ['page' => '2'];
    $req = new \App\Core\Request();
    if (!$req->isPost() || $req->isGet() || !$req->isHtmx() || !$req->isAjax() || $req->get('page') !== '2' || $req->post('foo') !== 'bar' || $req->input('page') !== '2' || !$req->has('foo') || $req->file('missing') !== null || $req->server('SCRIPT_NAME') !== '/doodhbee/index.php') {
        throw new \Exception("Request accessors failed");
    }
    $intReq = \App\Core\Request::createInternal('GET', '/api/test', ['a' => 1], 'tok123');
    if (!$intReq->isInternal() || !$intReq->hasBearerToken() || $intReq->json('x', 'def') !== 'def') {
        throw new \Exception("Request::createInternal failed");
    }
    unset($_SERVER['HTTP_HX_REQUEST'], $_SERVER['HTTP_X_REQUESTED_WITH'], $_SERVER['HTTP_AUTHORIZATION']);

    // Router methods & CSRF & 404
    $router = new \App\Core\Router();
    $hitRoute = false;
    $router->put('/ut/{id}', function (\App\Core\Request $r, array $p) use (&$hitRoute) {
        $hitRoute = ($p['id'] === '99');
    });
    $router->patch('/ut/{id}', fn() => null);
    $router->any('/ut-any', fn() => null);
    $_SERVER['REQUEST_METHOD'] = 'PUT';
    $_SERVER['REQUEST_URI'] = '/ut/99';
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    \App\Core\Auth::startSession();
    $_POST = ['csrf_token' => \App\Core\Auth::csrfToken()];
    $_GET = [];
    $router->dispatch(new \App\Core\Request());
    if (!$hitRoute) {
        throw new \Exception("Router PUT dispatch failed");
    }

    // Router external API CSRF block (419)
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/api/ut-blocked';
    $_POST = [];
    try {
        ob_start();
        $router->dispatch(new \App\Core\Request());
        ob_end_clean();
    } catch (\App\Core\HttpResponseException $e) {
        ob_end_clean();
        if ($e->statusCode !== 419) {
            throw new \Exception("Expected 419 CSRF block, got {$e->statusCode}");
        }
    }

    // View error guards & partial rendering
    $partial = \App\Core\View::renderPartial('errors/404', ['path' => '/missing']);
    if ($partial === '') {
        throw new \Exception("View::renderPartial errors/404 empty");
    }
    $threwView = false;
    try { \App\Core\View::renderPartial('does/not/exist'); } catch (\RuntimeException) { $threwView = true; }
    if (!$threwView) throw new \Exception("Missing view should throw RuntimeException");

    // Database transaction commit & rollback
    $txResult = $db->transaction(fn() => 'ok');
    if ($txResult !== 'ok') {
        throw new \Exception("Database transaction commit failed");
    }
    $threwTx = false;
    try {
        $db->transaction(function () {
            throw new \RuntimeException("rollback test");
        });
    } catch (\RuntimeException) {
        $threwTx = true;
    }
    if (!$threwTx) {
        throw new \Exception("Database transaction rollback test failed");
    }

    // Bootstrap init (restore exception handler & error_reporting afterwards)
    $prevErr = error_reporting(0);
    @\App\Core\Bootstrap::init();
    error_reporting($prevErr);
    restore_exception_handler();

    // Auth CSRF field & helpers
    if (!str_contains(\App\Core\Auth::csrfField(), 'csrf_token')) {
        throw new \Exception("Auth::csrfField failed");
    }
}, $passed, $failed);

// TEST 29: Deep Coverage for DeliveryService, BillingService, QuotaService, SubscriptionInvoiceService, RazorpayService, PdfExportService & Helpers
runTest("Deep Service & Helper Edge Cases (Delivery, Billing, Quota, SubscriptionInvoice, Razorpay, PDF, Helpers)", function () use ($db, $deliveryService, $billingService, $quotaService) {
    $routeSvc = new \App\Services\RouteService();
    $mainRoute = $routeSvc->ensureDefaultRoute(1);
    $mainRouteId = (int)$mainRoute['id'];

    // 1. Helpers & PdfExportService image MIME coverage
    $tmpImgDir = dirname(__DIR__) . '/public/uploads';
    if (!is_dir($tmpImgDir)) {
        @mkdir($tmpImgDir, 0755, true);
    }
    $tmpImgs = [];
    foreach (['jpg' => 'JPG', 'svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>', 'webp' => 'WEBP', 'gif' => 'GIF', 'bin' => 'BIN'] as $ext => $bytes) {
        $fName = "ut_cov_{$ext}." . $ext;
        $full = $tmpImgDir . '/' . $fName;
        file_put_contents($full, $bytes);
        $tmpImgs[] = $full;
        if (assetDataUri("uploads/{$fName}") === '') {
            throw new \Exception("assetDataUri failed for {$ext}");
        }
        \App\Services\PdfExportService::inlineLocalImages("<img src=\"/doodhbee/uploads/{$fName}\" />", dirname(__DIR__));
    }
    foreach ($tmpImgs as $f) {
        @unlink($f);
    }
    if (assetDataUri('uploads/favicon.ico') === '' && file_exists(dirname(__DIR__) . '/public/favicon.ico')) {
        if (!str_starts_with(assetDataUri('favicon.ico'), 'data:image/x-icon;base64,')) {
            throw new \Exception("assetDataUri ico failed");
        }
    }
    if (formatMilkTypeText('') !== 'Cow Milk') {
        throw new \Exception("formatMilkTypeText empty fallback failed");
    }

    // 2. DeliveryService edge cases (numeric route filter, legacy customer sync, pending bulk deliver, monthFill, month card)
    $db->execute(
        "INSERT INTO customers (tenant_id, route_id, name, phone, milk_types, status)
         VALUES (1, ?, 'Deep Deliv UT', '9800011223', 'cow', 'active')",
        [$mainRouteId]
    );
    $cid = (int)$db->lastInsertId();
    try {
        // Run-sheet before any customer_subscriptions exist -> triggers legacy sync inside getRunSheet
        $rs = $deliveryService->getRunSheet(1, '2025-05-10', 'morning', (string)$mainRouteId, 'Deep Deliv UT');
        if (empty($rs['items'])) {
            throw new \Exception("Numeric route filter in getRunSheet returned empty");
        }
        // Mark pending rows delivered in bulk
        $marked = $deliveryService->markAllPendingAsDelivered(1, '2025-05-10', 'morning');
        if ($marked < 1) {
            throw new \Exception("markAllPendingAsDelivered did not mark pending rows");
        }
        // fillMonthDeliveries validation + route filter
        foreach ([
            fn() => $deliveryService->fillMonthDeliveries(1, 1999, 5),
            fn() => $deliveryService->fillMonthDeliveries(1, 2025, 13),
            fn() => $deliveryService->getCustomerMonthSheet(1, 9999999, 2025, 5),
            fn() => $deliveryService->saveCustomerMonthSheet(1, 9999999, 2025, 5, []),
        ] as $badCall) {
            $threw = false;
            try { $badCall(); } catch (\InvalidArgumentException) { $threw = true; }
            if (!$threw) throw new \Exception("Expected DeliveryService InvalidArgumentException");
        }
        $mfRoute = $deliveryService->fillMonthDeliveries(1, 2025, 5, [
            'route_name' => 'Main Route',
            'shift' => 'both',
            'overwrite' => false,
            'customer_id' => $cid,
        ]);
        if ($mfRoute['days_in_month'] !== 31) {
            throw new \Exception("monthFill with route failed");
        }
        // fillMonthDeliveries with nonexistent route -> empty customers branch
        $emptyMf = $deliveryService->fillMonthDeliveries(1, 2025, 5, ['route_name' => 'Nonexistent Route XYZ']);
        if ($emptyMf['customers_processed'] !== 0) {
            throw new \Exception("Expected 0 customers_processed for unknown route");
        }

        // fillMonthDeliveries on legacy customer without customer_subscriptions
        $db->execute("DELETE FROM daily_deliveries WHERE customer_id = ? AND delivery_date LIKE '2025-06-%'", [$cid]);
        $db->execute("DELETE FROM customer_subscriptions WHERE customer_id = ?", [$cid]);
        $mfLegacy = $deliveryService->fillMonthDeliveries(1, 2025, 6, ['customer_id' => $cid, 'shift' => 'morning']);
        if ($mfLegacy['customers_processed'] !== 1) {
            throw new \Exception("fillMonthDeliveries legacy sync failed");
        }

        // getRunSheet with evening shift when sub is morning-only + pending multi-product
        $db->execute("UPDATE customer_subscriptions SET shift = 'morning' WHERE customer_id = ?", [$cid]);
        $rsEve = $deliveryService->getRunSheet(1, '2025-05-11', 'evening', null, 'Deep Deliv UT');
        if (empty($rsEve['items'])) {
            throw new \Exception("getRunSheet evening fallback failed");
        }

        // daily_deliveries WITHOUT daily_delivery_items -> triggers subscription fallback in getRunSheet & getCustomerMonthSheet
        $db->execute("DELETE FROM daily_deliveries WHERE customer_id = ? AND delivery_date IN ('2025-05-12', '2025-05-13')", [$cid]);
        $db->execute("INSERT INTO daily_deliveries (tenant_id, customer_id, delivery_date, shift, quantity, status) VALUES (1, ?, '2025-05-12', 'morning', 1.0, 'delivered')", [$cid]);
        $db->execute("INSERT INTO daily_deliveries (tenant_id, customer_id, delivery_date, shift, quantity, status) VALUES (1, ?, '2025-05-13', 'evening', 0.0, 'skipped')", [$cid]);
        $deliveryService->getRunSheet(1, '2025-05-12', 'morning', null, 'Deep Deliv UT');
        $deliveryService->getCustomerMonthSheet(1, $cid, 2025, 5);

        // Add a leave in May 2025 and clear deliveries -> getCustomerMonthSheet hits leave & legacy sync
        $db->execute("DELETE FROM daily_deliveries WHERE customer_id = ? AND delivery_date LIKE '2025-05-%'", [$cid]);
        $db->execute("DELETE FROM customer_subscriptions WHERE customer_id = ?", [$cid]);
        $db->execute("INSERT INTO customer_leaves (tenant_id, customer_id, start_date, end_date, reason) VALUES (1, ?, '2025-05-03', '2025-05-03', 'UT Leave')", [$cid]);
        $card = $deliveryService->getCustomerMonthSheet(1, $cid, 2025, 5);
        if ($card['summary']['leave_shifts'] < 1) {
            throw new \Exception("getCustomerMonthSheet leave shift mismatch");
        }
        // saveCustomerMonthSheet with out-of-range date and invalid shift/status fallback
        $deliveryService->saveCustomerMonthSheet(1, $cid, 2025, 5, [
            ['date' => '2025-06-01', 'shift' => 'morning', 'status' => 'delivered', 'quantity' => 1.0],
            ['date' => '2025-05-04', 'shift' => 'invalid_shift', 'status' => 'invalid_status', 'quantity' => 1.5],
        ]);
    } finally {
        $db->execute("DELETE FROM customer_leaves WHERE customer_id = ?", [$cid]);
        $db->execute("DELETE FROM daily_deliveries WHERE customer_id = ?", [$cid]);
        $db->execute("DELETE FROM customer_subscriptions WHERE customer_id = ?", [$cid]);
        $db->execute("DELETE FROM customers WHERE id = ?", [$cid]);
        $db->execute("DELETE FROM daily_deliveries WHERE tenant_id = 1 AND delivery_date = '2025-05-10'");
    }

    // 3. BillingService unallocated payments (before & within period) and empty invoice
    $db->execute(
        "INSERT INTO customers (tenant_id, route_id, name, phone, milk_types, status)
         VALUES (1, ?, 'Deep Bill UT', '9800011224', 'cow', 'active')",
        [$mainRouteId]
    );
    $bcid = (int)$db->lastInsertId();
    try {
        $db->execute("INSERT INTO payments (tenant_id, customer_id, invoice_id, amount, payment_date, payment_method) VALUES (1, ?, NULL, 100.00, '2025-04-20', 'cash')", [$bcid]);
        $db->execute("INSERT INTO payments (tenant_id, customer_id, invoice_id, amount, payment_date, payment_method) VALUES (1, ?, NULL, 50.00, '2025-05-10', 'upi')", [$bcid]);
        $billZero = $billingService->generateOrUpdateInvoice(1, $bcid, 2025, 5);
        if ((float)$billZero['final_amount'] !== 0.0) {
            throw new \Exception("Expected 0 final_amount with unallocated credit");
        }
        $billingService->reconcileCustomerInvoices(1, 9999999);
    } finally {
        $db->execute("DELETE FROM payments WHERE customer_id = ?", [$bcid]);
        $db->execute("DELETE FROM invoices WHERE customer_id = ?", [$bcid]);
        $db->execute("DELETE FROM customers WHERE id = ?", [$bcid]);
    }

    // 4. QuotaService, SubscriptionInvoiceService & RazorpayService edge cases
    $freePlan = $quotaService->getFreePlan();
    $starterPlan = $quotaService->getPlanByCode('starter');
    $quotaService->savePlan(['name' => $freePlan['name'], 'customer_limit' => $freePlan['customer_limit']], (int)$freePlan['id']);
    if ($quotaService->normalizeBillingCycle('') !== 'monthly' || $quotaService->getBlockPrice('yearly') <= 0) {
        throw new \Exception("QuotaService cycle/price helpers failed");
    }
    foreach ([
        fn() => $quotaService->savePlan(['name' => '']),
        fn() => $quotaService->savePlan(['name' => 'X'], 9999999),
        fn() => $quotaService->togglePlan(9999999),
        fn() => $quotaService->normalizeBillingCycle('weekly'),
        fn() => $quotaService->previewPlanSelection(1, 9999999, 'monthly'),
        fn() => $quotaService->previewPlanSelection(1, (int)$freePlan['id'], 'monthly'),
    ] as $badQuota) {
        $threw = false;
        try { $badQuota(); } catch (\InvalidArgumentException) { $threw = true; }
        if (!$threw) throw new \Exception("Expected QuotaService InvalidArgumentException");
    }

    $db->execute(
        "INSERT INTO tenants (business_name, owner_name, phone, email, password_hash, status)
         VALUES ('Deep Quota UT', 'Owner', '9800011225', 'deepq@ut.local', 'hash', 'active')"
    );
    $qtid = (int)$db->lastInsertId();
    try {
        // Apply plan directly when tenant has NO prior tenant_subscriptions row
        $quotaService->applyPlanSubscription($qtid, (int)$starterPlan['id'], 'monthly');
        $invSvc = new \App\Services\SubscriptionInvoiceService($db);
        if (\App\Services\SubscriptionInvoiceService::verifyToken(1, 1, 'short') !== false) {
            throw new \Exception("Short token should fail verifyToken");
        }
        $invRow = $db->fetchOne("SELECT id FROM subscription_invoices WHERE tenant_id = ? ORDER BY id DESC LIMIT 1", [$qtid]);
        if ($invRow) {
            $invSvc->dispatchNotifications((int)$invRow['id']);
            $db->execute("UPDATE tenants SET email = NULL WHERE id = ?", [$qtid]);
            $invSvc->dispatchNotifications((int)$invRow['id']);
        }
        // Mark expired with paid plan_id & test renewSubscription error when blocks=0 and plan_id=NULL
        $db->execute("UPDATE tenant_subscriptions SET payment_status = 'expired' WHERE tenant_id = ?", [$qtid]);
        $qExp = $quotaService->getTenantQuota($qtid);
        if (!$qExp['is_expired']) {
            throw new \Exception("Expired flag not set");
        }
        $db->execute("UPDATE tenant_subscriptions SET payment_status = 'expired', purchased_blocks = 0, plan_id = NULL WHERE tenant_id = ?", [$qtid]);
        $threwNoBlock = false;
        try { $quotaService->renewSubscription($qtid, 'monthly'); } catch (\InvalidArgumentException) { $threwNoBlock = true; }
        if (!$threwNoBlock) throw new \Exception("renewSubscription with 0 blocks should throw");

        // Block-based renewal when plan_id is NULL and purchased_blocks > 0
        $db->execute("UPDATE tenant_subscriptions SET payment_status = 'active', purchased_blocks = 1, plan_id = NULL, valid_until = '2026-12-31' WHERE tenant_id = ?", [$qtid]);
        try {
            $quotaService->renewSubscription($qtid, 'yearly');
        } catch (\InvalidArgumentException) {
            // Expected when Free fallback plan_id is resolved for legacy block-only row
        }
        $quotaService->applyPlanSubscription($qtid, (int)$starterPlan['id'], 'monthly');

        // Blocked downgrade when active_customers > targetLimit (Tenant 1 has >=6 active customers)
        $tinyPlan = $quotaService->savePlan([
            'name' => 'Tiny UT Plan',
            'code' => 'tiny_ut_' . time(),
            'customer_limit' => 2,
            'monthly_price' => 50,
            'yearly_price' => 500,
        ]);
        try {
            $blockedPrev = $quotaService->previewPlanSelection(1, (int)$tinyPlan['id'], 'monthly');
            if ($blockedPrev['allowed'] !== false) {
                throw new \Exception("Expected blocked plan selection when active > limit");
            }
            $threwApplyBlocked = false;
            try { $quotaService->applyPlanSubscription(1, (int)$tinyPlan['id'], 'monthly'); } catch (\InvalidArgumentException) { $threwApplyBlocked = true; }
            if (!$threwApplyBlocked) {
                throw new \Exception("Expected applyPlanSubscription to reject blocked plan");
            }
        } finally {
            $db->execute("DELETE FROM subscription_plans WHERE id = ?", [(int)$tinyPlan['id']]);
        }

        // CustomerCsvService, ProductService, StaffService, BillingService remaining edge lines
        $csvSvc2 = new \App\Services\CustomerCsvService();
        $csvSvc2->mapHeaderColumns(['', 'Name', 'Phone'], [['id' => 0], ['id' => 1, 'name' => 'Cow Milk', 'code' => 'cow', 'unit' => 'L']]);
        $csvSvc2->parseImportCsv("Name,Phone,Cow Qty\n , , \nUser A,9811100011,1\n", [['id' => 1, 'name' => 'Cow Milk', 'code' => 'cow', 'unit' => 'L']], [['id' => 1, 'phone' => '9811100011', 'status' => 'active']], true);

        $prodSvc2 = new \App\Services\ProductService();
        $prodSvc2->saveCustomerSubscriptions(1, 9999999, [['product_id' => 1, 'quantity' => 0]]);

        $staffSvc2 = new \App\Services\StaffService();
        $stA = $staffSvc2->createStaff(1, 'Edge S1', '9811100021', 'pass1234');
        $stB = $staffSvc2->createStaff(1, 'Edge S2', '9811100022', 'pass1234');
        try {
            $staffSvc2->updateStaff((int)$stB['id'], 1, 'Edge S2', '9811100022', null, 9999999, 'bad_role');
            $threwDupSt = false;
            try { $staffSvc2->updateStaff((int)$stB['id'], 1, 'Edge S2', '9811100021'); } catch (\InvalidArgumentException) { $threwDupSt = true; }
            if (!$threwDupSt) throw new \Exception("Expected duplicate staff phone error");
        } finally {
            $db->execute("DELETE FROM tenant_users WHERE id IN (?, ?)", [(int)$stA['id'], (int)$stB['id']]);
        }

        if (($billingService->getInvoicePaymentSummary(1, 9999999)['final_amount'] ?? -1.0) !== 0.0
            || $billingService->getInvoicePaymentSummariesBatch(1, [9999999]) !== []) {
            throw new \Exception("Unknown invoice payment summary mismatch");
        }

        // QuotaService duplicate code auto-suffix + unit size/price helpers + SubscriptionInvoiceService 404s
        $dupP1 = $quotaService->savePlan(['name' => 'DupName UT', 'customer_limit' => 50, 'monthly_price' => 100, 'yearly_price' => 1000]);
        $dupP2 = $quotaService->savePlan(['name' => 'DupName UT', 'customer_limit' => 60, 'monthly_price' => 110, 'yearly_price' => 1100]);
        $db->execute("DELETE FROM subscription_plans WHERE id IN (?, ?)", [(int)$dupP1['id'], (int)$dupP2['id']]);
        if ($quotaService->getPaidTierUnitSize() <= 0 || $quotaService->getPaidTierUnitPrice() <= 0) {
            throw new \Exception("QuotaService unit size/price invalid");
        }
        $threwSubT = false;
        try { $invSvc->generateInvoice(9999999, ['plan_name' => 'X']); } catch (\InvalidArgumentException) { $threwSubT = true; }
        $threwSubI = false;
        try { $invSvc->dispatchNotifications(9999999); } catch (\InvalidArgumentException) { $threwSubI = true; }
        if (!$threwSubT || !$threwSubI) {
            throw new \Exception("Expected SubscriptionInvoiceService InvalidArgumentException");
        }

        // RazorpayService edge cases (createSubscriptionOrder disabled/blocked/<1 INR, webhook bad JSON/missing ids/unknown/already paid)
        $rzp = new \App\Services\RazorpayService($db, $quotaService);
        foreach ([
            fn() => $rzp->verifyAndFulfillOrder($qtid, 'nonexistent_order', 'p1', 's1'),
            fn() => $rzp->createSubscriptionOrder(9999999, (int)$starterPlan['id'], 'monthly'),
        ] as $badRzp) {
            $threw = false;
            try { $badRzp(); } catch (\Throwable) { $threw = true; }
            if (!$threw) throw new \Exception("Expected RazorpayService exception");
        }
        // Temporarily enable Razorpay keys in system_settings to test createSubscriptionOrder validation & webhook error branches
        $prevRzpSet = $db->fetchAll("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('razorpay_enabled','razorpay_key_id','razorpay_key_secret','razorpay_webhook_secret')");
        try {
            foreach ([
                'razorpay_enabled' => '1',
                'razorpay_key_id' => 'rzp_test_ut',
                'razorpay_key_secret' => 'rzp_sec_ut',
                'razorpay_webhook_secret' => 'rzp_wh_ut',
            ] as $sk => $sv) {
                $db->execute("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)", [$sk, $sv]);
            }
            $zeroPlan = $quotaService->savePlan(['name' => 'Zero Rs Plan', 'code' => 'zero_rs_' . time(), 'customer_limit' => 50, 'monthly_price' => 0.50, 'yearly_price' => 0.50]);
            try {
                $threwLt1 = false;
                try { $rzp->createSubscriptionOrder($qtid, (int)$zeroPlan['id'], 'monthly'); } catch (\InvalidArgumentException) { $threwLt1 = true; }
                if (!$threwLt1) throw new \Exception("Expected < Rs 1 error");
            } finally {
                $db->execute("DELETE FROM subscription_plans WHERE id = ?", [(int)$zeroPlan['id']]);
            }
            // Invalid webhook JSON, missing order_id/payment_id, unknown order_id
            $badJson = '{bad';
            $threwBadJson = false;
            try { $rzp->handleWebhook($badJson, hash_hmac('sha256', $badJson, 'rzp_wh_ut')); } catch (\InvalidArgumentException) { $threwBadJson = true; }
            if (!$threwBadJson) throw new \Exception("Expected invalid webhook JSON error");

            $missBody = json_encode(['event' => 'payment.captured', 'payload' => []]);
            $missRes = $rzp->handleWebhook($missBody, hash_hmac('sha256', $missBody, 'rzp_wh_ut'));
            $unkBody = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => 'pay_x', 'order_id' => 'order_missing_x']]]]);
            $unkRes = $rzp->handleWebhook($unkBody, hash_hmac('sha256', $unkBody, 'rzp_wh_ut'));
            if ($missRes['handled'] !== false || $unkRes['handled'] !== false) {
                throw new \Exception("Expected handled=false for missing/unknown webhook order");
            }
        } finally {
            $db->execute("DELETE FROM system_settings WHERE setting_key IN ('razorpay_enabled','razorpay_key_id','razorpay_key_secret','razorpay_webhook_secret')");
            foreach ($prevRzpSet as $row) {
                $db->execute("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)", [$row['setting_key'], $row['setting_value']]);
            }
        }
    } finally {
        $db->execute("DELETE FROM subscription_invoices WHERE tenant_id = ?", [$qtid]);
        $db->execute("DELETE FROM tenant_subscriptions WHERE tenant_id = ?", [$qtid]);
        $db->execute("DELETE FROM tenants WHERE id = ?", [$qtid]);
    }
}, $passed, $failed);

// TEST 30: Deep Core Framework Coverage (Auth, Request, Router, RateLimiter, View, Env, ApiClient, Bootstrap)
runTest("Deep Core Framework Edge Cases (Auth, Request, Router, RateLimiter, View, Env, ApiClient, Bootstrap)", function () {
    // 1. Env edge cases
    \App\Core\Env::load(sys_get_temp_dir() . '/nonexistent_dir_xyz_' . getmypid());
    $_ENV['UT_FALSE'] = 'false';
    if (\App\Core\Env::get('UT_FALSE') !== false) {
        throw new \Exception("Env false parse failed");
    }
    unset($_ENV['UT_FALSE']);

    // 2. RateLimiter corrupt + expired file cleanup
    $rlKey = 'ut_corrupt_' . getmypid();
    $hash = hash('sha256', $rlKey);
    $rlDir = dirname(__DIR__) . '/storage/cache/rate_limit';
    @mkdir($rlDir, 0755, true);
    $rlFile = "{$rlDir}/throttle_{$hash}.json";
    file_put_contents($rlFile, '{bad json');
    $r1 = \App\Core\RateLimiter::check($rlKey);
    file_put_contents($rlFile, json_encode(['attempts' => 5, 'expires_at' => time() - 10]));
    $r2 = \App\Core\RateLimiter::check($rlKey);
    if ($r1['limited'] !== false || $r2['limited'] !== false) {
        throw new \Exception("RateLimiter corrupt/expired cleanup failed");
    }

    // 3. Request edge cases (?r=, PATH_INFO, CONTENT_TYPE/LENGTH, json(), GET validateCsrf)
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['CONTENT_TYPE'] = 'application/json';
    $_SERVER['CONTENT_LENGTH'] = '2';
    $_GET = ['r' => '/deliveries'];
    $reqR = new \App\Core\Request();
    if ($reqR->path() !== '/deliveries' || !$reqR->validateCsrf()) {
        throw new \Exception("Request ?r= path or GET csrf failed");
    }
    $_GET = [];
    $_SERVER['PATH_INFO'] = '/invoices';
    $reqPi = new \App\Core\Request();
    if ($reqPi->path() !== '/invoices') {
        throw new \Exception("Request PATH_INFO failed");
    }
    unset($_SERVER['PATH_INFO'], $_SERVER['CONTENT_TYPE'], $_SERVER['CONTENT_LENGTH']);
    $intPost = \App\Core\Request::createInternal('POST', '/api/x', ['k' => 'v']);
    if ($intPost->json('k') !== 'v' || !is_array($intPost->json())) {
        throw new \Exception("Request::json() failed");
    }

    // 4. Auth edge cases (REDIRECT_HTTP_AUTHORIZATION, X-API-KEY, unauthenticated/forbidden throws)
    \App\Core\Auth::resetApiState();
    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_API_KEY']);
    $threwUnauth = false;
    try { \App\Core\Auth::tenantId(); } catch (\RuntimeException) { $threwUnauth = true; }
    if (!$threwUnauth || \App\Core\Auth::adminId() !== null || \App\Core\Auth::isTenantAdmin()) {
        throw new \Exception("Auth unauthenticated checks failed");
    }
    foreach ([
        fn() => \App\Core\Auth::requireTenant(),
        fn() => \App\Core\Auth::requireAdmin(),
        fn() => \App\Core\Auth::requireApiTenant(),
    ] as $authGuard) {
        $threw = false;
        ob_start();
        try { $authGuard(); } catch (\App\Core\HttpResponseException) { $threw = true; }
        ob_end_clean();
        if (!$threw) throw new \Exception("Expected Auth guard HttpResponseException");
    }
    $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer invalid_tok_1';
    \App\Core\Auth::resolveApiUser();
    \App\Core\Auth::resetApiState();
    unset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
    $_SERVER['HTTP_X_API_KEY'] = 'invalid_tok_2';
    \App\Core\Auth::resolveApiUser();
    \App\Core\Auth::resetApiState();
    unset($_SERVER['HTTP_X_API_KEY']);

    // Delivery boy role guard on requireTenantAdmin()
    \App\Core\Auth::resetApiState();
    $_SESSION['tenant'] = ['id' => 1, 'role' => 'delivery', 'assigned_route_id' => 1];
    if (\App\Core\Auth::assignedRouteId() !== 1) {
        throw new \Exception("Auth::assignedRouteId failed");
    }
    $threwRider = false;
    try { \App\Core\Auth::requireTenantAdmin(); } catch (\App\Core\HttpResponseException) { $threwRider = true; }
    if (!$threwRider) throw new \Exception("requireTenantAdmin should block delivery boy");
    \App\Core\Auth::resetApiState();
    unset($_SESSION['tenant']);

    // 5. View null layout & missing layout
    ob_start();
    \App\Core\View::render('errors/404', ['path' => '/x'], null);
    $noLayoutHtml = ob_get_clean();
    if ($noLayoutHtml === '') {
        throw new \Exception("View::render with null layout empty");
    }
    $threwLayout = false;
    try { \App\Core\View::render('errors/404', [], 'missing_layout_xyz'); } catch (\RuntimeException) { $threwLayout = true; }
    if (!$threwLayout) throw new \Exception("Missing layout should throw");

    // 6. Router 404 (API & Web), HEAD for GET, non-API CSRF fail (intercept mode), [Class, method] dispatch
    $router = new \App\Core\Router();
    $router->get('/ut-health', [\App\Controllers\Api\ApiDocsController::class, 'spec']);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/nonexistent_web_page_xyz';
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_GET = [];
    $_POST = [];
    $prevErr = error_reporting(0);
    ob_start();
    $router->dispatch(new \App\Core\Request());
    $web404 = ob_get_clean();
    error_reporting($prevErr);
    if (!str_contains($web404, '404') && $web404 === '') {
        throw new \Exception("Web 404 failed");
    }

    $_SERVER['REQUEST_URI'] = '/api/nonexistent_api_xyz';
    $prevErr = error_reporting(0);
    ob_start();
    try { $router->dispatch(new \App\Core\Request()); } catch (\App\Core\HttpResponseException) {}
    $api404 = ob_get_clean();
    error_reporting($prevErr);
    if (!str_contains($api404, 'NOT_FOUND')) {
        throw new \Exception("API 404 failed");
    }

    // Non-API POST CSRF fail in intercept mode
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/ut-health';
    $prevErr = error_reporting(0);
    \App\Core\Response::beginIntercept();
    $router->dispatch(new \App\Core\Request());
    $csrfRes = \App\Core\Response::getInterceptedData();
    \App\Core\Response::endIntercept();
    error_reporting($prevErr);
    if (empty($csrfRes['redirect'])) {
        throw new \Exception("Non-API CSRF intercept redirect expected");
    }

    // 7. ApiClient unknown route (404) & without /api prefix
    $ac404 = \App\Core\ApiClient::get('/nonexistent_endpoint_xyz');
    $acHealth = \App\Core\ApiClient::get('health');
    if ($ac404['status'] !== 404 || $acHealth['status'] !== 200) {
        throw new \Exception("ApiClient 404/health failed");
    }

    // 8. Bootstrap non-debug mode via Reflection
    $refBoot = new \ReflectionProperty(\App\Core\Bootstrap::class, 'booted');
    $refBoot->setAccessible(true);
    $refBoot->setValue(null, false);
    $prevDebug = $_ENV['APP_DEBUG'] ?? null;
    $prevTz = $_ENV['APP_TIMEZONE'] ?? null;
    $_ENV['APP_DEBUG'] = 'false';
    $_ENV['APP_TIMEZONE'] = '';
    $_SERVER['HTTPS'] = 'on';
    $prevErr = error_reporting(0);
    @\App\Core\Bootstrap::init();
    error_reporting($prevErr);
    restore_exception_handler();
    if (isset($prevDebug)) $_ENV['APP_DEBUG'] = $prevDebug; else unset($_ENV['APP_DEBUG']);
    if ($prevTz !== null) $_ENV['APP_TIMEZONE'] = $prevTz; else unset($_ENV['APP_TIMEZONE']);
    unset($_SERVER['HTTPS']);

    // 9. Response::html & Response::error non-intercept mode (DOODHBEE_TEST_RUNNER throws HttpResponseException)
    foreach ([
        fn() => \App\Core\Response::html('<p>HTML</p>', 200, ['X-UT' => '1']),
        fn() => \App\Core\Response::error('Err Msg', 404),
    ] as $respCall) {
        $threw = false;
        ob_start();
        try { $respCall(); } catch (\App\Core\HttpResponseException) { $threw = true; }
        ob_end_clean();
        if (!$threw) throw new \Exception("Expected Response HttpResponseException");
    }

    // 10. Router middleware ('tenant', 'admin') & HEAD request & Request /api scriptDir
    $_SERVER['SCRIPT_NAME'] = '/doodhbee/api/index.php';
    $_SERVER['REQUEST_METHOD'] = 'HEAD';
    $_SERVER['REQUEST_URI'] = '/doodhbee/api/health';
    $apiReq = new \App\Core\Request();
    if (!str_starts_with($apiReq->path(), '/api')) {
        throw new \Exception("Request /api scriptDir failed");
    }
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $mwRouter = new \App\Core\Router();
    $mwRouter->get('/mw-tenant', fn() => null, ['tenant']);
    $mwRouter->get('/mw-admin', fn() => null, ['admin']);
    \App\Core\Auth::resetApiState();
    unset($_SESSION['tenant'], $_SESSION['admin']);
    foreach (['/mw-tenant', '/mw-admin'] as $mwPath) {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = $mwPath;
        $threwMw = false;
        try { $mwRouter->dispatch(new \App\Core\Request()); } catch (\App\Core\HttpResponseException) { $threwMw = true; }
        if (!$threwMw) throw new \Exception("Middleware {$mwPath} should redirect when unauth");
    }
    // 11. Auth::requireApiAdmin unauth & Router unknown middleware
    \App\Core\Auth::resetApiState();
    $_SESSION['tenant'] = ['id' => 1, 'role' => 'admin'];
    $threwAdmApi = false;
    ob_start();
    try { \App\Core\Auth::requireApiAdmin(); } catch (\App\Core\HttpResponseException) { $threwAdmApi = true; }
    ob_end_clean();
    unset($_SESSION['tenant']);
    \App\Core\Auth::resetApiState();
    if (!$threwAdmApi) throw new \Exception("requireApiAdmin should reject tenant");

    $noopRouter = new \App\Core\Router();
    $noopRouter->get('/ut-noop', fn() => null, ['unknown_mw']);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/ut-noop';
    $noopRouter->dispatch(new \App\Core\Request());
}, $passed, $failed);

// TEST: Customer Opening / Pending Balance Carry-Forward & Reconciliation
runTest("Billing Engine: Customer Opening / Pending Balance Carry-Forward, Pre-Invoice Payment & Reconciliation", function () use ($db) {
    $billingService = new \App\Services\BillingService();
    $routeId = (int)$db->fetchValue("SELECT id FROM routes WHERE tenant_id = 1 ORDER BY id ASC LIMIT 1");
    $prodId = (int)$db->fetchValue("SELECT id FROM products WHERE tenant_id = 1 ORDER BY id ASC LIMIT 1");
    if ($routeId <= 0 || $prodId <= 0) {
        throw new \Exception("Missing seed route or product for tenant 1");
    }

    $db->execute(
        "INSERT INTO customers (tenant_id, route_id, name, phone, address, milk_types, status, opening_balance, opening_balance_note)
         VALUES (1, ?, 'Opening Balance Test Customer', '9999900011', 'Test Flat', 'cow', 'active', 750.00, 'Half bill pending from prior month')",
        [$routeId]
    );
    $custId = (int)$db->lastInsertId();

    try {
        $db->execute(
            "INSERT INTO customer_subscriptions (tenant_id, customer_id, product_id, default_quantity, custom_rate, shift, is_active)
             VALUES (1, ?, ?, 1.00, 60.00, 'morning', 1)",
            [$custId, $prodId]
        );

        // 1. Before any invoice exists, balance summary must show opening balance due
        $preSummary = $billingService->getCustomerBalanceSummary(1, $custId);
        if (abs($preSummary['opening_balance'] - 750.00) > 0.01 || abs($preSummary['balance_due'] - 750.00) > 0.01) {
            throw new \Exception("Pre-invoice balance summary mismatch: " . json_encode($preSummary));
        }

        // 2. Partial payment (₹250) BEFORE any invoice -> balance due becomes ₹500
        $db->execute(
            "INSERT INTO payments (tenant_id, customer_id, invoice_id, amount, payment_date, payment_method, notes)
             VALUES (1, ?, NULL, 250.00, '2025-04-20', 'cash', 'Partial opening payment')",
            [$custId]
        );
        $prePayId = (int)$db->lastInsertId();

        $afterPrePay = $billingService->getCustomerBalanceSummary(1, $custId);
        if (abs($afterPrePay['balance_due'] - 500.00) > 0.01) {
            throw new \Exception("Balance after pre-invoice ₹250 payment should be ₹500, got " . json_encode($afterPrePay));
        }

        // 3. Log 5 delivered days in May 2025 (5 * 60 = ₹300) and generate May 2025 invoice
        for ($d = 1; $d <= 5; $d++) {
            $date = sprintf('2025-05-%02d', $d);
            $db->execute(
                "INSERT INTO daily_deliveries (tenant_id, customer_id, delivery_date, shift, quantity, status)
                 VALUES (1, ?, ?, 'morning', 1.00, 'delivered')",
                [$custId, $date]
            );
            $delId = (int)$db->lastInsertId();
            $db->execute(
                "INSERT INTO daily_delivery_items (tenant_id, delivery_id, product_id, quantity, unit_price, status)
                 VALUES (1, ?, ?, 1.00, 60.00, 'delivered')",
                [$delId, $prodId]
            );
        }

        $may = $billingService->generateOrUpdateInvoice(1, $custId, 2025, 5);
        $mayId = (int)$may['invoice_id'];
        // Opening ₹750 - prior unallocated ₹250 = ₹500 previous_balance
        if (abs((float)$may['previous_balance'] - 500.00) > 0.01) {
            throw new \Exception("May previous_balance should be ₹500.00, got {$may['previous_balance']}");
        }
        $expectedMayFinal = round((float)$may['milk_subtotal'] + (float)$may['additional_charges_total'] + (float)$may['tax_amount'] + 500.00, 2);
        if (abs((float)$may['final_amount'] - $expectedMayFinal) > 0.01) {
            throw new \Exception("May final_amount expected {$expectedMayFinal}, got {$may['final_amount']}");
        }

        // 4. Generate June 2025 (no deliveries) -> previous_balance equals May final_amount (no double count)
        $jun = $billingService->generateOrUpdateInvoice(1, $custId, 2025, 6);
        if (abs((float)$jun['previous_balance'] - $expectedMayFinal) > 0.01) {
            throw new \Exception("June previous_balance ({$jun['previous_balance']}) should equal May final_amount ({$expectedMayFinal})");
        }

        // 5. Edit opening_balance from ₹750 to ₹950 (+₹200) and reconcile -> May & June both increase by ₹200
        $db->execute("UPDATE customers SET opening_balance = 950.00 WHERE id = ?", [$custId]);
        $billingService->reconcileCustomerInvoices(1, $custId);
        $mayRow = $db->fetchOne("SELECT previous_balance, final_amount FROM invoices WHERE id = ?", [$mayId]);
        $junRow = $db->fetchOne("SELECT previous_balance FROM invoices WHERE id = ?", [(int)$jun['invoice_id']]);
        if (abs((float)$mayRow['previous_balance'] - 700.00) > 0.01 || abs((float)$junRow['previous_balance'] - ($expectedMayFinal + 200.00)) > 0.01) {
            throw new \Exception("Editing opening_balance failed to reconcile May/June invoices");
        }

        // 6. Void pre-invoice payment -> opening due increases by ₹250 again
        $db->execute("DELETE FROM payments WHERE id = ?", [$prePayId]);
        $billingService->reconcileCustomerInvoices(1, $custId);
        $mayAfterVoid = $db->fetchOne("SELECT previous_balance FROM invoices WHERE id = ?", [$mayId]);
        if (abs((float)$mayAfterVoid['previous_balance'] - 950.00) > 0.01) {
            throw new \Exception("Voiding pre-invoice payment should restore May previous_balance to ₹950, got {$mayAfterVoid['previous_balance']}");
        }
    } finally {
        $db->execute("DELETE FROM payments WHERE customer_id = ?", [$custId]);
        $db->execute("DELETE FROM invoices WHERE customer_id = ?", [$custId]);
        $db->execute("DELETE FROM daily_deliveries WHERE customer_id = ?", [$custId]);
        $db->execute("DELETE FROM customer_subscriptions WHERE customer_id = ?", [$custId]);
        $db->execute("DELETE FROM customers WHERE id = ?", [$custId]);
    }
}, $passed, $failed);

echo "\n========================================================\n";
echo "   TEST RESULTS: {$passed} PASSED, {$failed} FAILED\n";
echo "========================================================\n";

exit($failed > 0 ? 1 : 0);
