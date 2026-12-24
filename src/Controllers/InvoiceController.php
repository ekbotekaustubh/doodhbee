<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiClient;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\PdfExportService;

final class InvoiceController
{
    public function index(Request $request): void
    {
        Auth::requireTenantAdmin();
        $year = (int)$request->get('year', (int)date('Y'));
        $month = (int)$request->get('month', (int)date('m'));
        $status = (string)$request->get('status', '');
        $search = trim((string)$request->get('q', ''));
        $page = max(1, (int)$request->get('page', 1));
        $perPage = (int)$request->get('per_page', 25);
        if (!in_array($perPage, [10, 25, 50, 100], true)) {
            $perPage = 25;
        }

        // 1. Fetch invoices list via REST API (paginated, search & KPI summary span whole dataset)
        $res = ApiClient::get('/api/invoices', [
            'year' => $year,
            'month' => $month,
            'status' => $status,
            'q' => $search,
            'page' => $page,
            'per_page' => $perPage,
        ]);
        $invoices = $res['data'] ?? [];
        $pagination = $res['meta']['pagination'] ?? [
            'current_page' => $page,
            'per_page' => $perPage,
            'total_items' => count($invoices),
            'total_pages' => 1,
            'has_prev' => false,
            'has_next' => false,
        ];

        // 2. Fetch active customer count via REST API (meta total_count avoids fetching full rows)
        $custRes = ApiClient::get('/api/customers', ['status' => 'active', 'page' => 1, 'per_page' => 1]);
        $activeCustomersCount = (int)($custRes['meta']['total_count'] ?? count($custRes['data'] ?? []));

        // Compute summaries across ALL matching invoices (prefer API meta.summary)
        $apiSummary = $res['meta']['summary'] ?? null;
        if (is_array($apiSummary)) {
            $totalBilled = (float)($apiSummary['total_billed'] ?? 0.0);
            $totalPaid = (float)($apiSummary['total_paid'] ?? 0.0);
            $totalOutstanding = (float)($apiSummary['total_outstanding'] ?? 0.0);
            $unpaidCount = (int)($apiSummary['unpaid_count'] ?? 0);
        } else {
            $totalBilled = 0.0;
            $totalPaid = 0.0;
            $totalOutstanding = 0.0;
            $unpaidCount = 0;
            foreach ($invoices as $inv) {
                $finalAmt = (float)($inv['final_amount'] ?? 0.0);
                $paidAmt = isset($inv['paid_amount'])
                    ? (float)$inv['paid_amount']
                    : (($inv['payment_status'] ?? '') === 'paid' ? $finalAmt : 0.0);
                $balDue = isset($inv['balance_due'])
                    ? (float)$inv['balance_due']
                    : max(0.0, round($finalAmt - $paidAmt, 2));

                $totalBilled += $finalAmt;
                $totalPaid += $paidAmt;
                $totalOutstanding += $balDue;
                if (in_array(($inv['payment_status'] ?? ''), ['unpaid', 'partial'], true)) {
                    $unpaidCount++;
                }
            }
        }

        // Fetch WhatsApp Queue Stats via REST API
        $queueRes = ApiClient::get('/api/invoices/whatsapp-queue');
        $queueStats = $queueRes['data'] ?? ['pending' => 0, 'processing' => 0, 'sent' => 0, 'failed' => 0, 'total' => 0];

        // Fetch tenant settings via REST API to check configured WhatsApp provider
        $settingsRes = ApiClient::get('/api/settings');
        $settings = $settingsRes['data']['settings'] ?? [];
        $whatsappProvider = $settings['whatsapp_provider'] ?? 'browser';

        View::render('invoices/index', [
            'invoices' => $invoices,
            'year' => $year,
            'month' => $month,
            'selectedStatus' => $status,
            'search' => $search,
            'perPage' => $perPage,
            'pagination' => $pagination,
            'totalBilled' => round($totalBilled, 2),
            'totalPaid' => round($totalPaid, 2),
            'totalOutstanding' => round($totalOutstanding, 2),
            'unpaidCount' => $unpaidCount,
            'activeCustomersCount' => $activeCustomersCount,
            'queueStats' => $queueStats,
            'whatsappProvider' => $whatsappProvider,
            'success' => Auth::flash('success'),
            'error' => Auth::flash('error'),
        ], 'main');
    }

