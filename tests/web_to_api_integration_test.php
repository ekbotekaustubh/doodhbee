<?php
declare(strict_types=1);

define('DOODHBEE_TEST_RUNNER', true);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Controllers\AuthController;
use App\Controllers\CustomerController;
use App\Controllers\DashboardController;
use App\Controllers\DeliveryController;
use App\Controllers\InvoiceController;
use App\Controllers\SettingsController;
use App\Controllers\SuperAdminController;
use App\Core\Auth;
use App\Core\Request;

Auth::startSession();

echo "========================================================\n";
echo "   DOODHBEE WEB-TO-API INTEGRATION TEST SUITE          \n";
echo "========================================================\n\n";

$passed = 0;
$failed = 0;

function runWebTest(string $name, callable $testFn, int &$passed, int &$failed): void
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

Auth::startSession();

// TEST 1: Dashboard Controller API Delegation
runWebTest("DashboardController: Fetches KPIs & Shifts via API and Renders", function () {
    $_SESSION['tenant'] = [
        'id' => 1,
        'business_name' => 'Krushna Dairy Farm',
        'owner_name' => 'Ramesh',
        'phone' => '9822000001',
        'status' => 'active'
    ];

    ob_start();
    $controller = new DashboardController();
    $controller->index(new Request());
    $html = ob_get_clean();

    if (!str_contains($html, 'Krushna Dairy Farm') || !str_contains($html, 'Dashboard')) {
        throw new \Exception("Dashboard failed to render data fetched from API");
    }
}, $passed, $failed);

// TEST 2: Delivery Controller API Delegation
runWebTest("DeliveryController: Run-Sheet Rendering & API Toggle", function () {
    ob_start();
    $controller = new DeliveryController();
    $controller->index(new Request());
    $html = ob_get_clean();

    if (!str_contains($html, 'Run-Sheet')) {
        throw new \Exception("Delivery run-sheet failed to render data from /api/deliveries");
    }
}, $passed, $failed);

// TEST 3: Customer Controller API Delegation
runWebTest("CustomerController: Customer Roster & Routes via API", function () {
    ob_start();
    $controller = new CustomerController();
    $controller->index(new Request());
    $html = ob_get_clean();

    if (!str_contains($html, 'Customer')) {
        throw new \Exception("Customer roster failed to render data from /api/customers");
    }
}, $passed, $failed);

// TEST 4: Invoice Controller API Delegation
runWebTest("InvoiceController: Invoices List & Show via API", function () {
    ob_start();
    $controller = new InvoiceController();
    $controller->index(new Request());
    $html = ob_get_clean();

    if (!str_contains($html, 'Invoices')) {
        throw new \Exception("Invoice list failed to render data from /api/invoices");
    }
    if (!str_contains($html, 'WhatsApp Web Runner')) {
        throw new \Exception("Invoice list missing WhatsApp Web Runner component");
    }
    if (!str_contains($html, 'Queue for Cron')) {
        throw new \Exception("Invoice list missing Queue for Cron action");
    }

    // Test invoice show
    $db = \App\Core\Database::getInstance();
    $invRow = $db->fetchOne("SELECT id FROM invoices WHERE tenant_id = 1 LIMIT 1");
    $invId = (int)($invRow['id'] ?? 19);

    ob_start();
    $controller->show(new Request(), ['id' => $invId]);
    $showHtml = ob_get_clean();
    if (!str_contains($showHtml, 'Invoice #') && !str_contains($showHtml, 'Tax Invoice')) {
        throw new \Exception("Invoice show failed to render invoice details from /api/invoices/{$invId}");
    }
    if (!str_contains($showHtml, 'Send WhatsApp PDF') && !str_contains($showHtml, 'WhatsApp Web')) {
        throw new \Exception("Invoice show missing WhatsApp action button");
    }

    // Test whatsappSingle (Redirect)
    try {
        $controller->whatsappSingle(new Request(), ['id' => $invId]);
        throw new \Exception("whatsappSingle should have redirected to WhatsApp URL");
    } catch (\App\Core\HttpResponseException $e) {
        $redirUrl = $e->data['redirect'] ?? '';
        if (!str_contains($redirUrl, 'api.whatsapp.com/send') && !str_contains($redirUrl, 'wa.me')) {
            throw new \Exception("whatsappSingle redirected to invalid URL: {$redirUrl}");
        }
    }
}, $passed, $failed);

// TEST 5: Settings Controller API Delegation
runWebTest("SettingsController: Settings, Taxes & Charges via API", function () {
    ob_start();
    $controller = new SettingsController();
    $controller->index(new Request());
    $html = ob_get_clean();

    if (!str_contains($html, 'Settings')) {
        throw new \Exception("Settings failed to render data from /api/settings");
    }
}, $passed, $failed);

// TEST 6: SuperAdmin Controller API Delegation
runWebTest("SuperAdminController: Platform Governance via API", function () {
    $_SESSION['admin'] = [
        'id' => 1,
        'name' => 'Super Admin',
        'email' => 'admin@dairyflow.com'
    ];

    ob_start();
    $controller = new SuperAdminController();
    $controller->index(new Request());
    $html = ob_get_clean();

    if (!str_contains($html, 'Admin') && !str_contains($html, 'Platform')) {
        throw new \Exception("SuperAdmin portal failed to render data from /api/admin/*");
    }
}, $passed, $failed);

// TEST 7: Zero Direct Database References Verification
runWebTest("Architecture Audit: Ensure ZERO Direct SQL/Database in Web Controllers", function () {
    $webControllers = [
        dirname(__DIR__) . '/src/Controllers/AuthController.php',
        dirname(__DIR__) . '/src/Controllers/CustomerController.php',
        dirname(__DIR__) . '/src/Controllers/DashboardController.php',
        dirname(__DIR__) . '/src/Controllers/DeliveryController.php',
        dirname(__DIR__) . '/src/Controllers/InvoiceController.php',
        dirname(__DIR__) . '/src/Controllers/SettingsController.php',
        dirname(__DIR__) . '/src/Controllers/SuperAdminController.php',
    ];

    foreach ($webControllers as $filePath) {
        $content = file_get_contents($filePath);
        if (str_contains($content, 'Database::getInstance')) {
            throw new \Exception("Direct Database::getInstance found in " . basename($filePath));
        }
        if (str_contains($content, '$this->db')) {
            throw new \Exception("Direct \$this->db reference found in " . basename($filePath));
        }
        if (str_contains($content, '->fetchAll(') || str_contains($content, '->fetchOne(') || str_contains($content, '->execute(')) {
            throw new \Exception("Direct SQL query execution found in " . basename($filePath));
        }
    }
}, $passed, $failed);

