<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Auth;
use App\Core\Request;
use App\Services\BillingService;

final class PaymentApiController extends ApiBaseController
{
    private BillingService $billingService;

    public function __construct()
    {
        parent::__construct();
        Auth::requireApiTenantAdmin();
        $this->billingService = new BillingService();
    }

    public function invoicePayments(Request $request, array $params): void
    {
        $tenantId = $this->tenantId();
        $invoiceId = (int)($params['id'] ?? 0);

        $invoice = $this->db->fetchOne("SELECT id, customer_id, final_amount, payment_status FROM invoices WHERE id = ? AND tenant_id = ?", [$invoiceId, $tenantId]);
        if (!$invoice) {
            $this->jsonError('Invoice not found.', 404, 'NOT_FOUND');
        }

        $payments = $this->db->fetchAll(
            "SELECT * FROM payments WHERE invoice_id = ? AND tenant_id = ? ORDER BY payment_date DESC, id DESC",
            [$invoiceId, $tenantId]
        );
        foreach ($payments as &$p) {
            $p['amount'] = (float)$p['amount'];
        }
        unset($p);

        $summary = $this->billingService->getInvoicePaymentSummary($tenantId, $invoiceId);

        $this->jsonSuccess($payments, 'Payments retrieved', 200, [
            'invoice_amount' => $summary['final_amount'],
            'direct_paid' => $summary['direct_paid'],
            'carried_covered' => $summary['carried_covered'],
            'total_paid' => $summary['paid_amount'],
            'balance_due' => $summary['balance_due'],
            'status' => $summary['payment_status'],
        ]);
    }

