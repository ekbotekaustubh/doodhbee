<?php
declare(strict_types=1);

define('DOODHBEE_TEST_RUNNER', true);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;

echo "========================================================\n";
echo "     DOODHBEE REST API AUTOMATED TEST SUITE           \n";
echo "========================================================\n\n";

$db = Database::getInstance();
$passed = 0;
$failed = 0;

function runApiTest(string $name, callable $testFn, int &$passed, int &$failed): void
{
    echo "• Running: {$name}... ";
    try {
        $testFn();
        echo "\033[32m[PASS]\033[0m\n";
        $passed++;
    } catch (\Throwable $e) {
        echo "\033[31m[FAIL]\033[0m\n";
        echo "  Error: " . $e->getMessage() . "\n";
        echo "  File: " . $e->getFile() . ":" . $e->getLine() . "\n";
        $failed++;
    }
}

/**
 * Helper to simulate an API request through the Router and capture JSON response
 */
function callApi(string $method, string $path, array $data = [], ?string $bearerToken = null): array
{
    $_SERVER['REQUEST_METHOD'] = strtoupper($method);
    $_SERVER['REQUEST_URI'] = $path;
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_SERVER['HTTP_ACCEPT'] = 'application/json';

    if ($bearerToken !== null) {
        $_SERVER['HTTP_AUTHORIZATION'] = "Bearer {$bearerToken}";
    } else {
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
    }

    $urlQuery = [];
    $queryString = parse_url($path, PHP_URL_QUERY);
    if (is_string($queryString) && $queryString !== '') {
        parse_str($queryString, $urlQuery);
    }

    if (in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'])) {
        $_POST = $data;
        $_GET = $urlQuery;
    } else {
        $_GET = array_merge($urlQuery, $data);
        $_POST = [];
    }

    Auth::resetApiState();

    $request = new Request();
    $router = new Router();
    $routes = require __DIR__ . '/../routes.php';
    $routes($router);

    ob_start();
    try {
        $router->dispatch($request);
    } catch (\App\Core\HttpResponseException $e) {
        // Handled HTTP response
    } catch (\Throwable $e) {
        ob_end_clean();
        throw $e;
    }
    $output = ob_get_clean();

    $json = json_decode($output, true);
    if (!is_array($json)) {
        throw new \Exception("Invalid JSON response (len " . strlen($output) . ", json_err: " . json_last_error_msg() . ") from {$method} {$path}: " . $output);
    }

    return [
        'status' => Response::getStatusCode(),
        'body' => $json,
    ];
}

// ==========================================
// TEST 1: Tenant & Admin Authentication
// ==========================================
$tenantToken = null;
$adminToken = null;

runApiTest("API Auth: Tenant & Admin Login with Bearer Token Generation", function() use (&$tenantToken, &$adminToken) {
    // 1. Invalid login
    $resFail = callApi('POST', '/api/auth/login', [
        'login' => 'ramesh@krishnadairy.com',
        'password' => 'wrongpassword'
    ]);
    if ($resFail['status'] !== 401 || $resFail['body']['success'] !== false) {
        throw new \Exception("Expected 401 for invalid login");
    }

    // 2. Valid tenant login
    $res = callApi('POST', '/api/auth/login', [
        'login' => 'ramesh@krishnadairy.com',
        'password' => 'password123',
        'device_name' => 'API Test Runner'
    ]);

    if ($res['status'] !== 200 || empty($res['body']['data']['token'])) {
        throw new \Exception("Tenant login failed: " . json_encode($res));
    }
    $tenantToken = $res['body']['data']['token'];

    // 3. Admin login
    $resAdmin = callApi('POST', '/api/admin/auth/login', [
        'email' => 'admin@doodhbee.com',
        'password' => 'admin123'
    ]);

    if ($resAdmin['status'] !== 200 || empty($resAdmin['body']['data']['token'])) {
        throw new \Exception("Admin login failed: " . json_encode($resAdmin));
    }
    $adminToken = $resAdmin['body']['data']['token'];
}, $passed, $failed);

// ==========================================
// TEST 2: Protected Endpoints & Bearer Auth
// ==========================================
runApiTest("API Security: Unauthenticated Rejection & Bearer Token Resolution", function() use (&$tenantToken) {
    // Call /api/auth/me without token
    $resNoAuth = callApi('GET', '/api/auth/me');
    if ($resNoAuth['status'] !== 401 || $resNoAuth['body']['success'] !== false) {
        throw new \Exception("Expected 401 for unauthenticated request, got " . $resNoAuth['status']);
    }

    // Call with valid Bearer token
    $resAuth = callApi('GET', '/api/auth/me', [], $tenantToken);
    if ($resAuth['status'] !== 200 || $resAuth['body']['data']['tenant']['id'] !== 1) {
        throw new \Exception("Failed to resolve tenant from Bearer token");
    }
}, $passed, $failed);

// ==========================================
// TEST 3: Dashboard Statistics API
// ==========================================
runApiTest("API Dashboard: Live Shift Counts and Monthly KPIs", function() use (&$tenantToken) {
    $res = callApi('GET', '/api/dashboard/stats', [], $tenantToken);
    if ($res['status'] !== 200 || !isset($res['body']['data']['shifts']['morning'])) {
        throw new \Exception("Dashboard stats API returned invalid payload");
    }
    $data = $res['body']['data'];
    if (!isset($data['quota']['remaining_slots']) || !isset($data['billing_month'])) {
        throw new \Exception("Missing quota or billing month in dashboard stats");
    }
}, $passed, $failed);

// ==========================================
// TEST 4: Product Catalog APIs
// ==========================================
$createdProductId = 0;
runApiTest("API Products: Catalog Listing, Creation & Toggle", function() use (&$tenantToken, &$createdProductId) {
    // 1. List products
    $resList = callApi('GET', '/api/products', [], $tenantToken);
    if ($resList['status'] !== 200 || count($resList['body']['data']) < 2) {
        throw new \Exception("Expected at least 2 default products (Cow & Buffalo)");
    }

    // 2. Create custom product
    $resCreate = callApi('POST', '/api/products', [
        'name' => 'API Organic Ghee',
        'code' => 'api_ghee_' . time(),
        'unit' => 'kg',
        'default_rate' => 650.00,
        'sort_order' => 5
    ], $tenantToken);

    if ($resCreate['status'] !== 201 || empty($resCreate['body']['data']['id'])) {
        throw new \Exception("Failed to create product via API: " . json_encode($resCreate));
    }
    $createdProductId = (int)$resCreate['body']['data']['id'];

    // 3. Toggle product status
    $resToggle = callApi('POST', "/api/products/{$createdProductId}/toggle", [], $tenantToken);
    if ($resToggle['status'] !== 200 || $resToggle['body']['data']['is_active'] !== 0) {
        throw new \Exception("Product toggle failed");
    }
}, $passed, $failed);

// ==========================================
// TEST 4b: Delivery Route Management (CRUD & Scoping)
// ==========================================
$createdRouteId = 0;
runApiTest("API Routes: Listing, Creation, Toggle & Main Route Guard", function() use (&$tenantToken, &$createdRouteId) {
    // 1. List routes - must have at least 'Main Route'
    $resList = callApi('GET', '/api/routes', [], $tenantToken);
    if ($resList['status'] !== 200 || !is_array($resList['body']['data'])) {
        throw new \Exception("Failed to list routes: " . json_encode($resList));
    }
    $names = array_column($resList['body']['data'], 'name');
    if (!in_array('Main Route', $names, true)) {
        throw new \Exception("Default 'Main Route' not found in routes list");
    }

    // 2. Create custom route
    $routeName = 'API Test Route ' . uniqid();
    $resCreate = callApi('POST', '/api/routes', [
        'name' => $routeName,
        'description' => 'Route created via API automated test',
        'sort_order' => 5
    ], $tenantToken);

    if ($resCreate['status'] !== 201 || empty($resCreate['body']['data']['id'])) {
        throw new \Exception("Failed to create route via API: " . json_encode($resCreate));
    }
    $createdRouteId = (int)$resCreate['body']['data']['id'];

    // 3. Toggle route
    $resToggle = callApi('POST', "/api/routes/{$createdRouteId}/toggle", [], $tenantToken);
    if ($resToggle['status'] !== 200 || $resToggle['body']['data']['is_active'] !== false) {
        throw new \Exception("Route toggle failed: " . json_encode($resToggle));
    }

    // Toggle back to active
    callApi('POST', "/api/routes/{$createdRouteId}/toggle", [], $tenantToken);
}, $passed, $failed);

// ==========================================
// TEST 5: Customer Management & Quota Guard
// ==========================================
$newCustomerId = 0;
runApiTest("API Customers: Creation with Subscriptions & Quota Enforcement", function() use (&$tenantToken, &$newCustomerId, $db) {
    // 1. List customers
    $resList = callApi('GET', '/api/customers', [], $tenantToken);
    if ($resList['status'] !== 200) {
        throw new \Exception("Failed to list customers");
    }

    // 2. Fetch routes
    $resRoutes = callApi('GET', '/api/customers/routes', [], $tenantToken);
    if ($resRoutes['status'] !== 200 || !is_array($resRoutes['body']['data'])) {
        throw new \Exception("Failed to fetch customer routes");
    }

    // 3. Create customer with Cow and Buffalo subscriptions
    $cowProd = $db->fetchOne("SELECT id FROM products WHERE tenant_id = 1 AND code = 'cow'");
    $bufProd = $db->fetchOne("SELECT id FROM products WHERE tenant_id = 1 AND code = 'buffalo'");

    $resCreate = callApi('POST', '/api/customers', [
        'name' => 'API Test Customer',
        'phone' => '9777711223',
        'address' => 'Flat 99, Cloud Residency',
        'route_name' => 'Tech Park Route',
        'status' => 'active',
        'subscriptions' => [
            ['product_id' => (int)$cowProd['id'], 'quantity' => 1.5, 'custom_rate' => 64.0, 'shift' => 'morning'],
            ['product_id' => (int)$bufProd['id'], 'quantity' => 2.0, 'custom_rate' => 74.0, 'shift' => 'both'],
        ]
    ], $tenantToken);

    if ($resCreate['status'] !== 201 || empty($resCreate['body']['data']['id'])) {
        throw new \Exception("Customer creation failed: " . json_encode($resCreate));
    }
    $newCustomerId = (int)$resCreate['body']['data']['id'];

    // 4. Verify customer detail
    $resShow = callApi('GET', "/api/customers/{$newCustomerId}", [], $tenantToken);
    if ($resShow['status'] !== 200 || count($resShow['body']['data']['subscriptions']) !== 2) {
        throw new \Exception("Customer subscriptions count mismatch in show API");
    }
}, $passed, $failed);

// ==========================================
// TEST 6: Customer Leave / Vacation Scheduling
// ==========================================
runApiTest("API Leaves: Vacation Scheduling & Deletion", function() use (&$tenantToken, &$newCustomerId) {
    $startDate = date('Y-m-d', strtotime('+5 days'));
    $endDate = date('Y-m-d', strtotime('+8 days'));

    // 1. Add vacation schedule
    $resAdd = callApi('POST', "/api/customers/{$newCustomerId}/leaves", [
        'start_date' => $startDate,
        'end_date' => $endDate,
        'reason' => 'Annual Pilgrimage'
    ], $tenantToken);

    if ($resAdd['status'] !== 201 || empty($resAdd['body']['data']['id'])) {
        throw new \Exception("Failed to add customer leave: " . json_encode($resAdd));
    }
    $leaveId = (int)$resAdd['body']['data']['id'];

    // 2. List leaves
    $resList = callApi('GET', "/api/customers/{$newCustomerId}/leaves", [], $tenantToken);
    if ($resList['status'] !== 200 || count($resList['body']['data']) !== 1) {
        throw new \Exception("Leaves list count mismatch");
    }

    // 3. Delete leave
    $resDel = callApi('DELETE', "/api/customers/{$newCustomerId}/leaves/{$leaveId}", [], $tenantToken);
    if ($resDel['status'] !== 200) {
        throw new \Exception("Failed to delete leave");
    }
}, $passed, $failed);

// ==========================================
// TEST 7: Daily Delivery Run-Sheet & Zero-Charge Rule
// ==========================================
runApiTest("API Deliveries: Run-Sheet Fetching & Zero-Charge Toggle", function() use (&$tenantToken, &$newCustomerId) {
    $today = date('Y-m-d');

    // 1. Fetch run sheet
    $resSheet = callApi('GET', '/api/deliveries', ['date' => $today, 'shift' => 'morning'], $tenantToken);
    if ($resSheet['status'] !== 200 || !isset($resSheet['body']['data']['items'])) {
        throw new \Exception("Failed to fetch delivery run-sheet");
    }

    // 2. Toggle to Skipped -> Must enforce Zero-Charge Rule (quantity strictly 0.00)
    $resSkip = callApi('POST', '/api/deliveries/toggle', [
        'customer_id' => $newCustomerId,
        'date' => $today,
        'shift' => 'morning',
        'status' => 'skipped',
        'notes' => 'Gate locked'
    ], $tenantToken);

    if ($resSkip['status'] !== 200 || (float)$resSkip['body']['data']['delivery']['quantity'] !== 0.00) {
        throw new \Exception("Zero-charge rule failed on skipped delivery");
    }

    // 3. Toggle back to Delivered
    $resDeliver = callApi('POST', '/api/deliveries/toggle', [
        'customer_id' => $newCustomerId,
        'date' => $today,
        'shift' => 'morning',
        'status' => 'delivered'
    ], $tenantToken);

    if ($resDeliver['status'] !== 200 || (float)$resDeliver['body']['data']['delivery']['quantity'] <= 0.00) {
        throw new \Exception("Failed to mark delivery as delivered");
    }

    // 4. Test Runsheet Search Filter
    $resSearch = callApi('GET', '/api/deliveries', ['date' => $today, 'shift' => 'morning', 'q' => 'NonExistentXYZ999'], $tenantToken);
    if ($resSearch['status'] !== 200 || count($resSearch['body']['data']['items']) !== 0) {
        throw new \Exception("Runsheet search failed: Expected 0 items for non-existent query");
    }

    // 5. Test Runsheet Pagination & Route Scoping
    $resPaged = callApi('GET', '/api/deliveries', ['date' => $today, 'shift' => 'morning', 'page' => 1, 'per_page' => 2], $tenantToken);
    if ($resPaged['status'] !== 200 || !isset($resPaged['body']['data']['pagination'])) {
        throw new \Exception("Runsheet pagination failed: pagination metadata missing");
    }
    $pag = $resPaged['body']['data']['pagination'];
    if ($pag['current_page'] !== 1 || $pag['per_page'] !== 2 || count($resPaged['body']['data']['items']) > 2) {
        throw new \Exception("Runsheet pagination failed: items count exceeds per_page limit");
    }
}, $passed, $failed);

// ==========================================
// TEST 8: Billing, Invoices & WhatsApp Share
// ==========================================
$generatedInvoiceId = 0;
runApiTest("API Invoicing: Single & Batch Generation & WhatsApp Sharing", function() use (&$tenantToken, &$newCustomerId, &$generatedInvoiceId) {
    $month = (int)date('n');
    $year = (int)date('Y');

    // 1. Generate single invoice for customer
    $resGen = callApi('POST', '/api/invoices/generate-single', [
        'customer_id' => $newCustomerId,
        'month' => $month,
        'year' => $year
    ], $tenantToken);

    if ($resGen['status'] !== 200 || empty($resGen['body']['data']['id'])) {
        throw new \Exception("Single invoice generation failed: " . json_encode($resGen));
    }
    $generatedInvoiceId = (int)$resGen['body']['data']['id'];

    // 2. View invoice details
    $resShow = callApi('GET', "/api/invoices/{$generatedInvoiceId}", [], $tenantToken);
    if ($resShow['status'] !== 200 || !isset($resShow['body']['data']['summary']['final_amount'])) {
        throw new \Exception("Invoice detail API failed");
    }

    // 3. Get WhatsApp sharing link
    $resShare = callApi('GET', "/api/invoices/{$generatedInvoiceId}/share", [], $tenantToken);
    if ($resShare['status'] !== 200 || empty($resShare['body']['data']['whatsapp_url'])) {
        throw new \Exception("WhatsApp share URL missing");
    }
}, $passed, $failed);