// TEST 8: AuthController Full Web Flow
runWebTest("AuthController: Views, Login, Register, AdminLogin, DemoSwitch & Logout", function () {
    $db = \App\Core\Database::getInstance();
    $ctrl = new AuthController();

    $expectRedirect = static function (callable $fn, string $label): string {
        try {
            $fn();
        } catch (\App\Core\HttpResponseException $e) {
            return (string)($e->data['redirect'] ?? '');
        }
        throw new \Exception("Expected redirect for {$label}");
    };

    // Start unauthenticated
    Auth::resetApiState();
    unset($_SESSION['tenant'], $_SESSION['admin'], $_SESSION['api_token'], $_SERVER['HTTP_AUTHORIZATION']);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = [];
    $_POST = [];

    ob_start();
    $ctrl->loginView(new Request());
    $loginHtml = ob_get_clean();
    ob_start();
    $ctrl->registerView(new Request());
    $regHtml = ob_get_clean();
    ob_start();
    $ctrl->adminLoginView(new Request());
    $admHtml = ob_get_clean();
    if (!str_contains($loginHtml, 'Sign In') && !str_contains($loginHtml, 'Login')) {
        throw new \Exception("loginView output invalid");
    }
    if ($regHtml === '' || $admHtml === '') {
        throw new \Exception("registerView / adminLoginView output empty");
    }

    // Empty login redirect
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['login' => '', 'password' => ''];
    $r1 = $expectRedirect(fn() => $ctrl->login(new Request()), 'empty login');
    if (!str_contains($r1, '/login')) {
        throw new \Exception("Empty login should redirect to /login");
    }

    // Valid tenant login
    $_POST = ['login' => '9876543210', 'password' => 'password123'];
    $prevErr = error_reporting(0);
    try {
        $r2 = $expectRedirect(fn() => $ctrl->login(new Request()), 'valid login');
    } finally {
        error_reporting($prevErr);
    }
    if (!Auth::isTenant()) {
        throw new \Exception("Valid login did not set tenant session");
    }

    // loginView when already logged in redirects
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $r3 = $expectRedirect(fn() => $ctrl->loginView(new Request()), 'authed loginView');

    // Register failure + success (then cleanup)
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['business_name' => '', 'owner_name' => '', 'phone' => '', 'password' => ''];
    $rRegFail = $expectRedirect(fn() => $ctrl->register(new Request()), 'bad register');

    $regPhone = '9444411223';
    $_POST = [
        'business_name' => 'Web Auth Test Dairy',
        'owner_name' => 'Web Owner',
        'phone' => $regPhone,
        'email' => 'webauth_' . time() . '@test.local',
        'password' => 'secret123',
    ];
    $prevErr = error_reporting(0);
    $rRegOk = $expectRedirect(fn() => $ctrl->register(new Request()), 'valid register');
    error_reporting($prevErr);
    $regTenant = $db->fetchOne("SELECT id FROM tenants WHERE phone = ?", [$regPhone]);
    if (!$regTenant) {
        throw new \Exception("Web register did not create tenant");
    }
    $regTid = (int)$regTenant['id'];
    $db->execute("DELETE FROM api_tokens WHERE tenant_id = ?", [$regTid]);
    $db->execute("DELETE FROM tenant_subscriptions WHERE tenant_id = ?", [$regTid]);
    $db->execute("DELETE FROM tenant_settings WHERE tenant_id = ?", [$regTid]);
    $db->execute("DELETE FROM products WHERE tenant_id = ?", [$regTid]);
    $db->execute("DELETE FROM routes WHERE tenant_id = ?", [$regTid]);
    $db->execute("DELETE FROM tenants WHERE id = ?", [$regTid]);

    // Admin login failure + success
    Auth::resetApiState();
    $_POST = ['email' => 'admin@doodhbee.com', 'password' => 'wrong'];
    $expectRedirect(fn() => $ctrl->adminLogin(new Request()), 'bad admin login');
    $_POST = ['email' => 'admin@doodhbee.com', 'password' => 'admin123'];
    $prevErr = error_reporting(0);
    try {
        $expectRedirect(fn() => $ctrl->adminLogin(new Request()), 'valid admin login');
        $expectRedirect(fn() => $ctrl->adminLoginView(new Request()), 'authed adminLoginView');
        // Demo switchers
        $expectRedirect(fn() => $ctrl->demoSwitch(new Request(), ['role' => 'tenant2']), 'demo tenant2');
        $expectRedirect(fn() => $ctrl->demoSwitch(new Request(), ['role' => 'admin']), 'demo admin');
        $expectRedirect(fn() => $ctrl->demoSwitch(new Request(), ['role' => 'tenant1']), 'demo tenant1');
        // Logout
        $expectRedirect(fn() => $ctrl->logout(new Request()), 'logout');
    } finally {
        error_reporting($prevErr);
    }

    // Restore tenant 1 session for subsequent tests
    Auth::resetApiState();
    $_SESSION['tenant'] = [
        'id' => 1,
        'business_name' => 'Krishna Pure Milk Dairy',
        'owner_name' => 'Ramesh Patel',
        'phone' => '9876543210',
        'status' => 'active',
        'role' => 'admin',
        'is_owner' => true,
    ];
    $_SESSION['api_token'] = null;
}, $passed, $failed);

// TEST 9: CustomerController Full CRUD, Leave, CSV Import, Milk Card & Ledger
runWebTest("CustomerController: Create, Edit, Update, Leaves, CSV Import, Milk Card & Ledger", function () {
    $db = \App\Core\Database::getInstance();
    $ctrl = new CustomerController();
    $expectRedirect = static function (callable $fn, string $label): string {
        try {
            $fn();
        } catch (\App\Core\HttpResponseException $e) {
            return (string)($e->data['redirect'] ?? '');
        }
        throw new \Exception("Expected redirect for {$label}");
    };

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = [];
    $_POST = [];

    ob_start();
    $ctrl->createView(new Request());
    $createHtml = ob_get_clean();
    if (!str_contains($createHtml, 'Customer')) {
        throw new \Exception("createView failed");
    }

    // Store customer
    $phone = '9444488990';
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = [
        'name' => 'Web Test Customer',
        'phone' => $phone,
        'address' => 'Web Street 1',
        'route_name' => 'Main Route',
        'status' => 'active',
        'subscriptions' => [
            1 => ['is_active' => 1, 'quantity' => 2.0, 'custom_rate' => 65, 'shift' => 'morning'],
        ],
    ];
    $expectRedirect(fn() => $ctrl->store(new Request()), 'store customer');
    $custRow = $db->fetchOne("SELECT id FROM customers WHERE tenant_id = 1 AND phone = ?", [$phone]);
    if (!$custRow) {
        throw new \Exception("CustomerController::store did not create customer");
    }
    $cid = (int)$custRow['id'];

    try {
        // Edit view + update
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        $ctrl->editView(new Request(), ['id' => $cid]);
        $editHtml = ob_get_clean();
        if (!str_contains($editHtml, 'Web Test Customer')) {
            throw new \Exception("editView missing customer name");
        }

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'name' => 'Web Test Customer V2',
            'phone' => $phone,
            'address' => 'Web Street 2',
            'route_name' => 'Main Route',
            'status' => 'active',
            'subscriptions' => [
                1 => ['is_active' => 1, 'quantity' => 2.5, 'custom_rate' => 66, 'shift' => 'both'],
            ],
        ];
        $expectRedirect(fn() => $ctrl->update(new Request(), ['id' => $cid]), 'update customer');

        // Leaves add + delete
        $_POST = ['start_date' => '2026-12-20', 'end_date' => '2026-12-22', 'reason' => 'Web Leave'];
        $expectRedirect(fn() => $ctrl->addLeave(new Request(), ['id' => $cid]), 'addLeave');
        $leaveRow = $db->fetchOne("SELECT id FROM customer_leaves WHERE customer_id = ? ORDER BY id DESC LIMIT 1", [$cid]);
        if ($leaveRow) {
            $expectRedirect(fn() => $ctrl->deleteLeave(new Request(), ['id' => $cid, 'leave_id' => (int)$leaveRow['id']]), 'deleteLeave');
        }

        // Milk Card View & Save
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = ['year' => 2026, 'month' => 11];
        ob_start();
        $ctrl->milkCardView(new Request(), ['id' => $cid]);
        $cardHtml = ob_get_clean();
        if ($cardHtml === '') {
            throw new \Exception("milkCardView empty");
        }

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'year' => 2026,
            'month' => 11,
            'days' => [
                '2026-11-10' => [
                    'morning' => ['status' => 'delivered', 'quantity' => 2.0, 'notes' => 'Web Card'],
                ],
            ],
        ];
        $expectRedirect(fn() => $ctrl->saveMilkCard(new Request(), ['id' => $cid]), 'saveMilkCard');

        // Ledger view + payment record/void
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = [];
        ob_start();
        $ctrl->ledgerView(new Request(), ['id' => $cid]);
        $ledgerHtml = ob_get_clean();
        if ($ledgerHtml === '') {
            throw new \Exception("ledgerView empty");
        }

        // Generate an invoice for this customer so payment can be recorded
        (new \App\Services\BillingService())->generateOrUpdateInvoice(1, $cid, 2026, 11);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['amount' => 50, 'payment_date' => '2026-11-15', 'payment_method' => 'cash', 'notes' => 'Web test pay'];
        $expectRedirect(fn() => $ctrl->recordPayment(new Request(), ['id' => $cid]), 'recordPayment');
        $payRow = $db->fetchOne("SELECT id FROM payments WHERE customer_id = ? ORDER BY id DESC LIMIT 1", [$cid]);
        if ($payRow) {
            $expectRedirect(fn() => $ctrl->deletePayment(new Request(), ['id' => $cid, 'payment_id' => (int)$payRow['id']]), 'deletePayment');
        }

        // CSV import invalid & valid
        $_FILES = [];
        $expectRedirect(fn() => $ctrl->importCsv(new Request()), 'importCsv no file');
        $tmpCsv = tempnam(sys_get_temp_dir(), 'db_web_csv_');
        $csvImportPhone = '9444488991';
        file_put_contents($tmpCsv, "Name,Phone,Address,Route,Cow Qty (L),Cow Rate,Cow Shift,Status\nWeb CSV Imp,{$csvImportPhone},Addr,Main Route,1.0,60,morning,active\n");
        $_FILES = ['csv_file' => ['tmp_name' => $tmpCsv, 'error' => UPLOAD_ERR_OK, 'name' => 'imp.csv', 'size' => 100]];
        $_POST = ['update_existing' => '1'];
        $expectRedirect(fn() => $ctrl->importCsv(new Request()), 'importCsv valid');
        @unlink($tmpCsv);
        $_FILES = [];
        $db->execute("DELETE FROM customers WHERE tenant_id = 1 AND phone = ?", [$csvImportPhone]);

        // Delete existing customer via Web controller (with cascading records) + non-existent customer error path
        $expectRedirect(fn() => $ctrl->delete(new Request(), ['id' => 9999999]), 'delete missing customer');
        $expectRedirect(fn() => $ctrl->delete(new Request(), ['id' => $cid]), 'delete existing customer');
        $deletedCheck = $db->fetchOne("SELECT id FROM customers WHERE id = ?", [$cid]);
        if ($deletedCheck) {
            throw new \Exception("CustomerController::delete did not remove customer #{$cid}");
        }
    } finally {
        $db->execute("DELETE FROM payments WHERE customer_id = ?", [$cid]);
        $db->execute("DELETE FROM invoices WHERE customer_id = ?", [$cid]);
        $db->execute("DELETE FROM daily_deliveries WHERE customer_id = ?", [$cid]);
        $db->execute("DELETE FROM customer_leaves WHERE customer_id = ?", [$cid]);
        $db->execute("DELETE FROM customer_subscriptions WHERE customer_id = ?", [$cid]);
        $db->execute("DELETE FROM customers WHERE id = ?", [$cid]);
    }
}, $passed, $failed);