    public function store(Request $request): void
    {
        $tenantId = $this->tenantId();
        $customerId = (int)$request->input('customer_id', 0);
        $invoiceId = (int)$request->input('invoice_id', 0);
        $amount = round((float)$request->input('amount', 0.0), 2);
        $paymentDate = trim((string)$request->input('payment_date', date('Y-m-d')));
        if ($paymentDate === '') {
            $paymentDate = date('Y-m-d');
        }
        $rawMethod = $request->input('payment_method', $request->input('payment_mode', 'upi'));
        $method = strtolower(trim((string)$rawMethod));
        $refNo = trim((string)$request->input('reference_no', $request->input('reference_number', '')));
        $notes = trim((string)$request->input('notes', ''));

        $errors = $this->validate([
            'customer_id' => $customerId,
            'amount' => $amount,
            'payment_date' => $paymentDate,
        ], [
            'customer_id' => 'required|numeric',
            'amount' => 'required|numeric',
            'payment_date' => 'required',
        ]);

        if ($amount <= 0) {
            $errors['amount'] = 'Payment amount must be greater than 0.';
        }

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $paymentDate)) {
            $errors['payment_date'] = 'Invalid payment date format (expected YYYY-MM-DD).';
        }

        if (!in_array($method, ['upi', 'cash', 'bank_transfer', 'cheque', 'other'], true)) {
            $method = 'upi';
        }

        if (!empty($errors)) {
            $this->jsonError('Validation failed', 422, 'VALIDATION_ERROR', $errors);
        }

        $customer = $this->db->fetchOne("SELECT id, name FROM customers WHERE id = ? AND tenant_id = ?", [$customerId, $tenantId]);
        if (!$customer) {
            $this->jsonError('Customer not found.', 404, 'NOT_FOUND');
        }

        // Ensure all invoices for this customer are reconciled before checking payable balance
        $this->billingService->reconcileCustomerInvoices($tenantId, $customerId);

        // Multi-tenant isolation guard & overpayment prevention
        if ($invoiceId > 0) {
            $invoice = $this->db->fetchOne(
                "SELECT id, final_amount FROM invoices WHERE id = ? AND tenant_id = ? AND customer_id = ?",
                [$invoiceId, $tenantId, $customerId]
            );
            if (!$invoice) {
                $this->jsonError('Invoice not found or unauthorized for this customer and tenant.', 404, 'NOT_FOUND');
            }

            $invSummary = $this->billingService->getInvoicePaymentSummary($tenantId, $invoiceId);
            $balanceDue = $invSummary['balance_due'];
            if ($balanceDue <= 0.009) {
                $this->jsonError('This invoice is already paid in full. Overpayment is not allowed.', 422, 'OVERPAYMENT_NOT_ALLOWED', [
                    'amount' => 'No balance remaining on this invoice.',
                ]);
            }
            if ($amount > $balanceDue + 0.009) {
                $this->jsonError(
                    'Overpayment is not allowed. Maximum payable balance for this invoice is ₹' . number_format($balanceDue, 2) . '.',
                    422,
                    'OVERPAYMENT_NOT_ALLOWED',
                    ['amount' => 'Amount exceeds remaining invoice balance of ₹' . number_format($balanceDue, 2) . '.']
                );
            }
        } else {
            $custSummary = $this->billingService->getCustomerBalanceSummary($tenantId, $customerId);
            $customerDue = $custSummary['balance_due'];
            if ($customerDue <= 0.009) {
                $this->jsonError('Customer has no pending balance due. Overpayment is not allowed.', 422, 'OVERPAYMENT_NOT_ALLOWED', [
                    'amount' => 'No pending balance due for this customer.',
                ]);
            }
            if ($amount > $customerDue + 0.009) {
                $this->jsonError(
                    'Overpayment is not allowed. Maximum payable balance for this customer is ₹' . number_format($customerDue, 2) . '.',
                    422,
                    'OVERPAYMENT_NOT_ALLOWED',
                    ['amount' => 'Amount exceeds total customer balance due of ₹' . number_format($customerDue, 2) . '.']
                );
            }

            // Link customer-level payment to the latest unpaid/partial invoice (which already carries prior balances)
            $latestOpenInvoice = $this->db->fetchOne(
                "SELECT id FROM invoices
                 WHERE tenant_id = ? AND customer_id = ? AND payment_status IN ('unpaid', 'partial')
                 ORDER BY billing_year DESC, billing_month DESC LIMIT 1",
                [$tenantId, $customerId]
            );
            if ($latestOpenInvoice) {
                $invoiceId = (int)$latestOpenInvoice['id'];
            }
        }

        $paymentId = 0;
        $this->db->transaction(function () use ($tenantId, $customerId, $invoiceId, $amount, $paymentDate, $method, $refNo, $notes, &$paymentId) {
            $this->db->execute(
                "INSERT INTO payments (tenant_id, customer_id, invoice_id, amount, payment_date, payment_method, reference_no, notes)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                [$tenantId, $customerId, $invoiceId > 0 ? $invoiceId : null, $amount, $paymentDate, $method, empty($refNo) ? null : $refNo, empty($notes) ? null : $notes]
            );
            $paymentId = (int)$this->db->lastInsertId();

            // Reconcile all invoices of this customer (updates current, prior carried-forward, and subsequent bills)
            $this->billingService->reconcileCustomerInvoices($tenantId, $customerId);
        });

        $payment = $this->db->fetchOne("SELECT * FROM payments WHERE id = ?", [$paymentId]);
        if ($payment) {
            $payment['amount'] = (float)$payment['amount'];
        }

        $extraMeta = [
            'customer_balance' => $this->billingService->getCustomerBalanceSummary($tenantId, $customerId),
        ];
        if ($invoiceId > 0) {
            $extraMeta['invoice_summary'] = $this->billingService->getInvoicePaymentSummary($tenantId, $invoiceId);
        }

        $this->jsonSuccess($payment, 'Payment recorded successfully', 201, $extraMeta);
    }

    public function destroy(Request $request, array $params): void
    {
        $tenantId = $this->tenantId();
        $paymentId = (int)($params['id'] ?? 0);

        $payment = $this->db->fetchOne(
            "SELECT * FROM payments WHERE id = ? AND tenant_id = ?",
            [$paymentId, $tenantId]
        );
        if (!$payment) {
            $this->jsonError('Payment not found.', 404, 'NOT_FOUND');
        }

        $customerId = (int)$payment['customer_id'];
        $invoiceId = (int)($payment['invoice_id'] ?? 0);

        $this->db->transaction(function () use ($tenantId, $paymentId, $customerId) {
            $this->db->execute(
                "DELETE FROM payments WHERE id = ? AND tenant_id = ?",
                [$paymentId, $tenantId]
            );
            $this->billingService->reconcileCustomerInvoices($tenantId, $customerId);
        });

        $extraMeta = [
            'customer_balance' => $this->billingService->getCustomerBalanceSummary($tenantId, $customerId),
        ];
        if ($invoiceId > 0) {
            $extraMeta['invoice_summary'] = $this->billingService->getInvoicePaymentSummary($tenantId, $invoiceId);
        }

        $this->jsonSuccess([
            'deleted_payment_id' => $paymentId,
            'customer_id' => $customerId,
            'invoice_id' => $invoiceId > 0 ? $invoiceId : null,
        ], 'Payment voided and removed successfully', 200, $extraMeta);
    }

    public function customerLedger(Request $request, array $params): void
    {
        $tenantId = $this->tenantId();
        $customerId = (int)($params['id'] ?? 0);

        $customer = $this->db->fetchOne(
            "SELECT c.id, c.name, c.phone, c.address, c.route_id, c.opening_balance, c.opening_balance_note, c.created_at, r.name AS route_name 
             FROM customers c 
             LEFT JOIN routes r ON r.id = c.route_id 
             WHERE c.id = ? AND c.tenant_id = ?",
            [$customerId, $tenantId]
        );
        if (!$customer) {
            $this->jsonError('Customer not found.', 404, 'NOT_FOUND');
        }

        $openingBalance = max(0.0, round((float)($customer['opening_balance'] ?? 0.0), 2));
        $openingNote = trim((string)($customer['opening_balance_note'] ?? ''));
        $customer['opening_balance'] = $openingBalance;
        $customer['opening_balance_note'] = $openingNote !== '' ? $openingNote : null;

        $invoices = $this->db->fetchAll(
            "SELECT id, billing_month, billing_year, milk_subtotal, additional_charges_total, tax_amount,
                    previous_balance, final_amount, payment_status, generated_at as entry_date
             FROM invoices WHERE tenant_id = ? AND customer_id = ? ORDER BY billing_year ASC, billing_month ASC",
            [$tenantId, $customerId]
        );

        $payments = $this->db->fetchAll(
            "SELECT id, invoice_id, amount, payment_method, reference_no, notes, payment_date as entry_date
             FROM payments WHERE tenant_id = ? AND customer_id = ? ORDER BY payment_date ASC, id ASC",
            [$tenantId, $customerId]
        );

        // Build unified chronological ledger entries.
        // Opening balance is pinned first; each invoice debits current-period charges (excluding previous_balance) so dues are never double-counted.
        $ledger = [];
        if ($openingBalance > 0.009) {
            $ledger[] = [
                'type' => 'opening_balance',
                'id' => 0,
                'invoice_id' => null,
                'date' => substr((string)($customer['created_at'] ?? date('Y-m-d')), 0, 10),
                'sort_order' => -1,
                'description' => 'Opening / Previous Pending Balance' . ($openingNote !== '' ? " ({$openingNote})" : ''),
                'debit' => $openingBalance,
                'credit' => 0.00,
                'notes' => $openingNote !== '' ? $openingNote : null,
                'status' => 'opening',
            ];
        }

        foreach ($invoices as $inv) {
            $currentPeriodCharges = round(
                (float)$inv['milk_subtotal'] + (float)$inv['additional_charges_total'] + (float)$inv['tax_amount'],
                2
            );
            $prevBal = (float)$inv['previous_balance'];
            $monthLabel = date('F Y', mktime(0, 0, 0, (int)$inv['billing_month'], 10, (int)$inv['billing_year']));
            $desc = "Milk Invoice for {$monthLabel}";
            if ($prevBal > 0) {
                $desc .= " (Bill ₹" . number_format((float)$inv['final_amount'], 2) . " incl. ₹" . number_format($prevBal, 2) . " prev. due)";
            }

            $ledger[] = [
                'type' => 'invoice',
                'id' => (int)$inv['id'],
                'invoice_id' => (int)$inv['id'],
                'date' => substr((string)$inv['entry_date'], 0, 10),
                'sort_order' => 0,
                'description' => $desc,
                'debit' => $currentPeriodCharges,
                'credit' => 0.00,
                'bill_total' => (float)$inv['final_amount'],
                'previous_balance' => $prevBal,
                'status' => $inv['payment_status'],
            ];
        }

        foreach ($payments as $pay) {
            $ledger[] = [
                'type' => 'payment',
                'id' => (int)$pay['id'],
                'invoice_id' => $pay['invoice_id'] !== null ? (int)$pay['invoice_id'] : null,
                'date' => (string)$pay['entry_date'],
                'sort_order' => 1,
                'description' => "Payment received (" . strtoupper((string)$pay['payment_method']) . ")" . (!empty($pay['reference_no']) ? " Ref: {$pay['reference_no']}" : ''),
                'debit' => 0.00,
                'credit' => (float)$pay['amount'],
                'payment_method' => $pay['payment_method'],
                'reference_no' => $pay['reference_no'],
                'notes' => $pay['notes'],
                'status' => 'completed',
            ];
        }

        // Pin opening balance first; otherwise sort by date ascending, invoices before payments on same date
        usort($ledger, function ($a, $b) {
            if ($a['sort_order'] === -1 && $b['sort_order'] !== -1) {
                return -1;
            }
            if ($b['sort_order'] === -1 && $a['sort_order'] !== -1) {
                return 1;
            }
            $cmp = strcmp($a['date'], $b['date']);
            if ($cmp !== 0) {
                return $cmp;
            }
            return ($a['sort_order'] <=> $b['sort_order']) ?: ($a['id'] <=> $b['id']);
        });

        $runningBalance = 0.0;
        foreach ($ledger as &$entry) {
            $runningBalance += ($entry['debit'] - $entry['credit']);
            $entry['balance_after'] = round($runningBalance, 2);
            unset($entry['sort_order']);
        }
        unset($entry);

        $this->jsonSuccess([
            'customer' => $customer,
            'current_balance_due' => max(0.0, round($runningBalance, 2)),
            'ledger' => $ledger,
        ]);
    }
}