    public function generateBatch(Request $request): void
    {
        Auth::requireTenantAdmin();
        $year = (int)$request->post('year', (int)date('Y'));
        $month = (int)$request->post('month', (int)date('m'));

        // Batch generate via REST API
        $res = ApiClient::post('/api/invoices/generate-batch', [
            'year' => $year,
            'month' => $month,
        ]);

        if ($res['success']) {
            $count = $res['data']['generated_count'] ?? 0;
            Auth::flash('success', "Successfully generated {$count} invoices for " . sprintf('%02d/%04d', $month, $year) . "!");
        } else {
            Auth::flash('error', $res['error'] ?? 'Batch invoice generation failed.');
        }

        Response::redirect(url("/invoices?year={$year}&month={$month}"));
    }

    public function generateSingle(Request $request): void
    {
        Auth::requireTenantAdmin();
        $customerId = (int)$request->post('customer_id');
        $year = (int)$request->post('year', (int)date('Y'));
        $month = (int)$request->post('month', (int)date('m'));

        // Single invoice generation via REST API
        $res = ApiClient::post('/api/invoices/generate-single', [
            'customer_id' => $customerId,
            'year' => $year,
            'month' => $month,
        ]);

        if ($res['success'] && !empty($res['data'])) {
            $bill = $res['data'];
            $invoiceId = $bill['id'] ?? $bill['invoice_id'] ?? 0;
            Auth::flash('success', "Invoice updated for customer ({$month}/{$year}).");
            Response::redirect(url("/invoices/{$invoiceId}"));
        } else {
            Auth::flash('error', $res['error'] ?? 'Failed to generate customer invoice.');
            Response::redirect(url('/invoices'));
        }
    }

    public function show(Request $request, array $params): void
    {
        Auth::requireTenantAdmin();
        $id = (int)($params['id'] ?? 0);

        // Fetch invoice details via REST API
        $res = ApiClient::get("/api/invoices/{$id}");
        if (!$res['success'] || empty($res['data']['invoice'])) {
            Auth::flash('error', 'Invoice not found.');
            Response::redirect(url('/invoices'));
        }

        $data = $res['data'];
        $invoice = $data['invoice'];
        $breakdown = $this->ensureBreakdownMatrix($data['breakdown'] ?? [], $invoice);
        $payments = $data['payments'] ?? [];
        $summary = $data['summary'] ?? [];
        $settings = $data['settings'] ?? [];
        $tenant = Auth::tenant();

        View::render('invoices/show', [
            'invoice' => $invoice,
            'breakdown' => $breakdown,
            'tenant' => $tenant,
            'settings' => $settings,
            'payments' => $payments,
            'summary' => $summary,
            'whatsappMessage' => $data['whatsapp_message'] ?? null,
            'success' => Auth::flash('success'),
            'error' => Auth::flash('error'),
        ], 'main');
    }

    public function printA4(Request $request, array $params): void
    {
        Auth::requireTenantAdmin();
        $id = (int)($params['id'] ?? 0);

        $res = ApiClient::get("/api/invoices/{$id}");
        if (!$res['success'] || empty($res['data']['invoice'])) {
            Response::error('Invoice not found', 404);
        }

        $data = $res['data'];
        $invoice = $data['invoice'];
        $breakdown = $this->ensureBreakdownMatrix($data['breakdown'] ?? [], $invoice);
        $settings = $data['settings'] ?? [];
        $summary = $data['summary'] ?? [];
        $tenant = Auth::tenant();

        View::render('invoices/a4', [
            'invoice' => $invoice,
            'breakdown' => $breakdown,
            'summary' => $summary,
            'tenant' => $tenant,
            'settings' => $settings,
        ], 'print');
    }

    public function printThermal(Request $request, array $params): void
    {
        Auth::requireTenantAdmin();
        $id = (int)($params['id'] ?? 0);
        $format = (string)$request->get('format', '80mm');

        $res = ApiClient::get("/api/invoices/{$id}");
        if (!$res['success'] || empty($res['data']['invoice'])) {
            Response::error('Invoice not found', 404);
        }

        $data = $res['data'];
        $invoice = $data['invoice'];
        $breakdown = $this->ensureBreakdownMatrix($data['breakdown'] ?? [], $invoice);
        $settings = $data['settings'] ?? [];
        $summary = $data['summary'] ?? [];
        $tenant = Auth::tenant();

        View::render('invoices/thermal', [
            'invoice' => $invoice,
            'breakdown' => $breakdown,
            'summary' => $summary,
            'tenant' => $tenant,
            'settings' => $settings,
            'format' => $format,
        ], 'print');
    }