// TEST 10: DeliveryController Web & AJAX Actions
runWebTest("DeliveryController: Toggle, EditQuantity, MarkAllDelivered, StatsJson & MonthFill", function () {
    $db = \App\Core\Database::getInstance();
    $ctrl = new DeliveryController();
    $cust = $db->fetchOne("SELECT id FROM customers WHERE tenant_id = 1 AND status = 'active' LIMIT 1");
    $cid = (int)$cust['id'];
    $testDate = '2026-01-15';

    try {
        // AJAX toggle
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        $_POST = ['customer_id' => $cid, 'date' => $testDate, 'shift' => 'morning', 'status' => 'delivered', 'quantity' => 2.0];
        ob_start();
        try {
            $ctrl->toggle(new Request());
        } catch (\App\Core\HttpResponseException) {}
        ob_end_clean();

        // AJAX editQuantity
        $_POST = ['customer_id' => $cid, 'date' => $testDate, 'shift' => 'morning', 'quantity' => 3.0, 'notes' => 'Web adj'];
        ob_start();
        try {
            $ctrl->editQuantity(new Request());
        } catch (\App\Core\HttpResponseException) {}
        ob_end_clean();
        unset($_SERVER['HTTP_X_REQUESTED_WITH']);

        // Redirect markAllDelivered
        $_POST = ['date' => $testDate, 'shift' => 'morning'];
        try {
            $ctrl->markAllDelivered(new Request());
        } catch (\App\Core\HttpResponseException) {}

        // Stats JSON
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = ['date' => $testDate, 'shift' => 'morning'];
        ob_start();
        try {
            $ctrl->getStatsJson(new Request());
        } catch (\App\Core\HttpResponseException) {}
        ob_end_clean();

        // MonthFill
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['year' => 2026, 'month' => 1, 'customer_id' => $cid, 'shift' => 'morning', 'overwrite' => 0];
        try {
            $ctrl->monthFill(new Request());
        } catch (\App\Core\HttpResponseException) {}
    } finally {
        $db->execute("DELETE FROM daily_deliveries WHERE tenant_id = 1 AND customer_id = ? AND delivery_date LIKE '2026-01-%'", [$cid]);
    }
}, $passed, $failed);

// TEST 11: InvoiceController Print, Generate, Payments & WhatsApp Actions
runWebTest("InvoiceController: PrintA4, PrintThermal, Generate, Payments & WhatsApp", function () {
    $db = \App\Core\Database::getInstance();
    $ctrl = new InvoiceController();
    $invRow = $db->fetchOne("SELECT id, customer_id FROM invoices WHERE tenant_id = 1 LIMIT 1");
    $invId = (int)$invRow['id'];
    $cid = (int)$invRow['customer_id'];

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = [];
    ob_start();
    $ctrl->printA4(new Request(), ['id' => $invId]);
    $a4Html = ob_get_clean();
    ob_start();
    $ctrl->printThermal(new Request(), ['id' => $invId]);
    $thermHtml = ob_get_clean();
    if ($a4Html === '' || $thermHtml === '') {
        throw new \Exception("Invoice print views empty");
    }

    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['year' => 2026, 'month' => 11];
    try { $ctrl->generateBatch(new Request()); } catch (\App\Core\HttpResponseException) {}

    $_POST = ['customer_id' => $cid, 'year' => 2026, 'month' => 11];
    try { $ctrl->generateSingle(new Request()); } catch (\App\Core\HttpResponseException) {}

    // Payment record & delete on invoice
    $_POST = ['customer_id' => $cid, 'amount' => 1.00, 'payment_date' => date('Y-m-d'), 'payment_method' => 'cash', 'notes' => 'Web inv pay'];
    try { $ctrl->recordPayment(new Request(), ['id' => $invId]); } catch (\App\Core\HttpResponseException) {}
    $payRow = $db->fetchOne("SELECT id FROM payments WHERE invoice_id = ? AND notes = 'Web inv pay' ORDER BY id DESC LIMIT 1", [$invId]);
    if ($payRow) {
        try { $ctrl->deletePayment(new Request(), ['id' => $invId, 'payment_id' => (int)$payRow['id']]); } catch (\App\Core\HttpResponseException) {}
    }

    // WhatsApp sendNow + bulkQueue + retry
    $_POST = ['invoice_ids' => [$invId]];
    try { $ctrl->whatsappBulkQueue(new Request()); } catch (\App\Core\HttpResponseException) {}
    $msgRow = $db->fetchOne("SELECT id FROM whatsapp_messages WHERE tenant_id = 1 AND invoice_id = ? ORDER BY id DESC LIMIT 1", [$invId]);
    if ($msgRow) {
        $db->execute("UPDATE whatsapp_messages SET status = 'failed' WHERE id = ?", [(int)$msgRow['id']]);
        try { $ctrl->whatsappRetry(new Request(), ['id' => (int)$msgRow['id']]); } catch (\App\Core\HttpResponseException) {}
        $db->execute("DELETE FROM whatsapp_messages WHERE id = ?", [(int)$msgRow['id']]);
    }
    try { $ctrl->whatsappSendNow(new Request(), ['id' => $invId]); } catch (\App\Core\HttpResponseException) {}
}, $passed, $failed);

