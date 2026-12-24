<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiClient;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\CustomerCsvService;

final class CustomerController
{
    public function index(Request $request): void
    {
        Auth::requireTenantAdmin();
        $search = trim((string)$request->get('q', ''));
        $route = trim((string)$request->get('route', ''));
        $status = trim((string)$request->get('status', ''));
        $milkType = trim((string)$request->get('milk_type', ''));
        $page = max(1, (int)$request->get('page', 1));
        $perPage = (int)$request->get('per_page', 25);
        if (!in_array($perPage, [10, 25, 50, 100], true)) {
            $perPage = 25;
        }

        // 1. Fetch customer list via REST API (paginated, search runs across whole dataset)
        $res = ApiClient::get('/api/customers', [
            'q' => $search,
            'route' => $route,
            'status' => $status,
            'milk_type' => $milkType,
            'page' => $page,
            'per_page' => $perPage,
        ]);
        $customers = $res['data'] ?? [];
        $quota = $res['meta']['quota'] ?? null;
        $pagination = $res['meta']['pagination'] ?? [
            'current_page' => $page,
            'per_page' => $perPage,
            'total_items' => count($customers),
            'total_pages' => 1,
            'has_prev' => false,
            'has_next' => false,
        ];

        // 2. Fetch routes and products via REST API
        $routesRes = ApiClient::get('/api/customers/routes');
        $routes = $routesRes['data'] ?? [];

        $productsRes = ApiClient::get('/api/products', ['active_only' => true]);
        $products = $productsRes['data'] ?? [];

        // Fallback quota if meta wasn't returned
        if (!$quota) {
            $subRes = ApiClient::get('/api/subscription');
            $quota = $subRes['data']['quota'] ?? [];
        }

        View::render('customers/index', [
            'customers' => $customers,
            'routes' => $routes,
            'products' => $products,
            'search' => $search,
            'selectedRoute' => $route,
            'selectedStatus' => $status,
            'selectedMilkType' => $milkType,
            'perPage' => $perPage,
            'pagination' => $pagination,
            'quota' => $quota,
            'success' => Auth::flash('success'),
            'error' => Auth::flash('error'),
            'paywall' => Auth::flash('paywall'),
            'import_skipped' => Auth::flash('import_skipped'),
        ], 'main');
    }

    public function createView(Request $request): void
    {
        Auth::requireTenantAdmin();
        $subRes = ApiClient::get('/api/subscription');
        $quota = $subRes['data']['quota'] ?? [];

        // Guard: check quota before showing create form
        if (!empty($quota) && empty($quota['can_add'])) {
            Auth::flash('paywall', 'limit_reached');
            Response::redirect(url('/customers'));
        }

        $prodRes = ApiClient::get('/api/products', ['active_only' => true]);
        $products = $prodRes['data'] ?? [];

        $routesRes = ApiClient::get('/api/routes', ['active_only' => true]);
        $routes = $routesRes['data'] ?? [];

        View::render('customers/form', [
            'customer' => null,
            'quota' => $quota,
            'products' => $products,
            'routes' => $routes,
            'subscriptions' => [],
            'error' => Auth::flash('error'),
        ], 'main');
    }

