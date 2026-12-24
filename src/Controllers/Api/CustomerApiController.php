<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Auth;
use App\Core\Request;
use App\Services\BillingService;
use App\Services\CustomerCsvService;
use App\Services\DeliveryService;
use App\Services\ProductService;
use App\Services\QuotaService;
use App\Services\RouteService;

final class CustomerApiController extends ApiBaseController
{
    private QuotaService $quotaService;
    private ProductService $productService;
    private RouteService $routeService;
    private DeliveryService $deliveryService;
    private CustomerCsvService $csvService;
    private BillingService $billingService;

    public function __construct()
    {
        parent::__construct();
        $this->quotaService = new QuotaService();
        $this->productService = new ProductService();
        $this->routeService = new RouteService();
        $this->deliveryService = new DeliveryService();
        $this->csvService = new CustomerCsvService();
        $this->billingService = new BillingService();
    }

    public function index(Request $request): void
    {
        $tenantId = $this->tenantId();
        $search = trim((string)$request->get('q', ''));
        $route = trim((string)$request->get('route', ''));
        $routeId = (int)$request->get('route_id', 0);
        $status = trim((string)$request->get('status', ''));
        $milkType = trim((string)$request->get('milk_type', ''));
        $paginateRequested = ($request->get('page') !== null || $request->get('per_page') !== null);
        $page = max(1, (int)$request->get('page', 1));
        $perPage = max(1, min(100, (int)$request->get('per_page', 25)));

        $whereSql = " FROM customers c 
                      LEFT JOIN routes r ON r.id = c.route_id 
                      WHERE c.tenant_id = ?";
        $params = [$tenantId];

        if (!empty($search)) {
            $whereSql .= " AND (c.name LIKE ? OR c.phone LIKE ? OR c.address LIKE ? OR r.name LIKE ?)";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }

        if ($routeId > 0) {
            $whereSql .= " AND c.route_id = ?";
            $params[] = $routeId;
        } elseif (!empty($route)) {
            if (is_numeric($route)) {
                $whereSql .= " AND (c.route_id = ? OR r.name = ?)";
                $params[] = (int)$route;
                $params[] = $route;
            } else {
                $whereSql .= " AND r.name = ?";
                $params[] = $route;
            }
        }

        if (!empty($status)) {
            $whereSql .= " AND c.status = ?";
            $params[] = $status;
        }

        if (!empty($milkType)) {
            if ($milkType === 'both') {
                $whereSql .= " AND (c.milk_types LIKE '%cow%' AND c.milk_types LIKE '%buffalo%')";
            } elseif ($milkType === 'cow') {
                $whereSql .= " AND c.milk_types LIKE '%cow%'";
            } elseif ($milkType === 'buffalo') {
                $whereSql .= " AND c.milk_types LIKE '%buffalo%'";
            }
        }

        $totalItems = (int)$this->db->fetchValue("SELECT COUNT(*)" . $whereSql, $params);

        $sql = "SELECT c.*, r.name AS route_name" . $whereSql . " ORDER BY r.name ASC, c.name ASC";
        if ($paginateRequested) {
            $totalPages = max(1, (int)ceil($totalItems / $perPage));
            $page = min($page, $totalPages);
            $offset = ($page - 1) * $perPage;
            $sql .= " LIMIT {$perPage} OFFSET {$offset}";
        } else {
            $totalPages = 1;
            $page = 1;
            $perPage = max(1, $totalItems);
        }

        $customers = $this->db->fetchAll($sql, $params);

        $subsMap = [];
        $billedMap = [];
        $paidMap = [];

        if (!empty($customers)) {
            $customerIds = array_map(static fn(array $r): int => (int)$r['id'], $customers);
            $idPlaceholders = implode(',', array_fill(0, count($customerIds), '?'));
            $idParams = array_merge([$tenantId], $customerIds);

            // Fetch active subscriptions for returned customers
            $subscriptions = $this->db->fetchAll(
                "SELECT cs.*, p.name as product_name, p.code as product_code, p.unit, p.default_rate as product_default_rate,
                        COALESCE(cs.custom_rate, p.default_rate) as effective_rate
                 FROM customer_subscriptions cs
                 JOIN products p ON p.id = cs.product_id
                 WHERE cs.tenant_id = ? AND cs.is_active = 1 AND cs.customer_id IN ({$idPlaceholders})",
                $idParams
            );

            foreach ($subscriptions as $s) {
                $subsMap[(int)$s['customer_id']][] = [
                    'id' => (int)$s['id'],
                    'product_id' => (int)$s['product_id'],
                    'product_name' => $s['product_name'],
                    'product_code' => $s['product_code'],
                    'unit' => $s['unit'],
                    'default_quantity' => (float)$s['default_quantity'],
                    'custom_rate' => $s['custom_rate'] !== null ? (float)$s['custom_rate'] : null,
                    'effective_rate' => (float)$s['effective_rate'],
                    'product_default_rate' => (float)$s['product_default_rate'],
                    'shift' => $s['shift'],
                ];
            }

            // Fetch net balance due per customer (total billed charges - total payments)
            $chargesRows = $this->db->fetchAll(
                "SELECT customer_id, COALESCE(SUM(milk_subtotal + additional_charges_total + tax_amount), 0) AS total_billed
                 FROM invoices WHERE tenant_id = ? AND customer_id IN ({$idPlaceholders}) GROUP BY customer_id",
                $idParams
            );
            foreach ($chargesRows as $cr) {
                $billedMap[(int)$cr['customer_id']] = (float)$cr['total_billed'];
            }

            $paidRows = $this->db->fetchAll(
                "SELECT customer_id, COALESCE(SUM(amount), 0) AS total_paid
                 FROM payments WHERE tenant_id = ? AND customer_id IN ({$idPlaceholders}) GROUP BY customer_id",
                $idParams
            );
            foreach ($paidRows as $pr) {
                $paidMap[(int)$pr['customer_id']] = (float)$pr['total_paid'];
            }
        }

        foreach ($customers as &$c) {
            $cid = (int)$c['id'];
            $openingBalance = max(0.0, round((float)($c['opening_balance'] ?? 0.0), 2));
            $c['opening_balance'] = $openingBalance;
            $c['opening_balance_note'] = ($c['opening_balance_note'] ?? '') !== '' ? (string)$c['opening_balance_note'] : null;
            $c['subscriptions'] = $subsMap[$cid] ?? [];
            $c['total_daily_quantity'] = array_sum(array_column($c['subscriptions'], 'default_quantity'));
            $c['balance_due'] = max(0.0, round($openingBalance + ($billedMap[$cid] ?? 0.0) - ($paidMap[$cid] ?? 0.0), 2));
        }
        unset($c);

        $quota = $this->quotaService->getTenantQuota($tenantId);

        $this->jsonSuccess($customers, 'Customers retrieved', 200, [
            'total_count' => $totalItems,
            'quota' => $quota,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total_items' => $totalItems,
                'total_pages' => $totalPages,
                'has_prev' => $page > 1,
                'has_next' => $page < $totalPages,
            ],
        ]);
    }

    public function show(Request $request, array $params): void
    {
        $tenantId = $this->tenantId();
        $id = (int)($params['id'] ?? 0);

        $customer = $this->db->fetchOne(
            "SELECT c.*, r.name AS route_name 
             FROM customers c 
             LEFT JOIN routes r ON r.id = c.route_id 
             WHERE c.id = ? AND c.tenant_id = ?",
            [$id, $tenantId]
        );

        if (!$customer) {
            $this->jsonError('Customer not found.', 404, 'NOT_FOUND');
        }

        $subscriptions = $this->db->fetchAll(
            "SELECT cs.*, p.name as product_name, p.code as product_code, p.unit, p.default_rate as product_default_rate,
                    COALESCE(cs.custom_rate, p.default_rate) as effective_rate
             FROM customer_subscriptions cs
             JOIN products p ON p.id = cs.product_id
             WHERE cs.tenant_id = ? AND cs.customer_id = ?",
            [$tenantId, $id]
        );

        if (empty($subscriptions)) {
            $subscriptions = $this->productService->getCustomerSubscriptions($tenantId, $id);
        }

        $leaves = $this->db->fetchAll(
            "SELECT * FROM customer_leaves WHERE tenant_id = ? AND customer_id = ? ORDER BY start_date DESC",
            [$tenantId, $id]
        );

        $recentInvoices = $this->db->fetchAll(
            "SELECT id, billing_month, billing_year, total_units, final_amount, payment_status, generated_at
             FROM invoices WHERE tenant_id = ? AND customer_id = ? ORDER BY billing_year DESC, billing_month DESC LIMIT 6",
            [$tenantId, $id]
        );

        $balanceSummary = $this->billingService->getCustomerBalanceSummary($tenantId, $id);
        $customer['opening_balance'] = max(0.0, round((float)($customer['opening_balance'] ?? 0.0), 2));
        $customer['opening_balance_note'] = ($customer['opening_balance_note'] ?? '') !== '' ? (string)$customer['opening_balance_note'] : null;
        $customer['balance_due'] = $balanceSummary['balance_due'];
        $customer['subscriptions'] = $subscriptions;
        $customer['leaves'] = $leaves;
        $customer['recent_invoices'] = $recentInvoices;

        $this->jsonSuccess($customer);
    }

    private function resolveRouteId(int $tenantId, int $routeId, string $routeName, ?int $fallbackRouteId = null): int
    {
        if ($routeId > 0) {
            $rCheck = $this->db->fetchOne("SELECT id FROM routes WHERE id = ? AND tenant_id = ?", [$routeId, $tenantId]);
            if ($rCheck) {
                return $routeId;
            }
            if ($fallbackRouteId !== null && $fallbackRouteId > 0) {
                return $fallbackRouteId;
            }
            $mainRoute = $this->routeService->ensureDefaultRoute($tenantId);
            return (int)$mainRoute['id'];
        }

        if ($routeName !== '') {
            $existingRoute = $this->db->fetchOne("SELECT id FROM routes WHERE tenant_id = ? AND name = ?", [$tenantId, $routeName]);
            if ($existingRoute) {
                return (int)$existingRoute['id'];
            }
            $newR = $this->routeService->createRoute($tenantId, $routeName);
            return (int)$newR['id'];
        }

        if ($fallbackRouteId !== null && $fallbackRouteId > 0) {
            return $fallbackRouteId;
        }

        $mainRoute = $this->routeService->ensureDefaultRoute($tenantId);
        return (int)$mainRoute['id'];
    }

    private function parseSubscriptionsInput(int $tenantId, mixed $subsInput, bool $fallbackCowIfEmpty): array
    {
        $subsList = [];
        if (is_array($subsInput) && !empty($subsInput)) {
            foreach ($subsInput as $sub) {
                $pid = (int)($sub['product_id'] ?? 0);
                $qty = (float)($sub['quantity'] ?? 0.0);
                $rate = isset($sub['custom_rate']) && $sub['custom_rate'] !== '' && (float)$sub['custom_rate'] > 0 ? (float)$sub['custom_rate'] : null;
                $shift = (string)($sub['shift'] ?? 'both');
                $isActive = !isset($sub['is_active']) || !empty($sub['is_active']);

                if ($pid > 0 && $qty > 0 && $isActive) {
                    $subsList[] = [
                        'product_id' => $pid,
                        'quantity' => round($qty, 2),
                        'custom_rate' => $rate,
                        'shift' => in_array($shift, ['morning', 'evening', 'both'], true) ? $shift : 'both',
                        'is_active' => true,
                    ];
                }
            }
        }

        if (empty($subsList) && $fallbackCowIfEmpty) {
            $this->productService->ensureDefaultProducts($tenantId);
            $cowProd = $this->db->fetchOne("SELECT id FROM products WHERE tenant_id = ? AND code = 'cow'", [$tenantId]);
            if ($cowProd) {
                $subsList[] = [
                    'product_id' => (int)$cowProd['id'],
                    'quantity' => 1.0,
                    'custom_rate' => null,
                    'shift' => 'both',
                    'is_active' => true,
                ];
            }
        }

        return $subsList;
    }

    /**
     * Validate and parse opening / pending balance input (must be numeric and >= 0).
     *
     * @return array{valid: bool, value: float, error: ?string}
     */
    private function parseOpeningBalanceValue(mixed $raw): array
    {
        if ($raw === null || trim((string)$raw) === '') {
            return ['valid' => true, 'value' => 0.0, 'error' => null];
        }
        if (!is_numeric($raw)) {
            return ['valid' => false, 'value' => 0.0, 'error' => 'Pending / opening balance must be a valid number.'];
        }
        $val = round((float)$raw, 2);
        if ($val < 0) {
            return ['valid' => false, 'value' => 0.0, 'error' => 'Pending / opening balance cannot be negative.'];
        }
        return ['valid' => true, 'value' => $val, 'error' => null];
    }

    private function normalizeOpeningBalanceNote(mixed $raw): ?string
    {
        $note = trim((string)($raw ?? ''));
        if ($note === '') {
            return null;
        }
        return function_exists('mb_substr') ? mb_substr($note, 0, 255) : substr($note, 0, 255);
    }

    private function createCustomerRecord(
        int $tenantId,
        int $routeId,
        string $name,
        string $phone,
        string $address,
        string $status,
        array $subsList,
        float $openingBalance = 0.0,
        ?string $openingBalanceNote = null
    ): array {
        $newCustomerId = 0;
        $this->db->transaction(function () use ($tenantId, $routeId, $name, $phone, $address, $status, $subsList, $openingBalance, $openingBalanceNote, &$newCustomerId) {
            $this->db->execute(
                "INSERT INTO customers (tenant_id, route_id, name, phone, address, milk_types, status, opening_balance, opening_balance_note)
                 VALUES (?, ?, ?, ?, ?, 'cow', ?, ?, ?)",
                [$tenantId, $routeId, $name, $phone, $address, $status, round($openingBalance, 2), $openingBalanceNote]
            );
            $newCustomerId = (int)$this->db->lastInsertId();
            $this->productService->saveCustomerSubscriptions($tenantId, $newCustomerId, $subsList);
        });

        $created = $this->db->fetchOne(
            "SELECT c.*, r.name AS route_name 
             FROM customers c 
             LEFT JOIN routes r ON r.id = c.route_id 
             WHERE c.id = ? AND c.tenant_id = ?",
            [$newCustomerId, $tenantId]
        );
        $created['opening_balance'] = max(0.0, round((float)($created['opening_balance'] ?? 0.0), 2));
        $created['balance_due'] = $created['opening_balance'];
        $created['subscriptions'] = $subsList;
        return $created;
    }

    private function updateCustomerRecord(
        int $tenantId,
        int $id,
        int $routeId,
        string $name,
        string $phone,
        string $address,
        string $status,
        mixed $subsInput,
        ?float $openingBalance = null,
        bool $updateOpeningNote = false,
        ?string $openingBalanceNote = null
    ): array {
        $this->db->transaction(function () use ($tenantId, $id, $routeId, $name, $phone, $address, $status, $subsInput, $openingBalance, $updateOpeningNote, $openingBalanceNote) {
            $prevOpening = null;
            if ($openingBalance !== null) {
                $prevOpening = (float)$this->db->fetchValue(
                    "SELECT opening_balance FROM customers WHERE id = ? AND tenant_id = ?",
                    [$id, $tenantId]
                );
            }

            $setFields = "route_id = ?, name = ?, phone = ?, address = ?, status = ?";
            $params = [$routeId, $name, $phone, $address, $status];

            if ($openingBalance !== null) {
                $setFields .= ", opening_balance = ?";
                $params[] = round($openingBalance, 2);
            }
            if ($updateOpeningNote) {
                $setFields .= ", opening_balance_note = ?";
                $params[] = $openingBalanceNote;
            }

            $params[] = $id;
            $params[] = $tenantId;

            $this->db->execute(
                "UPDATE customers 
                 SET {$setFields}
                 WHERE id = ? AND tenant_id = ?",
                $params
            );

            if ($subsInput !== null && is_array($subsInput)) {
                $subsList = $this->parseSubscriptionsInput($tenantId, $subsInput, false);
                if (!empty($subsList)) {
                    $this->productService->saveCustomerSubscriptions($tenantId, $id, $subsList);
                }
            }

            if ($openingBalance !== null && $prevOpening !== null && abs($prevOpening - $openingBalance) > 0.009) {
                $this->billingService->reconcileCustomerInvoices($tenantId, $id);
            }
        });

        $updated = $this->db->fetchOne(
            "SELECT c.*, r.name AS route_name 
             FROM customers c 
             LEFT JOIN routes r ON r.id = c.route_id 
             WHERE c.id = ? AND c.tenant_id = ?",
            [$id, $tenantId]
        );
        $balanceSummary = $this->billingService->getCustomerBalanceSummary($tenantId, $id);
        $updated['opening_balance'] = max(0.0, round((float)($updated['opening_balance'] ?? 0.0), 2));
        $updated['opening_balance_note'] = ($updated['opening_balance_note'] ?? '') !== '' ? (string)$updated['opening_balance_note'] : null;
        $updated['balance_due'] = $balanceSummary['balance_due'];
        $updated['subscriptions'] = $this->db->fetchAll("SELECT * FROM customer_subscriptions WHERE customer_id = ? AND tenant_id = ?", [$id, $tenantId]);
        return $updated;
    }

    public function store(Request $request): void
    {
        Auth::requireApiTenantAdmin();
        $tenantId = $this->tenantId();
        $name = trim((string)$request->input('name', ''));
        $phone = trim((string)$request->input('phone', ''));
        $address = trim((string)$request->input('address', ''));
        $routeId = (int)$request->input('route_id', 0);
        $routeName = trim((string)$request->input('route_name', ''));
        $status = strtolower(trim((string)$request->input('status', 'active')));
        if (!in_array($status, ['active', 'inactive'], true)) {
            $status = 'active';
        }

        $routeId = $this->resolveRouteId($tenantId, $routeId, $routeName);

        $errors = $this->validate([
            'name' => $name,
            'phone' => $phone,
        ], [
            'name' => 'required',
            'phone' => 'required',
        ]);

        $openingParsed = $this->parseOpeningBalanceValue($request->input('opening_balance', null));
        if (!$openingParsed['valid']) {
            $errors['opening_balance'] = $openingParsed['error'];
        }

        if (!empty($errors)) {
            $this->jsonError('Validation failed', 422, 'VALIDATION_ERROR', $errors);
        }

        // Quota Guard Check
        if ($status === 'active' && !$this->quotaService->canCreateCustomer($tenantId)) {
            $quota = $this->quotaService->getTenantQuota($tenantId);
            $this->jsonError(
                'Customer limit reached for your current subscription plan. Please upgrade your quota capacity.',
                403,
                'QUOTA_EXCEEDED',
                ['quota' => $quota, 'upgrade_url' => '/api/subscription/upgrade']
            );
        }

        $subsList = $this->parseSubscriptionsInput($tenantId, $request->input('subscriptions', []), true);
        $openingNote = $this->normalizeOpeningBalanceNote($request->input('opening_balance_note', null));
        $created = $this->createCustomerRecord(
            $tenantId,
            $routeId,
            $name,
            $phone,
            $address,
            $status,
            $subsList,
            $openingParsed['value'],
            $openingNote
        );

        $this->jsonSuccess($created, 'Customer created successfully', 201);
    }

    public function update(Request $request, array $params): void
    {
        Auth::requireApiTenantAdmin();
        $tenantId = $this->tenantId();
        $id = (int)($params['id'] ?? 0);

        $customer = $this->db->fetchOne(
            "SELECT c.*, r.name AS route_name 
             FROM customers c 
             LEFT JOIN routes r ON r.id = c.route_id 
             WHERE c.id = ? AND c.tenant_id = ?",
            [$id, $tenantId]
        );

        if (!$customer) {
            $this->jsonError('Customer not found.', 404, 'NOT_FOUND');
        }

        $name = trim((string)$request->input('name', $customer['name']));
        $phone = trim((string)$request->input('phone', $customer['phone']));
        $address = trim((string)$request->input('address', $customer['address']));
        $routeId = (int)$request->input('route_id', 0);
        $routeName = trim((string)$request->input('route_name', ''));
        $status = strtolower(trim((string)$request->input('status', $customer['status'])));
        if (!in_array($status, ['active', 'inactive'], true)) {
            $status = 'active';
        }

        $routeId = $this->resolveRouteId($tenantId, $routeId, $routeName, (int)($customer['route_id'] ?? 0));

        $errors = $this->validate([
            'name' => $name,
            'phone' => $phone,
        ], [
            'name' => 'required',
            'phone' => 'required',
        ]);

        $hasOpeningBalance = $request->has('opening_balance');
        $openingBalanceVal = null;
        if ($hasOpeningBalance) {
            $openingParsed = $this->parseOpeningBalanceValue($request->input('opening_balance'));
            if (!$openingParsed['valid']) {
                $errors['opening_balance'] = $openingParsed['error'];
            } else {
                $openingBalanceVal = $openingParsed['value'];
            }
        }

        if (!empty($errors)) {
            $this->jsonError('Validation failed', 422, 'VALIDATION_ERROR', $errors);
        }

        // Quota Guard Check on activation
        if ($customer['status'] === 'inactive' && $status === 'active' && !$this->quotaService->canCreateCustomer($tenantId)) {
            $quota = $this->quotaService->getTenantQuota($tenantId);
            $this->jsonError(
                'Cannot activate customer: Active customer limit reached for your plan.',
                403,
                'QUOTA_EXCEEDED',
                ['quota' => $quota]
            );
        }

        $hasOpeningNote = $request->has('opening_balance_note');
        $openingNoteVal = $hasOpeningNote ? $this->normalizeOpeningBalanceNote($request->input('opening_balance_note')) : null;

        $updated = $this->updateCustomerRecord(
            $tenantId,
            $id,
            $routeId,
            $name,
            $phone,
            $address,
            $status,
            $request->input('subscriptions', null),
            $openingBalanceVal,
            $hasOpeningNote,
            $openingNoteVal
        );

        $this->jsonSuccess($updated, 'Customer updated successfully');
    }

    public function toggleStatus(Request $request, array $params): void
    {
        Auth::requireApiTenantAdmin();
        $tenantId = $this->tenantId();
        $id = (int)($params['id'] ?? 0);

        $customer = $this->db->fetchOne(
            "SELECT c.*, r.name AS route_name 
             FROM customers c 
             LEFT JOIN routes r ON r.id = c.route_id 
             WHERE c.id = ? AND c.tenant_id = ?",
            [$id, $tenantId]
        );

        if (!$customer) {
            $this->jsonError('Customer not found.', 404, 'NOT_FOUND');
        }

        $newStatus = $customer['status'] === 'active' ? 'inactive' : 'active';

        if ($newStatus === 'active' && !$this->quotaService->canCreateCustomer($tenantId)) {
            $quota = $this->quotaService->getTenantQuota($tenantId);
            $this->jsonError('Cannot activate customer: quota limit reached.', 403, 'QUOTA_EXCEEDED', ['quota' => $quota]);
        }

        $this->db->execute(
            "UPDATE customers SET status = ? WHERE id = ? AND tenant_id = ?",
            [$newStatus, $id, $tenantId]
        );

        $customer['status'] = $newStatus;
        $this->jsonSuccess($customer, "Customer status updated to {$newStatus}");
    }

    public function destroy(Request $request, array $params): void
    {
        Auth::requireApiTenantAdmin();
        $tenantId = $this->tenantId();
        $id = (int)($params['id'] ?? 0);

        $customer = $this->db->fetchOne(
            "SELECT id, name FROM customers WHERE id = ? AND tenant_id = ?",
            [$id, $tenantId]
        );

        if (!$customer) {
            $this->jsonError('Customer not found.', 404, 'NOT_FOUND');
        }

        // Foreign keys on customer_subscriptions, customer_leaves, daily_deliveries,
        // invoices, payments, and whatsapp_messages cascade on delete.
        $this->db->execute(
            "DELETE FROM customers WHERE id = ? AND tenant_id = ?",
            [$id, $tenantId]
        );

        $quota = $this->quotaService->getTenantQuota($tenantId);
        $this->jsonSuccess(
            ['id' => $id, 'name' => $customer['name']],
            "Customer '{$customer['name']}' deleted successfully",
            200,
            ['quota' => $quota]
        );
    }

    public function routes(Request $request): void
    {
        $tenantId = $this->tenantId();
        $routes = $this->routeService->getTenantRoutes($tenantId, true);
        $list = array_column($routes, 'name');
        $this->jsonSuccess($list);
    }

    public function monthDeliveries(Request $request, array $params): void
    {
        $tenantId = $this->tenantId();
        $customerId = (int)($params['id'] ?? 0);
        $year = (int)$request->get('year', date('Y'));
        $month = (int)$request->get('month', date('n'));

        if ($year < 2000 || $year > 2100) {
            $this->jsonError('Invalid year parameter.', 422, 'VALIDATION_ERROR');
            return;
        }
        if ($month < 1 || $month > 12) {
            $this->jsonError('Invalid month parameter.', 422, 'VALIDATION_ERROR');
            return;
        }

        try {
            $sheet = $this->deliveryService->getCustomerMonthSheet($tenantId, $customerId, $year, $month);
        } catch (\InvalidArgumentException $e) {
            $this->jsonError($e->getMessage(), 404, 'NOT_FOUND');
            return;
        } catch (\Throwable $e) {
            $this->jsonError('Failed to fetch customer month deliveries: ' . $e->getMessage(), 500, 'SERVER_ERROR');
            return;
        }

        $this->jsonSuccess($sheet);
    }

    public function saveMonthDeliveries(Request $request, array $params): void
    {
        $tenantId = $this->tenantId();
        $customerId = (int)($params['id'] ?? 0);
        $year = (int)$request->input('year', date('Y'));
        $month = (int)$request->input('month', date('n'));
        $days = (array)$request->input('days', []);

        if ($year < 2000 || $year > 2100) {
            $this->jsonError('Invalid year parameter.', 422, 'VALIDATION_ERROR');
            return;
        }
        if ($month < 1 || $month > 12) {
            $this->jsonError('Invalid month parameter.', 422, 'VALIDATION_ERROR');
            return;
        }

        try {
            $sheet = $this->deliveryService->saveCustomerMonthSheet($tenantId, $customerId, $year, $month, $days);
        } catch (\InvalidArgumentException $e) {
            $this->jsonError($e->getMessage(), 404, 'NOT_FOUND');
            return;
        } catch (\Throwable $e) {
            $this->jsonError('Failed to save customer month deliveries: ' . $e->getMessage(), 500, 'SERVER_ERROR');
            return;
        }

        $this->jsonSuccess($sheet, 'Customer monthly milk card updated successfully.');
    }

    public function sampleCsv(Request $request): void
    {
        Auth::requireApiTenantAdmin();
        $tenantId = $this->tenantId();
        $products = $this->productService->getTenantProducts($tenantId, true);
        $sample = $this->csvService->buildSampleCsv($products, false);
        $quota = $this->quotaService->getTenantQuota($tenantId);

        $this->jsonSuccess([
            'filename' => 'sample_customers.csv',
            'columns' => $sample['headers'],
            'csv' => $sample['csv'],
            'quota' => $quota,
        ], 'Sample customer CSV template generated');
    }

    public function exportCsv(Request $request): void
    {
        Auth::requireApiTenantAdmin();
        $tenantId = $this->tenantId();
        $products = $this->productService->getTenantProducts($tenantId, true);

        $customers = $this->db->fetchAll(
            "SELECT c.*, r.name AS route_name 
             FROM customers c 
             LEFT JOIN routes r ON r.id = c.route_id 
             WHERE c.tenant_id = ?
             ORDER BY r.name ASC, c.name ASC",
            [$tenantId]
        );

        $subscriptions = $this->db->fetchAll(
            "SELECT cs.*, p.code as product_code, p.default_rate as product_default_rate,
                    COALESCE(cs.custom_rate, p.default_rate) as effective_rate
             FROM customer_subscriptions cs
             JOIN products p ON p.id = cs.product_id
             WHERE cs.tenant_id = ? AND cs.is_active = 1",
            [$tenantId]
        );

        $subsMap = [];
        foreach ($subscriptions as $s) {
            $subsMap[(int)$s['customer_id']][] = $s;
        }
        foreach ($customers as &$c) {
            $c['subscriptions'] = $subsMap[(int)$c['id']] ?? [];
        }
        unset($c);

        $export = $this->csvService->buildExportCsv($customers, $products, false);
        $dateStr = date('Y-m-d');

        $this->jsonSuccess([
            'filename' => "customers_export_{$dateStr}.csv",
            'columns' => $export['headers'],
            'csv' => $export['csv'],
            'total_count' => count($customers),
        ], 'Customer CSV export generated');
    }

    public function importCsv(Request $request): void
    {
        Auth::requireApiTenantAdmin();
        $tenantId = $this->tenantId();

        $csvContent = (string)$request->input('csv_content', '');
        if ($csvContent === '') {
            $file = $request->file('csv_file');
            if ($file && !empty($file['tmp_name']) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $csvContent = (string)(file_get_contents($file['tmp_name']) ?: '');
            }
        }

        if (trim($csvContent) === '') {
            $this->jsonError('Please provide CSV content or upload a valid CSV file.', 422, 'VALIDATION_ERROR');
        }

        $rawUpdateExisting = $request->input('update_existing', true);
        $updateExisting = filter_var($rawUpdateExisting, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($updateExisting === null) {
            $updateExisting = !empty($rawUpdateExisting);
        }

        $products = $this->productService->getTenantProducts($tenantId, true);
        $existingCustomers = $this->db->fetchAll(
            "SELECT id, phone, status FROM customers WHERE tenant_id = ?",
            [$tenantId]
        );

        $parsed = $this->csvService->parseImportCsv($csvContent, $products, $existingCustomers, $updateExisting);
        if (!empty($parsed['error'])) {
            $this->jsonError((string)$parsed['error'], 422, 'VALIDATION_ERROR');
        }

        $quota = $this->quotaService->getTenantQuota($tenantId);
        $newActiveSlotsNeeded = (int)$parsed['new_active_slots_needed'];
        $remainingSlots = (int)($quota['remaining_slots'] ?? 0);

        if ($newActiveSlotsNeeded > $remainingSlots) {
            $planName = (string)($quota['plan_name'] ?? 'Free');
            $activeCustomers = (int)($quota['active_customers'] ?? 0);
            $maxAllowed = (int)($quota['max_allowed'] ?? 0);

            $message = !empty($quota['is_expired'])
                ? "Subscription expired! Your {$planName} plan reverted to the free limit ({$activeCustomers}/{$maxAllowed} active customers used, {$remainingSlots} slot(s) remaining), but this CSV requires {$newActiveSlotsNeeded} new active slot(s). Renew or upgrade your plan to import."
                : "Customer limit reached! Your {$planName} plan allows {$maxAllowed} active customers ({$activeCustomers} used, {$remainingSlots} remaining), but this CSV requires {$newActiveSlotsNeeded} new active slot(s).";

            $this->jsonError($message, 403, 'QUOTA_EXCEEDED', [
                'quota' => $quota,
                'required_slots' => $newActiveSlotsNeeded,
                'upgrade_url' => '/api/subscription/upgrade',
            ]);
        }

        $existingByPhone = $parsed['existing_by_phone'];
        $skipReasons = $parsed['skip_reasons'];
        $skipped = (int)$parsed['skipped'];
        $created = 0;
        $updated = 0;

        foreach ($parsed['operations'] as $op) {
            $phone = (string)$op['phone'];
            $payload = $op['payload'];
            $routeId = $this->resolveRouteId($tenantId, 0, (string)$payload['route_name']);
            $subsList = $this->parseSubscriptionsInput($tenantId, $payload['subscriptions'], false);

            if ($op['action'] === 'update' && isset($existingByPhone[$phone]['id'])) {
                $existingId = (int)$existingByPhone[$phone]['id'];
                $prevStatus = strtolower((string)($existingByPhone[$phone]['status'] ?? 'active'));
                if ($prevStatus === 'inactive' && $payload['status'] === 'active' && !$this->quotaService->canCreateCustomer($tenantId)) {
                    $quota = $this->quotaService->getTenantQuota($tenantId);
                    $this->jsonError(
                        "Quota reached! Created {$created} and updated {$updated} customers before hitting plan capacity.",
                        403,
                        'QUOTA_EXCEEDED',
                        ['quota' => $quota, 'created' => $created, 'updated' => $updated]
                    );
                }

                $updatedRow = $this->updateCustomerRecord(
                    $tenantId,
                    $existingId,
                    $routeId,
                    (string)$payload['name'],
                    $phone,
                    (string)$payload['address'],
                    (string)$payload['status'],
                    $subsList,
                    $payload['opening_balance'] ?? null,
                    array_key_exists('opening_balance_note', $payload) && $payload['opening_balance_note'] !== null,
                    $payload['opening_balance_note'] ?? null
                );
                $existingByPhone[$phone] = $updatedRow;
                $updated++;
            } else {
                if ($payload['status'] === 'active' && !$this->quotaService->canCreateCustomer($tenantId)) {
                    $quota = $this->quotaService->getTenantQuota($tenantId);
                    $this->jsonError(
                        "Quota reached! Created {$created} and updated {$updated} customers before hitting plan capacity.",
                        403,
                        'QUOTA_EXCEEDED',
                        ['quota' => $quota, 'created' => $created, 'updated' => $updated]
                    );
                }

                $createdRow = $this->createCustomerRecord(
                    $tenantId,
                    $routeId,
                    (string)$payload['name'],
                    $phone,
                    (string)$payload['address'],
                    (string)$payload['status'],
                    $subsList,
                    (float)($payload['opening_balance'] ?? 0.0),
                    $payload['opening_balance_note'] ?? null
                );
                $existingByPhone[$phone] = $createdRow;
                $created++;
            }
        }

        $updatedQuota = $this->quotaService->getTenantQuota($tenantId);

        $this->jsonSuccess([
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'skip_reasons' => $skipReasons,
            'quota' => $updatedQuota,
        ], "Import completed: {$created} created, {$updated} updated" . ($skipped > 0 ? ", {$skipped} skipped" : ''));
    }
}
