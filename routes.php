<?php
declare(strict_types=1);

use App\Controllers\AuthController;
use App\Controllers\CustomerController;
use App\Controllers\DashboardController;
use App\Controllers\DeliveryController;
use App\Controllers\InvoiceController;
use App\Controllers\SettingsController;
use App\Controllers\SuperAdminController;
use App\Core\Router;

return function (Router $router): void {
    // 0. System Health Check Endpoint
    $router->get('/health', function (\App\Core\Request $request) {
        $status = 'healthy';
        $dbStatus = 'disconnected';
        $error = null;

        try {
            $db = \App\Core\Database::getInstance();
            $db->fetchOne("SELECT 1");
            $dbStatus = 'connected';
        } catch (\Throwable $e) {
            $status = 'unhealthy';
            $error = $e->getMessage();
        }

        $statusCode = ($status === 'healthy') ? 200 : 503;
        $warnings = [];
        if (\App\Core\Env::isProduction() && isDemoMode()) {
            $warnings[] = 'CRITICAL: ALLOW_DEMO_MODE is active in production environment! Set ALLOW_DEMO_MODE=false.';
        }

        \App\Core\Response::json([
            'status' => $status,
            'timestamp' => date('c'),
            'app' => 'DoodhBee SaaS',
            'environment' => \App\Core\Env::get('APP_ENV', 'production'),
            'php' => PHP_VERSION,
            'database' => [
                'status' => $dbStatus,
                'name' => \App\Core\Env::get('DB_DATABASE', 'doodhbee'),
            ],
            'storage' => [
                'logs' => is_writable(__DIR__ . '/storage/logs') ? 'writable' : 'read-only',
                'uploads' => is_writable(__DIR__ . '/public/uploads') ? 'writable' : 'read-only',
            ],
            'security' => [
                'env_protected' => file_exists(__DIR__ . '/.env.php'),
                'rate_limiting' => 'active',
                'demo_mode_allowed' => isDemoMode(),
            ],
            'warnings' => $warnings,
            'error' => $error,
        ], $statusCode);
    });

    // 1. Auth & Public Pages
    $router->get('/privacy-policy', function () {
        \App\Core\View::render('legal/privacy_policy', [
            'title' => 'Privacy Policy - DoodhBee',
        ], null);
    });
    $router->get('/whatsapp/embedded-signup-bridge', [SettingsController::class, 'embeddedSignupBridge']);
    $router->get('/login', [AuthController::class, 'loginView']);
    $router->post('/login', [AuthController::class, 'login']);
    $router->get('/register', [AuthController::class, 'registerView']);
    $router->post('/register', [AuthController::class, 'register']);
    $router->get('/forgot-password', [AuthController::class, 'forgotPasswordView']);
    $router->post('/forgot-password', [AuthController::class, 'forgotPassword']);
    $router->get('/reset-password', [AuthController::class, 'resetPasswordView']);
    $router->post('/reset-password', [AuthController::class, 'resetPassword']);
    $router->get('/logout', [AuthController::class, 'logout']);
    if (isDemoMode()) {
        $router->get('/demo/{role}', [AuthController::class, 'demoSwitch']);
    }

    // Admin Auth
    $router->get('/admin/login', [AuthController::class, 'adminLoginView']);
    $router->post('/admin/login', [AuthController::class, 'adminLogin']);

    // 2. Tenant Dashboard
    $router->get('/', [DashboardController::class, 'index'], ['tenant']);

    // 3. Module 1: Daily Delivery Tracker (Core Anti-Error Engine)
    $router->get('/deliveries', [DeliveryController::class, 'index'], ['tenant']);
    $router->post('/deliveries/toggle', [DeliveryController::class, 'toggle'], ['tenant']);
    $router->post('/deliveries/edit-quantity', [DeliveryController::class, 'editQuantity'], ['tenant']);
    $router->post('/deliveries/bulk-deliver', [DeliveryController::class, 'markAllDelivered'], ['tenant']);
    $router->post('/deliveries/month-fill', [DeliveryController::class, 'monthFill'], ['tenant']);
    $router->get('/deliveries/stats-json', [DeliveryController::class, 'getStatsJson'], ['tenant']);

    // 4. Customers & Vacation Management (Quota Guarded)
    $router->get('/customers', [CustomerController::class, 'index'], ['tenant']);
    $router->get('/customers/create', [CustomerController::class, 'createView'], ['tenant']);
    $router->get('/customers/export', [CustomerController::class, 'exportCsv'], ['tenant']);
    $router->get('/customers/sample-csv', [CustomerController::class, 'sampleCsv'], ['tenant']);
    $router->post('/customers/import', [CustomerController::class, 'importCsv'], ['tenant']);
    $router->post('/customers', [CustomerController::class, 'store'], ['tenant']);
    $router->get('/customers/{id}/edit', [CustomerController::class, 'editView'], ['tenant']);
    $router->post('/customers/{id}', [CustomerController::class, 'update'], ['tenant']);
    $router->post('/customers/{id}/delete', [CustomerController::class, 'delete'], ['tenant']);
    $router->get('/customers/{id}/milk-card', [CustomerController::class, 'milkCardView'], ['tenant']);
    $router->post('/customers/{id}/milk-card', [CustomerController::class, 'saveMilkCard'], ['tenant']);
    $router->get('/customers/{id}/ledger', [CustomerController::class, 'ledgerView'], ['tenant']);
    $router->post('/customers/{id}/payment', [CustomerController::class, 'recordPayment'], ['tenant']);
    $router->post('/customers/{id}/payment/{payment_id}/delete', [CustomerController::class, 'deletePayment'], ['tenant']);
    $router->post('/customers/{id}/leaves', [CustomerController::class, 'addLeave'], ['tenant']);
    $router->post('/customers/{id}/leaves/{leave_id}/delete', [CustomerController::class, 'deleteLeave'], ['tenant']);

    // 5. Module 2: Billing & Invoicing Engine
    $router->get('/invoices', [InvoiceController::class, 'index'], ['tenant']);
    $router->post('/invoices/generate-batch', [InvoiceController::class, 'generateBatch'], ['tenant']);
    $router->post('/invoices/generate-single', [InvoiceController::class, 'generateSingle'], ['tenant']);
    $router->get('/invoices/{id}', [InvoiceController::class, 'show'], ['tenant']);
    $router->get('/invoices/{id}/a4', [InvoiceController::class, 'printA4'], ['tenant']);
    $router->get('/invoices/{id}/thermal', [InvoiceController::class, 'printThermal'], ['tenant']);
    $router->get('/invoices/{id}/pdf', [InvoiceController::class, 'downloadPdf'], ['tenant']);
    $router->post('/invoices/{id}/payment', [InvoiceController::class, 'recordPayment'], ['tenant']);
    $router->post('/invoices/{id}/payment/{payment_id}/delete', [InvoiceController::class, 'deletePayment'], ['tenant']);
    $router->get('/invoices/{id}/whatsapp', [InvoiceController::class, 'whatsappSingle'], ['tenant']);
    $router->post('/invoices/{id}/whatsapp-send', [InvoiceController::class, 'whatsappSendNow'], ['tenant']);
    $router->post('/invoices/whatsapp/bulk-queue', [InvoiceController::class, 'whatsappBulkQueue'], ['tenant']);
    $router->post('/invoices/whatsapp/retry/{id}', [InvoiceController::class, 'whatsappRetry'], ['tenant']);
    $router->get('/bill/{id}/pdf', [InvoiceController::class, 'publicPdf']);

    // 6. Settings, Taxes, Surcharges & Subscription
    $router->get('/settings', [SettingsController::class, 'index'], ['tenant']);
    $router->post('/settings/profile', [SettingsController::class, 'updateProfile'], ['tenant']);
    $router->post('/settings/password', [SettingsController::class, 'changePassword'], ['tenant']);
    $router->post('/settings/taxes', [SettingsController::class, 'updateTaxes'], ['tenant']);
    $router->post('/settings/whatsapp', [SettingsController::class, 'updateWhatsApp'], ['tenant']);
    $router->post('/settings/whatsapp/meta-connect', [SettingsController::class, 'metaConnect'], ['tenant']);
    $router->post('/settings/whatsapp/meta-sync', [SettingsController::class, 'metaSync'], ['tenant']);
    $router->post('/settings/whatsapp/meta-template', [SettingsController::class, 'metaTemplate'], ['tenant']);
    $router->post('/settings/whatsapp/meta-disconnect', [SettingsController::class, 'metaDisconnect'], ['tenant']);
    $router->post('/settings/whatsapp/test', [SettingsController::class, 'testWhatsApp'], ['tenant']);
    $router->post('/settings/products', [SettingsController::class, 'addProduct'], ['tenant']);
    $router->post('/settings/products/{id}/toggle', [SettingsController::class, 'toggleProduct'], ['tenant']);
    $router->post('/settings/products/{id}/delete', [SettingsController::class, 'deleteProduct'], ['tenant']);
    $router->post('/settings/charges', [SettingsController::class, 'addCharge'], ['tenant']);
    $router->post('/settings/charges/{id}/toggle', [SettingsController::class, 'toggleCharge'], ['tenant']);
    $router->post('/settings/charges/{id}/delete', [SettingsController::class, 'deleteCharge'], ['tenant']);
    $router->post('/settings/routes', [SettingsController::class, 'addRoute'], ['tenant']);
    $router->post('/settings/routes/{id}/toggle', [SettingsController::class, 'toggleRoute'], ['tenant']);
    $router->post('/settings/routes/{id}/delete', [SettingsController::class, 'deleteRoute'], ['tenant']);
    $router->post('/settings/staff', [SettingsController::class, 'addStaff'], ['tenant']);
    $router->post('/settings/staff/{id}/toggle', [SettingsController::class, 'toggleStaff'], ['tenant']);
    $router->post('/settings/staff/{id}/delete', [SettingsController::class, 'deleteStaff'], ['tenant']);
    $router->get('/subscription', [SettingsController::class, 'subscriptionView'], ['tenant']);
    $router->post('/subscription/upgrade', [SettingsController::class, 'upgradeQuota'], ['tenant']);
    $router->post('/subscription/razorpay/order', [SettingsController::class, 'createRazorpayOrder'], ['tenant']);
    $router->post('/subscription/razorpay/verify', [SettingsController::class, 'verifyRazorpayPayment'], ['tenant']);
    $router->get('/subscription/invoices/{id}', [SettingsController::class, 'subscriptionInvoiceView'], ['tenant']);
    $router->get('/subscription/invoices/{id}/pdf', [SettingsController::class, 'subscriptionInvoicePdf'], ['tenant']);
    $router->post('/subscription/invoices/{id}/resend', [SettingsController::class, 'resendSubscriptionInvoice'], ['tenant']);
    $router->get('/subscription-invoice/{id}/pdf', [SettingsController::class, 'publicSubscriptionInvoicePdf']);

    // 7. Super Admin SaaS Platform Governance
    $router->get('/admin', [SuperAdminController::class, 'index'], ['admin']);
    $router->post('/admin/settings', [SuperAdminController::class, 'updateSettings'], ['admin']);
    $router->post('/admin/plans', [SuperAdminController::class, 'savePlan'], ['admin']);
    $router->post('/admin/plans/{id}', [SuperAdminController::class, 'savePlan'], ['admin']);
    $router->post('/admin/plans/{id}/toggle', [SuperAdminController::class, 'togglePlan'], ['admin']);
    $router->post('/admin/tenants/{id}/toggle-status', [SuperAdminController::class, 'toggleTenantStatus'], ['admin']);
    $router->post('/admin/tenants/{id}/quota', [SuperAdminController::class, 'adjustQuota'], ['admin']);
    $router->get('/admin/subscription-invoices/{id}/pdf', [SuperAdminController::class, 'subscriptionInvoicePdf'], ['admin']);

    // 8. REST API Endpoints (Mobile & Headless)
    $apiRoutes = require __DIR__ . '/routes_api.php';
    $apiRoutes($router);
};