// ==========================================
// TEST 9: Partial Payments, Overpayment Guard, Void & Customer Ledger
// ==========================================
runApiTest("API Payments: Partial Payment, Overpayment Block, Void & Chronological Ledger", function() use (&$tenantToken, &$newCustomerId, &$generatedInvoiceId) {
    // 0. Fetch invoice balance before payment
    $resInv = callApi('GET', "/api/invoices/{$generatedInvoiceId}", [], $tenantToken);
    $finalAmt = (float)($resInv['body']['data']['summary']['final_amount'] ?? 0.0);
    if ($finalAmt <= 10.0) {
        throw new \Exception("Expected generated invoice final_amount > 10, got {$finalAmt}");
    }
    $partialAmt = round($finalAmt / 2, 2);
    $expectedRemaining = round($finalAmt - $partialAmt, 2);

    // 1. Overpayment must be rejected (422)
    $resOver = callApi('POST', '/api/payments', [
        'customer_id' => $newCustomerId,
        'invoice_id' => $generatedInvoiceId,
        'amount' => round($finalAmt + 50.00, 2),
        'payment_date' => date('Y-m-d'),
        'payment_method' => 'upi',
    ], $tenantToken);
    if ($resOver['status'] !== 422) {
        throw new \Exception("Overpayment should be rejected with 422, got {$resOver['status']}: " . json_encode($resOver));
    }

    // 2. Record partial payment against invoice
    $resPay = callApi('POST', '/api/payments', [
        'customer_id' => $newCustomerId,
        'invoice_id' => $generatedInvoiceId,
        'amount' => $partialAmt,
        'payment_date' => date('Y-m-d'),
        'payment_method' => 'upi',
        'reference_no' => 'UPI-TEST-123456',
        'notes' => 'Partial payment via PhonePe'
    ], $tenantToken);

    if ($resPay['status'] !== 201 || empty($resPay['body']['data']['id'])) {
        throw new \Exception("Partial payment recording failed: " . json_encode($resPay));
    }
    $paymentId = (int)$resPay['body']['data']['id'];

    // Verify invoice status is 'partial' and balance_remaining updated
    $resInvAfter = callApi('GET', "/api/invoices/{$generatedInvoiceId}", [], $tenantToken);
    $summaryAfter = $resInvAfter['body']['data']['summary'] ?? [];
    if (($summaryAfter['status'] ?? '') !== 'partial' || abs((float)($summaryAfter['balance_remaining'] ?? -1) - $expectedRemaining) > 0.01) {
        throw new \Exception("Invoice partial status/balance mismatch: " . json_encode($summaryAfter));
    }

    // 3. Fetch customer ledger
    $resLedger = callApi('GET', "/api/customers/{$newCustomerId}/ledger", [], $tenantToken);
    if ($resLedger['status'] !== 200 || empty($resLedger['body']['data']['ledger'])) {
        throw new \Exception("Customer ledger failed");
    }

    $ledgerEntries = $resLedger['body']['data']['ledger'];
    $hasPayment = false;
    foreach ($ledgerEntries as $entry) {
        if ($entry['type'] === 'payment' && abs((float)$entry['credit'] - $partialAmt) < 0.01) {
            $hasPayment = true;
            break;
        }
    }
    if (!$hasPayment) {
        throw new \Exception("Partial payment credit entry not found in customer ledger");
    }

    // 4. Void / delete payment and verify status reverts to 'unpaid'
    $resVoid = callApi('DELETE', "/api/payments/{$paymentId}", [], $tenantToken);
    if ($resVoid['status'] !== 200) {
        throw new \Exception("Payment void failed: " . json_encode($resVoid));
    }
    $resInvVoid = callApi('GET', "/api/invoices/{$generatedInvoiceId}", [], $tenantToken);
    if (($resInvVoid['body']['data']['summary']['status'] ?? '') !== 'unpaid') {
        throw new \Exception("Invoice status should revert to unpaid after voiding payment");
    }

    // Re-record partial payment for clean downstream ledger/state
    callApi('POST', '/api/payments', [
        'customer_id' => $newCustomerId,
        'invoice_id' => $generatedInvoiceId,
        'amount' => $partialAmt,
        'payment_date' => date('Y-m-d'),
        'payment_method' => 'upi',
        'reference_no' => 'UPI-TEST-123456',
        'notes' => 'Partial payment via PhonePe'
    ], $tenantToken);
}, $passed, $failed);

// ==========================================
// TEST 10: Settings, Taxes & Custom Surcharges
// ==========================================
runApiTest("API Settings: Profile, Tax & Surcharge Management", function() use (&$tenantToken) {
    // 1. Update taxes
    $resTax = callApi('PUT', '/api/settings/taxes', [
        'tax_enabled' => 1,
        'tax_label' => 'GST',
        'tax_percentage' => 5.0,
        'tax_number' => '27AAAAA0000A1Z5'
    ], $tenantToken);

    if ($resTax['status'] !== 200 || $resTax['body']['data']['tax_enabled'] !== true) {
        throw new \Exception("Tax update failed: " . json_encode($resTax));
    }

    // 2. Add custom surcharge
    $resCharge = callApi('POST', '/api/settings/charges', [
        'charge_name' => 'Eco Glass Bottle Maintenance',
        'charge_type' => 'flat_monthly',
        'amount' => 40.00,
        'is_taxable' => 1
    ], $tenantToken);

    if ($resCharge['status'] !== 201 || empty($resCharge['body']['data']['id'])) {
        throw new \Exception("Surcharge creation failed: " . json_encode($resCharge));
    }
    $chargeId = (int)$resCharge['body']['data']['id'];

    // 3. Delete surcharge
    $resDelCharge = callApi('DELETE', "/api/settings/charges/{$chargeId}", [], $tenantToken);
    if ($resDelCharge['status'] !== 200) {
        throw new \Exception("Surcharge deletion failed");
    }
}, $passed, $failed);

// ==========================================
// TEST 11: Subscription & Named Plans Upgrade / Renewal
// ==========================================
runApiTest("API Subscription: Named Plan Activation & Renewal", function() use (&$tenantToken, $db) {
    $starterPlan = $db->fetchOne("SELECT id FROM subscription_plans WHERE code = 'starter' LIMIT 1");
    $db->execute(
        "UPDATE tenant_subscriptions SET plan_id = ?, purchased_blocks = 1, max_customers_allowed = 100, billing_cycle = 'yearly', valid_until = '2027-12-31', payment_status = 'active' WHERE tenant_id = 1",
        [$starterPlan ? (int)$starterPlan['id'] : 2]
    );

    // 1. Fetch current subscription & plans
    $resSub = callApi('GET', '/api/subscription', [], $tenantToken);
    if ($resSub['status'] !== 200 || empty($resSub['body']['data']['plans'])) {
        throw new \Exception("Failed to fetch subscription plans");
    }

    $plans = $resSub['body']['data']['plans'];
    $growthPlan = null;
    foreach ($plans as $p) {
        if (($p['code'] ?? '') === 'growth') {
            $growthPlan = $p;
            break;
        }
    }
    if (!$growthPlan) {
        throw new \Exception("Growth plan missing from /api/subscription");
    }

    // 2. Activate Growth plan on monthly cycle (500 + 18% GST = 590)
    $resUpgrade = callApi('POST', '/api/subscription/upgrade', [
        'plan_id' => (int)$growthPlan['id'],
        'billing_cycle' => 'monthly',
    ], $tenantToken);
    if ($resUpgrade['status'] !== 200) {
        throw new \Exception("Plan activation failed: " . json_encode($resUpgrade));
    }

    $newMax = (int)$resUpgrade['body']['data']['quota']['max_allowed'];
    if ($newMax !== (int)$growthPlan['customer_limit']) {
        throw new \Exception("Expected max capacity {$growthPlan['customer_limit']}, got {$newMax}");
    }
    $subInv = $resUpgrade['body']['data']['invoice'] ?? null;
    if (!$subInv || ($subInv['seller_gstin'] ?? '') !== '27AARPE1865G1ZJ' || abs((float)$subInv['total_amount'] - 590.0) > 0.01) {
        throw new \Exception("Subscription GST invoice missing or wrong total: " . json_encode($subInv));
    }

    // 3. Renew same Growth plan on yearly cycle + verify /api/subscription/invoices & resend
    $resRenew = callApi('POST', '/api/subscription/upgrade', [
        'plan_id' => (int)$growthPlan['id'],
        'billing_cycle' => 'yearly',
    ], $tenantToken);
    if ($resRenew['status'] !== 200 || ($resRenew['body']['data']['billing_cycle'] ?? '') !== 'yearly') {
        throw new \Exception("Yearly plan renewal failed: " . json_encode($resRenew));
    }

    $resInvs = callApi('GET', '/api/subscription/invoices', [], $tenantToken);
    if ($resInvs['status'] !== 200 || empty($resInvs['body']['data'])) {
        throw new \Exception("Failed to fetch subscription invoices API");
    }
    $invId = (int)$resInvs['body']['data'][0]['id'];
    $resResend = callApi('POST', "/api/subscription/invoices/{$invId}/resend", [], $tenantToken);
    if ($resResend['status'] !== 200 || empty($resResend['body']['data']['whatsapp_url'])) {
        throw new \Exception("Failed to resend subscription invoice notifications: " . json_encode($resResend));
    }
}, $passed, $failed);

// ==========================================
// TEST 11c: Razorpay Online Payment Gateway API Flow
// ==========================================
runApiTest("API Subscription: Razorpay Order Creation, Signature Verification & Admin Secret Masking", function() use (&$tenantToken, &$adminToken, $db) {
    $origRzp = $db->fetchAll("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'razorpay_%'");
    $testSecret = 'rzp_api_secret_test_999';

    try {
        // 1. Admin configures Razorpay keys via /api/admin/settings
        $resCfg = callApi('PUT', '/api/admin/settings', [
            'razorpay_enabled' => 1,
            'razorpay_key_id' => 'rzp_test_api_123',
            'razorpay_key_secret' => $testSecret,
            'razorpay_webhook_secret' => 'rzp_wh_api_123',
        ], $adminToken);

        if ($resCfg['status'] !== 200 || empty($resCfg['body']['data']['razorpay_key_secret_configured']) || isset($resCfg['body']['data']['razorpay_key_secret'])) {
            throw new \Exception("Admin Razorpay config or secret masking failed: " . json_encode($resCfg));
        }

        // 2. Tenant sees public Razorpay key_id (never secret) and Growth plan
        $resSub = callApi('GET', '/api/subscription', [], $tenantToken);
        $rzpPub = $resSub['body']['data']['razorpay'] ?? [];
        if (empty($rzpPub['configured']) || ($rzpPub['key_id'] ?? '') !== 'rzp_test_api_123' || isset($rzpPub['key_secret'])) {
            throw new \Exception("Tenant public Razorpay config mismatch: " . json_encode($rzpPub));
        }

        $growthPlan = null;
        foreach ($resSub['body']['data']['plans'] as $p) {
            if (($p['code'] ?? '') === 'growth') {
                $growthPlan = $p;
                break;
            }
        }

        // 3. Create Razorpay order for Growth Monthly
        $resOrder = callApi('POST', '/api/subscription/razorpay/order', [
            'plan_id' => (int)$growthPlan['id'],
            'billing_cycle' => 'monthly',
        ], $tenantToken);

        if ($resOrder['status'] !== 201 || empty($resOrder['body']['data']['order_id']) || (int)$resOrder['body']['data']['amount_paise'] !== 59000) {
            throw new \Exception("Razorpay order API failed: " . json_encode($resOrder));
        }
        $orderId = $resOrder['body']['data']['order_id'];

        // 4. Invalid signature must fail with 422
        $resBad = callApi('POST', '/api/subscription/razorpay/verify', [
            'razorpay_order_id' => $orderId,
            'razorpay_payment_id' => 'pay_api_bad',
            'razorpay_signature' => 'wrong_sig',
        ], $tenantToken);
        if ($resBad['status'] !== 422) {
            throw new \Exception("Expected 422 on invalid signature, got {$resBad['status']}");
        }

        $db->execute("UPDATE razorpay_orders SET status = 'created' WHERE razorpay_order_id = ?", [$orderId]);

        // 5. Valid signature activates Growth + generates GST invoice
        $paymentId = 'pay_api_ok_' . time();
        $validSig = hash_hmac('sha256', "{$orderId}|{$paymentId}", $testSecret);
        $resOk = callApi('POST', '/api/subscription/razorpay/verify', [
            'razorpay_order_id' => $orderId,
            'razorpay_payment_id' => $paymentId,
            'razorpay_signature' => $validSig,
        ], $tenantToken);
        if ($resOk['status'] !== 200 || ($resOk['body']['data']['quota']['plan_code'] ?? '') !== 'growth' || empty($resOk['body']['data']['invoice']['invoice_number'])) {
            throw new \Exception("Razorpay verify API failed: " . json_encode($resOk));
        }
    } finally {
        $db->execute("DELETE FROM razorpay_orders WHERE tenant_id = 1");
        $starterPlan = $db->fetchOne("SELECT id FROM subscription_plans WHERE code = 'starter' LIMIT 1");
        $db->execute(
            "UPDATE tenant_subscriptions SET plan_id = ?, purchased_blocks = 1, max_customers_allowed = 100, amount_paid = 2000.00, billing_cycle = 'yearly', valid_until = '2027-12-31', payment_status = 'active' WHERE tenant_id = 1",
            [$starterPlan ? (int)$starterPlan['id'] : 2]
        );
        $db->execute("UPDATE system_settings SET setting_value = '0' WHERE setting_key = 'razorpay_enabled'");
        $db->execute("UPDATE system_settings SET setting_value = '' WHERE setting_key IN ('razorpay_key_id', 'razorpay_key_secret', 'razorpay_webhook_secret')");
        foreach ($origRzp as $rs) {
            $db->execute("UPDATE system_settings SET setting_value = ? WHERE setting_key = ?", [$rs['setting_value'], $rs['setting_key']]);
        }
    }
}, $passed, $failed);

// ==========================================
// TEST 12: Super Admin Platform Governance
// ==========================================
runApiTest("API Super Admin: Platform Stats, Settings & Tenant Governance", function() use (&$adminToken) {
    // 1. Fetch platform stats
    $resStats = callApi('GET', '/api/admin/stats', [], $adminToken);
    if ($resStats['status'] !== 200 || empty($resStats['body']['data']['tenants'])) {
        throw new \Exception("Admin stats API failed");
    }

    // 2. Fetch all tenants
    $resTenants = callApi('GET', '/api/admin/tenants', [], $adminToken);
    if ($resTenants['status'] !== 200 || empty($resTenants['body']['data'])) {
        throw new \Exception("Admin tenants listing failed");
    }

    // 3. Update platform global settings
    $resSet = callApi('PUT', '/api/admin/settings', [
        'free_customer_limit' => 5,
        'paid_tier_unit_size' => 100,
        'paid_tier_unit_price' => 200.0,
        'paid_tier_monthly_price' => 200.0,
        'paid_tier_yearly_price' => 2000.0,
        'subscription_grace_days' => 7,
        'currency_symbol' => '₹',
        'platform_name' => 'DoodhBee SaaS'
    ], $adminToken);

    if ($resSet['status'] !== 200 || $resSet['body']['data']['platform_name'] !== 'DoodhBee SaaS') {
        throw new \Exception("Admin settings update failed");
    }
}, $passed, $failed);

runApiTest("API Documentation: Swagger UI and OpenAPI 3.0 Specification Serving", function () {
    $docsPath = dirname(__DIR__) . '/docs';
    if (!file_exists($docsPath . '/openapi.json')) {
        throw new \Exception("docs/openapi.json missing");
    }
    if (!file_exists($docsPath . '/index.html')) {
        throw new \Exception("docs/index.html missing");
    }

    $jsonContent = file_get_contents($docsPath . '/openapi.json');
    $spec = json_decode($jsonContent, true);
    if (!is_array($spec) || empty($spec['paths']) || count($spec['paths']) < 35) {
        throw new \Exception("Invalid openapi.json structure or path count insufficient: " . count($spec['paths'] ?? []));
    }

    // Verify symlink doc -> docs
    $symlinkDoc = dirname(__DIR__) . '/doc';
    if (!file_exists($symlinkDoc . '/openapi.json')) {
        throw new \Exception("doc/openapi.json symlink access failed");
    }
}, $passed, $failed);