    public function downloadPdf(Request $request, array $params): void
    {
        Auth::requireTenantAdmin();
        $id = (int)($params['id'] ?? 0);
        $type = (string)$request->get('type', 'a4');

        $res = ApiClient::get("/api/invoices/{$id}");
        if (!$res['success'] || empty($res['data']['invoice'])) {
            Response::error('Invoice not found', 404);
        }

        $data = $res['data'];
        $invoice = $data['invoice'];
        $breakdown = $this->ensureBreakdownMatrix($data['breakdown'] ?? [], $invoice);
        $settings = $data['settings'] ?? [];
        $summary = $data['summary'] ?? [];
        $tenant = Auth::tenant();

        $viewName = str_starts_with($type, 'thermal') ? 'invoices/thermal' : 'invoices/a4';
        $paper = match ($type) {
            'thermal80' => 'thermal80',
            'thermal58' => 'thermal58',
            default => 'A4',
        };

        $html = View::renderPartial($viewName, [
            'invoice' => $invoice,
            'breakdown' => $breakdown,
            'summary' => $summary,
            'tenant' => $tenant,
            'settings' => $settings,
            'format' => $type === 'thermal58' ? '58mm' : '80mm',
            'isPdf' => true,
        ]);

        $filename = "Invoice-{$invoice['billing_year']}-{$invoice['billing_month']}-" . preg_replace('/[^a-zA-Z0-9_-]/', '_', (string)($invoice['customer_name'] ?? 'Bill')) . ".pdf";
        PdfExportService::streamPdf($html, $filename, $paper);
    }