// TEST 12: SettingsController & SuperAdminController Actions
runWebTest("SettingsController & SuperAdminController: CRUD, Subscription & Admin Governance", function () {
    $db = \App\Core\Database::getInstance();
    $settingsCtrl = new SettingsController();
    $expectRedirect = static function (callable $fn, string $label): string {
        try {
            $fn();
        } catch (\App\Core\HttpResponseException $e) {
            return (string)($e->data['redirect'] ?? '');
        }
        throw new \Exception("Expected redirect for {$label}");
    };

    $t1Row = $db->fetchOne("SELECT business_name, owner_name, phone, email FROM tenants WHERE id = 1");
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = [
        'business_name' => $t1Row['business_name'],
        'owner_name' => $t1Row['owner_name'],
        'phone' => $t1Row['phone'],
        'email' => $t1Row['email'],
    ];
    $expectRedirect(fn() => $settingsCtrl->updateProfile(new Request()), 'updateProfile');

    $_POST = ['tax_enabled' => 1, 'tax_label' => 'GST', 'tax_percentage' => 5.0, 'upi_id' => 'krishna@oksbi'];
    $expectRedirect(fn() => $settingsCtrl->updateTaxes(new Request()), 'updateTaxes');

    $_POST = ['whatsapp_provider' => 'browser'];
    $expectRedirect(fn() => $settingsCtrl->updateWhatsApp(new Request()), 'updateWhatsApp');

    // Products add/toggle/delete
    $_POST = ['name' => 'Web Curd', 'code' => 'web_curd_' . time(), 'unit' => 'kg', 'default_rate' => 80];
    $expectRedirect(fn() => $settingsCtrl->addProduct(new Request()), 'addProduct');
    $prod = $db->fetchOne("SELECT id FROM products WHERE tenant_id = 1 AND name = 'Web Curd' ORDER BY id DESC LIMIT 1");
    if ($prod) {
        $expectRedirect(fn() => $settingsCtrl->toggleProduct(new Request(), ['id' => (int)$prod['id']]), 'toggleProduct');
        $expectRedirect(fn() => $settingsCtrl->deleteProduct(new Request(), ['id' => (int)$prod['id']]), 'deleteProduct');
    }

    // Charges add/toggle/delete
    $_POST = ['charge_name' => 'Web Fee', 'charge_type' => 'flat_monthly', 'amount' => 15, 'is_taxable' => 1];
    $expectRedirect(fn() => $settingsCtrl->addCharge(new Request()), 'addCharge');
    $ch = $db->fetchOne("SELECT id FROM tenant_additional_charges WHERE tenant_id = 1 AND charge_name = 'Web Fee' ORDER BY id DESC LIMIT 1");
    if ($ch) {
        $expectRedirect(fn() => $settingsCtrl->toggleCharge(new Request(), ['id' => (int)$ch['id']]), 'toggleCharge');
        $expectRedirect(fn() => $settingsCtrl->deleteCharge(new Request(), ['id' => (int)$ch['id']]), 'deleteCharge');
    }

    // Routes add/toggle/delete
    $rName = 'Web Route ' . time();
    $_POST = ['name' => $rName, 'description' => 'Web'];
    $expectRedirect(fn() => $settingsCtrl->addRoute(new Request()), 'addRoute');
    $rt = $db->fetchOne("SELECT id FROM routes WHERE tenant_id = 1 AND name = ?", [$rName]);
    if ($rt) {
        $expectRedirect(fn() => $settingsCtrl->toggleRoute(new Request(), ['id' => (int)$rt['id']]), 'toggleRoute');
        $expectRedirect(fn() => $settingsCtrl->deleteRoute(new Request(), ['id' => (int)$rt['id']]), 'deleteRoute');
    }

    // Staff add/toggle/delete
    $stPhone = '9333322211';
    $_POST = ['name' => 'Web Rider', 'phone' => $stPhone, 'password' => 'pass1234', 'role' => 'delivery'];
    $expectRedirect(fn() => $settingsCtrl->addStaff(new Request()), 'addStaff');
    $st = $db->fetchOne("SELECT id FROM tenant_users WHERE tenant_id = 1 AND phone = ?", [$stPhone]);
    if ($st) {
        $expectRedirect(fn() => $settingsCtrl->toggleStaff(new Request(), ['id' => (int)$st['id']]), 'toggleStaff');
        $expectRedirect(fn() => $settingsCtrl->deleteStaff(new Request(), ['id' => (int)$st['id']]), 'deleteStaff');
    }

    // Subscription view + invoice view + razorpay endpoints
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = [];
    ob_start();
    $settingsCtrl->subscriptionView(new Request());
    $subHtml = ob_get_clean();
    if ($subHtml === '') {
        throw new \Exception("subscriptionView empty");
    }
    $subInv = $db->fetchOne("SELECT id FROM subscription_invoices WHERE tenant_id = 1 ORDER BY id DESC LIMIT 1");
    if ($subInv) {
        ob_start();
        $settingsCtrl->subscriptionInvoiceView(new Request(), ['id' => (int)$subInv['id']]);
        $invHtml = ob_get_clean();
        if ($invHtml === '') {
            throw new \Exception("subscriptionInvoiceView empty");
        }
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $expectRedirect(fn() => $settingsCtrl->resendSubscriptionInvoice(new Request(), ['id' => (int)$subInv['id']]), 'resendSubscriptionInvoice');
    }
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['plan_id' => 0, 'billing_cycle' => 'monthly'];
    ob_start();
    try { $settingsCtrl->createRazorpayOrder(new Request()); } catch (\App\Core\HttpResponseException) {}
    ob_end_clean();
    $_POST = ['razorpay_order_id' => '', 'razorpay_payment_id' => '', 'razorpay_signature' => ''];
    ob_start();
    try { $settingsCtrl->verifyRazorpayPayment(new Request()); } catch (\App\Core\HttpResponseException) {}
    ob_end_clean();

    // SuperAdminController actions
    $_SESSION['admin'] = ['id' => 1, 'name' => 'Super Admin', 'email' => 'admin@doodhbee.com'];
    $adminCtrl = new SuperAdminController();
    $_POST = [
        'name' => 'Web Admin Plan',
        'code' => 'web_adm_' . time(),
        'customer_limit' => 450,
        'monthly_price' => 600,
        'yearly_price' => 6000,
    ];
    $expectRedirect(fn() => $adminCtrl->savePlan(new Request()), 'savePlan');
    $admPlan = $db->fetchOne("SELECT id FROM subscription_plans WHERE name = 'Web Admin Plan' ORDER BY id DESC LIMIT 1");
    if ($admPlan) {
        $expectRedirect(fn() => $adminCtrl->togglePlan(new Request(), ['id' => (int)$admPlan['id']]), 'togglePlan');
        $db->execute("DELETE FROM subscription_plans WHERE id = ?", [(int)$admPlan['id']]);
    }

    // SuperAdmin updateSettings (preserving existing settings), toggleTenantStatus & adjustQuota on temp tenant
    $curSys = (new \App\Services\QuotaService())->getSystemSettings();
    $_POST = [
        'free_customer_limit' => $curSys['free_customer_limit'] ?? 5,
        'paid_tier_unit_size' => $curSys['paid_tier_unit_size'] ?? 100,
        'paid_tier_monthly_price' => $curSys['paid_tier_monthly_price'] ?? 200,
        'paid_tier_yearly_price' => $curSys['paid_tier_yearly_price'] ?? 2000,
        'subscription_grace_days' => $curSys['subscription_grace_days'] ?? 7,
        'subscription_gst_enabled' => !empty($curSys['subscription_gst_enabled']) ? 1 : 0,
        'subscription_gst_percentage' => $curSys['subscription_gst_percentage'] ?? 18,
        'company_legal_name' => $curSys['company_legal_name'] ?? 'Shri Ram Open Source Technologies',
        'company_gstin' => $curSys['company_gstin'] ?? '27AARPE1865G1ZJ',
        'company_sac_code' => $curSys['company_sac_code'] ?? '998314',
        'company_address' => $curSys['company_address'] ?? 'Maharashtra, India',
        'currency_symbol' => $curSys['currency_symbol'] ?? '₹',
        'platform_name' => $curSys['platform_name'] ?? 'DoodhBee SaaS',
        'razorpay_enabled' => !empty($curSys['razorpay_enabled']) ? 1 : 0,
        'razorpay_key_id' => $curSys['razorpay_key_id'] ?? '',
    ];
    $expectRedirect(fn() => $adminCtrl->updateSettings(new Request()), 'admin updateSettings');

    $db->execute(
        "INSERT INTO tenants (business_name, owner_name, phone, email, password_hash, status)
         VALUES ('Web Admin Temp Dairy', 'Owner', '9333399999', 'webadmtmp@test.local', 'hash', 'active')"
    );
    $tmpAdmTid = (int)$db->lastInsertId();
    try {
        $expectRedirect(fn() => $adminCtrl->toggleTenantStatus(new Request(), ['id' => $tmpAdmTid]), 'admin toggleTenantStatus');
        $_POST = ['purchased_blocks' => 1, 'billing_cycle' => 'monthly'];
        $expectRedirect(fn() => $adminCtrl->adjustQuota(new Request(), ['id' => $tmpAdmTid]), 'admin adjustQuota');
    } finally {
        $db->execute("DELETE FROM tenant_subscriptions WHERE tenant_id = ?", [$tmpAdmTid]);
        $db->execute("DELETE FROM tenants WHERE id = ?", [$tmpAdmTid]);
    }

    // SettingsController upgradeQuota, 404/403 guards
    $_POST = ['additional_blocks' => 0, 'billing_cycle' => 'monthly'];
    $expectRedirect(fn() => $settingsCtrl->upgradeQuota(new Request()), 'upgradeQuota invalid');
    $expectRedirect(fn() => $settingsCtrl->subscriptionInvoiceView(new Request(), ['id' => 9999999]), 'subInv 404');
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = ['token' => 'bad'];
    ob_start();
    $settingsCtrl->publicSubscriptionInvoicePdf(new Request(), ['id' => 9999999]);
    $pubSubErr = ob_get_clean();
    if (!str_contains($pubSubErr, 'Invalid')) {
        throw new \Exception("publicSubscriptionInvoicePdf 403 expected");
    }

    // CustomerController & InvoiceController filter + error branch coverage
    $custCtrl = new CustomerController();
    $_GET = ['q' => 'Aarav', 'status' => 'active', 'milk_type' => 'cow', 'route' => 'Main Route'];
    ob_start();
    $custCtrl->index(new Request());
    ob_end_clean();
    $expectRedirect(fn() => $custCtrl->editView(new Request(), ['id' => 9999999]), 'cust edit 404');
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['name' => 'No Subs'];
    $expectRedirect(fn() => $custCtrl->update(new Request(), ['id' => 1]), 'cust update empty subs');
    $_POST = ['name' => '', 'phone' => '', 'default_quantity' => 1.0, 'rate_per_unit' => 60];
    $expectRedirect(fn() => $custCtrl->store(new Request()), 'cust store validation error');

    $invCtrl = new InvoiceController();
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = ['month' => 11, 'year' => 2026, 'status' => 'unpaid', 'q' => 'Aarav'];
    ob_start();
    $invCtrl->index(new Request());
    ob_end_clean();
    $expectRedirect(fn() => $invCtrl->show(new Request(), ['id' => 9999999]), 'inv show 404');
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['invoice_ids' => []];
    $expectRedirect(fn() => $invCtrl->whatsappBulkQueue(new Request()), 'inv bulk queue empty');
    $_POST = ['customer_id' => 1, 'amount' => 0];
    $expectRedirect(fn() => $invCtrl->recordPayment(new Request(), ['id' => 9999999]), 'inv pay error');
}, $passed, $failed);