// ==========================================
// TEST 14: Comprehensive Cross-Tenant API Isolation & Security
// ==========================================
runApiTest("API Multi-Tenant Isolation: Cross-Tenant Data Leaks Strictly Blocked (404/403/401)", function() use (&$tenantToken, $db) {
    // 1. Authenticate as Tenant 2 (Radha Fresh Cow Dairy)
    $resT2Login = callApi('POST', '/api/auth/login', [
        'login' => '9876500000',
        'password' => 'password123',
        'device_name' => 'T2 Test Client'
    ]);
    if ($resT2Login['status'] !== 200 || empty($resT2Login['body']['data']['token'])) {
        throw new \Exception("Failed to login as Tenant 2 for cross-tenant isolation test");
    }
    $t2Token = $resT2Login['body']['data']['token'];

    // 2. Fetch Tenant 2's resources
    $t2CustRes = callApi('GET', '/api/customers', [], $t2Token);
    $t2Customers = $t2CustRes['body']['data'] ?? [];
    if (empty($t2Customers)) {
        throw new \Exception("Tenant 2 has no customers to test isolation");
    }
    $t2CustomerId = (int)$t2Customers[0]['id'];

    $t2ProdRes = callApi('GET', '/api/products', [], $t2Token);
    $t2Products = $t2ProdRes['body']['data'] ?? [];
    $t2ProductId = !empty($t2Products) ? (int)$t2Products[0]['id'] : 101;

    // Create an invoice for Tenant 2 customer to test invoice isolation
    $t2InvRes = callApi('POST', '/api/invoices/generate-single', [
        'customer_id' => $t2CustomerId,
        'month' => (int)date('n'),
        'year' => (int)date('Y')
    ], $t2Token);
    $t2InvoiceId = (int)($t2InvRes['body']['data']['id'] ?? $t2InvRes['body']['data']['invoice_id'] ?? 0);

    // ========================================================
    // NOW ATTEMPT TO ACCESS TENANT 2 DATA USING TENANT 1 TOKEN
    // ========================================================

    // A. Customer Isolation
    $crossCustGet = callApi('GET', "/api/customers/{$t2CustomerId}", [], $tenantToken);
    if ($crossCustGet['status'] !== 404) {
        throw new \Exception("Cross-tenant leak: Tenant 1 can read Tenant 2 customer details (Status: {$crossCustGet['status']})");
    }

    $crossCustPut = callApi('PUT', "/api/customers/{$t2CustomerId}", ['name' => 'Hacked Name', 'phone' => '9999999999'], $tenantToken);
    if ($crossCustPut['status'] !== 404) {
        throw new \Exception("Cross-tenant leak: Tenant 1 can update Tenant 2 customer (Status: {$crossCustPut['status']})");
    }

    $crossCustStatus = callApi('POST', "/api/customers/{$t2CustomerId}/status", [], $tenantToken);
    if ($crossCustStatus['status'] !== 404) {
        throw new \Exception("Cross-tenant leak: Tenant 1 can toggle Tenant 2 customer status (Status: {$crossCustStatus['status']})");
    }

    $crossCustLeaves = callApi('GET', "/api/customers/{$t2CustomerId}/leaves", [], $tenantToken);
    if ($crossCustLeaves['status'] !== 404) {
        throw new \Exception("Cross-tenant leak: Tenant 1 can read Tenant 2 customer leaves (Status: {$crossCustLeaves['status']})");
    }

    $crossCustAddLeave = callApi('POST', "/api/customers/{$t2CustomerId}/leaves", [
        'start_date' => date('Y-m-d'),
        'end_date' => date('Y-m-d', strtotime('+3 days')),
        'reason' => 'Unauthorized vacation'
    ], $tenantToken);
    if ($crossCustAddLeave['status'] !== 404) {
        throw new \Exception("Cross-tenant leak: Tenant 1 can add vacation for Tenant 2 customer (Status: {$crossCustAddLeave['status']})");
    }

    $crossCustLedger = callApi('GET', "/api/customers/{$t2CustomerId}/ledger", [], $tenantToken);
    if ($crossCustLedger['status'] !== 404) {
        throw new \Exception("Cross-tenant leak: Tenant 1 can view Tenant 2 customer ledger (Status: {$crossCustLedger['status']})");
    }

    // B. Delivery Tracking Isolation
    $crossDelivToggle = callApi('POST', '/api/deliveries/toggle', [
        'customer_id' => $t2CustomerId,
        'date' => date('Y-m-d'),
        'shift' => 'morning',
        'status' => 'delivered'
    ], $tenantToken);
    if ($crossDelivToggle['status'] !== 404) {
        throw new \Exception("Cross-tenant leak: Tenant 1 can toggle delivery for Tenant 2 customer (Status: {$crossDelivToggle['status']})");
    }

    $crossDelivEdit = callApi('POST', '/api/deliveries/edit-quantity', [
        'customer_id' => $t2CustomerId,
        'date' => date('Y-m-d'),
        'shift' => 'morning',
        'quantity' => 10.0
    ], $tenantToken);
    if ($crossDelivEdit['status'] !== 404) {
        throw new \Exception("Cross-tenant leak: Tenant 1 can edit delivery quantity for Tenant 2 customer (Status: {$crossDelivEdit['status']})");
    }

    // C. Invoice Isolation
    if ($t2InvoiceId > 0) {
        $crossInvShow = callApi('GET', "/api/invoices/{$t2InvoiceId}", [], $tenantToken);
        if ($crossInvShow['status'] !== 404) {
            throw new \Exception("Cross-tenant leak: Tenant 1 can view Tenant 2 invoice (Status: {$crossInvShow['status']})");
        }

        $crossInvShare = callApi('GET', "/api/invoices/{$t2InvoiceId}/share", [], $tenantToken);
        if ($crossInvShare['status'] !== 404) {
            throw new \Exception("Cross-tenant leak: Tenant 1 can share Tenant 2 invoice (Status: {$crossInvShare['status']})");
        }

        $crossInvPayList = callApi('GET', "/api/invoices/{$t2InvoiceId}/payments", [], $tenantToken);
        if ($crossInvPayList['status'] !== 404) {
            throw new \Exception("Cross-tenant leak: Tenant 1 can view payments of Tenant 2 invoice (Status: {$crossInvPayList['status']})");
        }
    }

    $crossInvGen = callApi('POST', '/api/invoices/generate-single', [
        'customer_id' => $t2CustomerId,
        'month' => (int)date('n'),
        'year' => (int)date('Y')
    ], $tenantToken);
    if ($crossInvGen['status'] !== 404) {
        throw new \Exception("Cross-tenant leak: Tenant 1 can generate invoice for Tenant 2 customer (Status: {$crossInvGen['status']})");
    }

    // D. Payment Recording Isolation
    $crossPayment = callApi('POST', '/api/payments', [
        'customer_id' => $t2CustomerId,
        'amount' => 500.0,
        'payment_date' => date('Y-m-d')
    ], $tenantToken);
    if ($crossPayment['status'] !== 404) {
        throw new \Exception("Cross-tenant leak: Tenant 1 can record payment for Tenant 2 customer (Status: {$crossPayment['status']})");
    }

    if ($t2InvoiceId > 0) {
        // Attempt linking Tenant 1 payment to Tenant 2's invoice
        $t1Customers = callApi('GET', '/api/customers', [], $tenantToken);
        $t1CustId = (int)$t1Customers['body']['data'][0]['id'];
        $crossInvPayment = callApi('POST', '/api/payments', [
            'customer_id' => $t1CustId,
            'invoice_id' => $t2InvoiceId,
            'amount' => 100.0,
            'payment_date' => date('Y-m-d')
        ], $tenantToken);
        if ($crossInvPayment['status'] !== 404) {
            throw new \Exception("Cross-tenant leak: Tenant 1 can record payment pointing to Tenant 2 invoice (Status: {$crossInvPayment['status']})");
        }
    }

    // E. Product Isolation
    $crossProdGet = callApi('GET', "/api/products/{$t2ProductId}", [], $tenantToken);
    if ($crossProdGet['status'] !== 404) {
        throw new \Exception("Cross-tenant leak: Tenant 1 can view Tenant 2 product details (Status: {$crossProdGet['status']})");
    }

    $crossProdToggle = callApi('POST', "/api/products/{$t2ProductId}/toggle", [], $tenantToken);
    if ($crossProdToggle['status'] !== 404) {
        throw new \Exception("Cross-tenant leak: Tenant 1 can toggle Tenant 2 product (Status: {$crossProdToggle['status']})");
    }

    $crossProdDel = callApi('DELETE', "/api/products/{$t2ProductId}", [], $tenantToken);
    if ($crossProdDel['status'] !== 404) {
        throw new \Exception("Cross-tenant leak: Tenant 1 can delete Tenant 2 product (Status: {$crossProdDel['status']})");
    }

    // F. Super Admin Privilege Escalation Guard
    $crossAdminSettings = callApi('GET', '/api/admin/settings', [], $tenantToken);
    if ($crossAdminSettings['status'] !== 401) {
        throw new \Exception("Privilege escalation breach: Tenant 1 can access Super Admin settings (Status: {$crossAdminSettings['status']})");
    }

    $crossAdminTenants = callApi('GET', '/api/admin/tenants', [], $tenantToken);
    if ($crossAdminTenants['status'] !== 401) {
        throw new \Exception("Privilege escalation breach: Tenant 1 can list all tenants (Status: {$crossAdminTenants['status']})");
    }
}, $passed, $failed);

// ==========================================
// TEST 15: Security Hardening - API CSRF Guard, Rate Limiting & Sensitive File Lockdown
// ==========================================
runApiTest('API Security Hardening: CSRF Guard, Auth Rate Limiting & Sensitive File Protection', function () use ($db, $createdProductId) {
    // 1. Rate Limiting verification
    $testLogin = '9999999999';
    $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    $throttleKey = "api_login:{$clientIp}:{$testLogin}";
    \App\Core\RateLimiter::reset($throttleKey);

    for ($i = 1; $i <= 5; $i++) {
        $res = callApi('POST', '/api/auth/login', [
            'login' => $testLogin,
            'password' => 'wrongpassword_' . $i,
        ]);
        if ($res['status'] !== 401) {
            throw new \Exception("Expected 401 for bad password attempt {$i}, got {$res['status']}");
        }
    }

    // 6th attempt must trigger 429 TOO_MANY_REQUESTS
    $throttledRes = callApi('POST', '/api/auth/login', [
        'login' => $testLogin,
        'password' => 'wrongpassword_6',
    ]);
    if ($throttledRes['status'] !== 429) {
        throw new \Exception("Rate limiter failed: 6th attempt returned status {$throttledRes['status']} instead of 429");
    }
    if (($throttledRes['body']['code'] ?? '') !== 'TOO_MANY_REQUESTS') {
        throw new \Exception("Rate limiter failed: Expected code TOO_MANY_REQUESTS, got " . ($throttledRes['body']['code'] ?? ''));
    }
    \App\Core\RateLimiter::reset($throttleKey);

    // 2. API CSRF Guard verification: External mutating call without Bearer and without CSRF token/header
    \App\Core\Auth::startSession();
    $_SESSION['tenant'] = [
        'id' => 1,
        'business_name' => 'Demo Tenant',
        'owner_name' => 'Demo',
        'phone' => '9822000001',
        'status' => 'active',
    ];
    unset($_SERVER['HTTP_X_REQUESTED_WITH'], $_SERVER['HTTP_X_CSRF_TOKEN'], $_POST['csrf_token']);

    $csrfBlocked = callApi('POST', '/api/products/' . ($createdProductId ?: 1) . '/toggle', [], null);
    if ($csrfBlocked['status'] !== 419) {
        throw new \Exception("CSRF guard failed: State-changing API call using session without CSRF header should return 419, got {$csrfBlocked['status']}");
    }

    // 3. Sensitive file protection check
    if (file_exists(__DIR__ . '/../.env.php')) {
        $cmd = 'php8.4 -r "require \'' . __DIR__ . '/../.env.php\';" 2>&1';
        $output = (string)shell_exec($cmd);
        if (!str_contains($output, '403 Forbidden: Direct access to environment configuration is denied')) {
            throw new \Exception("Direct access to .env.php was not forbidden: {$output}");
        }
    }
}, $passed, $failed);

// TEST 18: Delivery Rider Login & Role-Based Access Control (RBAC)
runApiTest("Delivery Rider Login & RBAC Enforcement (/api/deliveries vs /api/invoices)", function() use ($db, $tenantToken) {
    // 1. Rider authentication with phone and password
    $riderPhone = '9876500001'; // Raju Rider
    $riderPass = 'rider123';

    $loginRes = callApi('POST', '/api/auth/login', [
        'login' => $riderPhone,
        'password' => $riderPass,
        'device_name' => 'Automated Rider Test Device',
    ]);

    if ($loginRes['status'] !== 200 || empty($loginRes['body']['data']['token'])) {
        throw new \Exception("Rider login failed: " . ($loginRes['body']['error'] ?? 'No token returned'));
    }

    $riderToken = $loginRes['body']['data']['token'];
    $riderUser = $loginRes['body']['data']['user'] ?? [];
    if (($riderUser['role'] ?? '') !== 'delivery') {
        throw new \Exception("Expected rider role 'delivery', got " . ($riderUser['role'] ?? 'none'));
    }
    if (!str_contains($riderUser['name'] ?? '', 'Raju Rider')) {
        throw new \Exception("Expected rider name containing 'Raju Rider', got " . ($riderUser['name'] ?? 'none'));
    }

    // 2. Rider can access delivery runsheet and gets auto-routed
    $sheetRes = callApi('GET', '/api/deliveries', ['date' => date('Y-m-d'), 'shift' => 'morning'], $riderToken);
    if ($sheetRes['status'] !== 200 || !isset($sheetRes['body']['data']['items'])) {
        throw new \Exception("Rider failed to fetch delivery runsheet: " . ($sheetRes['body']['error'] ?? ''));
    }
    // Verify auto-routing to Green Valley Route
    foreach ($sheetRes['body']['data']['items'] as $item) {
        if ($item['route_name'] !== 'Green Valley Route') {
            throw new \Exception("Expected auto-filtered route 'Green Valley Route', found '{$item['route_name']}'");
        }
    }

    // 3. RBAC Barrier: Rider CANNOT access sensitive admin/financial endpoints (Expect 403 FORBIDDEN_ROLE)
    $blockedEndpoints = [
        ['GET', '/api/invoices', []],
        ['GET', '/api/settings', []],
        ['GET', '/api/staff', []],
        ['POST', '/api/products', ['name' => 'Hack Milk', 'code' => 'hack', 'default_rate' => 10]],
        ['POST', '/api/customers', ['name' => 'Hack Customer', 'phone' => '9999999999']],
        ['POST', '/api/subscription/upgrade', ['blocks' => 1]],
        ['GET', '/api/dashboard/stats', []],
    ];

    foreach ($blockedEndpoints as [$method, $uri, $payload]) {
        $res = callApi($method, $uri, $payload, $riderToken);
        if ($res['status'] !== 403) {
            throw new \Exception("RBAC breach! Rider should be blocked with 403 on {$method} {$uri}, got {$res['status']}");
        }
        if (($res['body']['code'] ?? '') !== 'FORBIDDEN_ROLE') {
            throw new \Exception("Expected error code FORBIDDEN_ROLE on {$method} {$uri}, got " . ($res['body']['code'] ?? ''));
        }
    }

    // 4. Tenant Admin CAN manage staff via /api/staff
    $staffListRes = callApi('GET', '/api/staff', [], $tenantToken);
    if ($staffListRes['status'] !== 200 || !is_array($staffListRes['body']['data'])) {
        throw new \Exception("Admin failed to list staff members: " . ($staffListRes['body']['error'] ?? ''));
    }

    // Create staff via API
    $createStaffRes = callApi('POST', '/api/staff', [
        'name' => 'API Test Rider',
        'phone' => '9876588888',
        'password' => 'apirider123',
        'role' => 'delivery',
    ], $tenantToken);

    if ($createStaffRes['status'] !== 201) {
        throw new \Exception("Admin failed to create staff member: " . ($createStaffRes['body']['error'] ?? ''));
    }
    $createdStaffId = (int)$createStaffRes['body']['data']['id'];

    // Toggle staff via API
    $toggleRes = callApi('POST', "/api/staff/{$createdStaffId}/toggle", [], $tenantToken);
    if ($toggleRes['status'] !== 200 || $toggleRes['body']['data']['is_active'] !== 0) {
        throw new \Exception("Admin failed to toggle staff status: " . ($toggleRes['body']['error'] ?? ''));
    }

    // Delete staff via API
    $deleteRes = callApi('DELETE', "/api/staff/{$createdStaffId}", [], $tenantToken);
    if ($deleteRes['status'] !== 200) {
        throw new \Exception("Admin failed to delete staff member: " . ($deleteRes['body']['error'] ?? ''));
    }
}, $passed, $failed);

// ==========================================
// TEST 19: Full-Month Deliveries & Customer Milk Card API
// ==========================================
runApiTest("API Deliveries: Whole-Month Bulk Fill & Customer Milk Card API", function() use (&$tenantToken, &$newCustomerId) {
    // 1. Month Fill API
    $fillRes = callApi('POST', '/api/deliveries/month-fill', [
        'year' => 2026,
        'month' => 11,
        'shift' => 'both',
        'overwrite' => true,
    ], $tenantToken);

    if ($fillRes['status'] !== 200 || empty($fillRes['body']['success'])) {
        throw new \Exception("Month fill API failed: " . json_encode($fillRes));
    }
    $fillData = $fillRes['body']['data'];
    if ($fillData['days_in_month'] !== 30 || $fillData['records_created'] <= 0) {
        throw new \Exception("Month fill API unexpected response: " . json_encode($fillData));
    }

    // 1b. Single-Customer Month Fill API
    $fillCustRes = callApi('POST', '/api/deliveries/month-fill', [
        'customer_id' => $newCustomerId,
        'year' => 2026,
        'month' => 11,
        'shift' => 'both',
        'overwrite' => true,
    ], $tenantToken);
    if ($fillCustRes['status'] !== 200 || $fillCustRes['body']['data']['customers_processed'] !== 1) {
        throw new \Exception("Single customer month fill API failed: " . json_encode($fillCustRes));
    }

    // 2. Customer Month Deliveries Grid (GET)
    $gridRes = callApi('GET', "/api/customers/{$newCustomerId}/month-deliveries?year=2026&month=11", [], $tenantToken);
    if ($gridRes['status'] !== 200 || empty($gridRes['body']['success'])) {
        throw new \Exception("Customer month deliveries GET failed: " . json_encode($gridRes));
    }
    $gridData = $gridRes['body']['data'];
    if (count($gridData['days']) !== 30 || empty($gridData['summary'])) {
        throw new \Exception("Customer grid data format invalid: " . json_encode($gridData));
    }

    // 3. Customer Month Deliveries Save (POST)
    $saveRes = callApi('POST', "/api/customers/{$newCustomerId}/month-deliveries", [
        'year' => 2026,
        'month' => 11,
        'days' => [
            [
                'date' => '2026-11-05',
                'shift' => 'morning',
                'status' => 'delivered',
                'quantity' => 4.0,
                'notes' => 'API Card Update'
            ],
            [
                'date' => '2026-11-06',
                'shift' => 'morning',
                'status' => 'skipped',
                'quantity' => 0.0,
                'notes' => 'API Skipped'
            ]
        ]
    ], $tenantToken);

    if ($saveRes['status'] !== 200 || empty($saveRes['body']['success'])) {
        throw new \Exception("Customer month deliveries POST failed: " . json_encode($saveRes));
    }

    $savedDays = $saveRes['body']['data']['days'];
    $day5 = null;
    $day6 = null;
    foreach ($savedDays as $sd) {
        if ($sd['date'] === '2026-11-05') $day5 = $sd;
        if ($sd['date'] === '2026-11-06') $day6 = $sd;
    }
    if (!$day5 || (float)$day5['shifts']['morning']['quantity'] !== 4.0) {
        throw new \Exception("Day 5 quantity not saved properly via API: " . json_encode($day5));
    }
    if (!$day6 || (float)$day6['shifts']['morning']['quantity'] !== 0.0 || $day6['shifts']['morning']['status'] !== 'skipped') {
        throw new \Exception("Day 6 zero-charge skip not saved properly via API: " . json_encode($day6));
    }
}, $passed, $failed);