    public function store(Request $request): void
    {
        Auth::requireTenantAdmin();
        $name = trim((string)$request->post('name', ''));
        $phone = trim((string)$request->post('phone', ''));
        $address = trim((string)$request->post('address', ''));
        $routeId = (int)$request->post('route_id', 0);
        $routeName = trim((string)$request->post('route_name', 'Main Route'));
        $status = (string)$request->post('status', 'active');
        $rawOpeningBalance = trim((string)$request->post('opening_balance', ''));
        $openingBalanceNote = trim((string)$request->post('opening_balance_note', ''));

        if ($rawOpeningBalance !== '' && (!is_numeric($rawOpeningBalance) || (float)$rawOpeningBalance < 0)) {
            Auth::flash('error', 'Pending / opening balance must be 0 or greater.');
            Response::redirect(url('/customers/create'));
        }
        $openingBalance = $rawOpeningBalance !== '' ? round((float)$rawOpeningBalance, 2) : 0.0;

        // Parse subscriptions payload
        $rawSubs = $request->post('subscriptions');
        $subsList = [];
        if (is_array($rawSubs)) {
            foreach ($rawSubs as $pId => $subData) {
                $isActive = is_array($subData) && (!empty($subData['is_active']) || !empty($subData['active']));
                if ($isActive) {
                    $qty = (float)($subData['quantity'] ?? 0.0);
                    $rate = isset($subData['custom_rate']) && $subData['custom_rate'] !== '' ? (float)$subData['custom_rate'] : null;
                    $shift = (string)($subData['shift'] ?? 'both');
                    if ($qty > 0) {
                        $subsList[] = [
                            'product_id' => (int)$pId,
                            'quantity' => $qty,
                            'custom_rate' => $rate,
                            'shift' => $shift,
                            'is_active' => true,
                        ];
                    }
                }
            }
        }

        // Fallback for simple legacy form submissions
        if (empty($subsList)) {
            $defaultQty = (float)$request->post('default_quantity', 1.0);
            $customRate = $request->post('rate_per_unit') !== null && $request->post('rate_per_unit') !== '' ? (float)$request->post('rate_per_unit') : null;
            $subsList[] = [
                'product_id' => 1,
                'quantity' => $defaultQty > 0 ? $defaultQty : 1.0,
                'custom_rate' => $customRate,
                'shift' => 'both',
            ];
        }

        // 1. Execute customer creation via REST API
        $res = ApiClient::post('/api/customers', [
            'name' => $name,
            'phone' => $phone,
            'address' => $address,
            'route_id' => $routeId,
            'route_name' => $routeName,
            'status' => $status,
            'opening_balance' => $openingBalance,
            'opening_balance_note' => $openingBalanceNote,
            'subscriptions' => $subsList,
        ]);

        if ($res['status'] === 201 || $res['success']) {
            Auth::flash('success', "Customer '{$name}' created successfully.");
            Response::redirect(url('/customers'));
        }

        if ($res['status'] === 403) {
            Auth::flash('error', $res['error'] ?? 'Customer limit reached for your current subscription plan.');
            Auth::flash('paywall', 'limit_reached');
            Response::redirect(url('/customers'));
        }

        Auth::flash('error', $res['error'] ?? 'Failed to create customer.');
        Response::redirect(url('/customers/create'));
    }

    public function editView(Request $request, array $params): void
    {
        Auth::requireTenantAdmin();
        $id = (int)($params['id'] ?? 0);

        // Fetch customer details via REST API
        $custRes = ApiClient::get("/api/customers/{$id}");
        if (!$custRes['success'] || empty($custRes['data'])) {
            Auth::flash('error', 'Customer not found.');
            Response::redirect(url('/customers'));
        }
        $customer = $custRes['data'];

        $subRes = ApiClient::get('/api/subscription');
        $quota = $subRes['data']['quota'] ?? [];

        $prodRes = ApiClient::get('/api/products', ['active_only' => true]);
        $products = $prodRes['data'] ?? [];

        $routesRes = ApiClient::get('/api/routes');
        $routes = $routesRes['data'] ?? [];

        View::render('customers/form', [
            'customer' => $customer,
            'quota' => $quota,
            'products' => $products,
            'routes' => $routes,
            'subscriptions' => $customer['subscriptions'] ?? [],
            'error' => Auth::flash('error'),
            'success' => Auth::flash('success'),
        ], 'main');
    }

