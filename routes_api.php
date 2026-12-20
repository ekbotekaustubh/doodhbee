<?php
declare(strict_types=1);

use App\Controllers\Api\AdminApiController;
use App\Controllers\Api\ApiDocsController;
use App\Controllers\Api\AuthApiController;
use App\Controllers\Api\CustomerApiController;
use App\Controllers\Api\DashboardApiController;
use App\Controllers\Api\DeliveryApiController;
use App\Controllers\Api\InvoiceApiController;
use App\Controllers\Api\LeaveApiController;
use App\Controllers\Api\PaymentApiController;
use App\Controllers\Api\ProductApiController;
use App\Controllers\Api\RouteApiController;
use App\Controllers\Api\SettingsApiController;
use App\Controllers\Api\StaffApiController;
use App\Controllers\Api\SubscriptionApiController;
use App\Controllers\Api\WebhookApiController;
use App\Core\Router;

return function (Router $router): void {
    // 0. API Health Check
    $router->get('/api/health', function (\App\Core\Request $request) {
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

    // 0b. API Documentation (Interactive Swagger UI & OpenAPI 3.0 Spec)
    $router->get('/api/docs', [ApiDocsController::class, 'ui']);
    $router->get('/api/docs/openapi.json', [ApiDocsController::class, 'spec']);

    // 1. Authentication
    $router->post('/api/auth/login', [AuthApiController::class, 'login']);
    $router->post('/api/auth/register', [AuthApiController::class, 'register']);
    $router->post('/api/auth/forgot-password', [AuthApiController::class, 'forgotPassword']);
    $router->post('/api/auth/reset-password', [AuthApiController::class, 'resetPassword']);
    $router->post('/api/auth/change-password', [AuthApiController::class, 'changePassword'], ['api.tenant']);
    $router->get('/api/auth/me', [AuthApiController::class, 'me'], ['api.tenant']);
    $router->post('/api/auth/logout', [AuthApiController::class, 'logout'], ['api.tenant']);
    $router->post('/api/admin/auth/login', [AuthApiController::class, 'adminLogin']);

    // 2. Dashboard KPIs
    $router->get('/api/dashboard/stats', [DashboardApiController::class, 'stats'], ['api.tenant']);

    // 3. Products
    $router->get('/api/products', [ProductApiController::class, 'index'], ['api.tenant']);
    $router->post('/api/products', [ProductApiController::class, 'store'], ['api.tenant']);
    $router->get('/api/products/{id}', [ProductApiController::class, 'show'], ['api.tenant']);
    $router->put('/api/products/{id}', [ProductApiController::class, 'update'], ['api.tenant']);
    $router->post('/api/products/{id}', [ProductApiController::class, 'update'], ['api.tenant']);
    $router->post('/api/products/{id}/toggle', [ProductApiController::class, 'toggle'], ['api.tenant']);
    $router->delete('/api/products/{id}', [ProductApiController::class, 'destroy'], ['api.tenant']);

    // 3b. Delivery Routes Entity
    $router->get('/api/routes', [RouteApiController::class, 'index'], ['api.tenant']);
    $router->post('/api/routes', [RouteApiController::class, 'store'], ['api.tenant']);
    $router->get('/api/routes/{id}', [RouteApiController::class, 'show'], ['api.tenant']);
    $router->put('/api/routes/{id}', [RouteApiController::class, 'update'], ['api.tenant']);
    $router->post('/api/routes/{id}', [RouteApiController::class, 'update'], ['api.tenant']);
    $router->post('/api/routes/{id}/toggle', [RouteApiController::class, 'toggle'], ['api.tenant']);
    $router->delete('/api/routes/{id}', [RouteApiController::class, 'destroy'], ['api.tenant']);

    // 4. Customers
    $router->get('/api/customers', [CustomerApiController::class, 'index'], ['api.tenant']);
    $router->get('/api/customers/routes', [CustomerApiController::class, 'routes'], ['api.tenant']);
    $router->get('/api/customers/sample-csv', [CustomerApiController::class, 'sampleCsv'], ['api.tenant']);
    $router->get('/api/customers/export-csv', [CustomerApiController::class, 'exportCsv'], ['api.tenant']);
    $router->post('/api/customers/import', [CustomerApiController::class, 'importCsv'], ['api.tenant']);
    $router->get('/api/customers/{id}', [CustomerApiController::class, 'show'], ['api.tenant']);
    $router->post('/api/customers', [CustomerApiController::class, 'store'], ['api.tenant']);
    $router->put('/api/customers/{id}', [CustomerApiController::class, 'update'], ['api.tenant']);
    $router->post('/api/customers/{id}', [CustomerApiController::class, 'update'], ['api.tenant']);
    $router->delete('/api/customers/{id}', [CustomerApiController::class, 'destroy'], ['api.tenant']);
    $router->post('/api/customers/{id}/status', [CustomerApiController::class, 'toggleStatus'], ['api.tenant']);
    $router->get('/api/customers/{id}/month-deliveries', [CustomerApiController::class, 'monthDeliveries'], ['api.tenant']);
    $router->post('/api/customers/{id}/month-deliveries', [CustomerApiController::class, 'saveMonthDeliveries'], ['api.tenant']);

    // 5. Customer Leaves / Vacations
    $router->get('/api/customers/{id}/leaves', [LeaveApiController::class, 'index'], ['api.tenant']);
    $router->post('/api/customers/{id}/leaves', [LeaveApiController::class, 'store'], ['api.tenant']);
    $router->delete('/api/customers/{id}/leaves/{leave_id}', [LeaveApiController::class, 'destroy'], ['api.tenant']);

    // 6. Delivery Run-Sheet (Anti-Dispute Engine)
    $router->get('/api/deliveries', [DeliveryApiController::class, 'index'], ['api.tenant']);
    $router->post('/api/deliveries/toggle', [DeliveryApiController::class, 'toggle'], ['api.tenant']);
    $router->post('/api/deliveries/edit-quantity', [DeliveryApiController::class, 'editQuantity'], ['api.tenant']);
    $router->post('/api/deliveries/bulk-deliver', [DeliveryApiController::class, 'bulkDeliver'], ['api.tenant']);
    $router->post('/api/deliveries/month-fill', [DeliveryApiController::class, 'monthFill'], ['api.tenant']);
    $router->get('/api/deliveries/summary', [DeliveryApiController::class, 'summary'], ['api.tenant']);

    // 7. Billing & Invoices
    $router->get('/api/invoices', [InvoiceApiController::class, 'index'], ['api.tenant']);
    $router->get('/api/invoices/{id}', [InvoiceApiController::class, 'show'], ['api.tenant']);
    $router->post('/api/invoices/generate-batch', [InvoiceApiController::class, 'generateBatch'], ['api.tenant']);
    $router->post('/api/invoices/generate-single', [InvoiceApiController::class, 'generateSingle'], ['api.tenant']);
    $router->get('/api/invoices/{id}/share', [InvoiceApiController::class, 'share'], ['api.tenant']);
    $router->post('/api/invoices/{id}/send-whatsapp', [InvoiceApiController::class, 'sendWhatsAppSingle'], ['api.tenant']);
    $router->post('/api/invoices/whatsapp-queue', [InvoiceApiController::class, 'queueWhatsApp'], ['api.tenant']);
    $router->get('/api/invoices/whatsapp-queue', [InvoiceApiController::class, 'queueStats'], ['api.tenant']);
    $router->post('/api/invoices/whatsapp-queue/{id}/retry', [InvoiceApiController::class, 'retryWhatsApp'], ['api.tenant']);
    $router->get('/api/public/invoices/{id}', [InvoiceApiController::class, 'publicShow']);
    $router->get('/api/bill/{id}/pdf', [\App\Controllers\InvoiceController::class, 'publicPdf']);
    $router->get('/api/subscription-invoice/{id}/pdf', [\App\Controllers\SettingsController::class, 'publicSubscriptionInvoicePdf']);

    // 8. Payments & Ledger
    $router->get('/api/invoices/{id}/payments', [PaymentApiController::class, 'invoicePayments'], ['api.tenant']);
    $router->post('/api/payments', [PaymentApiController::class, 'store'], ['api.tenant']);
    $router->delete('/api/payments/{id}', [PaymentApiController::class, 'destroy'], ['api.tenant']);
    $router->get('/api/customers/{id}/ledger', [PaymentApiController::class, 'customerLedger'], ['api.tenant']);

    // 9. Settings, Taxes & Charges
    $router->get('/api/settings', [SettingsApiController::class, 'getSettings'], ['api.tenant']);
    $router->put('/api/settings/profile', [SettingsApiController::class, 'updateProfile'], ['api.tenant']);
    $router->post('/api/settings/profile', [SettingsApiController::class, 'updateProfile'], ['api.tenant']);
    $router->put('/api/settings/password', [AuthApiController::class, 'changePassword'], ['api.tenant']);
    $router->post('/api/settings/password', [AuthApiController::class, 'changePassword'], ['api.tenant']);
    $router->put('/api/settings/taxes', [SettingsApiController::class, 'updateTaxes'], ['api.tenant']);
    $router->post('/api/settings/taxes', [SettingsApiController::class, 'updateTaxes'], ['api.tenant']);
    $router->put('/api/settings/upi', [SettingsApiController::class, 'updateUpi'], ['api.tenant']);
    $router->post('/api/settings/upi', [SettingsApiController::class, 'updateUpi'], ['api.tenant']);
    $router->put('/api/settings/whatsapp', [SettingsApiController::class, 'updateWhatsApp'], ['api.tenant']);
    $router->post('/api/settings/whatsapp', [SettingsApiController::class, 'updateWhatsApp'], ['api.tenant']);
    $router->get('/api/settings/whatsapp/meta-config', [SettingsApiController::class, 'getWhatsAppMetaConfig'], ['api.tenant']);
    $router->post('/api/settings/whatsapp/meta-connect', [SettingsApiController::class, 'connectWhatsAppMeta'], ['api.tenant']);
    $router->post('/api/settings/whatsapp/meta-sync', [SettingsApiController::class, 'syncWhatsAppMeta'], ['api.tenant']);
    $router->post('/api/settings/whatsapp/meta-template', [SettingsApiController::class, 'provisionWhatsAppTemplate'], ['api.tenant']);
    $router->post('/api/settings/whatsapp/meta-disconnect', [SettingsApiController::class, 'disconnectWhatsAppMeta'], ['api.tenant']);
    $router->post('/api/settings/whatsapp/test', [SettingsApiController::class, 'testWhatsApp'], ['api.tenant']);
    $router->get('/api/settings/charges', [SettingsApiController::class, 'getCharges'], ['api.tenant']);
    $router->post('/api/settings/charges', [SettingsApiController::class, 'addCharge'], ['api.tenant']);
    $router->post('/api/settings/charges/{id}/toggle', [SettingsApiController::class, 'toggleCharge'], ['api.tenant']);
    $router->delete('/api/settings/charges/{id}', [SettingsApiController::class, 'deleteCharge'], ['api.tenant']);

    // 9b. Staff & Delivery Riders
    $router->get('/api/staff', [StaffApiController::class, 'index'], ['api.tenant']);
    $router->post('/api/staff', [StaffApiController::class, 'store'], ['api.tenant']);
    $router->get('/api/staff/{id}', [StaffApiController::class, 'show'], ['api.tenant']);
    $router->put('/api/staff/{id}', [StaffApiController::class, 'update'], ['api.tenant']);
    $router->post('/api/staff/{id}', [StaffApiController::class, 'update'], ['api.tenant']);
    $router->post('/api/staff/{id}/toggle', [StaffApiController::class, 'toggle'], ['api.tenant']);
    $router->delete('/api/staff/{id}', [StaffApiController::class, 'destroy'], ['api.tenant']);

    // 10. Subscription & Quota
    $router->get('/api/subscription', [SubscriptionApiController::class, 'getSubscription'], ['api.tenant']);
    $router->post('/api/subscription/upgrade', [SubscriptionApiController::class, 'upgradeQuota'], ['api.tenant']);
    $router->post('/api/subscription/razorpay/order', [SubscriptionApiController::class, 'createRazorpayOrder'], ['api.tenant']);
    $router->post('/api/subscription/razorpay/verify', [SubscriptionApiController::class, 'verifyRazorpayPayment'], ['api.tenant']);
    $router->get('/api/subscription/invoices', [SubscriptionApiController::class, 'getInvoices'], ['api.tenant']);
    $router->get('/api/subscription/invoices/{id}', [SubscriptionApiController::class, 'getInvoice'], ['api.tenant']);
    $router->post('/api/subscription/invoices/{id}/resend', [SubscriptionApiController::class, 'resendInvoice'], ['api.tenant']);

    // 10b. Public Webhooks (Signature / Verify-Token verified)
    $router->post('/api/webhooks/razorpay', [WebhookApiController::class, 'razorpay']);
    $router->get('/api/webhooks/whatsapp', [WebhookApiController::class, 'whatsappVerify']);
    $router->post('/api/webhooks/whatsapp', [WebhookApiController::class, 'whatsappEvent']);
    $router->post('/api/webhooks/meta/data-deletion', [WebhookApiController::class, 'metaDataDeletion']);

    // 11. Super Admin Platform Governance
    $router->get('/api/admin/stats', [AdminApiController::class, 'stats'], ['api.admin']);
    $router->get('/api/admin/settings', [AdminApiController::class, 'getSettings'], ['api.admin']);
    $router->put('/api/admin/settings', [AdminApiController::class, 'updateSettings'], ['api.admin']);
    $router->post('/api/admin/settings', [AdminApiController::class, 'updateSettings'], ['api.admin']);
    $router->get('/api/admin/plans', [AdminApiController::class, 'getPlans'], ['api.admin']);
    $router->post('/api/admin/plans', [AdminApiController::class, 'savePlan'], ['api.admin']);
    $router->put('/api/admin/plans/{id}', [AdminApiController::class, 'savePlan'], ['api.admin']);
    $router->post('/api/admin/plans/{id}', [AdminApiController::class, 'savePlan'], ['api.admin']);
    $router->post('/api/admin/plans/{id}/toggle', [AdminApiController::class, 'togglePlan'], ['api.admin']);
    $router->get('/api/admin/tenants', [AdminApiController::class, 'getTenants'], ['api.admin']);
    $router->post('/api/admin/tenants/{id}/toggle-status', [AdminApiController::class, 'toggleTenantStatus'], ['api.admin']);
    $router->post('/api/admin/tenants/{id}/quota', [AdminApiController::class, 'adjustQuota'], ['api.admin']);
};