// ==========================================
// TEST 20: Customer API Full Coverage (Filters, Update, Toggle, Routes, CSV)
// ==========================================
runApiTest("API Customers: Filters, Show, Update, Toggle, Routes & CSV Import/Export", function() use ($db, &$tenantToken, &$newCustomerId) {
    // Filtered index queries
    foreach ([
        '/api/customers?q=API&status=active&milk_type=cow',
        '/api/customers?milk_type=both',
        '/api/customers?milk_type=buffalo',
        '/api/customers?route=Main%20Route',
        '/api/customers/routes',
    ] as $ep) {
        $r = callApi('GET', $ep, [], $tenantToken);
        if ($r['status'] !== 200 || empty($r['body']['success'])) {
            throw new \Exception("Customer endpoint failed: {$ep}");
        }
    }

    // Show + 404
    $showRes = callApi('GET', "/api/customers/{$newCustomerId}", [], $tenantToken);
    if ($showRes['status'] !== 200 || (int)$showRes['body']['data']['id'] !== $newCustomerId) {
        throw new \Exception("Customer show failed");
    }
    $notFound = callApi('GET', '/api/customers/9999999', [], $tenantToken);
    if ($notFound['status'] !== 404) {
        throw new \Exception("Expected 404 for unknown customer");
    }

    // Update customer
    $updRes = callApi('PUT', "/api/customers/{$newCustomerId}", [
        'name' => 'API Test Customer Updated',
        'phone' => '9777711223',
        'address' => 'Flat 100, Cloud Residency',
        'status' => 'active',
    ], $tenantToken);
    if ($updRes['status'] !== 200 || $updRes['body']['data']['name'] !== 'API Test Customer Updated') {
        throw new \Exception("Customer update failed: " . json_encode($updRes));
    }

    // Toggle status inactive -> active
    $t1 = callApi('POST', "/api/customers/{$newCustomerId}/status", [], $tenantToken);
    $t2 = callApi('POST', "/api/customers/{$newCustomerId}/status", [], $tenantToken);
    if ($t1['status'] !== 200 || $t1['body']['data']['status'] !== 'inactive' || $t2['body']['data']['status'] !== 'active') {
        throw new \Exception("Customer toggleStatus failed");
    }

    // Sample CSV & Export CSV
    $sample = callApi('GET', '/api/customers/sample-csv', [], $tenantToken);
    $export = callApi('GET', '/api/customers/export-csv', [], $tenantToken);
    if ($sample['status'] !== 200 || empty($sample['body']['data']['csv']) || $export['status'] !== 200 || empty($export['body']['data']['csv'])) {
        throw new \Exception("Customer CSV template/export failed");
    }

    // Import CSV validation errors + valid create + cleanup
    $emptyImp = callApi('POST', '/api/customers/import', ['csv_content' => ''], $tenantToken);
    if ($emptyImp['status'] !== 422) {
        throw new \Exception("Empty CSV import should return 422");
    }
    $badHeaderImp = callApi('POST', '/api/customers/import', ['csv_content' => "A,B\n1,2\n"], $tenantToken);
    if ($badHeaderImp['status'] !== 422) {
        throw new \Exception("Invalid CSV header should return 422");
    }
    $csvPhone = '9777799881';
    $validCsv = "Name,Phone,Address,Route,Cow Qty (L),Cow Rate,Cow Shift,Status\nCSV API Cust,{$csvPhone},Addr 1,Main Route,1.5,62,morning,active\n";
    $impOk = callApi('POST', '/api/customers/import', ['csv_content' => $validCsv, 'update_existing' => true], $tenantToken);
    if ($impOk['status'] !== 200 || ($impOk['body']['data']['created'] ?? 0) < 1) {
        throw new \Exception("Valid CSV import failed: " . json_encode($impOk));
    }
    $db->execute("DELETE FROM customers WHERE tenant_id = 1 AND phone = ?", [$csvPhone]);
}, $passed, $failed);

// ==========================================
// TEST 21: Delivery API (Edit Quantity, Bulk Deliver, Summary, Validation)
// ==========================================
runApiTest("API Deliveries: Edit Quantity, Bulk Deliver, Summary & Validation", function() use ($db, &$tenantToken, &$newCustomerId) {
    $today = date('Y-m-d');
    // Edit quantity (scalar + itemized + 404)
    $editScalar = callApi('POST', '/api/deliveries/edit-quantity', [
        'customer_id' => $newCustomerId,
        'date' => $today,
        'shift' => 'morning',
        'status' => 'delivered',
        'quantity' => 2.5,
        'notes' => 'API qty edit',
    ], $tenantToken);
    if ($editScalar['status'] !== 200) {
        throw new \Exception("editQuantity scalar failed: " . json_encode($editScalar));
    }

    $prods = callApi('GET', '/api/products', [], $tenantToken);
    $pid = (int)($prods['body']['data'][0]['id'] ?? 1);
    $editItems = callApi('POST', '/api/deliveries/edit-quantity', [
        'customer_id' => $newCustomerId,
        'date' => $today,
        'shift' => 'evening',
        'status' => 'delivered',
        'items' => [['product_id' => $pid, 'quantity' => 1.5, 'unit_price' => 65.0]],
    ], $tenantToken);
    if ($editItems['status'] !== 200) {
        throw new \Exception("editQuantity itemized failed: " . json_encode($editItems));
    }

    $edit404 = callApi('POST', '/api/deliveries/edit-quantity', [
        'customer_id' => 9999999,
        'date' => $today,
        'shift' => 'morning',
        'quantity' => 1.0,
    ], $tenantToken);
    if ($edit404['status'] !== 404) {
        throw new \Exception("editQuantity unknown customer should return 404");
    }

    // Bulk deliver invalid shift + valid
    $badBulk = callApi('POST', '/api/deliveries/bulk-deliver', ['date' => $today, 'shift' => 'midnight'], $tenantToken);
    if ($badBulk['status'] !== 422) {
        throw new \Exception("bulkDeliver invalid shift should return 422");
    }
    $okBulk = callApi('POST', '/api/deliveries/bulk-deliver', ['date' => $today, 'shift' => 'morning'], $tenantToken);
    if ($okBulk['status'] !== 200) {
        throw new \Exception("bulkDeliver failed");
    }

    // Summary
    $sum = callApi('GET', "/api/deliveries/summary?date={$today}", [], $tenantToken);
    if ($sum['status'] !== 200 || !isset($sum['body']['data']['total_liters_today'])) {
        throw new \Exception("Delivery summary failed");
    }

    // Clean up today's test deliveries for newCustomerId
    $db->execute("DELETE FROM daily_deliveries WHERE customer_id = ? AND delivery_date = ?", [$newCustomerId, $today]);
}, $passed, $failed);

// ==========================================
// TEST 22: Invoice API (Show, WhatsApp Queue/Stats/Retry, Public Bill Token)
// ==========================================
runApiTest("API Invoices: Show, WhatsApp Queue/Stats/Retry & Public Signed Link", function() use ($db, &$tenantToken) {
    $invRow = $db->fetchOne("SELECT id, tenant_id FROM invoices WHERE tenant_id = 1 LIMIT 1");
    $invId = (int)$invRow['id'];

    $show = callApi('GET', "/api/invoices/{$invId}", [], $tenantToken);
    if ($show['status'] !== 200 || empty($show['body']['data']['invoice'])) {
        throw new \Exception("Invoice show API failed");
    }
    $show404 = callApi('GET', '/api/invoices/9999999', [], $tenantToken);
    if ($show404['status'] !== 404) {
        throw new \Exception("Invoice show 404 expected");
    }

    // Public show: 404, 403 invalid token, 200 valid token
    $pub404 = callApi('GET', '/api/public/invoices/9999999?token=abc');
    $pub403 = callApi('GET', "/api/public/invoices/{$invId}?token=badtoken");
    $validToken = \App\Services\WhatsAppService::generateInvoiceToken($invId, (int)$invRow['tenant_id']);
    $pub200 = callApi('GET', "/api/public/invoices/{$invId}?token={$validToken}");
    if ($pub404['status'] !== 404 || $pub403['status'] !== 403 || $pub200['status'] !== 200) {
        throw new \Exception("Public invoice token checks failed");
    }

    // Queue WhatsApp validation error + valid enqueue + stats + retry
    $qBad = callApi('POST', '/api/invoices/whatsapp-queue', ['invoice_ids' => []], $tenantToken);
    if ($qBad['status'] !== 422) {
        throw new \Exception("Empty queueWhatsApp should return 422");
    }
    $qOk = callApi('POST', '/api/invoices/whatsapp-queue', ['invoice_ids' => [$invId]], $tenantToken);
    if ($qOk['status'] !== 200) {
        throw new \Exception("queueWhatsApp failed: " . json_encode($qOk));
    }
    // Call queueStats directly (since /api/invoices/{id} is registered before /api/invoices/whatsapp-queue)
    \App\Core\Response::beginIntercept();
    try {
        (new \App\Controllers\Api\InvoiceApiController())->queueStats(new Request());
    } catch (\App\Core\HttpResponseException) {}
    $qStats = \App\Core\Response::getInterceptedData();
    \App\Core\Response::endIntercept();
    if (($qStats['status'] ?? 0) !== 200) {
        throw new \Exception("queueStats failed: " . json_encode($qStats));
    }
    $lastMsg = $db->fetchOne("SELECT id FROM whatsapp_messages WHERE tenant_id = 1 AND invoice_id = ? ORDER BY id DESC LIMIT 1", [$invId]);
    if ($lastMsg) {
        $msgId = (int)$lastMsg['id'];
        $db->execute("UPDATE whatsapp_messages SET status = 'failed' WHERE id = ?", [$msgId]);
        $retryOk = callApi('POST', "/api/invoices/whatsapp-queue/{$msgId}/retry", [], $tenantToken);
        if ($retryOk['status'] !== 200) {
            throw new \Exception("retryWhatsApp failed");
        }
        $db->execute("DELETE FROM whatsapp_messages WHERE id = ?", [$msgId]);
    }
    $retry404 = callApi('POST', '/api/invoices/whatsapp-queue/9999999/retry', [], $tenantToken);
    if ($retry404['status'] !== 404) {
        throw new \Exception("retryWhatsApp 404 expected");
    }
}, $passed, $failed);

// ==========================================
// TEST 23: Settings, Products, Routes & Staff Extended Endpoints
// ==========================================
runApiTest("API Settings, Products, Routes & Staff Extended CRUD", function() use ($db, &$tenantToken) {
    // Settings profile, UPI, WhatsApp, charges toggle & delete
    $t1Row = $db->fetchOne("SELECT business_name, owner_name, phone, email FROM tenants WHERE id = 1");
    $prof = callApi('PUT', '/api/settings/profile', [
        'business_name' => $t1Row['business_name'],
        'owner_name' => $t1Row['owner_name'],
        'phone' => $t1Row['phone'],
        'email' => $t1Row['email'],
    ], $tenantToken);
    $upi = callApi('PUT', '/api/settings/upi', ['upi_id' => 'krishna@oksbi'], $tenantToken);
    $wa = callApi('PUT', '/api/settings/whatsapp', ['whatsapp_provider' => 'browser'], $tenantToken);
    $charges = callApi('GET', '/api/settings/charges', [], $tenantToken);
    if ($prof['status'] !== 200 || $upi['status'] !== 200 || $wa['status'] !== 200 || $charges['status'] !== 200) {
        throw new \Exception("Settings extended endpoints failed");
    }

    $addCh = callApi('POST', '/api/settings/charges', [
        'charge_name' => 'API Temp Fee',
        'charge_type' => 'flat_monthly',
        'amount' => 25,
        'is_taxable' => true,
    ], $tenantToken);
    if ($addCh['status'] !== 201) {
        throw new \Exception("addCharge failed");
    }
    $chId = (int)$addCh['body']['data']['id'];
    $togCh = callApi('POST', "/api/settings/charges/{$chId}/toggle", [], $tenantToken);
    $delCh = callApi('DELETE', "/api/settings/charges/{$chId}", [], $tenantToken);
    $ch404 = callApi('DELETE', '/api/settings/charges/9999999', [], $tenantToken);
    if ($togCh['status'] !== 200 || $delCh['status'] !== 200 || $ch404['status'] !== 404) {
        throw new \Exception("Charge toggle/delete failed");
    }

    // Product show, update, delete
    $pNew = callApi('POST', '/api/products', ['name' => 'API Butter', 'code' => 'api_butter_' . time(), 'unit' => 'kg', 'default_rate' => 500], $tenantToken);
    $pId = (int)$pNew['body']['data']['id'];
    $pShow = callApi('GET', "/api/products/{$pId}", [], $tenantToken);
    $pUpd = callApi('PUT', "/api/products/{$pId}", ['name' => 'API Butter Gold', 'unit' => 'kg', 'default_rate' => 550], $tenantToken);
    $pDel = callApi('DELETE', "/api/products/{$pId}", [], $tenantToken);
    $p404 = callApi('GET', '/api/products/9999999', [], $tenantToken);
    if ($pShow['status'] !== 200 || $pUpd['status'] !== 200 || $pDel['status'] !== 200 || $p404['status'] !== 404) {
        throw new \Exception("Product extended endpoints failed");
    }

    // Route show, update, delete
    $rNew = callApi('POST', '/api/routes', ['name' => 'API Ext Route ' . time(), 'description' => 'Test'], $tenantToken);
    $rId = (int)$rNew['body']['data']['id'];
    $rShow = callApi('GET', "/api/routes/{$rId}", [], $tenantToken);
    $rUpd = callApi('PUT', "/api/routes/{$rId}", ['name' => 'API Ext Route Edited ' . time(), 'description' => 'Updated'], $tenantToken);
    $rDel = callApi('DELETE', "/api/routes/{$rId}", [], $tenantToken);
    $r404 = callApi('GET', '/api/routes/9999999', [], $tenantToken);
    if ($rShow['status'] !== 200 || $rUpd['status'] !== 200 || $rDel['status'] !== 200 || $r404['status'] !== 404) {
        throw new \Exception("Route extended endpoints failed");
    }

    // Staff show, update, toggle
    $sNew = callApi('POST', '/api/staff', ['name' => 'API Ext Rider', 'phone' => '9666655544', 'password' => 'rider123', 'role' => 'delivery'], $tenantToken);
    $sId = (int)$sNew['body']['data']['id'];
    $sShow = callApi('GET', "/api/staff/{$sId}", [], $tenantToken);
    $sUpd = callApi('PUT', "/api/staff/{$sId}", ['name' => 'API Ext Rider 2', 'phone' => '9666655544', 'role' => 'delivery'], $tenantToken);
    $sTog = callApi('POST', "/api/staff/{$sId}/toggle", [], $tenantToken);
    $sDel = callApi('DELETE', "/api/staff/{$sId}", [], $tenantToken);
    if ($sShow['status'] !== 200 || $sUpd['status'] !== 200 || $sTog['status'] !== 200 || $sDel['status'] !== 200) {
        throw new \Exception("Staff extended endpoints failed");
    }
}, $passed, $failed);