// TEST 13: Deep Web Controller Error, Role & Edge Branches
runWebTest("Deep Web Controller Branches (Dashboard, Delivery, Customer, Invoice, Settings, SuperAdmin, Auth)", function () {
    $db = \App\Core\Database::getInstance();
    $expectRedirect = static function (callable $fn, string $label): string {
        try {
            $fn();
        } catch (\App\Core\HttpResponseException $e) {
            return (string)($e->data['redirect'] ?? '');
        }
        throw new \Exception("Expected redirect for {$label}");
    };

    // 1. AuthController invalid credentials & unknown demo role
    $authCtrl = new AuthController();
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['login' => '9876543210', 'password' => 'wrong_pw_xyz'];
    $expectRedirect(fn() => $authCtrl->login(new Request()), 'bad login');
    $expectRedirect(fn() => $authCtrl->demoSwitch(new Request(), ['role' => 'unknown_role']), 'bad demo role');

    // 2. DashboardController & DeliveryController as delivery rider
    Auth::resetApiState();
    $_SESSION['tenant'] = [
        'id' => 1,
        'business_name' => 'Krishna Pure Milk Dairy',
        'owner_name' => 'Rider',
        'phone' => '9876543210',
        'status' => 'active',
        'role' => 'delivery',
        'assigned_route_id' => 1,
        'assigned_route_name' => 'Main Route',
        'is_owner' => false,
    ];
    $dashCtrl = new DashboardController();
    $expectRedirect(fn() => $dashCtrl->index(new Request()), 'rider dashboard redirect');

    $delCtrl = new DeliveryController();
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = ['shift' => 'invalid_shift', 'per_page' => 'all'];
    ob_start();
    $delCtrl->index(new Request());
    ob_end_clean();

    // Restore admin tenant 1 session
    Auth::resetApiState();
    $_SESSION['tenant'] = [
        'id' => 1,
        'business_name' => 'Krishna Pure Milk Dairy',
        'owner_name' => 'Ramesh Patel',
        'phone' => '9876543210',
        'status' => 'active',
        'role' => 'admin',
        'is_owner' => true,
    ];

    // DeliveryController editQuantity with product_items array + monthFill error
    $cust = $db->fetchOne("SELECT id FROM customers WHERE tenant_id = 1 AND status = 'active' LIMIT 1");
    $cid = (int)$cust['id'];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['customer_id' => $cid, 'date' => '2026-01-16', 'shift' => 'morning', 'product_items' => [1 => 2.0]];
    try { $delCtrl->editQuantity(new Request()); } catch (\App\Core\HttpResponseException) {}
    $db->execute("DELETE FROM daily_deliveries WHERE tenant_id = 1 AND customer_id = ? AND delivery_date = '2026-01-16'", [$cid]);
    $_POST = ['year' => 1999, 'month' => 13];
    $expectRedirect(fn() => $delCtrl->monthFill(new Request()), 'monthFill error');

    // 3. CustomerController error/AJAX/quota branches
    $custCtrl = new CustomerController();
    $_POST = ['start_date' => '', 'end_date' => ''];
    $expectRedirect(fn() => $custCtrl->addLeave(new Request(), ['id' => $cid]), 'addLeave error');
    $expectRedirect(fn() => $custCtrl->deleteLeave(new Request(), ['id' => $cid, 'leave_id' => 9999999]), 'deleteLeave error');

    // Empty uploaded file on importCsv
    $emptyTmp = tempnam(sys_get_temp_dir(), 'empty_csv_');
    file_put_contents($emptyTmp, '');
    $_FILES = ['csv_file' => ['tmp_name' => $emptyTmp, 'error' => UPLOAD_ERR_OK, 'name' => 'empty.csv', 'size' => 0]];
    $expectRedirect(fn() => $custCtrl->importCsv(new Request()), 'importCsv empty');
    @unlink($emptyTmp);
    $_FILES = [];

    // milkCardView invalid year/month + 404, saveMilkCard AJAX success & error, ledgerView 404, payment error
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = ['year' => 1999, 'month' => 13];
    $expectRedirect(fn() => $custCtrl->milkCardView(new Request(), ['id' => 9999999]), 'milkCard 404');
    $expectRedirect(fn() => $custCtrl->ledgerView(new Request(), ['id' => 9999999]), 'ledger 404');

    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    $_POST = ['year' => 2026, 'month' => 11, 'days' => []];
    ob_start();
    try { $custCtrl->saveMilkCard(new Request(), ['id' => $cid]); } catch (\App\Core\HttpResponseException) {}
    ob_end_clean();
    ob_start();
    try { $custCtrl->saveMilkCard(new Request(), ['id' => 9999999]); } catch (\App\Core\HttpResponseException) {}
    ob_end_clean();
    unset($_SERVER['HTTP_X_REQUESTED_WITH']);

    $_POST = ['amount' => 0];
    $expectRedirect(fn() => $custCtrl->recordPayment(new Request(), ['id' => $cid]), 'cust recordPayment error');
    $expectRedirect(fn() => $custCtrl->deletePayment(new Request(), ['id' => $cid, 'payment_id' => 9999999]), 'cust deletePayment error');

    // 4. InvoiceController error branches
    $invCtrl = new InvoiceController();
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['year' => 1999, 'month' => 13];
    $expectRedirect(fn() => $invCtrl->generateBatch(new Request()), 'inv genBatch error');
    $_POST = ['customer_id' => 0, 'year' => 1999, 'month' => 13];
    $expectRedirect(fn() => $invCtrl->generateSingle(new Request()), 'inv genSingle error');
    $expectRedirect(fn() => $invCtrl->deletePayment(new Request(), ['id' => 1, 'payment_id' => 9999999]), 'inv delPay error');
    $expectRedirect(fn() => $invCtrl->whatsappSingle(new Request(), ['id' => 9999999]), 'inv waSingle error');
    $expectRedirect(fn() => $invCtrl->whatsappSendNow(new Request(), ['id' => 9999999]), 'inv waSendNow error');
    $expectRedirect(fn() => $invCtrl->whatsappRetry(new Request(), ['id' => 9999999]), 'inv waRetry error');

    // 5. SettingsController error branches
    $setCtrl = new SettingsController();
    $_POST = ['name' => '', 'default_rate' => 0];
    $expectRedirect(fn() => $setCtrl->addProduct(new Request()), 'addProduct err');
    $expectRedirect(fn() => $setCtrl->toggleProduct(new Request(), ['id' => 9999999]), 'toggleProduct err');
    $cowProd = $db->fetchOne("SELECT id FROM products WHERE tenant_id = 1 AND code = 'cow'");
    if ($cowProd) {
        $expectRedirect(fn() => $setCtrl->deleteProduct(new Request(), ['id' => (int)$cowProd['id']]), 'deleteProduct default err');
    }
    $_POST = ['business_name' => '', 'owner_name' => '', 'phone' => ''];
    $expectRedirect(fn() => $setCtrl->updateProfile(new Request()), 'updateProfile err');
    $_POST = ['tax_percentage' => 150];
    $expectRedirect(fn() => $setCtrl->updateTaxes(new Request()), 'updateTaxes err');
    $_POST = ['charge_name' => '', 'charge_type' => 'bad', 'amount' => -1];
    $expectRedirect(fn() => $setCtrl->addCharge(new Request()), 'addCharge err');
    $expectRedirect(fn() => $setCtrl->toggleCharge(new Request(), ['id' => 9999999]), 'toggleCharge err');
    $expectRedirect(fn() => $setCtrl->deleteCharge(new Request(), ['id' => 9999999]), 'deleteCharge err');
    $_POST = ['name' => ''];
    $expectRedirect(fn() => $setCtrl->addRoute(new Request()), 'addRoute err');
    $expectRedirect(fn() => $setCtrl->toggleRoute(new Request(), ['id' => 9999999]), 'toggleRoute err');
    $expectRedirect(fn() => $setCtrl->deleteRoute(new Request(), ['id' => 9999999]), 'deleteRoute err');
    $_POST = ['name' => '', 'phone' => '', 'password' => ''];
    $expectRedirect(fn() => $setCtrl->addStaff(new Request()), 'addStaff err');
    $expectRedirect(fn() => $setCtrl->toggleStaff(new Request(), ['id' => 9999999]), 'toggleStaff err');
    $expectRedirect(fn() => $setCtrl->deleteStaff(new Request(), ['id' => 9999999]), 'deleteStaff err');
    $expectRedirect(fn() => $setCtrl->resendSubscriptionInvoice(new Request(), ['id' => 9999999]), 'resendSubInv err');

    // 6. SuperAdminController error branches
    $_SESSION['admin'] = ['id' => 1, 'name' => 'Super Admin', 'email' => 'admin@doodhbee.com'];
    $admCtrl = new SuperAdminController();
    $expectRedirect(fn() => $admCtrl->toggleTenantStatus(new Request(), ['id' => 9999999]), 'admin toggleTenant err');
    $expectRedirect(fn() => $admCtrl->adjustQuota(new Request(), ['id' => 9999999]), 'admin adjustQuota err');
    $_POST = ['name' => ''];
    $expectRedirect(fn() => $admCtrl->savePlan(new Request()), 'admin savePlan err');
    $expectRedirect(fn() => $admCtrl->togglePlan(new Request(), ['id' => 9999999]), 'admin togglePlan err');
}, $passed, $failed);

