<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Auth;
use App\Core\Request;
use App\Services\BillingService;
use App\Services\WhatsAppService;

final class InvoiceApiController extends ApiBaseController
{
    private BillingService $billingService;
    private WhatsAppService $whatsAppService;

    public function __construct()
    {
        parent::__construct();
        $this->billingService = new BillingService();
        $this->whatsAppService = new WhatsAppService($this->db);
    }

    public function index(Request $request): void
    {
        Auth::requireApiTenantAdmin();
        $tenantId = $this->tenantId();
        $month = (int)$request->get('month', date('n'));
        $year = (int)$request->get('year', date('Y'));
        $status = trim((string)$request->get('status', ''));
        $search = trim((string)$request->get('q', ''));
        $customerId = (int)$request->get('customer_id', 0);
        $paginateRequested = ($request->get('page') !== null || $request->get('per_page') !== null);
        $page = max(1, (int)$request->get('page', 1));
        $perPage = max(1, min(100, (int)$request->get('per_page', 25)));

        $whereSql = " FROM invoices i
                      JOIN customers c ON c.id = i.customer_id
                      LEFT JOIN routes r ON r.id = c.route_id
                      WHERE i.tenant_id = ?";
        $params = [$tenantId];

        if ($month > 0) {
            $whereSql .= " AND i.billing_month = ?";
            $params[] = $month;
        }

        if ($year > 0) {
            $whereSql .= " AND i.billing_year = ?";
            $params[] = $year;
        }

        if (!empty($status)) {
            $whereSql .= " AND i.payment_status = ?";
            $params[] = $status;
        }

        if ($customerId > 0) {
            $whereSql .= " AND i.customer_id = ?";
            $params[] = $customerId;
        }

        if ($search !== '') {
            $like = "%{$search}%";
            $cleanId = ltrim($search, '#');
            if ($cleanId !== '' && ctype_digit($cleanId)) {
                $whereSql .= " AND (c.name LIKE ? OR c.phone LIKE ? OR c.address LIKE ? OR r.name LIKE ? OR i.id = ?)";
                array_push($params, $like, $like, $like, $like, (int)$cleanId);
            } else {
                $whereSql .= " AND (c.name LIKE ? OR c.phone LIKE ? OR c.address LIKE ? OR r.name LIKE ?)";
                array_push($params, $like, $like, $like, $like);
            }
        }

        // Compute summary totals across ALL matching invoices (not just the current page)
        $allMatching = $this->db->fetchAll(
            "SELECT i.id, i.final_amount, i.payment_status" . $whereSql,
            $params
        );
        $totalItems = count($allMatching);
        $allInvoiceIds = array_map(static fn(array $r): int => (int)$r['id'], $allMatching);
        $summaries = $this->billingService->getInvoicePaymentSummariesBatch($tenantId, $allInvoiceIds);

        $totalBilled = 0.0;
        $totalPaid = 0.0;
        $totalOutstanding = 0.0;
        $unpaidCount = 0;
        foreach ($allMatching as $m) {
            $invId = (int)$m['id'];
            $finalAmt = (float)($m['final_amount'] ?? 0.0);
            $summary = $summaries[$invId] ?? [
                'paid_amount' => ($m['payment_status'] ?? '') === 'paid' ? $finalAmt : 0.0,
                'balance_due' => ($m['payment_status'] ?? '') === 'paid' ? 0.0 : $finalAmt,
            ];
            $totalBilled += $finalAmt;
            $totalPaid += (float)$summary['paid_amount'];
            $totalOutstanding += (float)$summary['balance_due'];
            if (in_array(($m['payment_status'] ?? ''), ['unpaid', 'partial'], true)) {
                $unpaidCount++;
            }
        }

        $sql = "SELECT i.*, c.name as customer_name, c.phone as customer_phone, r.name as route_name"
             . $whereSql
             . " ORDER BY i.billing_year DESC, i.billing_month DESC, r.name ASC, c.name ASC";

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

        $invoices = $this->db->fetchAll($sql, $params);

        foreach ($invoices as &$inv) {
            $invId = (int)$inv['id'];
            $summary = $summaries[$invId] ?? [
                'paid_amount' => 0.0,
                'direct_paid' => 0.0,
                'carried_covered' => 0.0,
                'balance_due' => (float)$inv['final_amount'],
            ];
            $inv['total_units'] = (float)$inv['total_units'];
            $inv['milk_subtotal'] = (float)$inv['milk_subtotal'];
            $inv['additional_charges_total'] = (float)$inv['additional_charges_total'];
            $inv['tax_amount'] = (float)$inv['tax_amount'];
            $inv['previous_balance'] = (float)$inv['previous_balance'];
            $inv['final_amount'] = (float)$inv['final_amount'];
            $inv['paid_amount'] = $summary['paid_amount'];
            $inv['direct_paid'] = $summary['direct_paid'];
            $inv['carried_covered'] = $summary['carried_covered'];
            $inv['balance_due'] = $summary['balance_due'];
            if (!empty($inv['breakdown_json'])) {
                $inv['breakdown'] = json_decode((string)$inv['breakdown_json'], true);
            }
            unset($inv['breakdown_json']);
        }
        unset($inv);

        $this->jsonSuccess($invoices, 'Invoices retrieved', 200, [
            'total_count' => $totalItems,
            'month' => $month,
            'year' => $year,
            'q' => $search,
            'summary' => [
                'total_billed' => round($totalBilled, 2),
                'total_paid' => round($totalPaid, 2),
                'total_outstanding' => round($totalOutstanding, 2),
                'unpaid_count' => $unpaidCount,
            ],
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
        Auth::requireApiTenant();
        $tenantId = $this->tenantId();
        $id = (int)($params['id'] ?? 0);

        $invoice = $this->db->fetchOne(
            "SELECT i.*, c.name as customer_name, c.phone as customer_phone, c.address as customer_address, c.route_id as customer_route_id, r.name as route_name
             FROM invoices i
             JOIN customers c ON c.id = i.customer_id
             LEFT JOIN routes r ON r.id = c.route_id
             WHERE i.id = ? AND i.tenant_id = ?",
            [$id, $tenantId]
        );

        if (!$invoice) {
            $this->jsonError('Invoice not found.', 404, 'NOT_FOUND');
        }

        $this->assertRiderRouteAccess((int)($invoice['customer_route_id'] ?? 0));
        unset($invoice['customer_route_id']);

        $payments = $this->db->fetchAll(
            "SELECT * FROM payments WHERE invoice_id = ? AND tenant_id = ? ORDER BY payment_date ASC",
            [$id, $tenantId]
        );

        foreach ($payments as &$p) {
            $p['amount'] = (float)$p['amount'];
        }
        unset($p);

        $summary = $this->billingService->getInvoicePaymentSummary($tenantId, $id);

        $invoice['total_units'] = (float)$invoice['total_units'];
        $invoice['milk_subtotal'] = (float)$invoice['milk_subtotal'];
        $invoice['additional_charges_total'] = (float)$invoice['additional_charges_total'];
        $invoice['tax_amount'] = (float)$invoice['tax_amount'];
        $invoice['previous_balance'] = (float)$invoice['previous_balance'];
        $invoice['final_amount'] = (float)$invoice['final_amount'];
        $invoice['paid_amount'] = $summary['paid_amount'];
        $invoice['direct_paid'] = $summary['direct_paid'];
        $invoice['carried_covered'] = $summary['carried_covered'];
        $invoice['balance_due'] = $summary['balance_due'];
        $invoice['payment_status'] = $summary['payment_status'];

        $breakdown = !empty($invoice['breakdown_json']) ? json_decode((string)$invoice['breakdown_json'], true) : null;
        if (is_array($breakdown)) {
            $breakdown = $this->normalizeBreakdownDayCounts($breakdown, (int)$invoice['billing_year'], (int)$invoice['billing_month']);
        }
        unset($invoice['breakdown_json']);

        $settings = $this->db->fetchOne(
            "SELECT tax_enabled, tax_label, tax_percentage, tax_number, upi_id, invoice_footer_note, whatsapp_provider FROM tenant_settings WHERE tenant_id = ?",
            [$tenantId]
        );

        $whatsappMessage = $this->whatsAppService->getInvoiceMessageStatus($tenantId, $id);

        $this->jsonSuccess([
            'invoice' => $invoice,
            'breakdown' => $breakdown,
            'payments' => $payments,
            'summary' => [
                'final_amount' => $summary['final_amount'],
                'direct_paid' => $summary['direct_paid'],
                'carried_covered' => $summary['carried_covered'],
                'paid_amount' => $summary['paid_amount'],
                'balance_remaining' => $summary['balance_due'],
                'balance_due' => $summary['balance_due'],
                'status' => $summary['payment_status'],
            ],
            'settings' => $settings,
            'whatsapp_message' => $whatsappMessage,
        ]);
    }

    public function generateBatch(Request $request): void
    {
        Auth::requireApiTenantAdmin();
        $tenantId = $this->tenantId();
        $month = (int)$request->input('month', date('n'));
        $year = (int)$request->input('year', date('Y'));

        if ($month < 1 || $month > 12 || $year < 2020 || $year > 2050) {
            $this->jsonError('Invalid month or year.', 422, 'VALIDATION_ERROR');
        }

        $results = $this->billingService->generateBatchInvoices($tenantId, $year, $month);
        $count = count($results);

        $this->jsonSuccess([
            'generated_count' => $count,
            'invoices' => $results,
        ], "Batch generation completed: {$count} invoice(s) processed.");
    }

    public function generateSingle(Request $request): void
    {
        Auth::requireApiTenantAdmin();
        $tenantId = $this->tenantId();
        $customerId = (int)$request->input('customer_id', 0);
        $month = (int)$request->input('month', date('n'));
        $year = (int)$request->input('year', date('Y'));

        $errors = $this->validate([
            'customer_id' => $customerId,
            'month' => $month,
            'year' => $year,
        ], [
            'customer_id' => 'required|numeric',
            'month' => 'required|numeric',
            'year' => 'required|numeric',
        ]);

        if (!empty($errors)) {
            $this->jsonError('Validation failed', 422, 'VALIDATION_ERROR', $errors);
        }

        $customer = $this->db->fetchOne("SELECT id, name FROM customers WHERE id = ? AND tenant_id = ?", [$customerId, $tenantId]);
        if (!$customer) {
            $this->jsonError('Customer not found.', 404, 'NOT_FOUND');
        }

        $invoice = $this->billingService->generateOrUpdateInvoice($tenantId, $customerId, $year, $month);
        if (isset($invoice['invoice_id'])) {
            $invoice['id'] = (int)$invoice['invoice_id'];
        }

        $this->jsonSuccess($invoice, "Invoice generated successfully for {$customer['name']}.");
    }

    public function share(Request $request, array $params): void
    {
        Auth::requireApiTenant();
        $tenantId = $this->tenantId();
        $id = (int)($params['id'] ?? 0);

        $this->assertInvoiceRiderRoute($tenantId, $id);

        $payload = $this->whatsAppService->getInvoiceSharePayload($tenantId, $id);
        if (!$payload) {
            $this->jsonError('Invoice not found.', 404, 'NOT_FOUND');
        }

        $this->jsonSuccess($payload);
    }

    public function sendWhatsAppSingle(Request $request, array $params): void
    {
        Auth::requireApiTenant();
        $tenantId = $this->tenantId();
        $id = (int)($params['id'] ?? 0);

        $this->assertInvoiceRiderRoute($tenantId, $id);

        $settings = $this->db->fetchOne(
            "SELECT whatsapp_provider FROM tenant_settings WHERE tenant_id = ?",
            [$tenantId]
        );
        if (($settings['whatsapp_provider'] ?? 'browser') !== 'meta_cloud') {
            $this->jsonError(
                'Direct WhatsApp PDF sending is only available when "Meta Cloud API (Graph API)" is selected in Settings.',
                422,
                'WHATSAPP_PROVIDER_NOT_META_CLOUD'
            );
        }

        $provider = $request->input('provider');

        $result = $this->whatsAppService->sendSingleInvoiceNow($tenantId, $id, $provider ? (string)$provider : null);

        if ($result['success']) {
            $this->jsonSuccess($result, 'Invoice PDF successfully sent to customer on WhatsApp.');
        } else {
            $this->jsonError($result['error'] ?? 'Failed to send WhatsApp message.', 422, 'WHATSAPP_SEND_FAILED', $result);
        }
    }

    public function queueWhatsApp(Request $request): void
    {
        Auth::requireApiTenantAdmin();
        $tenantId = $this->tenantId();
        $invoiceIds = $request->post('invoice_ids');

        if (empty($invoiceIds) || !is_array($invoiceIds)) {
            // Also check raw json
            $json = $request->json();
            $invoiceIds = $json['invoice_ids'] ?? [];
        }

        if (empty($invoiceIds) || !is_array($invoiceIds)) {
            $this->jsonError('No invoices selected.', 422, 'VALIDATION_FAILED');
        }

        $cleanedIds = array_map('intval', $invoiceIds);
        $result = $this->whatsAppService->enqueueInvoices($tenantId, $cleanedIds);

        $this->jsonSuccess($result, "Successfully enqueued {$result['enqueued_count']} invoices for WhatsApp delivery.");
    }

    public function queueStats(Request $request): void
    {
        Auth::requireApiTenantAdmin();
        $tenantId = $this->tenantId();
        $stats = $this->whatsAppService->getQueueStats($tenantId);
        $this->jsonSuccess($stats);
    }

    public function retryWhatsApp(Request $request, array $params): void
    {
        Auth::requireApiTenantAdmin();
        $tenantId = $this->tenantId();
        $id = (int)($params['id'] ?? 0);

        $success = $this->whatsAppService->retryMessage($id, $tenantId);
        if ($success) {
            $this->jsonSuccess(null, 'Message re-queued for delivery.');
        } else {
            $this->jsonError('Message not found or already processed.', 404, 'NOT_FOUND');
        }
    }

    public function publicShow(Request $request, array $params): void
    {
        $id = (int)($params['id'] ?? 0);
        $token = (string)$request->get('token', '');

        $invoice = $this->db->fetchOne(
            "SELECT i.*, c.name as customer_name, c.phone as customer_phone, c.address as customer_address, r.name as route_name
             FROM invoices i
             JOIN customers c ON c.id = i.customer_id
             JOIN routes r ON r.id = c.route_id
             WHERE i.id = ?",
            [$id]
        );

        if (!$invoice) {
            $this->jsonError('Invoice not found.', 404, 'NOT_FOUND');
        }

        if (!WhatsAppService::verifyInvoiceToken((int)$invoice['id'], (int)$invoice['tenant_id'], $token)) {
            $this->jsonError('Invalid or expired bill token.', 403, 'FORBIDDEN');
        }

        $tenantId = (int)$invoice['tenant_id'];
        $summary = $this->billingService->getInvoicePaymentSummary($tenantId, (int)$invoice['id']);
        $invoice['paid_amount'] = $summary['paid_amount'];
        $invoice['balance_due'] = $summary['balance_due'];
        $tenant = $this->db->fetchOne("SELECT * FROM tenants WHERE id = ?", [$tenantId]) ?? [];
        $settings = $this->db->fetchOne("SELECT * FROM tenant_settings WHERE tenant_id = ?", [$tenantId]) ?? [];
        $breakdown = !empty($invoice['breakdown_json']) ? json_decode((string)$invoice['breakdown_json'], true) : [];
        if (is_array($breakdown)) {
            $breakdown = $this->normalizeBreakdownDayCounts($breakdown, (int)$invoice['billing_year'], (int)$invoice['billing_month']);
        }

        $this->jsonSuccess([
            'invoice' => $invoice,
            'summary' => $summary,
            'tenant' => $tenant,
            'settings' => $settings,
            'breakdown' => $breakdown,
        ]);
    }

    private function normalizeBreakdownDayCounts(array $breakdown, int $year, int $month): array
    {
        if (function_exists('buildCalendarMatrix') && (empty($breakdown['calendar_matrix']) || !empty($breakdown['itemized_deliveries']))) {
            $matrixInput = $breakdown;
            if (!empty($breakdown['itemized_deliveries'])) {
                unset($matrixInput['calendar_matrix']);
            }
            $matrixData = buildCalendarMatrix($matrixInput, $year, $month);
            $breakdown['calendar_matrix'] = $matrixData['matrix'] ?? [];
            $breakdown['first_day_of_week'] = $matrixData['first_day_of_week'] ?? 1;
            $breakdown['days_in_month'] = $matrixData['days_in_month'] ?? 30;
        }

        if (function_exists('summarizeCalendarMatrixDays') && !empty($breakdown['calendar_matrix']) && is_array($breakdown['calendar_matrix'])) {
            $dayCounts = summarizeCalendarMatrixDays($breakdown['calendar_matrix']);
            $breakdown['delivered_days'] = $dayCounts['delivered_days'];
            $breakdown['distinct_delivered_days'] = $dayCounts['delivered_days'];
            $breakdown['skipped_days'] = $dayCounts['skipped_days'];
            $breakdown['leave_days'] = $dayCounts['leave_days'];
        } elseif (isset($breakdown['distinct_delivered_days'])) {
            $breakdown['delivered_days'] = (int)$breakdown['distinct_delivered_days'];
        }

        return $breakdown;
    }

    private function assertInvoiceRiderRoute(int $tenantId, int $invoiceId): void
    {
        if (!Auth::isDeliveryBoy()) {
            return;
        }
        $row = $this->db->fetchOne(
            "SELECT c.route_id
             FROM invoices i
             JOIN customers c ON c.id = i.customer_id
             WHERE i.id = ? AND i.tenant_id = ?",
            [$invoiceId, $tenantId]
        );
        if (!$row) {
            $this->jsonError('Invoice not found.', 404, 'NOT_FOUND');
        }
        $this->assertRiderRouteAccess((int)($row['route_id'] ?? 0));
    }

    private function assertRiderRouteAccess(int $customerRouteId): void
    {
        if (!Auth::isDeliveryBoy()) {
            return;
        }
        $assignedRouteId = Auth::assignedRouteId();
        if ($assignedRouteId !== null && $customerRouteId !== $assignedRouteId) {
            $this->jsonError(
                'Forbidden: This invoice belongs to a different delivery route.',
                403,
                'FORBIDDEN_ROUTE'
            );
        }
    }
}