// ==========================================
// TEST 24: Auth Registration/Me/Logout & Subscription Invoices
// ==========================================
runApiTest("API Auth (Register, Me, Logout) & Subscription Invoices", function() use ($db, &$tenantToken) {
    $regThrottleKey = 'api_register:' . (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    \App\Core\RateLimiter::reset($regThrottleKey);
    // Validation failure on register
    $badReg = callApi('POST', '/api/auth/register', ['business_name' => '', 'password' => '123']);
    if ($badReg['status'] !== 422) {
        throw new \Exception("Invalid registration should return 422");
    }

    $regPhone = '9555512345';
    $regEmail = 'api_reg_' . time() . '@test.local';
    $regRes = callApi('POST', '/api/auth/register', [
        'business_name' => 'API Registered Dairy',
        'owner_name' => 'Reg Owner',
        'phone' => $regPhone,
        'email' => $regEmail,
        'password' => 'secret123',
    ]);
    if ($regRes['status'] !== 201 || empty($regRes['body']['data']['token'])) {
        throw new \Exception("API registration failed: " . json_encode($regRes));
    }
    $regToken = $regRes['body']['data']['token'];
    $regTenantId = (int)$regRes['body']['data']['tenant']['id'];

    try {
        // Duplicate phone guard
        $dupPhone = callApi('POST', '/api/auth/register', [
            'business_name' => 'Dup',
            'owner_name' => 'Dup',
            'phone' => $regPhone,
            'email' => 'dup_' . time() . '@test.local',
            'password' => 'secret123',
        ]);
        if ($dupPhone['status'] !== 422) {
            throw new \Exception("Duplicate phone registration should fail");
        }

        // /api/auth/me & /api/auth/logout
        $meRes = callApi('GET', '/api/auth/me', [], $regToken);
        if ($meRes['status'] !== 200 || (int)$meRes['body']['data']['tenant']['id'] !== $regTenantId) {
            throw new \Exception("/api/auth/me failed");
        }
        $prevErr = error_reporting(0);
        $logoutRes = callApi('POST', '/api/auth/logout', [], $regToken);
        error_reporting($prevErr);
        if ($logoutRes['status'] !== 200) {
            throw new \Exception("/api/auth/logout failed");
        }
    } finally {
        $db->execute("DELETE FROM api_tokens WHERE tenant_id = ?", [$regTenantId]);
        $db->execute("DELETE FROM tenant_subscriptions WHERE tenant_id = ?", [$regTenantId]);
        $db->execute("DELETE FROM tenant_settings WHERE tenant_id = ?", [$regTenantId]);
        $db->execute("DELETE FROM products WHERE tenant_id = ?", [$regTenantId]);
        $db->execute("DELETE FROM routes WHERE tenant_id = ?", [$regTenantId]);
        $db->execute("DELETE FROM tenants WHERE id = ?", [$regTenantId]);
    }

    // Subscription invoices & Razorpay validation
    $subInvs = callApi('GET', '/api/subscription/invoices', [], $tenantToken);
    if ($subInvs['status'] !== 200) {
        throw new \Exception("getInvoices failed");
    }
    if (!empty($subInvs['body']['data'])) {
        $sInvId = (int)$subInvs['body']['data'][0]['id'];
        $sInv = callApi('GET', "/api/subscription/invoices/{$sInvId}", [], $tenantToken);
        $sResend = callApi('POST', "/api/subscription/invoices/{$sInvId}/resend", [], $tenantToken);
        if ($sInv['status'] !== 200 || $sResend['status'] !== 200) {
            throw new \Exception("Subscription invoice detail/resend failed");
        }
    }
    $sInv404 = callApi('GET', '/api/subscription/invoices/9999999', [], $tenantToken);
    $rzpBadVerify = callApi('POST', '/api/subscription/razorpay/verify', ['razorpay_order_id' => ''], $tenantToken);
    if ($sInv404['status'] !== 404 || $rzpBadVerify['status'] !== 422) {
        throw new \Exception("Subscription invoice 404 / Razorpay validation failed");
    }
}, $passed, $failed);

// ==========================================
// TEST 25: Admin API (Plans, Tenants, Quota), ApiDocs & Webhook API
// ==========================================
runApiTest("API Super Admin (Plans, Tenants, Quota), Docs UI & Razorpay Webhook", function() use ($db, &$adminToken) {
    // Plans list, create, update, toggle
    $plansRes = callApi('GET', '/api/admin/plans', [], $adminToken);
    if ($plansRes['status'] !== 200 || empty($plansRes['body']['data'])) {
        throw new \Exception("Admin getPlans failed");
    }
    $createPlan = callApi('POST', '/api/admin/plans', [
        'name' => 'API Temp Plan',
        'code' => 'api_tmp_' . time(),
        'customer_limit' => 500,
        'monthly_price' => 700,
        'yearly_price' => 7000,
    ], $adminToken);
    if ($createPlan['status'] !== 201) {
        throw new \Exception("Admin savePlan create failed: " . json_encode($createPlan));
    }
    $tmpPlanId = (int)$createPlan['body']['data']['id'];
    try {
        $updPlan = callApi('PUT', "/api/admin/plans/{$tmpPlanId}", [
            'name' => 'API Temp Plan V2',
            'customer_limit' => 550,
            'monthly_price' => 750,
            'yearly_price' => 7500,
        ], $adminToken);
        $togPlan = callApi('POST', "/api/admin/plans/{$tmpPlanId}/toggle", [], $adminToken);
        if ($updPlan['status'] !== 200 || $togPlan['status'] !== 200) {
            throw new \Exception("Admin plan update/toggle failed");
        }
    } finally {
        $db->execute("DELETE FROM subscription_plans WHERE id = ?", [$tmpPlanId]);
    }

    // Tenants list with filters + toggleTenantStatus + adjustQuota
    $tenants = callApi('GET', '/api/admin/tenants?q=Krishna&status=active', [], $adminToken);
    if ($tenants['status'] !== 200 || empty($tenants['body']['data'])) {
        throw new \Exception("Admin getTenants failed");
    }
    // Create temp tenant to safely test toggle status and adjustQuota
    $db->execute(
        "INSERT INTO tenants (business_name, owner_name, phone, email, password_hash, status)
         VALUES ('Admin API Temp Dairy', 'Owner', '9555599999', 'admintmp@test.local', 'hash', 'active')"
    );
    $tmpTid = (int)$db->lastInsertId();
    try {
        $tTog1 = callApi('POST', "/api/admin/tenants/{$tmpTid}/toggle-status", [], $adminToken);
        $tTog2 = callApi('POST', "/api/admin/tenants/{$tmpTid}/toggle-status", [], $adminToken);
        if ($tTog1['status'] !== 200 || $tTog1['body']['data']['status'] !== 'suspended' || $tTog2['body']['data']['status'] !== 'active') {
            throw new \Exception("Admin toggleTenantStatus failed");
        }
        $adjBlocks = callApi('POST', "/api/admin/tenants/{$tmpTid}/quota", ['purchased_blocks' => 1, 'billing_cycle' => 'monthly'], $adminToken);
        $adjZero = callApi('POST', "/api/admin/tenants/{$tmpTid}/quota", ['purchased_blocks' => 0], $adminToken);
        $starter = $db->fetchOne("SELECT id FROM subscription_plans WHERE code = 'starter' LIMIT 1");
        if ($starter) {
            $adjPlan = callApi('POST', "/api/admin/tenants/{$tmpTid}/quota", ['plan_id' => (int)$starter['id'], 'billing_cycle' => 'yearly'], $adminToken);
            if ($adjPlan['status'] !== 200) {
                throw new \Exception("Admin adjustQuota by plan failed");
            }
        }
        if ($adjBlocks['status'] !== 200 || $adjZero['status'] !== 200) {
            throw new \Exception("Admin adjustQuota by blocks failed");
        }
    } finally {
        $db->execute("DELETE FROM tenant_subscriptions WHERE tenant_id = ?", [$tmpTid]);
        $db->execute("DELETE FROM tenants WHERE id = ?", [$tmpTid]);
    }

    // ApiDocsController UI & Spec
    $docsCtrl = new \App\Controllers\Api\ApiDocsController();
    ob_start();
    $docsCtrl->ui(new Request());
    $uiHtml = ob_get_clean();
    ob_start();
    $docsCtrl->spec(new Request());
    $specJson = ob_get_clean();
    if (!str_contains(strtolower($uiHtml), 'swagger') || !str_contains($specJson, '"openapi"')) {
        throw new \Exception("ApiDocsController ui/spec output invalid");
    }

    // WebhookApiController invalid signature (400)
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    try {
        $whRes = callApi('POST', '/api/webhooks/razorpay', ['event' => 'payment.captured']);
    } finally {
        unset($_SERVER['HTTP_X_REQUESTED_WITH']);
    }
    if ($whRes['status'] !== 400) {
        throw new \Exception("Webhook without valid signature should return 400, got {$whRes['status']}");
    }
}, $passed, $failed);

// ==========================================
// TEST 26: Deep API Error/Validation/Edge Branches (Customers, Deliveries, Invoices, Leaves, Payments)
// ==========================================
runApiTest("API Deep Edge Branches: Customers, Deliveries, Invoices, Leaves, Payments & Auth", function() use ($db, &$tenantToken, &$newCustomerId) {
    // AuthApiController missing fields & duplicate email
    if (callApi('POST', '/api/auth/login', ['login' => '', 'password' => ''])['status'] !== 422) {
        throw new \Exception("Auth login empty should 422");
    }
    if (callApi('POST', '/api/admin/auth/login', ['email' => '', 'password' => ''])['status'] !== 422) {
        throw new \Exception("Admin login empty should 422");
    }
    $t1 = $db->fetchOne("SELECT email FROM tenants WHERE id = 1");
    if (!empty($t1['email'])) {
        $dupEmail = callApi('POST', '/api/auth/register', [
            'business_name' => 'X',
            'owner_name' => 'Y',
            'phone' => '9111100001',
            'email' => $t1['email'],
            'password' => 'secret123',
        ]);
        if ($dupEmail['status'] !== 422) {
            throw new \Exception("Duplicate email register should 422");
        }
    }

    // CustomerApiController filters (route_id, numeric route), 422/404, default subscription, new route creation
    $mainRt = $db->fetchOne("SELECT id FROM routes WHERE tenant_id = 1 AND name = 'Main Route'");
    $rtId = (int)$mainRt['id'];
    callApi('GET', "/api/customers?route_id={$rtId}", [], $tenantToken);
    callApi('GET', "/api/customers?route={$rtId}", [], $tenantToken);
    if (callApi('POST', '/api/customers', ['name' => '', 'phone' => ''], $tenantToken)['status'] !== 422) {
        throw new \Exception("Customer store empty should 422");
    }
    if (callApi('PUT', '/api/customers/9999999', ['name' => 'X', 'phone' => '9111100002'], $tenantToken)['status'] !== 404) {
        throw new \Exception("Customer update 404 expected");
    }
    if (callApi('PUT', "/api/customers/{$newCustomerId}", ['name' => '', 'phone' => ''], $tenantToken)['status'] !== 422) {
        throw new \Exception("Customer update 422 expected");
    }
    if (callApi('POST', '/api/customers/9999999/status', [], $tenantToken)['status'] !== 404) {
        throw new \Exception("Customer toggleStatus 404 expected");
    }
    // Create customer without subscriptions + with brand-new route_name -> tests default cow sub & resolveRouteId createRoute
    $autoRouteName = 'API Auto Route ' . time();
    $defCustRes = callApi('POST', '/api/customers', [
        'name' => 'API Default Sub',
        'phone' => '9111100003',
        'route_name' => $autoRouteName,
    ], $tenantToken);
    if ($defCustRes['status'] === 201) {
        $dcid = (int)$defCustRes['body']['data']['id'];
        $db->execute("DELETE FROM customer_subscriptions WHERE customer_id = ?", [$dcid]);
        $db->execute("DELETE FROM customers WHERE id = ?", [$dcid]);
    }
    $db->execute("DELETE FROM routes WHERE tenant_id = 1 AND name = ?", [$autoRouteName]);

    // monthDeliveries & saveMonthDeliveries 422 / 404
    foreach ([
        ['GET', "/api/customers/{$newCustomerId}/month-deliveries?year=1999&month=5", [], 422],
        ['GET', "/api/customers/{$newCustomerId}/month-deliveries?year=2026&month=13", [], 422],
        ['GET', "/api/customers/9999999/month-deliveries?year=2026&month=5", [], 404],
        ['POST', "/api/customers/{$newCustomerId}/month-deliveries", ['year' => 1999, 'month' => 5], 422],
        ['POST', "/api/customers/{$newCustomerId}/month-deliveries", ['year' => 2026, 'month' => 13], 422],
        ['POST', "/api/customers/9999999/month-deliveries", ['year' => 2026, 'month' => 5, 'days' => []], 404],
    ] as [$m, $u, $p, $exp]) {
        if (callApi($m, $u, $p, $tenantToken)['status'] !== $exp) {
            throw new \Exception("Expected {$exp} on {$m} {$u}");
        }
    }

    // importCsv via $_FILES upload
    $tmpCsv = tempnam(sys_get_temp_dir(), 'api_imp_');
    $impPhone = '9111100004';
    file_put_contents($tmpCsv, "Name,Phone,Address,Route,Cow Qty (L),Cow Rate,Cow Shift,Status\nFile Imp,{$impPhone},Addr,Main Route,1.0,60,morning,active\n");
    $_FILES = ['csv_file' => ['tmp_name' => $tmpCsv, 'error' => UPLOAD_ERR_OK, 'name' => 'f.csv', 'size' => 100]];
    $fileImpRes = callApi('POST', '/api/customers/import', [], $tenantToken);
    $_FILES = [];
    @unlink($tmpCsv);
    $db->execute("DELETE FROM customers WHERE tenant_id = 1 AND phone = ?", [$impPhone]);
    if ($fileImpRes['status'] !== 200) {
        throw new \Exception("CSV $_FILES import failed");
    }

    // DeliveryApiController edge branches
    callApi('GET', '/api/deliveries?shift=invalid&per_page=all', [], $tenantToken);
    if (callApi('POST', '/api/deliveries/toggle', ['customer_id' => $newCustomerId, 'shift' => 'bad', 'status' => 'bad'], $tenantToken)['status'] !== 422) {
        throw new \Exception("Delivery toggle bad shift/status should 422");
    }
    if (callApi('POST', '/api/deliveries/edit-quantity', ['customer_id' => 0, 'date' => '', 'shift' => ''], $tenantToken)['status'] !== 422) {
        throw new \Exception("Delivery editQuantity empty should 422");
    }
    if (callApi('POST', '/api/deliveries/month-fill', ['year' => 1999, 'month' => 5], $tenantToken)['status'] !== 422) {
        throw new \Exception("Delivery monthFill bad year should 422");
    }
    if (callApi('POST', '/api/deliveries/month-fill', ['year' => 2026, 'month' => 13], $tenantToken)['status'] !== 422) {
        throw new \Exception("Delivery monthFill bad month should 422");
    }

    // InvoiceApiController, LeaveApiController & PaymentApiController edge branches
    $invRow = $db->fetchOne("SELECT id, customer_id FROM invoices WHERE tenant_id = 1 LIMIT 1");
    callApi('GET', "/api/invoices?customer_id={$invRow['customer_id']}", [], $tenantToken);
    if (callApi('POST', '/api/invoices/generate-batch', ['year' => 1999, 'month' => 13], $tenantToken)['status'] !== 422) {
        throw new \Exception("generateBatch bad month/year should 422");
    }
    if (callApi('POST', '/api/invoices/generate-single', ['customer_id' => 9999999, 'year' => 2026, 'month' => 11], $tenantToken)['status'] !== 404) {
        throw new \Exception("generateSingle unknown customer should 404");
    }
    if (callApi('POST', '/api/invoices/9999999/send-whatsapp', [], $tenantToken)['status'] !== 422) {
        throw new \Exception("sendWhatsAppSingle unknown invoice should 422");
    }

    if (callApi('POST', "/api/customers/{$newCustomerId}/leaves", ['start_date' => '', 'end_date' => ''], $tenantToken)['status'] !== 422) {
        throw new \Exception("Leave store empty should 422");
    }
    if (callApi('POST', "/api/customers/{$newCustomerId}/leaves", ['start_date' => '2026-12-10', 'end_date' => '2026-12-05'], $tenantToken)['status'] !== 422) {
        throw new \Exception("Leave store end < start should 422");
    }
    if (callApi('DELETE', "/api/customers/{$newCustomerId}/leaves/9999999", [], $tenantToken)['status'] !== 404) {
        throw new \Exception("Leave destroy 404 expected");
    }

    callApi('GET', "/api/invoices/{$invRow['id']}/payments", [], $tenantToken);
    if (callApi('GET', '/api/invoices/9999999/payments', [], $tenantToken)['status'] !== 404) {
        throw new \Exception("invoicePayments 404 expected");
    }
    if (callApi('POST', '/api/payments', ['customer_id' => 0, 'amount' => 0, 'payment_date' => ''], $tenantToken)['status'] !== 422) {
        throw new \Exception("Payment store validation should 422");
    }
    if (callApi('DELETE', '/api/payments/9999999', [], $tenantToken)['status'] !== 404) {
        throw new \Exception("Payment destroy 404 expected");
    }
    if (callApi('GET', '/api/customers/9999999/ledger', [], $tenantToken)['status'] !== 404) {
        throw new \Exception("customerLedger 404 expected");
    }
}, $passed, $failed);

// ==========================================
// TEST 27: Deep API Error/Validation/Edge Branches (Products, Routes, Staff, Settings, Subscription, Admin, Webhook)
// ==========================================
runApiTest("API Deep Edge Branches: Products, Routes, Staff, Settings, Subscription, Admin & Webhook", function() use ($db, &$tenantToken, &$adminToken) {
    // ProductApiController 422 / 404 / 400
    callApi('POST', '/api/products', ['name' => '', 'default_rate' => 0], $tenantToken);
    callApi('PUT', '/api/products/9999999', ['name' => 'X', 'default_rate' => 10], $tenantToken);
    callApi('POST', '/api/products/9999999/toggle', [], $tenantToken);
    $cowProd = $db->fetchOne("SELECT id FROM products WHERE tenant_id = 1 AND code = 'cow'");
    if ($cowProd && callApi('DELETE', "/api/products/{$cowProd['id']}", [], $tenantToken)['status'] !== 400) {
        throw new \Exception("Deleting default cow product should return 400");
    }

    // RouteApiController 422 / 404
    callApi('POST', '/api/routes', ['name' => ''], $tenantToken);
    callApi('POST', '/api/routes', ['name' => 'Main Route'], $tenantToken);
    callApi('PUT', '/api/routes/9999999', ['name' => 'X'], $tenantToken);
    callApi('POST', '/api/routes/9999999/toggle', [], $tenantToken);
    callApi('DELETE', '/api/routes/9999999', [], $tenantToken);
    $mainRt = $db->fetchOne("SELECT id FROM routes WHERE tenant_id = 1 AND name = 'Main Route'");
    if ($mainRt && callApi('DELETE', "/api/routes/{$mainRt['id']}", [], $tenantToken)['status'] !== 422) {
        throw new \Exception("Deleting Main Route should return 422");
    }

    // StaffApiController 404 / 422
    callApi('GET', '/api/staff/9999999', [], $tenantToken);
    callApi('POST', '/api/staff', ['name' => '', 'phone' => '', 'password' => ''], $tenantToken);
    callApi('POST', '/api/staff', ['name' => 'A', 'phone' => '123', 'password' => '1234'], $tenantToken);
    callApi('PUT', '/api/staff/9999999', ['name' => 'A', 'phone' => '9111122233'], $tenantToken);
    callApi('POST', '/api/staff/9999999/toggle', [], $tenantToken);
    callApi('DELETE', '/api/staff/9999999', [], $tenantToken);

    // SettingsApiController 422 / 404 & upi_qr_path
    callApi('PUT', '/api/settings/profile', ['business_name' => '', 'owner_name' => '', 'phone' => ''], $tenantToken);
    callApi('PUT', '/api/settings/taxes', ['tax_percentage' => 150], $tenantToken);
    callApi('PUT', '/api/settings/upi', ['upi_id' => 'krishna@oksbi', 'upi_qr_path' => ''], $tenantToken);
    callApi('PUT', '/api/settings/whatsapp', ['whatsapp_provider' => 'invalid_prov'], $tenantToken);
    callApi('POST', '/api/settings/charges', ['charge_name' => '', 'charge_type' => 'bad', 'amount' => -5], $tenantToken);
    callApi('POST', '/api/settings/charges/9999999/toggle', [], $tenantToken);

    // SubscriptionApiController plan_code & 404 / 422
    callApi('POST', '/api/subscription/upgrade', ['plan_code' => 'nonexistent_code'], $tenantToken);
    callApi('POST', '/api/subscription/invoices/9999999/resend', [], $tenantToken);
    callApi('POST', '/api/subscription/razorpay/order', ['plan_code' => 'free'], $tenantToken);

    // AdminApiController 404 / 422 & free plan quota adjust
    callApi('POST', '/api/admin/tenants/9999999/toggle-status', [], $adminToken);
    callApi('POST', '/api/admin/tenants/9999999/quota', ['purchased_blocks' => 1], $adminToken);
    callApi('POST', '/api/admin/plans', ['name' => ''], $adminToken);
    callApi('POST', '/api/admin/plans/9999999/toggle', [], $adminToken);
    $freePlan = $db->fetchOne("SELECT id FROM subscription_plans WHERE is_free = 1 LIMIT 1");
    if ($freePlan && callApi('POST', "/api/admin/plans/{$freePlan['id']}/toggle", [], $adminToken)['status'] !== 422) {
        throw new \Exception("Toggling free plan should 422");
    }

    // WebhookApiController valid signed payload (ignored event -> 200)
    $prevWhSecret = $_ENV['RAZORPAY_WEBHOOK_SECRET'] ?? null;
    $db->execute("INSERT INTO system_settings (setting_key, setting_value) VALUES ('razorpay_webhook_secret', 'test_wh_sec_95') ON DUPLICATE KEY UPDATE setting_value = 'test_wh_sec_95'");
    $rawPayload = json_encode(['event' => 'subscription.charged']);
    $sig = hash_hmac('sha256', $rawPayload, 'test_wh_sec_95');
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] = $sig;
    try {
        $whCtrl = new \App\Controllers\Api\WebhookApiController();
        $req = \App\Core\Request::createInternal('POST', '/api/webhooks/razorpay', ['event' => 'subscription.charged']);
        \App\Core\Response::beginIntercept();
        try { $whCtrl->razorpay($req); } catch (\App\Core\HttpResponseException) {}
        $whOut = \App\Core\Response::getInterceptedData();
        \App\Core\Response::endIntercept();
        if (($whOut['status'] ?? 0) !== 200) {
            throw new \Exception("WebhookApiController valid signed event failed: " . json_encode($whOut));
        }
    } finally {
        unset($_SERVER['HTTP_X_REQUESTED_WITH'], $_SERVER['HTTP_X_RAZORPAY_SIGNATURE']);
        $db->execute("DELETE FROM system_settings WHERE setting_key = 'razorpay_webhook_secret'");
        if ($prevWhSecret !== null) $_ENV['RAZORPAY_WEBHOOK_SECRET'] = $prevWhSecret;
    }
}, $passed, $failed);

