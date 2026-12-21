<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Auth;
use App\Core\Request;
use App\Services\BillingService;
use App\Services\DeliveryService;
use App\Services\QuotaService;

final class DashboardApiController extends ApiBaseController
{
    private DeliveryService $deliveryService;
    private QuotaService $quotaService;
    private BillingService $billingService;

    public function __construct()
    {
        parent::__construct();
        Auth::requireApiTenantAdmin();
        $this->deliveryService = new DeliveryService();
        $this->quotaService = new QuotaService();
        $this->billingService = new BillingService();
    }

    public function stats(Request $request): void
    {
        $tenantId = $this->tenantId();
        $today = date('Y-m-d');
        $currentMonth = (int)date('n');
        $currentYear = (int)date('Y');

        $morningStats = $this->deliveryService->getShiftStats($tenantId, $today, 'morning');
        $eveningStats = $this->deliveryService->getShiftStats($tenantId, $today, 'evening');
        $quota = $this->quotaService->getTenantQuota($tenantId);

        // Month-to-date invoicing & collection (accounting for partial payments)
        $monthInvoices = $this->db->fetchAll(
            "SELECT id, final_amount FROM invoices WHERE tenant_id = ? AND billing_month = ? AND billing_year = ?",
            [$tenantId, $currentMonth, $currentYear]
        );
        $monthIds = array_map(fn($r) => (int)$r['id'], $monthInvoices);
        $monthSummaries = $this->billingService->getInvoicePaymentSummariesBatch($tenantId, $monthIds);

        $totalBilled = 0.0;
        $totalInvoiceCollected = 0.0;
        $pendingBalance = 0.0;
        foreach ($monthInvoices as $mi) {
            $id = (int)$mi['id'];
            $s = $monthSummaries[$id] ?? ['final_amount' => (float)$mi['final_amount'], 'paid_amount' => 0.0, 'balance_due' => (float)$mi['final_amount']];
            $totalBilled += $s['final_amount'];
            $totalInvoiceCollected += $s['paid_amount'];
            $pendingBalance += $s['balance_due'];
        }

        $paymentsThisMonth = (float)$this->db->fetchValue(
            "SELECT COALESCE(SUM(amount), 0) FROM payments
             WHERE tenant_id = ? AND MONTH(payment_date) = ? AND YEAR(payment_date) = ?",
            [$tenantId, $currentMonth, $currentYear]
        );

        $unpaidInvoicesCount = (int)$this->db->fetchValue(
            "SELECT COUNT(*) FROM invoices WHERE tenant_id = ? AND payment_status IN ('unpaid', 'partial')",
            [$tenantId]
        );

        // Include remaining opening balances for customers who do not have any generated invoice yet
        // (once an invoice exists, opening_balance is already carried into invoice final_amount/balance_due)
        $uninvoicedOpeningRows = $this->db->fetchAll(
            "SELECT c.id, c.opening_balance, COALESCE(SUM(p.amount), 0) AS total_paid
             FROM customers c
             LEFT JOIN payments p ON p.customer_id = c.id AND p.tenant_id = c.tenant_id
             WHERE c.tenant_id = ?
               AND c.opening_balance > 0
               AND NOT EXISTS (
                   SELECT 1 FROM invoices i WHERE i.tenant_id = c.tenant_id AND i.customer_id = c.id
               )
             GROUP BY c.id, c.opening_balance",
            [$tenantId]
        );
        $openingPendingBalance = 0.0;
        $customersWithOpeningDue = 0;
        foreach ($uninvoicedOpeningRows as $row) {
            $rem = max(0.0, round((float)$row['opening_balance'] - (float)$row['total_paid'], 2));
            if ($rem > 0.009) {
                $openingPendingBalance += $rem;
                $customersWithOpeningDue++;
            }
        }
        $openingPendingBalance = round($openingPendingBalance, 2);

        $recentDeliveries = $this->db->fetchAll(
            "SELECT dd.*, c.name AS customer_name, r.name AS route_name
             FROM daily_deliveries dd
             JOIN customers c ON c.id = dd.customer_id
             JOIN routes r ON r.id = c.route_id
             WHERE dd.tenant_id = ?
             ORDER BY dd.delivery_date DESC, dd.updated_at DESC
             LIMIT 8",
            [$tenantId]
        );

        $this->jsonSuccess([
            'date' => $today,
            'shifts' => [
                'morning' => $morningStats,
                'evening' => $eveningStats,
            ],
            'quota' => $quota,
            'billing_month' => [
                'month' => $currentMonth,
                'year' => $currentYear,
                'invoices_generated' => count($monthInvoices),
                'total_billed' => round($totalBilled, 2),
                'total_collected' => round(max($paymentsThisMonth, $totalInvoiceCollected), 2),
                'pending_balance' => round($pendingBalance + $openingPendingBalance, 2),
                'opening_pending_balance' => $openingPendingBalance,
                'customers_with_opening_due' => $customersWithOpeningDue,
                'unpaid_invoices_count' => $unpaidInvoicesCount,
            ],
            'unpaid_invoices_count' => $unpaidInvoicesCount,
            'recent_deliveries' => $recentDeliveries,
        ]);
    }
}