    public function update(Request $request, array $params): void
    {
        Auth::requireTenantAdmin();
        $id = (int)($params['id'] ?? 0);
        $name = trim((string)$request->post('name', ''));
        $phone = trim((string)$request->post('phone', ''));
        $address = trim((string)$request->post('address', ''));
        $routeId = (int)$request->post('route_id', 0);
        $routeName = trim((string)$request->post('route_name', 'Main Route'));
        $status = (string)$request->post('status', 'active');
        $rawOpeningBalance = trim((string)$request->post('opening_balance', ''));
        $openingBalanceNote = trim((string)$request->post('opening_balance_note', ''));

        if ($rawOpeningBalance !== '' && (!is_numeric($rawOpeningBalance) || (float)$rawOpeningBalance < 0)) {
            Auth::flash('error', 'Pending / opening balance must be 0 or greater.');
            Response::redirect(url("/customers/{$id}/edit"));
        }
        $openingBalance = $rawOpeningBalance !== '' ? round((float)$rawOpeningBalance, 2) : 0.0;

        // Parse subscriptions
        $rawSubs = $request->post('subscriptions');
        $subsList = [];
        if (is_array($rawSubs)) {
            foreach ($rawSubs as $pId => $subData) {
                $isActive = is_array($subData) && (!empty($subData['is_active']) || !empty($subData['active']));
                if ($isActive) {
                    $qty = (float)($subData['quantity'] ?? 0.0);
                    $rate = isset($subData['custom_rate']) && $subData['custom_rate'] !== '' ? (float)$subData['custom_rate'] : null;
                    $shift = (string)($subData['shift'] ?? 'both');
                    if ($qty > 0) {
                        $subsList[] = [
                            'product_id' => (int)$pId,
                            'quantity' => $qty,
                            'custom_rate' => $rate,
                            'shift' => $shift,
                            'is_active' => true,
                        ];
                    }
                }
            }
        }

        if (empty($subsList)) {
            Auth::flash('error', 'Please select at least one milk product subscription (e.g. Cow Milk or Buffalo Milk).');
            Response::redirect(url("/customers/{$id}/edit"));
            return;
        }

        // 1. Update customer via REST API
        $res = ApiClient::put("/api/customers/{$id}", [
            'name' => $name,
            'phone' => $phone,
            'address' => $address,
            'route_id' => $routeId,
            'route_name' => $routeName,
            'status' => $status,
            'opening_balance' => $openingBalance,
            'opening_balance_note' => $openingBalanceNote,
            'subscriptions' => $subsList,
        ]);

        if ($res['success']) {
            Auth::flash('success', "Customer '{$name}' updated successfully.");
            Response::redirect(url('/customers'));
        }

        if ($res['status'] === 403) {
            Auth::flash('error', $res['error'] ?? 'Quota exceeded when attempting to activate customer.');
            Auth::flash('paywall', 'limit_reached');
            Response::redirect(url("/customers/{$id}/edit"));
        }

        Auth::flash('error', $res['error'] ?? 'Failed to update customer.');
        Response::redirect(url("/customers/{$id}/edit"));
    }

    public function delete(Request $request, array $params): void
    {
        Auth::requireTenantAdmin();
        $id = (int)($params['id'] ?? 0);

        $res = ApiClient::delete("/api/customers/{$id}");
        if ($res['success']) {
            Auth::flash('success', $res['message'] ?? 'Customer deleted successfully.');
        } else {
            Auth::flash('error', $res['error'] ?? 'Failed to delete customer.');
        }

        Response::redirect(url('/customers'));
    }

    public function addLeave(Request $request, array $params): void
    {
        Auth::requireTenantAdmin();
        $customerId = (int)($params['id'] ?? 0);
        $startDate = (string)$request->post('start_date');
        $endDate = (string)$request->post('end_date');
        $reason = trim((string)$request->post('reason', 'Vacation / Pause'));

        // Schedule pause via REST API
        $res = ApiClient::post("/api/customers/{$customerId}/leaves", [
            'start_date' => $startDate,
            'end_date' => $endDate,
            'reason' => $reason,
        ]);

        if ($res['success']) {
            Auth::flash('success', "Vacation schedule recorded! Deliveries between {$startDate} and {$endDate} will automatically pause.");
        } else {
            Auth::flash('error', $res['error'] ?? 'Please provide a valid leave date range.');
        }

        Response::redirect(url("/customers/{$customerId}/edit"));
    }

    public function deleteLeave(Request $request, array $params): void
    {
        Auth::requireTenantAdmin();
        $customerId = (int)($params['id'] ?? 0);
        $leaveId = (int)($params['leave_id'] ?? 0);

        // Cancel pause via REST API
        $res = ApiClient::delete("/api/customers/{$customerId}/leaves/{$leaveId}");

        if ($res['success']) {
            Auth::flash('success', 'Leave schedule removed.');
        } else {
            Auth::flash('error', $res['error'] ?? 'Failed to remove leave schedule.');
        }

        Response::redirect(url("/customers/{$customerId}/edit"));
    }

    private function getCsvProducts(bool $activeOnly = true): array
    {
        $prodRes = ApiClient::get('/api/products', ['active_only' => $activeOnly]);
        $products = $prodRes['data'] ?? [];
        if (empty($products)) {
            return [
                ['id' => 0, 'name' => 'Cow Milk', 'code' => 'cow', 'unit' => 'L', 'default_rate' => 60.00],
                ['id' => 0, 'name' => 'Buffalo Milk', 'code' => 'buffalo', 'unit' => 'L', 'default_rate' => 70.00],
            ];
        }
        return $products;
    }

    public function sampleCsv(Request $request): void
    {
        Auth::requireTenantAdmin();
        $products = $this->getCsvProducts(true);
        $sample = (new CustomerCsvService())->buildSampleCsv($products, true);

        if (!defined('DOODHBEE_TEST_RUNNER') || !DOODHBEE_TEST_RUNNER) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
        }