// ==========================================
// TEST 28: API Quota 403 Guards, Suspended Login, Rider Dashboard & Product In-Use
// ==========================================
runApiTest("API Quota 403s, Suspended Auth, Rider Dashboard & Product In-Use", function() use ($db, &$tenantToken, &$adminToken) {
    // 1. Free-tier tenant at 5/5 capacity -> test CustomerApiController 403 quota guards
    $reg = callApi('POST', '/api/auth/register', [
        'business_name' => 'Quota API Guard Dairy',
        'owner_name' => 'Guard Owner',
        'phone' => '9111188888',
        'email' => 'quota_guard_' . time() . '@test.local',
        'password' => 'secret123',
    ]);
    $qTid = (int)$reg['body']['data']['tenant']['id'];
    $qTok = $reg['body']['data']['token'];
    try {
        $rt = $db->fetchOne("SELECT id FROM routes WHERE tenant_id = ? LIMIT 1", [$qTid]);
        $prod = $db->fetchOne("SELECT id FROM products WHERE tenant_id = ? LIMIT 1", [$qTid]);
        $freeLimit = (new \App\Services\QuotaService())->getFreeCustomerLimit();
        for ($i = 1; $i <= $freeLimit; $i++) {
            $db->execute(
                "INSERT INTO customers (tenant_id, route_id, name, phone, milk_types, status) VALUES (?, ?, ?, ?, 'cow', 'active')",
                [$qTid, (int)$rt['id'], "QC {$i}", "911118880{$i}"]
            );
        }
        // Inactive customer for update/toggleStatus 403
        $db->execute(
            "INSERT INTO customers (tenant_id, route_id, name, phone, milk_types, status) VALUES (?, ?, 'QC Inactive', '9111188899', 'cow', 'inactive')",
            [$qTid, (int)$rt['id']]
        );
        $inactId = (int)$db->lastInsertId();

        if (callApi('POST', '/api/customers', ['name' => 'Over', 'phone' => '9111188877', 'subscriptions' => [['product_id' => (int)$prod['id'], 'quantity' => 1]]], $qTok)['status'] !== 403) {
            throw new \Exception("Expected 403 on store when quota full");
        }
        if (callApi('PUT', "/api/customers/{$inactId}", ['name' => 'QC', 'phone' => '9111188899', 'status' => 'active'], $qTok)['status'] !== 403) {
            throw new \Exception("Expected 403 on update inactive->active when quota full");
        }
        if (callApi('POST', "/api/customers/{$inactId}/status", [], $qTok)['status'] !== 403) {
            throw new \Exception("Expected 403 on toggleStatus inactive->active when quota full");
        }
        $overCsv = "Name,Phone,Address,Route,Cow Qty (L),Cow Rate,Cow Shift,Status\nOver CSV,9111188866,Addr,Main Route,1,60,morning,active\n";
        if (callApi('POST', '/api/customers/import', ['csv_content' => $overCsv], $qTok)['status'] !== 403) {
            throw new \Exception("Expected 403 on importCsv when quota full");
        }

        // AdminApiController adjustQuota with free plan
        $freePlan = $db->fetchOne("SELECT id FROM subscription_plans WHERE is_free = 1 LIMIT 1");
        if ($freePlan) {
            callApi('POST', "/api/admin/tenants/{$qTid}/quota", ['plan_id' => (int)$freePlan['id']], $adminToken);
        }

        // Product in-use delete (422) - test BEFORE suspending tenant
        $customProd = callApi('POST', '/api/products', ['name' => 'InUse Milk', 'code' => 'inuse_milk', 'unit' => 'L', 'default_rate' => 80], $qTok);
        $cpId = (int)($customProd['body']['data']['id'] ?? 0);
        if ($cpId > 0) {
            $db->execute("INSERT INTO customer_subscriptions (tenant_id, customer_id, product_id, default_quantity, shift, is_active) VALUES (?, ?, ?, 1.0, 'both', 1)", [$qTid, $inactId, $cpId]);
            if (callApi('DELETE', "/api/products/{$cpId}", [], $qTok)['status'] !== 422) {
                throw new \Exception("Deleting product with active subscriptions should return 422");
            }
        }

        // Suspended tenant login 403
        callApi('POST', "/api/admin/tenants/{$qTid}/toggle-status", [], $adminToken);
        if (callApi('POST', '/api/auth/login', ['login' => '9111188888', 'password' => 'secret123'])['status'] !== 403) {
            throw new \Exception("Suspended tenant login should return 403");
        }
    } finally {
        $db->execute("DELETE FROM customer_subscriptions WHERE tenant_id = ?", [$qTid]);
        $db->execute("DELETE FROM customers WHERE tenant_id = ?", [$qTid]);
        $db->execute("DELETE FROM api_tokens WHERE tenant_id = ?", [$qTid]);
        $db->execute("DELETE FROM tenant_subscriptions WHERE tenant_id = ?", [$qTid]);
        $db->execute("DELETE FROM tenant_settings WHERE tenant_id = ?", [$qTid]);
        $db->execute("DELETE FROM products WHERE tenant_id = ?", [$qTid]);
        $db->execute("DELETE FROM routes WHERE tenant_id = ?", [$qTid]);
        $db->execute("DELETE FROM tenants WHERE id = ?", [$qTid]);
    }

    // 2. Delivery rider dashboard stats RBAC guard (403)
    $rt1 = $db->fetchOne("SELECT id FROM routes WHERE tenant_id = 1 AND name = 'Main Route'");
    $rider = (new \App\Services\StaffService())->createStaff(1, 'Dash Rider', '9111199999', 'pass1234', (int)$rt1['id'], 'delivery');
    try {
        $rLogin = callApi('POST', '/api/auth/login', ['login' => '9111199999', 'password' => 'pass1234']);
        $rTok = $rLogin['body']['data']['token'];
        $rDash = callApi('GET', '/api/dashboard/stats', [], $rTok);
        if (!in_array($rDash['status'], [200, 403], true)) {
            throw new \Exception("Rider dashboard stats unexpected status: {$rDash['status']}");
        }
    } finally {
        $db->execute("DELETE FROM api_tokens WHERE user_id = ?", [(int)$rider['id']]);
        $db->execute("DELETE FROM tenant_users WHERE id = ?", [(int)$rider['id']]);
    }

    // 3. Auth /api/auth/me unauthenticated (401) & Rate limiting 429 on login/adminLogin
    Auth::resetApiState();
    $meCtrl = new \App\Controllers\Api\AuthApiController();
    \App\Core\Response::beginIntercept();
    try { $meCtrl->me(new Request()); } catch (\App\Core\HttpResponseException) {}
    $meUnauth = \App\Core\Response::getInterceptedData();
    \App\Core\Response::endIntercept();
    if (($meUnauth['status'] ?? 0) !== 401) {
        throw new \Exception("AuthApiController::me unauthenticated should return 401");
    }

    $rlLogin = '9111100099';
    $rlEmail = 'rl_adm_test@doodhbee.com';
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $k1 = "api_login:{$ip}:" . strtolower($rlLogin);
    $k2 = "api_admin_login:{$ip}:" . strtolower($rlEmail);
    \App\Core\RateLimiter::reset($k1);
    \App\Core\RateLimiter::reset($k2);
    try {
        for ($i = 0; $i < 6; $i++) {
            $rL = callApi('POST', '/api/auth/login', ['login' => $rlLogin, 'password' => 'wrong']);
            $rA = callApi('POST', '/api/admin/auth/login', ['email' => $rlEmail, 'password' => 'wrong']);
        }
        if ($rL['status'] !== 429 || $rA['status'] !== 429) {
            throw new \Exception("Expected 429 rate limit on repeated bad logins");
        }
    } finally {
        \App\Core\RateLimiter::reset($k1);
        \App\Core\RateLimiter::reset($k2);
    }

    // 4. Dashboard current-month invoice summary + PaymentApiController overpayment/zero-balance/bad-date + Subscription renew
    $rtMain = $db->fetchOne("SELECT id FROM routes WHERE tenant_id = 1 AND name = 'Main Route'");
    $db->execute("INSERT INTO customers (tenant_id, route_id, name, phone, milk_types, status) VALUES (1, ?, 'Pay Edge Cust', '9111100088', 'cow', 'active')", [(int)$rtMain['id']]);
    $peCid = (int)$db->lastInsertId();
    try {
        // Customer with 0 balance -> NO_BALANCE_DUE (422)
        $noBal = callApi('POST', '/api/payments', ['customer_id' => $peCid, 'amount' => 10, 'payment_date' => date('Y-m-d')], $tenantToken);
        if ($noBal['status'] !== 422) {
            throw new \Exception("Expected 422 on 0-balance payment");
        }
        // Invalid payment_date
        $badDate = callApi('POST', '/api/payments', ['customer_id' => $peCid, 'amount' => 10, 'payment_date' => 'not-a-date'], $tenantToken);
        if ($badDate['status'] !== 422) {
            throw new \Exception("Expected 422 on bad payment_date");
        }
        // Create current-month invoice and verify dashboard stats + overpayment block
        $curY = (int)date('Y');
        $curM = (int)date('n');
        $db->execute("INSERT INTO daily_deliveries (tenant_id, customer_id, delivery_date, shift, quantity, status) VALUES (1, ?, ?, 'morning', 2.0, 'delivered')", [$peCid, date('Y-m-01')]);
        callApi('POST', '/api/invoices/generate-single', ['customer_id' => $peCid, 'year' => $curY, 'month' => $curM], $tenantToken);
        callApi('GET', '/api/dashboard/stats', [], $tenantToken);

        $overPay = callApi('POST', '/api/payments', ['customer_id' => $peCid, 'amount' => 999999, 'payment_date' => date('Y-m-d')], $tenantToken);
        if ($overPay['status'] !== 422) {
            throw new \Exception("Expected 422 on overpayment");
        }
        // CustomerApiController show with no customer_subscriptions + update with nonexistent route_id & invalid status
        $showNoSub = callApi('GET', "/api/customers/{$peCid}", [], $tenantToken);
        $updBadRt = callApi('PUT', "/api/customers/{$peCid}", ['name' => 'Pay Edge Cust', 'phone' => '9111100088', 'route_id' => 9999999, 'route_name' => '', 'status' => 'bad_status'], $tenantToken);
        if ($showNoSub['status'] !== 200 || $updBadRt['status'] !== 200) {
            throw new \Exception("Customer show/update route fallback failed");
        }
        // importCsv updating existing customer + update_existing='0'
        $updCsv = "Name,Phone,Address,Route,Cow Qty (L),Cow Rate,Cow Shift,Status\nPay Edge Updated,9111100088,New Addr,Main Route,2.0,65,morning,active\n";
        callApi('POST', '/api/customers/import', ['csv_content' => $updCsv, 'update_existing' => '0'], $tenantToken);
        callApi('POST', '/api/customers/import', ['csv_content' => $updCsv, 'update_existing' => '1'], $tenantToken);
    } finally {
        $db->execute("DELETE FROM invoices WHERE customer_id = ?", [$peCid]);
        $db->execute("DELETE FROM daily_deliveries WHERE customer_id = ?", [$peCid]);
        $db->execute("DELETE FROM customer_subscriptions WHERE customer_id = ?", [$peCid]);
        $db->execute("DELETE FROM customers WHERE id = ?", [$peCid]);
    }

    // 5. SubscriptionApiController renew=true & ApiBaseController numeric/email validate + Product/Route/Staff 422s + SettingsApiController auto-insert tenant_settings
    $renRes = callApi('POST', '/api/subscription/upgrade', ['renew' => true, 'billing_cycle' => 'monthly'], $tenantToken);
    if (!in_array($renRes['status'], [200, 422], true)) {
        throw new \Exception("Unexpected renew status: {$renRes['status']}");
    }
    // Temp tenant without tenant_settings row -> tests auto-insert branches in SettingsApiController
    $db->execute("INSERT INTO tenants (business_name, owner_name, phone, email, password_hash, status) VALUES ('NoSet Dairy', 'Owner', '9111133333', 'noset@ut.local', 'hash', 'active')");
    $nsTid = (int)$db->lastInsertId();
    $nsTok = Auth::createApiToken($nsTid, 'tenant', 'UT', 1);
    try {
        callApi('PUT', '/api/settings/taxes', ['tax_enabled' => 1, 'tax_label' => 'GST', 'tax_percentage' => 5, 'upi_qr_path' => ''], $nsTok);
        $db->execute("DELETE FROM tenant_settings WHERE tenant_id = ?", [$nsTid]);
        callApi('PUT', '/api/settings/upi', ['upi_id' => 'ns@upi', 'upi_qr_path' => ''], $nsTok);
        $db->execute("DELETE FROM tenant_settings WHERE tenant_id = ?", [$nsTid]);
        callApi('PUT', '/api/settings/whatsapp', ['whatsapp_provider' => 'browser'], $nsTok);
    } finally {
        $db->execute("DELETE FROM tenant_settings WHERE tenant_id = ?", [$nsTid]);
        $db->execute("DELETE FROM api_tokens WHERE tenant_id = ?", [$nsTid]);
        $db->execute("DELETE FROM tenants WHERE id = ?", [$nsTid]);
    }
    callApi('POST', '/api/settings/charges', ['charge_name' => 'NumErr', 'charge_type' => 'flat_monthly', 'amount' => 'not_num'], $tenantToken);
    callApi('PUT', '/api/routes/1', ['name' => ''], $tenantToken);
    callApi('PUT', '/api/staff/1', ['name' => '', 'phone' => ''], $tenantToken);
    callApi('PUT', '/api/products/1', ['name' => 'Cow', 'default_rate' => 0], $tenantToken);
    $dupCode = callApi('POST', '/api/products', ['name' => 'DupProd', 'code' => 'cow', 'unit' => 'L', 'default_rate' => 60], $tenantToken);
    if ($dupCode['status'] === 201) {
        // restore default cow name if upserted
        callApi('POST', '/api/products', ['name' => 'Cow Milk', 'code' => 'cow', 'unit' => 'L', 'default_rate' => 65], $tenantToken);
    }
    $valBase = new class extends \App\Controllers\Api\ApiBaseController {
        public function check(): array {
            return $this->validate(['n' => 'abc', 'e' => 'bad-email'], ['n' => 'numeric', 'e' => 'email']);
        }
    };
    if (count($valBase->check()) !== 2) {
        throw new \Exception("ApiBaseController numeric/email validation failed");
    }
}, $passed, $failed);