    public function recordPayment(Request $request, array $params): void
    {
        Auth::requireTenantAdmin();
        $invoiceId = (int)($params['id'] ?? 0);
        $customerId = (int)$request->post('customer_id', 0);
        $amount = (float)$request->post('amount');
        $paymentDate = trim((string)$request->post('payment_date', date('Y-m-d')));
        $paymentMethod = (string)$request->post('payment_method', 'cash');
        $referenceNo = trim((string)$request->post('reference_no', ''));
        $notes = trim((string)$request->post('notes', ''));
        $redirectTo = (string)$request->post('redirect_to', '');

        // Resolve customer_id from invoice API if omitted in form
        if ($customerId <= 0 && $invoiceId > 0) {
            $invRes = ApiClient::get("/api/invoices/{$invoiceId}");
            $customerId = (int)($invRes['data']['invoice']['customer_id'] ?? 0);
        }

        // Record payment via REST API
        $res = ApiClient::post('/api/payments', [
            'customer_id' => $customerId,
            'invoice_id' => $invoiceId,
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

        if ($redirectTo === 'list') {
            $year = (int)$request->post('year', (int)date('Y'));
            $month = (int)$request->post('month', (int)date('m'));
            Response::redirect(url("/invoices?year={$year}&month={$month}"));
        }
        Response::redirect(url("/invoices/{$invoiceId}"));
    }

    public function deletePayment(Request $request, array $params): void
    {
        Auth::requireTenantAdmin();
        $invoiceId = (int)($params['id'] ?? 0);
        $paymentId = (int)($params['payment_id'] ?? 0);

        $res = ApiClient::delete("/api/payments/{$paymentId}");
        if ($res['success']) {
            Auth::flash('success', 'Payment voided and removed successfully. Invoice balances updated.');
        } else {
            Auth::flash('error', $res['error'] ?? 'Failed to void payment.');
        }

        Response::redirect(url("/invoices/{$invoiceId}"));
    }

    public function whatsappSingle(Request $request, array $params): void
    {
        Auth::requireTenantAdmin();
        $id = (int)($params['id'] ?? 0);
        $res = ApiClient::get("/api/invoices/{$id}/share");

        if (!$res['success'] || empty($res['data']['whatsapp_url'])) {
            Auth::flash('error', $res['error'] ?? 'Failed to generate WhatsApp share link.');
            Response::redirect(url('/invoices'));
        }

        $waUrl = $res['data']['whatsapp_url'];

        // If client requests JSON, return it
        if ($request->isAjax() || str_contains((string)($request->getHeader('accept') ?? $request->server('HTTP_ACCEPT', '')), 'application/json')) {
            Response::json($res['data']);
        }

        Response::redirect($waUrl);
    }

    public function whatsappSendNow(Request $request, array $params): void
    {
        Auth::requireTenantAdmin();
        $id = (int)($params['id'] ?? 0);
        $provider = $request->post('provider');

        $res = ApiClient::post("/api/invoices/{$id}/send-whatsapp", [
            'provider' => $provider,
        ]);

        if ($res['success']) {
            Auth::flash('success', $res['message'] ?? 'Invoice PDF sent to customer on WhatsApp!');
        } else {
            Auth::flash('error', $res['error'] ?? 'Failed to send WhatsApp message.');
        }

        if ($request->isAjax() || str_contains((string)($request->getHeader('accept') ?? $request->server('HTTP_ACCEPT', '')), 'application/json')) {
            Response::json($res);
        }

        Response::redirect(url("/invoices/{$id}"));
    }

    public function whatsappBulkQueue(Request $request): void
    {
        Auth::requireTenantAdmin();
        $invoiceIds = $request->post('invoice_ids');
        $year = (int)$request->post('year', (int)date('Y'));
        $month = (int)$request->post('month', (int)date('m'));

        if (empty($invoiceIds) || !is_array($invoiceIds)) {
            Auth::flash('error', 'No invoices selected to send.');
            Response::redirect(url("/invoices?year={$year}&month={$month}"));
        }

        $res = ApiClient::post('/api/invoices/whatsapp-queue', [
            'invoice_ids' => array_map('intval', $invoiceIds),
        ]);

        if ($res['success']) {
            $enqueued = $res['data']['enqueued_count'] ?? count($invoiceIds);
            Auth::flash('success', "Queued {$enqueued} invoices for background WhatsApp delivery!");
        } else {
            Auth::flash('error', $res['error'] ?? 'Failed to enqueue WhatsApp messages.');
        }

        Response::redirect(url("/invoices?year={$year}&month={$month}"));
    }

    public function whatsappRetry(Request $request, array $params): void
    {
        Auth::requireTenantAdmin();
        $id = (int)($params['id'] ?? 0);
        $year = (int)$request->get('year', (int)date('Y'));
        $month = (int)$request->get('month', (int)date('m'));

        $res = ApiClient::post("/api/invoices/whatsapp-queue/{$id}/retry");

        if ($res['success']) {
            Auth::flash('success', 'Message re-queued for delivery.');
        } else {
            Auth::flash('error', $res['error'] ?? 'Failed to re-queue message.');
        }

        Response::redirect(url("/invoices?year={$year}&month={$month}"));
    }

    public function publicPdf(Request $request, array $params): void
    {
        $id = (int)($params['id'] ?? 0);
        $token = (string)$request->get('token', '');

        $res = ApiClient::get("/api/public/invoices/{$id}", ['token' => $token]);
        if (!$res['success'] || empty($res['data']['invoice'])) {
            Response::error($res['error'] ?? 'Invoice not found or unauthorized access.', 403);
        }

        $data = $res['data'];
        $invoice = $data['invoice'];
        $breakdown = $this->ensureBreakdownMatrix($data['breakdown'] ?? [], $invoice);
        $tenant = $data['tenant'] ?? [];
        $settings = $data['settings'] ?? [];
        $summary = $data['summary'] ?? [];

        $html = View::renderPartial('invoices/a4', [
            'invoice' => $invoice,
            'breakdown' => $breakdown,
            'summary' => $summary,
            'tenant' => $tenant,
            'settings' => $settings,
            'isPdf' => true,
        ]);

        $cleanCustName = preg_replace('/[^a-zA-Z0-9_-]/', '_', (string)($invoice['customer_name'] ?? 'Bill'));
        $filename = "Milk-Bill-{$invoice['billing_year']}-{$invoice['billing_month']}-{$cleanCustName}.pdf";
        PdfExportService::streamPdf($html, $filename, 'A4');
    }

    private function ensureBreakdownMatrix(array $breakdown, array $invoice): array
    {
        if (function_exists('buildCalendarMatrix') && (empty($breakdown['calendar_matrix']) || !empty($breakdown['itemized_deliveries']))) {
            $matrixInput = $breakdown;
            if (!empty($breakdown['itemized_deliveries'])) {
                // Recompute from itemized_deliveries so older cached matrices pick up leave/skip fixes
                unset($matrixInput['calendar_matrix']);
            }
            $matrixData = buildCalendarMatrix($matrixInput, (int)($invoice['billing_year'] ?? date('Y')), (int)($invoice['billing_month'] ?? date('m')));
            $breakdown['calendar_matrix'] = $matrixData['matrix'] ?? [];
            $breakdown['first_day_of_week'] = $matrixData['first_day_of_week'] ?? 1;
            $breakdown['days_in_month'] = $matrixData['days_in_month'] ?? 30;
        }

        // Normalize day counters from the unique-date calendar matrix so previously generated
        // invoices (which cached shift counts under *_days) always show true calendar days.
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
}