        if (!headers_sent()) {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="sample_customers.csv"');
            header('Pragma: no-cache');
            header('Expires: 0');
        }

        echo $sample['csv'];
        if (defined('DOODHBEE_TEST_RUNNER') && DOODHBEE_TEST_RUNNER) {
            return;
        }
        exit;
    }

    public function exportCsv(Request $request): void
    {
        Auth::requireTenantAdmin();
        $search = trim((string)$request->get('q', ''));
        $route = trim((string)$request->get('route', ''));
        $status = trim((string)$request->get('status', ''));
        $milkType = trim((string)$request->get('milk_type', ''));

        // Fetch all matching customers via REST API
        $res = ApiClient::get('/api/customers', [
            'q' => $search,
            'route' => $route,
            'status' => $status,
            'milk_type' => $milkType,
        ]);
        $customers = $res['data'] ?? [];
        $products = $this->getCsvProducts(true);
        $export = (new CustomerCsvService())->buildExportCsv($customers, $products, true);

        if (!defined('DOODHBEE_TEST_RUNNER') || !DOODHBEE_TEST_RUNNER) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
        }

        $dateStr = date('Y-m-d');
        $filename = "customers_export_{$dateStr}.csv";

        if (!headers_sent()) {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Pragma: no-cache');
            header('Expires: 0');
        }

        echo $export['csv'];
        if (defined('DOODHBEE_TEST_RUNNER') && DOODHBEE_TEST_RUNNER) {
            return;
        }
        exit;
    }

    public function importCsv(Request $request): void
    {
        Auth::requireTenantAdmin();
        $file = $request->file('csv_file');
        if (!$file || empty($file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK) {
            Auth::flash('error', 'Please select a valid CSV file to upload.');
            Response::redirect(url('/customers'));
            return;
        }

        $csvContent = file_get_contents($file['tmp_name']);
        if ($csvContent === false || trim($csvContent) === '') {
            Auth::flash('error', 'Uploaded CSV file is empty or unreadable.');
            Response::redirect(url('/customers'));
            return;
        }

        $updateExisting = !empty($request->post('update_existing'));
        $res = ApiClient::post('/api/customers/import', [
            'csv_content' => $csvContent,
            'update_existing' => $updateExisting,
        ]);

        $data = is_array($res['data'] ?? null) ? $res['data'] : [];
        $skipReasons = $data['skip_reasons'] ?? [];
        if (!empty($skipReasons) && is_array($skipReasons)) {
            $preview = array_slice($skipReasons, 0, 5);
            $extra = count($skipReasons) - count($preview);
            $notice = implode('; ', $preview) . ($extra > 0 ? " (and {$extra} more)" : '');
            Auth::flash('import_skipped', $notice);
        }

        if (!empty($res['success'])) {
            $created = (int)($data['created'] ?? 0);
            $updated = (int)($data['updated'] ?? 0);
            $skipped = (int)($data['skipped'] ?? 0);
            $parts = [];
            if ($created > 0 || $updated === 0) {
                $parts[] = "{$created} created";
            }
            if ($updated > 0) {
                $parts[] = "{$updated} updated";
            }
            $summary = implode(', ', $parts);
            Auth::flash('success', "Import completed: {$summary}." . ($skipped > 0 ? " ({$skipped} skipped)" : ''));
        } elseif (($res['status'] ?? 0) === 403) {
            Auth::flash('error', $res['error'] ?? 'Customer limit reached for your current subscription plan.');
            Auth::flash('paywall', 'limit_reached');
        } else {
            Auth::flash('error', $res['error'] ?? 'Failed to import CSV.');
        }

        Response::redirect(url('/customers'));
    }

    public function milkCardView(Request $request, array $params): void
    {
        $customerId = (int)($params['id'] ?? 0);
        $year = (int)$request->get('year', date('Y'));
        $month = (int)$request->get('month', date('n'));

        if ($year < 2000 || $year > 2100) $year = (int)date('Y');
        if ($month < 1 || $month > 12) $month = (int)date('n');

        $res = ApiClient::get("/api/customers/{$customerId}/month-deliveries", [
            'year' => $year,
            'month' => $month,
        ]);

        if (empty($res['success']) || empty($res['data'])) {
            Auth::flash('error', $res['error'] ?? 'Customer not found.');
            Response::redirect(url('/customers'));
            return;
        }

        View::render('customers/milk_card', [
            'sheet' => $res['data'],
            'customer' => $res['data']['customer'] ?? [],
            'year' => $year,
            'month' => $month,
            'success' => Auth::flash('success'),
            'error' => Auth::flash('error'),
        ], 'main');
    }

    public function saveMilkCard(Request $request, array $params): void
    {
        $customerId = (int)($params['id'] ?? 0);
        $year = (int)$request->post('year', date('Y'));
        $month = (int)$request->post('month', date('n'));
        $rawDays = $request->post('days', []);

        // Structure raw form post into array of day records
        $daysData = [];
        if (is_array($rawDays)) {
            foreach ($rawDays as $date => $shifts) {
                if (!is_array($shifts)) continue;
                foreach ($shifts as $shift => $info) {
                    $status = (string)($info['status'] ?? 'delivered');
                    $qty = isset($info['quantity']) ? (float)$info['quantity'] : null;
                    $notes = (string)($info['notes'] ?? '');
                    $productItems = $info['products'] ?? null;

                    $daysData[] = [
                        'date' => $date,
                        'shift' => $shift,
                        'status' => $status,
                        'quantity' => $qty,
                        'notes' => $notes,
                        'product_items' => $productItems,
                    ];
                }
            }
        }

        $res = ApiClient::post("/api/customers/{$customerId}/month-deliveries", [
            'year' => $year,
            'month' => $month,
            'days' => $daysData,
        ]);

        if (!empty($res['success'])) {
            if ($request->isAjax()) {
                Response::json(['success' => true, 'message' => 'Monthly milk card updated successfully.']);
            }
            Auth::flash('success', 'Monthly milk card saved successfully.');
        } else {
            if ($request->isAjax()) {
                Response::json(['success' => false, 'error' => $res['error'] ?? 'Failed to save card.'], 400);
            }
            Auth::flash('error', $res['error'] ?? 'Failed to save milk card.');
        }

        Response::redirect(url("/customers/{$customerId}/milk-card?year={$year}&month={$month}"));
    }

    public function ledgerView(Request $request, array $params): void
    {
        Auth::requireTenantAdmin();
        $customerId = (int)($params['id'] ?? 0);

        $res = ApiClient::get("/api/customers/{$customerId}/ledger");
        if (empty($res['success']) || empty($res['data'])) {
            Auth::flash('error', $res['error'] ?? 'Customer ledger not found.');
            Response::redirect(url('/customers'));
            return;
        }

        View::render('customers/ledger', [
            'customer' => $res['data']['customer'] ?? [],
            'currentBalanceDue' => (float)($res['data']['current_balance_due'] ?? 0.0),
            'ledger' => $res['data']['ledger'] ?? [],
            'success' => Auth::flash('success'),
            'error' => Auth::flash('error'),
        ], 'main');
    }

    public function recordPayment(Request $request, array $params): void
    {
        Auth::requireTenantAdmin();
        $customerId = (int)($params['id'] ?? 0);
        $amount = (float)$request->post('amount');
        $paymentDate = trim((string)$request->post('payment_date', date('Y-m-d')));
        $paymentMethod = (string)$request->post('payment_method', 'cash');
        $referenceNo = trim((string)$request->post('reference_no', ''));
        $notes = trim((string)$request->post('notes', ''));

        $res = ApiClient::post('/api/payments', [
            'customer_id' => $customerId,
            'invoice_id' => 0,
            'amount' => $amount,
            'payment_date' => $paymentDate !== '' ? $paymentDate : date('Y-m-d'),
            'payment_method' => $paymentMethod,
            'reference_no' => $referenceNo,
            'notes' => $notes,
        ]);

        if ($res['success']) {
            Auth::flash('success', "Payment of " . formatMoney($amount) . " recorded successfully!");
        } else {
            Auth::flash('error', $res['error'] ?? 'Failed to record payment.');
        }

        Response::redirect(url("/customers/{$customerId}/ledger"));
    }

    public function deletePayment(Request $request, array $params): void
    {
        Auth::requireTenantAdmin();
        $customerId = (int)($params['id'] ?? 0);
        $paymentId = (int)($params['payment_id'] ?? 0);

        $res = ApiClient::delete("/api/payments/{$paymentId}");
        if ($res['success']) {
            Auth::flash('success', 'Payment voided and removed successfully.');
        } else {
            Auth::flash('error', $res['error'] ?? 'Failed to void payment.');
        }

        Response::redirect(url("/customers/{$customerId}/ledger"));
    }
}