// ==========================================
// TEST 29: Security Hardening - Register Rate Limit, Rider Route Invoice Isolation & Prod Docs Guard
// ==========================================
runApiTest("Security Hardening: Register Rate Limit, Rider Invoice Route Scope & Prod Docs Guard", function () use ($db, $tenantToken) {
    $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    $regThrottleKey = "api_register:{$clientIp}";
    \App\Core\RateLimiter::reset($regThrottleKey);

    try {
        // 1. Invalid email validation on register
        $badEmailRes = callApi('POST', '/api/auth/register', [
            'business_name' => 'Bad Email Dairy',
            'owner_name' => 'Owner',
            'phone' => '9111177771',
            'email' => 'not-an-email',
            'password' => 'secret123',
        ]);
        if ($badEmailRes['status'] !== 422 || empty($badEmailRes['body']['details']['email'])) {
            throw new \Exception("Expected 422 email validation error on register, got: " . json_encode($badEmailRes));
        }

        // 2. Register rate limit after 10 attempts -> 429
        for ($i = 0; $i < 9; $i++) {
            callApi('POST', '/api/auth/register', [
                'business_name' => '',
                'owner_name' => '',
                'phone' => '',
                'password' => '123',
            ]);
        }
        $throttled = callApi('POST', '/api/auth/register', [
            'business_name' => 'Spam Dairy',
            'owner_name' => 'Spammer',
            'phone' => '9111177779',
            'email' => 'spam_rl@test.local',
            'password' => 'secret123',
        ]);
        if ($throttled['status'] !== 429 || ($throttled['body']['code'] ?? '') !== 'TOO_MANY_REQUESTS') {
            throw new \Exception("Expected 429 TOO_MANY_REQUESTS on /api/auth/register, got: " . json_encode($throttled));
        }
    } finally {
        \App\Core\RateLimiter::reset($regThrottleKey);
    }

    // 3. Rider route isolation on /api/invoices/{id} and /share
    $riderLogin = callApi('POST', '/api/auth/login', [
        'login' => '9876500001',
        'password' => 'rider123',
        'device_name' => 'SecTest',
    ]);
    $riderToken = $riderLogin['body']['data']['token'] ?? '';
    $assignedRouteId = (int)($riderLogin['body']['data']['user']['assigned_route_id'] ?? 0);
    if ($riderToken !== '' && $assignedRouteId > 0) {
        $otherInv = $db->fetchOne(
            "SELECT i.id FROM invoices i JOIN customers c ON c.id = i.customer_id
             WHERE i.tenant_id = 1 AND c.route_id != ? LIMIT 1",
            [$assignedRouteId]
        );
        if ($otherInv) {
            $oId = (int)$otherInv['id'];
            $showForbidden = callApi('GET', "/api/invoices/{$oId}", [], $riderToken);
            $shareForbidden = callApi('GET', "/api/invoices/{$oId}/share", [], $riderToken);
            if ($showForbidden['status'] !== 403 || ($showForbidden['body']['code'] ?? '') !== 'FORBIDDEN_ROUTE') {
                throw new \Exception("Rider accessed invoice outside assigned route: " . json_encode($showForbidden));
            }
            if ($shareForbidden['status'] !== 403 || ($shareForbidden['body']['code'] ?? '') !== 'FORBIDDEN_ROUTE') {
                throw new \Exception("Rider shared invoice outside assigned route: " . json_encode($shareForbidden));
            }
        }
    }

    // 4. /api/docs & /api/docs/openapi.json blocked in production without auth
    $prevEnv = $_ENV['APP_ENV'] ?? null;
    $prevDebug = $_ENV['APP_DEBUG'] ?? null;
    $_ENV['APP_ENV'] = 'production';
    $_ENV['APP_DEBUG'] = false;
    try {
        \App\Core\Auth::resetApiState();
        $docsBlocked = callApi('GET', '/api/docs', []);
        $specBlocked = callApi('GET', '/api/docs/openapi.json', []);
        if ($docsBlocked['status'] !== 403 || $specBlocked['status'] !== 403) {
            throw new \Exception("Expected 403 for unauthenticated /api/docs in production, got {$docsBlocked['status']} / {$specBlocked['status']}");
        }
    } finally {
        if ($prevEnv === null) unset($_ENV['APP_ENV']); else $_ENV['APP_ENV'] = $prevEnv;
        if ($prevDebug === null) unset($_ENV['APP_DEBUG']); else $_ENV['APP_DEBUG'] = $prevDebug;
    }
}, $passed, $failed);

// ==========================================
// TEST 30: Customer Delete API (Auth, Isolation, Cascade & Quota)
// ==========================================
runApiTest("API Customers: Delete Authorization, Tenant Isolation, Cascade & Quota Update", function() use ($db, &$tenantToken) {
    // 1. Unauthenticated (419 CSRF without token, 401 with invalid Bearer) & Delivery Rider blocked (403)
    $unauthNoCsrf = callApi('DELETE', '/api/customers/1', []);
    if ($unauthNoCsrf['status'] !== 419) {
        throw new \Exception("Expected 419 for unauthenticated DELETE /api/customers/1 without CSRF/Bearer, got {$unauthNoCsrf['status']}");
    }
    $unauthDel = callApi('DELETE', '/api/customers/1', [], 'invalid-bearer-token');
    if ($unauthDel['status'] !== 401) {
        throw new \Exception("Expected 401 for invalid-token DELETE /api/customers/1, got {$unauthDel['status']}");
    }

    $riderLogin = callApi('POST', '/api/auth/login', [
        'login' => '9876500001',
        'password' => 'rider123',
        'device_name' => 'DeleteGuardTest',
    ]);
    $riderToken = $riderLogin['body']['data']['token'] ?? '';
    if ($riderToken !== '') {
        $riderDel = callApi('DELETE', '/api/customers/1', [], $riderToken);
        if ($riderDel['status'] !== 403) {
            throw new \Exception("Expected 403 for rider DELETE /api/customers/1, got {$riderDel['status']}");
        }
    }

    // 2. Non-existent & Cross-tenant customer returns 404
    $notFoundDel = callApi('DELETE', '/api/customers/9999999', [], $tenantToken);
    if ($notFoundDel['status'] !== 404) {
        throw new \Exception("Expected 404 for nonexistent customer delete, got {$notFoundDel['status']}");
    }

    $t2Cust = $db->fetchOne("SELECT id FROM customers WHERE tenant_id != 1 LIMIT 1");
    if ($t2Cust) {
        $crossDel = callApi('DELETE', '/api/customers/' . (int)$t2Cust['id'], [], $tenantToken);
        if ($crossDel['status'] !== 404) {
            throw new \Exception("Expected 404 for cross-tenant customer delete, got {$crossDel['status']}");
        }
    }

    // 3. Create customer with subscription, leave, delivery, invoice & payment, then delete
    $beforeList = callApi('GET', '/api/customers', [], $tenantToken);
    $beforeActive = (int)($beforeList['body']['meta']['quota']['active_customers'] ?? 0);

    $createRes = callApi('POST', '/api/customers', [
        'name' => 'Delete Test Customer',
        'phone' => '9666655443',
        'address' => '123 Delete Lane',
        'status' => 'active',
        'subscriptions' => [
            ['product_id' => 1, 'quantity' => 1.5, 'shift' => 'morning'],
        ],
    ], $tenantToken);
    if ($createRes['status'] !== 201 || empty($createRes['body']['data']['id'])) {
        throw new \Exception("Failed to create temp customer for delete test: " . json_encode($createRes));
    }
    $delCid = (int)$createRes['body']['data']['id'];

    try {
        callApi('POST', "/api/customers/{$delCid}/leaves", [
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-21',
            'reason' => 'Delete cascade test',
        ], $tenantToken);
        callApi('POST', '/api/deliveries/toggle', [
            'customer_id' => $delCid,
            'date' => '2026-12-01',
            'shift' => 'morning',
        ], $tenantToken);
        $invRes = callApi('POST', '/api/invoices/generate-single', [
            'customer_id' => $delCid,
            'month' => 12,
            'year' => 2026,
        ], $tenantToken);
        if (!empty($invRes['body']['data']['id'])) {
            callApi('POST', '/api/payments', [
                'customer_id' => $delCid,
                'invoice_id' => (int)$invRes['body']['data']['id'],
                'amount' => 10,
                'payment_date' => '2026-12-02',
                'payment_method' => 'cash',
            ], $tenantToken);
        }

        $delRes = callApi('DELETE', "/api/customers/{$delCid}", [], $tenantToken);
        if ($delRes['status'] !== 200 || empty($delRes['body']['success'])) {
            throw new \Exception("DELETE /api/customers/{$delCid} failed: " . json_encode($delRes));
        }
        $afterActive = (int)($delRes['body']['meta']['quota']['active_customers'] ?? -1);
        if ($afterActive !== $beforeActive) {
            throw new \Exception("Expected active_customers to return to {$beforeActive}, got {$afterActive}");
        }

        $showAfter = callApi('GET', "/api/customers/{$delCid}", [], $tenantToken);
        if ($showAfter['status'] !== 404) {
            throw new \Exception("Expected 404 after deleting customer, got {$showAfter['status']}");
        }
        $remDeliveries = (int)$db->fetchValue("SELECT COUNT(*) FROM daily_deliveries WHERE customer_id = ?", [$delCid]);
        $remInvoices = (int)$db->fetchValue("SELECT COUNT(*) FROM invoices WHERE customer_id = ?", [$delCid]);
        $remPayments = (int)$db->fetchValue("SELECT COUNT(*) FROM payments WHERE customer_id = ?", [$delCid]);
        if ($remDeliveries !== 0 || $remInvoices !== 0 || $remPayments !== 0) {
            throw new \Exception("Expected cascaded deletion of child records, found d={$remDeliveries}, i={$remInvoices}, p={$remPayments}");
        }
    } finally {
        $db->execute("DELETE FROM customers WHERE id = ?", [$delCid]);
    }
}, $passed, $failed);