// TEST 14: PDF Streaming, CSV Downloads, HTMX Swaps, QR Upload Guards & Quota Paywalls
runWebTest("Web PDF Streaming, CSV Downloads, HTMX Swaps, QR Upload Guards & Quota Paywalls", function () {
    $db = \App\Core\Database::getInstance();
    $expectRedirect = static function (callable $fn, string $label): string {
        try {
            $fn();
        } catch (\App\Core\HttpResponseException $e) {
            return (string)($e->data['redirect'] ?? '');
        }
        throw new \Exception("Expected redirect for {$label}");
    };

    Auth::resetApiState();
    $_SESSION['tenant'] = [
        'id' => 1,
        'business_name' => 'Krishna Pure Milk Dairy',
        'owner_name' => 'Ramesh Patel',
        'phone' => '9876543210',
        'status' => 'active',
        'role' => 'admin',
        'is_owner' => true,
    ];

    // 1. CustomerController sampleCsv & exportCsv & legacy store fallback
    $custCtrl = new CustomerController();
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = [];
    ob_start();
    $custCtrl->sampleCsv(new Request());
    $sCsv = ob_get_clean();
    ob_start();
    $custCtrl->exportCsv(new Request());
    $eCsv = ob_get_clean();
    if (!str_contains($sCsv, 'Aarav Sharma') || !str_contains($eCsv, 'Phone')) {
        throw new \Exception("Web CSV sample/export invalid");
    }

    // Legacy store fallback + delete
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['name' => 'Web Legacy Store', 'phone' => '9111177777', 'default_quantity' => 1.5, 'rate_per_unit' => 60];
    $expectRedirect(fn() => $custCtrl->store(new Request()), 'legacy store');
    $legCust = $db->fetchOne("SELECT id FROM customers WHERE tenant_id = 1 AND phone = '9111177777'");
    if ($legCust) {
        $db->execute("DELETE FROM customer_subscriptions WHERE customer_id = ?", [(int)$legCust['id']]);
        $db->execute("DELETE FROM customers WHERE id = ?", [(int)$legCust['id']]);
    }

    // 2. DeliveryController HTMX toggle & editQuantity
    $delCtrl = new DeliveryController();
    $cust1 = $db->fetchOne("SELECT id FROM customers WHERE tenant_id = 1 AND status = 'active' LIMIT 1");
    $c1Id = (int)$cust1['id'];
    $_SERVER['HTTP_HX_REQUEST'] = 'true';
    $_POST = ['customer_id' => $c1Id, 'date' => '2026-01-17', 'shift' => 'morning', 'status' => 'delivered', 'quantity' => 2.0];
    ob_start();
    $delCtrl->toggle(new Request());
    $htmxToggle = ob_get_clean();
    $_POST = ['customer_id' => $c1Id, 'date' => '2026-01-17', 'shift' => 'morning', 'quantity' => 2.5];
    ob_start();
    $delCtrl->editQuantity(new Request());
    $htmxEdit = ob_get_clean();
    unset($_SERVER['HTTP_HX_REQUEST']);
    $db->execute("DELETE FROM daily_deliveries WHERE tenant_id = 1 AND customer_id = ? AND delivery_date = '2026-01-17'", [$c1Id]);
    if ($htmxToggle === '' || $htmxEdit === '') {
        throw new \Exception("DeliveryController HTMX partials empty");
    }

    // 3. InvoiceController downloadPdf (a4, thermal80, thermal58) & publicPdf (valid + invalid) & 404 Response::error
    $invCtrl = new InvoiceController();
    $invRow = $db->fetchOne("SELECT id, tenant_id FROM invoices WHERE tenant_id = 1 LIMIT 1");
    $invId = (int)$invRow['id'];
    $invTid = (int)$invRow['tenant_id'];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    foreach (['a4', 'thermal80', 'thermal58'] as $t) {
        $_GET = ['type' => $t];
        ob_start();
        try { $invCtrl->downloadPdf(new Request(), ['id' => $invId]); } catch (\App\Core\HttpResponseException) {}
        $pdfOut = ob_get_clean();
        if (!str_starts_with($pdfOut, '%PDF-')) {
            throw new \Exception("downloadPdf {$t} did not emit PDF");
        }
    }
    $validTok = \App\Services\WhatsAppService::generateInvoiceToken($invId, $invTid);
    $_GET = ['token' => $validTok];
    ob_start();
    try { $invCtrl->publicPdf(new Request(), ['id' => $invId]); } catch (\App\Core\HttpResponseException) {}
    $pubPdf = ob_get_clean();
    if (!str_starts_with($pubPdf, '%PDF-')) {
        throw new \Exception("publicPdf did not emit PDF");
    }
    $_GET = ['token' => 'bad_token'];
    ob_start();
    try { $invCtrl->publicPdf(new Request(), ['id' => $invId]); } catch (\App\Core\HttpResponseException) {}
    ob_end_clean();
    ob_start();
    try { $invCtrl->printA4(new Request(), ['id' => 9999999]); } catch (\App\Core\HttpResponseException) {}
    ob_end_clean();
    ob_start();
    try { $invCtrl->printThermal(new Request(), ['id' => 9999999]); } catch (\App\Core\HttpResponseException) {}
    ob_end_clean();

    // 4. SettingsController subscriptionInvoicePdf, publicSubscriptionInvoicePdf, QR upload validation
    $setCtrl = new SettingsController();
    $subInv = $db->fetchOne("SELECT id, tenant_id FROM subscription_invoices WHERE tenant_id = 1 ORDER BY id DESC LIMIT 1");
    if ($subInv) {
        $sId = (int)$subInv['id'];
        $sTid = (int)$subInv['tenant_id'];
        ob_start();
        try { $setCtrl->subscriptionInvoicePdf(new Request(), ['id' => $sId]); } catch (\App\Core\HttpResponseException) {}
        $sPdf = ob_get_clean();
        if (!str_starts_with($sPdf, '%PDF-')) {
            throw new \Exception("subscriptionInvoicePdf did not emit PDF");
        }
        $sTok = \App\Services\SubscriptionInvoiceService::generateToken($sId, $sTid);
        $_GET = ['token' => $sTok];
        ob_start();
        try { $setCtrl->publicSubscriptionInvoicePdf(new Request(), ['id' => $sId]); } catch (\App\Core\HttpResponseException) {}
        $pSubPdf = ob_get_clean();
        if (!str_starts_with($pSubPdf, '%PDF-')) {
            throw new \Exception("publicSubscriptionInvoicePdf did not emit PDF");
        }

        // SuperAdminController::subscriptionInvoicePdf
        $_SESSION['admin'] = ['id' => 1, 'name' => 'Super Admin', 'email' => 'admin@doodhbee.com'];
        $admCtrl = new SuperAdminController();
        ob_start();
        try { $admCtrl->subscriptionInvoicePdf(new Request(), ['id' => $sId]); } catch (\App\Core\HttpResponseException) {}
        $admPdf = ob_get_clean();
        if (!str_starts_with($admPdf, '%PDF-')) {
            throw new \Exception("SuperAdmin subscriptionInvoicePdf did not emit PDF");
        }
        $expectRedirect(fn() => $admCtrl->subscriptionInvoicePdf(new Request(), ['id' => 9999999]), 'admin subInvPdf 404');
    }
    $expectRedirect(fn() => $setCtrl->subscriptionInvoicePdf(new Request(), ['id' => 9999999]), 'settings subInvPdf 404');

    // QR upload size > 2MB, invalid format, and valid PNG upload (exercises finfo + dest path)
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['tax_enabled' => 1, 'tax_label' => 'GST', 'tax_percentage' => 5];
    $tmpTxt = tempnam(sys_get_temp_dir(), 'bad_qr_');
    file_put_contents($tmpTxt, 'not an image');
    $_FILES = ['upi_qr_file' => ['tmp_name' => $tmpTxt, 'error' => UPLOAD_ERR_OK, 'size' => 3 * 1024 * 1024, 'name' => 'big.png']];
    $expectRedirect(fn() => $setCtrl->updateTaxes(new Request()), 'QR size > 2MB');
    $_FILES = ['upi_qr_file' => ['tmp_name' => $tmpTxt, 'error' => UPLOAD_ERR_OK, 'size' => 100, 'name' => 'bad.txt']];
    $expectRedirect(fn() => $setCtrl->updateTaxes(new Request()), 'QR invalid mime');
    $tmpPng = tempnam(sys_get_temp_dir(), 'ok_qr_');
    file_put_contents($tmpPng, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    $_FILES = ['upi_qr_file' => ['tmp_name' => $tmpPng, 'error' => UPLOAD_ERR_OK, 'size' => 68, 'name' => 'ok.png']];
    $expectRedirect(fn() => $setCtrl->updateTaxes(new Request()), 'QR valid png');
    @unlink($tmpTxt);
    @unlink($tmpPng);
    $_FILES = [];

    // CustomerController::importCsv with >5 skip_reasons, update_existing, 422 header error, and non-AJAX saveMilkCard error
    $badImp = tempnam(sys_get_temp_dir(), 'web_badimp_');
    file_put_contents($badImp, "ColA,ColB\n1,2\n");
    $_FILES = ['csv_file' => ['tmp_name' => $badImp, 'error' => UPLOAD_ERR_OK, 'size' => 14, 'name' => 'bad.csv']];
    $expectRedirect(fn() => $custCtrl->importCsv(new Request()), 'importCsv bad header');
    $skipCsv = "Name,Phone,Address,Route,Cow Qty (L),Cow Rate,Cow Shift,Status\n"
        . ",98001,A,R,1,60,m,active\n,98002,A,R,1,60,m,active\n,98003,A,R,1,60,m,active\n"
        . ",98004,A,R,1,60,m,active\n,98005,A,R,1,60,m,active\n,98006,A,R,1,60,m,active\n"
        . "Aarav Sharma,7709324816,Flat 101,Green Valley Route,2.0,65,both,active\n";
    file_put_contents($badImp, $skipCsv);
    $_POST = ['update_existing' => '1'];
    $expectRedirect(fn() => $custCtrl->importCsv(new Request()), 'importCsv >5 skips + update');
    @unlink($badImp);
    $_FILES = [];
    $_POST = [];
    $expectRedirect(fn() => $custCtrl->saveMilkCard(new Request(), ['id' => 9999999]), 'saveMilkCard 404 redirect');

    // InvoiceController::ensureBreakdownMatrix with invoice having no calendar_matrix in breakdown_json
    $db->execute("INSERT INTO invoices (tenant_id, customer_id, billing_month, billing_year, total_units, milk_subtotal, additional_charges_total, tax_amount, previous_balance, final_amount, payment_status, breakdown_json) VALUES (1, ?, 2, 2024, 1, 60, 0, 0, 0, 60, 'unpaid', '{}')", [$c1Id]);
    $noMatInvId = (int)$db->lastInsertId();
    try {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        $invCtrl->show(new Request(), ['id' => $noMatInvId]);
        ob_end_clean();
    } finally {
        $db->execute("DELETE FROM invoices WHERE id = ?", [$noMatInvId]);
    }
    // SettingsController upgradeQuota invalid plan_id error flash
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['plan_id' => 9999999, 'billing_cycle' => 'monthly'];
    $expectRedirect(fn() => $setCtrl->upgradeQuota(new Request()), 'upgradeQuota invalid plan');

    // AuthController::login as delivery rider -> redirects to /deliveries
    $rt1 = $db->fetchOne("SELECT id FROM routes WHERE tenant_id = 1 LIMIT 1");
    $webRider = (new \App\Services\StaffService())->createStaff(1, 'Web Rider Auth', '9111155555', 'pass1234', (int)$rt1['id'], 'delivery');
    try {
        Auth::resetApiState();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['login' => '9111155555', 'password' => 'pass1234'];
        $prevErr = error_reporting(0);
        try {
            $redirRider = $expectRedirect(fn() => (new AuthController())->login(new Request()), 'rider login');
        } finally {
            error_reporting($prevErr);
        }
        if (!str_contains($redirRider, '/deliveries')) {
            throw new \Exception("Rider login should redirect to /deliveries, got {$redirRider}");
        }
    } finally {
        $db->execute("DELETE FROM api_tokens WHERE user_id = ?", [(int)$webRider['id']]);
        $db->execute("DELETE FROM tenant_users WHERE id = ?", [(int)$webRider['id']]);
    }
    Auth::resetApiState();
    $_SESSION['tenant'] = ['id' => 1, 'business_name' => 'Krishna Pure Milk Dairy', 'owner_name' => 'Ramesh Patel', 'phone' => '9876543210', 'status' => 'active', 'role' => 'admin', 'is_owner' => true];

    // InvoiceController recordPayment (customer_id=0 fallback, no redirect_to) + AJAX whatsappSingle & whatsappSendNow
    $payInv = $db->fetchOne("SELECT id, final_amount FROM invoices WHERE tenant_id = 1 AND payment_status != 'paid' LIMIT 1");
    if ($payInv) {
        $pInvId = (int)$payInv['id'];
        $_POST = ['customer_id' => 0, 'amount' => 1.00, 'payment_date' => date('Y-m-d'), 'payment_method' => 'cash', 'notes' => 'Web AutoCust'];
        $expectRedirect(fn() => $invCtrl->recordPayment(new Request(), ['id' => $pInvId]), 'recordPayment auto customer');
        $pDel = $db->fetchOne("SELECT id FROM payments WHERE invoice_id = ? AND notes = 'Web AutoCust' ORDER BY id DESC LIMIT 1", [$pInvId]);
        if ($pDel) {
            $expectRedirect(fn() => $invCtrl->deletePayment(new Request(), ['id' => $pInvId, 'payment_id' => (int)$pDel['id']]), 'deletePayment auto');
        }
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        ob_start();
        try { $invCtrl->whatsappSingle(new Request(), ['id' => $pInvId]); } catch (\App\Core\HttpResponseException) {}
        ob_end_clean();
        ob_start();
        try { $invCtrl->whatsappSendNow(new Request(), ['id' => $pInvId]); } catch (\App\Core\HttpResponseException) {}
        ob_end_clean();
        unset($_SERVER['HTTP_X_REQUESTED_WITH']);
        $db->execute("DELETE FROM whatsapp_messages WHERE tenant_id = 1 AND invoice_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 1 MINUTE)", [$pInvId]);
    }

    // CustomerController update validation error (name empty with valid subscriptions)
    $_POST = ['name' => '', 'phone' => '9822011111', 'subscriptions' => [1 => ['is_active' => 1, 'quantity' => 1.0]]];
    $expectRedirect(fn() => $custCtrl->update(new Request(), ['id' => $c1Id]), 'cust update validation err');

    // AuthController registerView while logged in + demoSwitch disabled demo mode
    $authCtrl = new AuthController();
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $prevDemo = $_ENV['ALLOW_DEMO_MODE'] ?? null;
    $_ENV['ALLOW_DEMO_MODE'] = 'false';
    $expectRedirect(fn() => $authCtrl->demoSwitch(new Request(), ['role' => 'tenant1']), 'demo disabled');
    if ($prevDemo !== null) $_ENV['ALLOW_DEMO_MODE'] = $prevDemo; else unset($_ENV['ALLOW_DEMO_MODE']);
    $prevErr = error_reporting(0);
    ob_start();
    $authCtrl->registerView(new Request());
    ob_end_clean();
    error_reporting($prevErr);
    Auth::resetApiState();
    $_SESSION['tenant'] = ['id' => 1, 'business_name' => 'Krishna Pure Milk Dairy', 'owner_name' => 'Ramesh Patel', 'phone' => '9876543210', 'status' => 'active', 'role' => 'admin', 'is_owner' => true];

    // 5. Free-tier quota paywall redirects on CustomerController::createView, store, update + SettingsController::upgradeQuota
    $freeReg = \App\Core\ApiClient::post('/api/auth/register', [
        'business_name' => 'Web Paywall Dairy',
        'owner_name' => 'Pay Owner',
        'phone' => '9111166666',
        'email' => 'web_paywall_' . time() . '@test.local',
        'password' => 'secret123',
    ]);
    $pwTid = (int)$freeReg['data']['tenant']['id'];
    try {
        $rt = $db->fetchOne("SELECT id FROM routes WHERE tenant_id = ? LIMIT 1", [$pwTid]);
        $freeLimit = (new \App\Services\QuotaService())->getFreeCustomerLimit();
        for ($i = 1; $i <= $freeLimit; $i++) {
            $db->execute("INSERT INTO customers (tenant_id, route_id, name, phone, milk_types, status) VALUES (?, ?, ?, ?, 'cow', 'active')", [$pwTid, (int)$rt['id'], "PW {$i}", "911116660{$i}"]);
        }
        $db->execute("INSERT INTO customers (tenant_id, route_id, name, phone, milk_types, status) VALUES (?, ?, 'PW Inact', '9111166699', 'cow', 'inactive')", [$pwTid, (int)$rt['id']]);
        $pwInact = (int)$db->lastInsertId();

        Auth::resetApiState();
        $_SESSION['tenant'] = ['id' => $pwTid, 'business_name' => 'Web Paywall Dairy', 'owner_name' => 'Pay Owner', 'phone' => '9111166666', 'status' => 'active', 'role' => 'admin', 'is_owner' => true];
        $expectRedirect(fn() => $custCtrl->createView(new Request()), 'paywall createView');
        $_POST = ['name' => 'Over', 'phone' => '9111166677', 'default_quantity' => 1.0];
        $expectRedirect(fn() => $custCtrl->store(new Request()), 'paywall store');
        $_POST = ['name' => 'PW Inact', 'phone' => '9111166699', 'status' => 'active', 'subscriptions' => [1 => ['is_active' => 1, 'quantity' => 1.0]]];
        $expectRedirect(fn() => $custCtrl->update(new Request(), ['id' => $pwInact]), 'paywall update');

        $starter = $db->fetchOne("SELECT id FROM subscription_plans WHERE code = 'starter' LIMIT 1");
        if ($starter) {
            // Also test CustomerController::importCsv 403 quota redirect BEFORE upgrading!
            $pwCsvTmp = tempnam(sys_get_temp_dir(), 'pw_csv_');
            file_put_contents($pwCsvTmp, "Name,Phone,Address,Route,Cow Qty (L),Cow Rate,Cow Shift,Status\nOver,9111166655,Addr,Main Route,1,60,morning,active\n");
            $_FILES = ['csv_file' => ['tmp_name' => $pwCsvTmp, 'error' => UPLOAD_ERR_OK, 'size' => 100, 'name' => 'pw.csv']];
            $expectRedirect(fn() => $custCtrl->importCsv(new Request()), 'paywall importCsv');
            @unlink($pwCsvTmp);
            $_FILES = [];

            // SuperAdminController::adjustQuota with plan_id on temp tenant
            $_SESSION['admin'] = ['id' => 1, 'name' => 'Super Admin', 'email' => 'admin@doodhbee.com'];
            $_POST = ['plan_id' => (int)$starter['id'], 'billing_cycle' => 'monthly'];
            $expectRedirect(fn() => (new SuperAdminController())->adjustQuota(new Request(), ['id' => $pwTid]), 'admin adjustQuota plan_id');

            $_POST = ['plan_id' => (int)$starter['id'], 'billing_cycle' => 'monthly'];
            $expectRedirect(fn() => $setCtrl->upgradeQuota(new Request()), 'upgradeQuota plan');
        }
    } finally {
        $db->execute("DELETE FROM customers WHERE tenant_id = ?", [$pwTid]);
        $db->execute("DELETE FROM subscription_invoices WHERE tenant_id = ?", [$pwTid]);
        $db->execute("DELETE FROM api_tokens WHERE tenant_id = ?", [$pwTid]);
        $db->execute("DELETE FROM tenant_subscriptions WHERE tenant_id = ?", [$pwTid]);
        $db->execute("DELETE FROM tenant_settings WHERE tenant_id = ?", [$pwTid]);
        $db->execute("DELETE FROM products WHERE tenant_id = ?", [$pwTid]);
        $db->execute("DELETE FROM routes WHERE tenant_id = ?", [$pwTid]);
        $db->execute("DELETE FROM tenants WHERE id = ?", [$pwTid]);
    }

    // Restore Tenant 1 session
    Auth::resetApiState();
    $_SESSION['tenant'] = ['id' => 1, 'business_name' => 'Krishna Pure Milk Dairy', 'owner_name' => 'Ramesh Patel', 'phone' => '9876543210', 'status' => 'active', 'role' => 'admin', 'is_owner' => true];
}, $passed, $failed);

// TEST 15: Web Forgot/Reset Password & Settings Change Password
runWebTest("AuthController & SettingsController: Forgot/Reset Password & Change Password", function () {
    $db = \App\Core\Database::getInstance();
    $authCtrl = new AuthController();
    $setCtrl = new SettingsController();

    $expectRedirect = static function (callable $fn, string $label): string {
        try {
            $fn();
        } catch (\App\Core\HttpResponseException $e) {
            return (string)($e->data['redirect'] ?? '');
        }
        throw new \Exception("Expected redirect for {$label}");
    };

    $email = 'web_pw_test_' . time() . '@test.local';
    $phone = '9555544332';
    $regRes = \App\Core\ApiClient::post('/api/auth/register', [
        'business_name' => 'Web PW Dairy',
        'owner_name' => 'PW Owner',
        'phone' => $phone,
        'email' => $email,
        'password' => 'WebPass@111',
    ]);
    $tid = (int)($regRes['data']['tenant']['id'] ?? 0);
    if ($tid <= 0) {
        throw new \Exception("Failed to create temp tenant for Web password test");
    }

    try {
        Auth::resetApiState();
        $_SESSION['tenant'] = [
            'id' => $tid,
            'business_name' => 'Web PW Dairy',
            'owner_name' => 'PW Owner',
            'phone' => $phone,
            'email' => $email,
            'status' => 'active',
            'role' => 'admin',
            'is_owner' => true,
        ];

        // Change password via SettingsController
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'current_password' => 'WebPass@111',
            'new_password' => 'WebPass@222',
            'confirm_password' => 'WebPass@222',
        ];
        $rChg = $expectRedirect(fn() => $setCtrl->changePassword(new Request()), 'settings changePassword');
        if (!str_contains($rChg, '/settings')) {
            throw new \Exception("Expected redirect to /settings after changePassword");
        }

        // Forgot/Reset password views & actions
        Auth::resetApiState();
        unset($_SESSION['tenant']);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        $authCtrl->forgotPasswordView(new Request());
        $fpHtml = ob_get_clean();
        $_GET = ['email' => $email];
        ob_start();
        $authCtrl->resetPasswordView(new Request());
        $rpHtml = ob_get_clean();
        if (!str_contains($fpHtml, 'Forgot Password') || !str_contains($rpHtml, 'Reset Password')) {
            throw new \Exception("Forgot/Reset password views failed to render");
        }

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['email' => $email];
        $expectRedirect(fn() => $authCtrl->forgotPassword(new Request()), 'forgotPassword post');

        $prt = $db->fetchOne("SELECT id FROM password_reset_tokens WHERE user_type = 'tenant' AND user_id = ? AND used_at IS NULL ORDER BY id DESC LIMIT 1", [$tid]);
        if (!$prt) {
            throw new \Exception("Missing reset token row after web forgotPassword");
        }
        $db->execute("UPDATE password_reset_tokens SET code_hash = ? WHERE id = ?", [hash('sha256', '778899'), (int)$prt['id']]);

        $_POST = [
            'email' => $email,
            'code' => '778899',
            'new_password' => 'WebPass@333',
            'confirm_password' => 'WebPass@333',
        ];
        $rReset = $expectRedirect(fn() => $authCtrl->resetPassword(new Request()), 'resetPassword post');
        if (!str_contains($rReset, '/login')) {
            throw new \Exception("Expected redirect to /login after resetPassword");
        }

        // Login with new password
        $_POST = ['login' => $phone, 'password' => 'WebPass@333'];
        $prevErr = error_reporting(0);
        try {
            $rLogin = $expectRedirect(fn() => $authCtrl->login(new Request()), 'login after reset');
        } finally {
            error_reporting($prevErr);
        }
        if (!Auth::isTenant()) {
            throw new \Exception("Tenant could not log in after web resetPassword");
        }
    } finally {
        $db->execute("DELETE FROM password_reset_tokens WHERE user_type = 'tenant' AND user_id = ?", [$tid]);
        $db->execute("DELETE FROM api_tokens WHERE tenant_id = ?", [$tid]);
        $db->execute("DELETE FROM tenant_subscriptions WHERE tenant_id = ?", [$tid]);
        $db->execute("DELETE FROM tenant_settings WHERE tenant_id = ?", [$tid]);
        $db->execute("DELETE FROM products WHERE tenant_id = ?", [$tid]);
        $db->execute("DELETE FROM routes WHERE tenant_id = ?", [$tid]);
        $db->execute("DELETE FROM tenants WHERE id = ?", [$tid]);
        Auth::resetApiState();
        $_SESSION['tenant'] = ['id' => 1, 'business_name' => 'Krishna Pure Milk Dairy', 'owner_name' => 'Ramesh Patel', 'phone' => '9876543210', 'status' => 'active', 'role' => 'admin', 'is_owner' => true];
    }
}, $passed, $failed);

echo "\n========================================================\n";
echo "   INTEGRATION TEST RESULTS: {$passed} PASSED, {$failed} FAILED\n";
Auth::startSession();

echo "========================================================\n";

if ($failed > 0) {
    exit(1);
}