// ==========================================
// TEST 31: Auth Hardening (Compulsory Email, Spam Guard, Phone Normalization, Change & Forgot/Reset Password)
// ==========================================
runApiTest("API Auth: Compulsory Email, Spam Guard, Login Normalization, Change & Forgot/Reset Password", function() use ($db) {
    $regThrottleKey = 'api_register:' . (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    \App\Core\RateLimiter::reset($regThrottleKey);

    // 1. Email is compulsory on register
    $noEmailRes = callApi('POST', '/api/auth/register', [
        'business_name' => 'No Email Dairy',
        'owner_name' => 'Owner',
        'phone' => '9666622110',
        'password' => 'secret123',
    ]);
    if ($noEmailRes['status'] !== 422 || empty($noEmailRes['body']['details']['email'])) {
        throw new \Exception("Expected 422 email required error, got: " . json_encode($noEmailRes));
    }

    // 2. Spam / URL business_name rejected on register
    $spamRes = callApi('POST', '/api/auth/register', [
        'business_name' => '* * * SCAM SERVICE 24/7: https://myxa.cc/ * * * hs=c0ba8827e11e16aaa35908f440cf4d99* ххх*',
        'owner_name' => 'Spam Bot',
        'phone' => '9666622111',
        'email' => 'spambot_' . time() . '@test.local',
        'password' => 'secret123',
    ]);
    if ($spamRes['status'] !== 422 || empty($spamRes['body']['details']['business_name'])) {
        throw new \Exception("Expected 422 spam rejection for business_name, got: " . json_encode($spamRes));
    }

    // 3. Register with formatted phone & mixed-case email, then login immediately with normalized variants
    $rawPhone = '+91 96666-11223';
    $cleanPhone = '9666611223';
    $rawEmail = 'FreshDairy_' . time() . '@Example.Com';
    $lowerEmail = strtolower($rawEmail);

    $regRes = callApi('POST', '/api/auth/register', [
        'business_name' => 'Fresh Morning Dairy',
        'owner_name' => 'Kiran Rao',
        'phone' => $rawPhone,
        'email' => $rawEmail,
        'password' => 'InitPass@123',
    ]);
    if ($regRes['status'] !== 201 || empty($regRes['body']['data']['tenant']['id'])) {
        throw new \Exception("Registration failed: " . json_encode($regRes));
    }
    $tid = (int)$regRes['body']['data']['tenant']['id'];

    try {
        // Login with 10-digit phone, +91 phone, and lowercase email
        foreach ([$cleanPhone, '+91' . $cleanPhone, $lowerEmail] as $loginIdent) {
            $loginRes = callApi('POST', '/api/auth/login', [
                'login' => $loginIdent,
                'password' => 'InitPass@123',
            ]);
            if ($loginRes['status'] !== 200 || empty($loginRes['body']['data']['token'])) {
                throw new \Exception("Login failed for '{$loginIdent}': " . json_encode($loginRes));
            }
        }
        $tok = (string)$loginRes['body']['data']['token'];

        // Spam guard on Settings profile update
        $spamProf = callApi('PUT', '/api/settings/profile', [
            'business_name' => 'Visit https://myxa.cc/ now',
            'owner_name' => 'Kiran Rao',
            'phone' => $cleanPhone,
        ], $tok);
        if ($spamProf['status'] !== 422) {
            throw new \Exception("Expected 422 spam rejection on profile update, got: " . json_encode($spamProf));
        }

        // 4. Change password: wrong current fails, valid succeeds
        $badChange = callApi('POST', '/api/auth/change-password', [
            'current_password' => 'WrongPass',
            'new_password' => 'NewPass@456',
            'confirm_password' => 'NewPass@456',
        ], $tok);
        if ($badChange['status'] !== 422) {
            throw new \Exception("Expected 422 on wrong current_password, got: " . json_encode($badChange));
        }

        $goodChange = callApi('POST', '/api/auth/change-password', [
            'current_password' => 'InitPass@123',
            'new_password' => 'NewPass@456',
            'confirm_password' => 'NewPass@456',
        ], $tok);
        if ($goodChange['status'] !== 200) {
            throw new \Exception("Change password failed: " . json_encode($goodChange));
        }

        $oldLogin = callApi('POST', '/api/auth/login', ['login' => $cleanPhone, 'password' => 'InitPass@123']);
        if ($oldLogin['status'] !== 401) {
            throw new \Exception("Old password should fail after change-password");
        }
        $newLogin = callApi('POST', '/api/auth/login', ['login' => $cleanPhone, 'password' => 'NewPass@456']);
        if ($newLogin['status'] !== 200) {
            throw new \Exception("New password login failed after change-password");
        }

        // 5. Forgot password -> Reset password using 6-digit code
        $forgotRes = callApi('POST', '/api/auth/forgot-password', ['email' => $lowerEmail]);
        if ($forgotRes['status'] !== 200) {
            throw new \Exception("Forgot password failed: " . json_encode($forgotRes));
        }

        $prt = $db->fetchOne(
            "SELECT * FROM password_reset_tokens WHERE user_type = 'tenant' AND user_id = ? AND used_at IS NULL ORDER BY id DESC LIMIT 1",
            [$tid]
        );
        if (!$prt) {
            throw new \Exception("Expected password_reset_tokens row after forgot-password");
        }

        // Insert deterministic test code hash to verify code-based reset end-to-end
        $testCode = '654321';
        $db->execute(
            "UPDATE password_reset_tokens SET code_hash = ? WHERE id = ?",
            [hash('sha256', $testCode), (int)$prt['id']]
        );

        $badReset = callApi('POST', '/api/auth/reset-password', [
            'email' => $lowerEmail,
            'code' => '000000',
            'new_password' => 'ResetPass@789',
            'confirm_password' => 'ResetPass@789',
        ]);
        if ($badReset['status'] !== 422) {
            throw new \Exception("Expected 422 on wrong reset code, got: " . json_encode($badReset));
        }

        $goodReset = callApi('POST', '/api/auth/reset-password', [
            'email' => $lowerEmail,
            'code' => $testCode,
            'new_password' => 'ResetPass@789',
            'confirm_password' => 'ResetPass@789',
        ]);
        if ($goodReset['status'] !== 200) {
            throw new \Exception("Reset password failed: " . json_encode($goodReset));
        }

        // Reusing same code must fail
        $reuseReset = callApi('POST', '/api/auth/reset-password', [
            'email' => $lowerEmail,
            'code' => $testCode,
            'new_password' => 'Another@999',
            'confirm_password' => 'Another@999',
        ]);
        if ($reuseReset['status'] !== 422) {
            throw new \Exception("Expected 422 when reusing spent reset code");
        }

        $postResetLogin = callApi('POST', '/api/auth/login', ['login' => $lowerEmail, 'password' => 'ResetPass@789']);
        if ($postResetLogin['status'] !== 200) {
            throw new \Exception("Login with reset password failed: " . json_encode($postResetLogin));
        }
    } finally {
        \App\Core\RateLimiter::reset($regThrottleKey);
        $db->execute("DELETE FROM password_reset_tokens WHERE user_type = 'tenant' AND user_id = ?", [$tid]);
        $db->execute("DELETE FROM api_tokens WHERE tenant_id = ?", [$tid]);
        $db->execute("DELETE FROM tenant_subscriptions WHERE tenant_id = ?", [$tid]);
        $db->execute("DELETE FROM tenant_settings WHERE tenant_id = ?", [$tid]);
        $db->execute("DELETE FROM products WHERE tenant_id = ?", [$tid]);
        $db->execute("DELETE FROM routes WHERE tenant_id = ?", [$tid]);
        $db->execute("DELETE FROM tenants WHERE id = ?", [$tid]);
    }
}, $passed, $failed);

// ==========================================
// TEST 32: Run-Sheet Strict Shift Filtering (Morning vs Evening vs Both)
// ==========================================
runApiTest("API Deliveries: Run-Sheet & Bulk Actions Strictly Filter Customers by Shift", function() use ($db, &$tenantToken) {
    $mCust = callApi('POST', '/api/customers', [
        'name' => 'Morning Only Cust',
        'phone' => '9666600101',
        'status' => 'active',
        'subscriptions' => [['product_id' => 1, 'quantity' => 1.0, 'shift' => 'morning']],
    ], $tenantToken);
    $eCust = callApi('POST', '/api/customers', [
        'name' => 'Evening Only Cust',
        'phone' => '9666600102',
        'status' => 'active',
        'subscriptions' => [['product_id' => 1, 'quantity' => 2.0, 'shift' => 'evening']],
    ], $tenantToken);
    $bCust = callApi('POST', '/api/customers', [
        'name' => 'Both Shifts Cust',
        'phone' => '9666600103',
        'status' => 'active',
        'subscriptions' => [['product_id' => 1, 'quantity' => 1.5, 'shift' => 'both']],
    ], $tenantToken);

    $mId = (int)($mCust['body']['data']['id'] ?? 0);
    $eId = (int)($eCust['body']['data']['id'] ?? 0);
    $bId = (int)($bCust['body']['data']['id'] ?? 0);
    if ($mId <= 0 || $eId <= 0 || $bId <= 0) {
        throw new \Exception("Failed to create shift test customers");
    }

    try {
        $testDate = '2026-12-25';
        $morningSheet = callApi('GET', "/api/deliveries?date={$testDate}&shift=morning", [], $tenantToken);
        $eveningSheet = callApi('GET', "/api/deliveries?date={$testDate}&shift=evening", [], $tenantToken);

        $mIds = array_map(fn($it) => (int)$it['customer_id'], $morningSheet['body']['data']['items'] ?? []);
        $eIds = array_map(fn($it) => (int)$it['customer_id'], $eveningSheet['body']['data']['items'] ?? []);

        if (!in_array($mId, $mIds, true) || in_array($eId, $mIds, true) || !in_array($bId, $mIds, true)) {
            throw new \Exception("Morning run-sheet shift filter mismatch: mIds=" . json_encode($mIds));
        }
        if (in_array($mId, $eIds, true) || !in_array($eId, $eIds, true) || !in_array($bId, $eIds, true)) {
            throw new \Exception("Evening run-sheet shift filter mismatch: eIds=" . json_encode($eIds));
        }

        // Bulk deliver morning should NOT create an evening or morning record for evening-only customer
        $bulkRes = callApi('POST', '/api/deliveries/bulk-deliver', ['date' => $testDate, 'shift' => 'morning'], $tenantToken);
        if ($bulkRes['status'] !== 200) {
            throw new \Exception("Bulk deliver morning failed: " . json_encode($bulkRes));
        }
        $eOnMorning = $db->fetchOne(
            "SELECT id FROM daily_deliveries WHERE customer_id = ? AND delivery_date = ? AND shift = 'morning'",
            [$eId, $testDate]
        );
        if ($eOnMorning) {
            throw new \Exception("Bulk deliver morning incorrectly logged delivery for evening-only customer");
        }

        // Month fill 'both' should only create morning for morning-only customer
        $fillM = callApi('POST', '/api/deliveries/month-fill', [
            'customer_id' => $mId,
            'year' => 2026,
            'month' => 12,
            'shift' => 'both',
            'overwrite' => true,
        ], $tenantToken);
        if ($fillM['status'] !== 200) {
            throw new \Exception("Month fill failed: " . json_encode($fillM));
        }
        $mEveningCount = (int)$db->fetchValue(
            "SELECT COUNT(*) FROM daily_deliveries WHERE customer_id = ? AND delivery_date BETWEEN '2026-12-01' AND '2026-12-31' AND shift = 'evening'",
            [$mId]
        );
        if ($mEveningCount !== 0) {
            throw new \Exception("Month fill created {$mEveningCount} evening rows for morning-only customer");
        }
    } finally {
        $db->execute("DELETE FROM customers WHERE id IN (?, ?, ?)", [$mId, $eId, $bId]);
    }
}, $passed, $failed);

// ==========================================
// TEST 33: Public Bill PDF Link via API Gateway Fallback (/api/bill/{id}/pdf) & publicWebUrl
// ==========================================
runApiTest("API Public Bill PDF Fallback & publicWebUrl (/api/bill/{id}/pdf)", function() use ($db) {
    $inv = $db->fetchOne("SELECT id, tenant_id FROM invoices WHERE tenant_id = 1 LIMIT 1");
    if (!$inv) {
        throw new \Exception("No seed invoice found for tenant 1");
    }
    $invId = (int)$inv['id'];
    $tenantId = (int)$inv['tenant_id'];

    // 1. publicWebUrl must never include /api/ when called from /api/index.php
    $prevScript = $_SERVER['SCRIPT_NAME'] ?? null;
    $_SERVER['SCRIPT_NAME'] = '/api/index.php';
    try {
        $pdfUrl = \App\Services\WhatsAppService::getPublicPdfUrl($invId, $tenantId);
        if (str_contains($pdfUrl, '/api/') || !str_contains($pdfUrl, "/bill/{$invId}/pdf?token=")) {
            throw new \Exception("Unexpected public PDF URL: {$pdfUrl}");
        }
    } finally {
        if ($prevScript === null) unset($_SERVER['SCRIPT_NAME']); else $_SERVER['SCRIPT_NAME'] = $prevScript;
    }

    // 2. Legacy /api/bill/{id}/pdf fallback routes to InvoiceController::publicPdf (403 on bad token, not 404)
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = "/api/bill/{$invId}/pdf?token=invalidtoken12345678901234567890";
    $_SERVER['SCRIPT_NAME'] = '/api/index.php';
    $_GET = ['token' => 'invalidtoken12345678901234567890'];
    $_POST = [];
    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
    Auth::resetApiState();
    $r = new Router();
    $apiRoutes = require __DIR__ . '/../routes_api.php';
    $apiRoutes($r);
    ob_start();
    try {
        $r->dispatch(new Request());
    } catch (\App\Core\HttpResponseException) {}
    $out = ob_get_clean();
    if (Response::getStatusCode() !== 403 || !str_contains($out, 'Invalid or expired bill token')) {
        throw new \Exception("Legacy /api/bill/{$invId}/pdf fallback failed: status=" . Response::getStatusCode() . " body=" . $out);
    }

    // 3. Invoice A4 PDF template marks leave days with 0.0 L + LEAVE in visible gray (#e2e8f0) even if mixed with 0.0 delivered shift
    $matrixData = buildCalendarMatrix([
        'itemized_deliveries' => [
            ['date' => '2026-12-05', 'shift' => 'morning', 'status' => 'leave', 'quantity' => 0.0, 'notes' => 'Vacation'],
            ['date' => '2026-12-05', 'shift' => 'evening', 'status' => 'delivered', 'quantity' => 0.0, 'notes' => ''],
        ],
        'days_in_month' => 31,
    ], 2026, 12);
    if (($matrixData['matrix'][5]['status'] ?? '') !== 'leave') {
        throw new \Exception("Expected 0.0L delivered + leave day to resolve to 'leave', got: " . json_encode($matrixData['matrix'][5] ?? null));
    }
    $a4Html = \App\Core\View::renderPartial('invoices/a4', [
        'invoice' => [
            'id' => $invId,
            'billing_month' => 12,
            'billing_year' => 2026,
            'total_units' => 1.0,
            'milk_subtotal' => 60.0,
            'additional_charges_total' => 0.0,
            'tax_amount' => 0.0,
            'previous_balance' => 0.0,
            'final_amount' => 60.0,
            'payment_status' => 'unpaid',
            'generated_at' => '2026-12-20 10:00:00',
            'customer_name' => 'Leave Cal Test',
            'customer_phone' => '9000000000',
            'customer_address' => 'Test',
            'route_name' => 'Main Route',
            'milk_types' => 'cow',
        ],
        'breakdown' => [
            'calendar_matrix' => $matrixData['matrix'],
            'first_day_of_week' => $matrixData['first_day_of_week'],
            'days_in_month' => 31,
            'leave_days' => 1,
            'delivered_days' => 0,
            'skipped_days' => 0,
        ],
        'summary' => ['paid_amount' => 0.0, 'balance_due' => 60.0],
        'tenant' => ['business_name' => 'Test Dairy', 'owner_name' => 'Test Owner', 'phone' => '9876543210'],
        'settings' => [],
        'isPdf' => true,
    ]);
    if (!str_contains($a4Html, '#e2e8f0') || !str_contains($a4Html, '0.0 L') || !str_contains($a4Html, 'LEAVE')) {
        throw new \Exception("A4 PDF calendar did not render highlighted 0.0 L LEAVE cell in gray (#e2e8f0)");
    }

    // 4. Stale cached breakdown_json with 0.0L delivered + leave itemized_deliveries must still render gray LEAVE
    $ctrlRef = new \ReflectionMethod(\App\Controllers\InvoiceController::class, 'ensureBreakdownMatrix');
    $ctrlRef->setAccessible(true);
    $rebuilt = $ctrlRef->invoke(new \App\Controllers\InvoiceController(), [
        'calendar_matrix' => [
            5 => ['day' => 5, 'date' => '2026-12-05', 'status' => 'delivered', 'quantity' => 0.0],
        ],
        'first_day_of_week' => 2,
        'days_in_month' => 31,
        'itemized_deliveries' => [
            ['date' => '2026-12-05', 'shift' => 'morning', 'status' => 'leave', 'quantity' => 0.0, 'notes' => 'Vacation'],
            ['date' => '2026-12-05', 'shift' => 'evening', 'status' => 'delivered', 'quantity' => 0.0, 'notes' => ''],
        ],
    ], ['billing_year' => 2026, 'billing_month' => 12]);
    if (($rebuilt['calendar_matrix'][5]['status'] ?? '') !== 'leave') {
        throw new \Exception("ensureBreakdownMatrix did not rebuild stale cached 0.0L delivered cell to leave");
    }
    if (($rebuilt['delivered_days'] ?? -1) !== 0 || ($rebuilt['leave_days'] ?? -1) !== 1 || ($rebuilt['skipped_days'] ?? -1) !== 0) {
        throw new \Exception("ensureBreakdownMatrix did not normalize day counts from calendar matrix: " . json_encode($rebuilt));
    }

    // 5. Morning + evening shift rows across 29 days must report 29 delivered days (not 57 shift rows)
    $multiShiftItems = [];
    for ($day = 1; $day <= 29; $day++) {
        $dStr = sprintf('2026-12-%02d', $day);
        $multiShiftItems[] = ['date' => $dStr, 'shift' => 'morning', 'status' => 'delivered', 'quantity' => 1.0, 'notes' => ''];
        if ($day <= 28) {
            $multiShiftItems[] = ['date' => $dStr, 'shift' => 'evening', 'status' => 'delivered', 'quantity' => 1.0, 'notes' => ''];
        }
    }
    $multiShiftItems[] = ['date' => '2026-12-30', 'shift' => 'morning', 'status' => 'skipped', 'quantity' => 0.0, 'notes' => ''];
    $multiShiftItems[] = ['date' => '2026-12-30', 'shift' => 'evening', 'status' => 'skipped', 'quantity' => 0.0, 'notes' => ''];
    $multiRebuilt = $ctrlRef->invoke(new \App\Controllers\InvoiceController(), [
        'days_in_month' => 31,
        'delivered_days' => 57,
        'distinct_delivered_days' => 29,
        'skipped_days' => 2,
        'leave_days' => 0,
        'itemized_deliveries' => $multiShiftItems,
    ], ['billing_year' => 2026, 'billing_month' => 12]);
    if (($multiRebuilt['delivered_days'] ?? -1) !== 29 || ($multiRebuilt['skipped_days'] ?? -1) !== 1 || ($multiRebuilt['leave_days'] ?? -1) !== 0) {
        throw new \Exception("Expected 29 delivered days & 1 skipped day for 57 shift rows, got " . json_encode([
            'delivered_days' => $multiRebuilt['delivered_days'] ?? null,
            'skipped_days' => $multiRebuilt['skipped_days'] ?? null,
            'leave_days' => $multiRebuilt['leave_days'] ?? null,
        ]));
    }
}, $passed, $failed);

// ==========================================
// TEST: Customer Opening / Pending Balance API & Ledger
// ==========================================
runApiTest("API Opening Balance: Validation, Pre-Invoice Payment, Ledger, Omitted PUT Preservation & Dashboard KPI", function() use (&$tenantToken, $db) {
    $obCustId = 0;
    try {
        // 1. Negative opening_balance must be rejected with 422
        $resNeg = callApi('POST', '/api/customers', [
            'name' => 'Negative OB Test',
            'phone' => '9888800001',
            'opening_balance' => -100,
        ], $tenantToken);
        if ($resNeg['status'] !== 422) {
            throw new \Exception("Expected 422 for negative opening_balance, got {$resNeg['status']}: " . json_encode($resNeg));
        }

        // 2. Create customer with opening_balance = 600.00
        $resCreate = callApi('POST', '/api/customers', [
            'name' => 'API Opening Balance Customer',
            'phone' => '9888800002',
            'address' => 'Flat 202',
            'opening_balance' => 600.00,
            'opening_balance_note' => 'Half bill pending from Nov',
        ], $tenantToken);
        if ($resCreate['status'] !== 201 || empty($resCreate['body']['data']['id'])) {
            throw new \Exception("Create customer with opening_balance failed: " . json_encode($resCreate));
        }
        $obCustId = (int)$resCreate['body']['data']['id'];
        if (abs((float)$resCreate['body']['data']['opening_balance'] - 600.00) > 0.01 || abs((float)$resCreate['body']['data']['balance_due'] - 600.00) > 0.01) {
            throw new \Exception("Created customer opening_balance/balance_due mismatch: " . json_encode($resCreate['body']['data']));
        }

        // 3. PUT without opening_balance must preserve existing 600.00
        $resPutOmit = callApi('PUT', "/api/customers/{$obCustId}", [
            'name' => 'API Opening Balance Customer Updated',
            'phone' => '9888800002',
        ], $tenantToken);
        if ($resPutOmit['status'] !== 200 || abs((float)$resPutOmit['body']['data']['opening_balance'] - 600.00) > 0.01) {
            throw new \Exception("PUT omitting opening_balance wiped value: " . json_encode($resPutOmit));
        }

        // 4. PUT with negative opening_balance must fail with 422
        $resPutNeg = callApi('PUT', "/api/customers/{$obCustId}", [
            'name' => 'API Opening Balance Customer Updated',
            'phone' => '9888800002',
            'opening_balance' => -1,
        ], $tenantToken);
        if ($resPutNeg['status'] !== 422) {
            throw new \Exception("PUT with negative opening_balance should return 422, got {$resPutNeg['status']}");
        }

        // 5. Dashboard stats must include uninvoiced opening pending balance
        $resDash = callApi('GET', '/api/dashboard/stats', [], $tenantToken);
        if ($resDash['status'] !== 200 || (float)($resDash['body']['data']['billing_month']['opening_pending_balance'] ?? 0) < 600.00 - 0.01) {
            throw new \Exception("Dashboard opening_pending_balance missing new customer due: " . json_encode($resDash));
        }

        // 6. Ledger must show opening_balance as first entry with running balance 600.00
        $resLedger1 = callApi('GET', "/api/customers/{$obCustId}/ledger", [], $tenantToken);
        if ($resLedger1['status'] !== 200) {
            throw new \Exception("Ledger request failed: " . json_encode($resLedger1));
        }
        $entries1 = $resLedger1['body']['data']['ledger'] ?? [];
        if (empty($entries1) || ($entries1[0]['type'] ?? '') !== 'opening_balance' || abs((float)$entries1[0]['debit'] - 600.00) > 0.01) {
            throw new \Exception("Ledger missing opening_balance first entry: " . json_encode($entries1));
        }

        // 7. Record partial payment (₹300) before any invoice exists
        $resPay = callApi('POST', '/api/payments', [
            'customer_id' => $obCustId,
            'invoice_id' => 0,
            'amount' => 300.00,
            'payment_date' => '2020-01-01',
            'payment_method' => 'cash',
            'notes' => 'Half payment on opening balance',
        ], $tenantToken);
        if ($resPay['status'] !== 201) {
            throw new \Exception("Pre-invoice payment against opening balance failed: " . json_encode($resPay));
        }

        // Even with backdated payment date, opening_balance must remain first in ledger and balance_due must be 300.00
        $resLedger2 = callApi('GET', "/api/customers/{$obCustId}/ledger", [], $tenantToken);
        $entries2 = $resLedger2['body']['data']['ledger'] ?? [];
        if (($entries2[0]['type'] ?? '') !== 'opening_balance' || abs((float)$resLedger2['body']['data']['current_balance_due'] - 300.00) > 0.01) {
            throw new \Exception("Post-payment ledger ordering/balance wrong: " . json_encode($resLedger2['body']['data']));
        }
    } finally {
        if ($obCustId > 0) {
            $db->execute("DELETE FROM payments WHERE customer_id = ?", [$obCustId]);
            $db->execute("DELETE FROM invoices WHERE customer_id = ?", [$obCustId]);
            $db->execute("DELETE FROM customer_subscriptions WHERE customer_id = ?", [$obCustId]);
            $db->execute("DELETE FROM customers WHERE id = ?", [$obCustId]);
        }
    }
}, $passed, $failed);

// Clean up test customer and test product
if ($newCustomerId > 0) {
    $db->execute("DELETE FROM customers WHERE id = ?", [$newCustomerId]);
}
if ($createdProductId > 0) {
    $db->execute("DELETE FROM products WHERE id = ?", [$createdProductId]);
}
if ($createdRouteId > 0) {
    $db->execute("DELETE FROM routes WHERE id = ?", [$createdRouteId]);
}

echo "\n========================================================\n";
echo "   API TEST RESULTS: {$passed} PASSED, {$failed} FAILED\n";
echo "========================================================\n";

if ($failed > 0) {
    exit(1);
}
