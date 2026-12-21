<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Enums\ChargeType;

final class BillingService
{
    private Database $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    public function calculateCustomerBill(int $tenantId, int $customerId, int $year, int $month): array
    {
        // 1. Fetch customer details
        $customer = $this->db->fetchOne(
            "SELECT * FROM customers WHERE id = ? AND tenant_id = ?",
            [$customerId, $tenantId]
        );
        if (!$customer) {
            throw new \InvalidArgumentException("Customer not found.");
        }

        $primarySub = $this->db->fetchOne(
            "SELECT cs.custom_rate, p.default_rate 
             FROM customer_subscriptions cs
             JOIN products p ON p.id = cs.product_id
             WHERE cs.tenant_id = ? AND cs.customer_id = ? AND cs.is_active = 1
             ORDER BY p.sort_order ASC, cs.id ASC LIMIT 1",
            [$tenantId, $customerId]
        );
        $customerRate = $primarySub 
            ? (float)($primarySub['custom_rate'] ?? $primarySub['default_rate']) 
            : 60.0;

        // Determine date range for billing month
        $daysInMonth = (int)cal_days_in_month(CAL_GREGORIAN, $month, $year);
        $startDate = sprintf('%04d-%02d-01', $year, $month);
        $endDate = sprintf('%04d-%02d-%02d', $year, $month, $daysInMonth);

        // Fetch all delivery records for this customer in the month
        $deliveries = $this->db->fetchAll(
            "SELECT id, delivery_date, shift, quantity, status, notes
             FROM daily_deliveries
             WHERE tenant_id = ? AND customer_id = ? AND delivery_date BETWEEN ? AND ?
             ORDER BY delivery_date ASC, shift ASC",
            [$tenantId, $customerId, $startDate, $endDate]
        );

        // Fetch detailed product delivery items if available (Approach A)
        $deliveryItems = $this->db->fetchAll(
            "SELECT ddi.*, dd.delivery_date, dd.shift, dd.status as delivery_status, 
                    p.name as product_name, p.code as product_code, p.unit
             FROM daily_delivery_items ddi
             JOIN daily_deliveries dd ON dd.id = ddi.delivery_id
             JOIN products p ON p.id = ddi.product_id
             WHERE ddi.tenant_id = ? AND dd.customer_id = ? AND dd.delivery_date BETWEEN ? AND ?
             ORDER BY dd.delivery_date ASC, dd.shift ASC, p.sort_order ASC",
            [$tenantId, $customerId, $startDate, $endDate]
        );

        // Analyze deliveries
        $totalUnits = 0.0;
        $deliveredDaysSet = [];
        $recordedDatesSet = [];
        $deliveredCount = 0;
        $skippedCount = 0;
        $leaveCount = 0;
        $itemizedDeliveries = [];

        foreach ($deliveries as $del) {
            $status = $del['status'];
            $qty = (float)$del['quantity'];
            $date = $del['delivery_date'];
            $recordedDatesSet[$date] = true;

            if ($status === 'delivered') {
                $deliveredCount++;
                $totalUnits += $qty;
                if ($qty > 0.0) {
                    $deliveredDaysSet[$date] = true;
                }
            } elseif ($status === 'skipped') {
                $skippedCount++;
            } elseif ($status === 'leave') {
                $leaveCount++;
            }

            $itemizedDeliveries[] = [
                'date' => $date,
                'shift' => $del['shift'],
                'status' => $status,
                'quantity' => $qty,
                'amount' => round($qty * $customerRate, 2),
                'notes' => $del['notes'] ?? '',
            ];
        }

        // Also include scheduled vacation dates from customer_leaves not yet logged in daily_deliveries
        $scheduledLeaves = $this->db->fetchAll(
            "SELECT start_date, end_date, reason
             FROM customer_leaves
             WHERE tenant_id = ? AND customer_id = ? AND start_date <= ? AND end_date >= ?",
            [$tenantId, $customerId, $endDate, $startDate]
        );
        if (!empty($scheduledLeaves)) {
            for ($day = 1; $day <= $daysInMonth; $day++) {
                $dStr = sprintf('%04d-%02d-%02d', $year, $month, $day);
                if (isset($recordedDatesSet[$dStr])) {
                    continue;
                }
                foreach ($scheduledLeaves as $lv) {
                    if ($dStr >= $lv['start_date'] && $dStr <= $lv['end_date']) {
                        $leaveCount++;
                        $recordedDatesSet[$dStr] = true;
                        $itemizedDeliveries[] = [
                            'date' => $dStr,
                            'shift' => 'morning',
                            'status' => 'leave',
                            'quantity' => 0.0,
                            'amount' => 0.0,
                            'notes' => (string)($lv['reason'] ?: 'Scheduled Leave'),
                        ];
                        break;
                    }
                }
            }
            usort($itemizedDeliveries, static fn(array $a, array $b): int => strcmp($a['date'], $b['date']));
        }

        $distinctDeliveredDays = count($deliveredDaysSet);

        // 1. Base Product / Milk Subtotal
        $productSummaries = [];
        if (!empty($deliveryItems)) {
            $calculatedSubtotal = 0.0;
            foreach ($deliveryItems as $di) {
                $pId = (int)$di['product_id'];
                $pQty = (float)$di['quantity'];
                $pRate = (float)$di['unit_price'];
                $pStatus = $di['status'];

                if (!isset($productSummaries[$pId])) {
                    $productSummaries[$pId] = [
                        'product_id' => $pId,
                        'name' => (string)$di['product_name'],
                        'code' => (string)$di['product_code'],
                        'unit' => (string)$di['unit'],
                        'unit_price' => $pRate,
                        'total_units' => 0.0,
                        'subtotal' => 0.0,
                    ];
                }

                if ($pStatus === 'delivered') {
                    $productSummaries[$pId]['total_units'] += $pQty;
                    $lineAmt = round($pQty * $pRate, 2);
                    $productSummaries[$pId]['subtotal'] += $lineAmt;
                    $calculatedSubtotal += $lineAmt;
                }
            }
            $milkSubtotal = round($calculatedSubtotal, 2);
        } else {
            // Fallback for single-rate legacy deliveries
            $milkSubtotal = round($totalUnits * $customerRate, 2);
            $productSummaries[] = [
                'product_id' => 1,
                'name' => 'Farm Fresh Milk',
                'code' => 'milk',
                'unit' => 'L',
                'unit_price' => $customerRate,
                'total_units' => $totalUnits,
                'subtotal' => $milkSubtotal,
            ];
        }

        // 2. Additional Charges from tenant_additional_charges (Active custom charges)
        $activeCharges = $this->db->fetchAll(
            "SELECT * FROM tenant_additional_charges WHERE tenant_id = ? AND is_active = 1",
            [$tenantId]
        );

        $chargeLineItems = [];
        $additionalChargesTotal = 0.0;
        $taxableChargesTotal = 0.0;

        foreach ($activeCharges as $charge) {
            $cType = $charge['charge_type'];
            $cAmount = (float)$charge['amount'];
            $isTaxable = (bool)$charge['is_taxable'];
            $lineAmount = 0.0;
            $calculationNote = '';

            match ($cType) {
                ChargeType::FlatMonthly->value => (function() use (&$lineAmount, &$calculationNote, $cAmount) {
                    $lineAmount = $cAmount;
                    $calculationNote = 'Flat monthly fee';
                })(),
                ChargeType::PerLiter->value => (function() use (&$lineAmount, &$calculationNote, $cAmount, $totalUnits) {
                    $lineAmount = round($cAmount * $totalUnits, 2);
                    $calculationNote = "₹{$cAmount}/L × {$totalUnits} Liters";
                })(),
                ChargeType::PerDeliveryDay->value => (function() use (&$lineAmount, &$calculationNote, $cAmount, $distinctDeliveredDays) {
                    $lineAmount = round($cAmount * $distinctDeliveredDays, 2);
                    $calculationNote = "₹{$cAmount}/Day × {$distinctDeliveredDays} Days";
                })(),
                default => null,
            };

            $additionalChargesTotal += $lineAmount;
            if ($isTaxable) {
                $taxableChargesTotal += $lineAmount;
            }

            $chargeLineItems[] = [
                'charge_id' => (int)$charge['id'],
                'name' => (string)$charge['charge_name'],
                'type' => $cType,
                'rate' => $cAmount,
                'is_taxable' => $isTaxable,
                'amount' => $lineAmount,
                'note' => $calculationNote,
            ];
        }

        $additionalChargesTotal = round($additionalChargesTotal, 2);

        // 3. Tax Amount = (Base Subtotal + Taxable Charges) * (Tax% / 100)
        $tenantSettings = $this->db->fetchOne(
            "SELECT * FROM tenant_settings WHERE tenant_id = ?",
            [$tenantId]
        );

        $taxEnabled = $tenantSettings ? (bool)$tenantSettings['tax_enabled'] : false;
        $taxLabel = $tenantSettings['tax_label'] ?? 'GST';
        $taxRate = $tenantSettings ? (float)$tenantSettings['tax_percentage'] : 0.00;
        $taxNumber = $tenantSettings['tax_number'] ?? null;
        $taxAmount = 0.00;
        $taxableBase = 0.00;

        if ($taxEnabled && $taxRate > 0) {
            $taxableBase = round($milkSubtotal + $taxableChargesTotal, 2);
            $taxAmount = round($taxableBase * ($taxRate / 100), 2);
        }

        // 4. Previous Balance & Unallocated Advance Credits
        $periodKey = ($year * 12) + $month;
        $priorInvoices = $this->db->fetchAll(
            "SELECT id, billing_year, billing_month, milk_subtotal, additional_charges_total, tax_amount
             FROM invoices
             WHERE tenant_id = ? AND customer_id = ? AND ((billing_year * 12) + billing_month) < ?
             ORDER BY billing_year ASC, billing_month ASC",
            [$tenantId, $customerId, $periodKey]
        );

        $openingBalance = max(0.0, round((float)($customer['opening_balance'] ?? 0.0), 2));
        $priorNewCharges = $openingBalance;
        $priorInvoiceIds = [];
        foreach ($priorInvoices as $pi) {
            $priorNewCharges += (float)$pi['milk_subtotal'] + (float)$pi['additional_charges_total'] + (float)$pi['tax_amount'];
            $priorInvoiceIds[] = (int)$pi['id'];
        }

        $priorLinkedPayments = 0.0;
        if (!empty($priorInvoiceIds)) {
            $placeholders = implode(',', array_fill(0, count($priorInvoiceIds), '?'));
            $priorLinkedPayments = (float)$this->db->fetchValue(
                "SELECT COALESCE(SUM(amount), 0) FROM payments WHERE tenant_id = ? AND invoice_id IN ({$placeholders})",
                array_merge([$tenantId], $priorInvoiceIds)
            );
        }

        $priorUnallocatedPayments = (float)$this->db->fetchValue(
            "SELECT COALESCE(SUM(amount), 0) FROM payments
             WHERE tenant_id = ? AND customer_id = ? AND invoice_id IS NULL AND payment_date < ?",
            [$tenantId, $customerId, $startDate]
        );

        $netPriorBalance = round($priorNewCharges - $priorLinkedPayments - $priorUnallocatedPayments, 2);
        $previousBalance = $netPriorBalance > 0 ? $netPriorBalance : 0.0;
        $priorAdvanceCredit = $netPriorBalance < 0 ? abs($netPriorBalance) : 0.0;

        // Unallocated payments received during current cycle (invoice-linked payments are tracked against final_amount directly)
        $currentUnallocatedPayments = (float)$this->db->fetchValue(
            "SELECT COALESCE(SUM(amount), 0) FROM payments
             WHERE tenant_id = ? AND customer_id = ? AND invoice_id IS NULL AND payment_date BETWEEN ? AND ?",
            [$tenantId, $customerId, $startDate, $endDate]
        );
        $paymentsReceived = round($priorAdvanceCredit + $currentUnallocatedPayments, 2);

        // Total Payable = Base Subtotal + Additional Charges + Tax Amount + Previous Balance - Unallocated Advances
        $totalPayable = round($milkSubtotal + $additionalChargesTotal + $taxAmount + $previousBalance - $paymentsReceived, 2);
        if ($totalPayable < 0) {
            $totalPayable = 0.00;
        }

        // Check existing invoice-linked payments (and any payments on later invoices covering carried-forward dues)
        $existingInvoiceId = (int)$this->db->fetchValue(
            "SELECT id FROM invoices WHERE tenant_id = ? AND customer_id = ? AND billing_year = ? AND billing_month = ?",
            [$tenantId, $customerId, $year, $month]
        );

        $directPaid = 0.0;
        if ($existingInvoiceId > 0) {
            $directPaid = (float)$this->db->fetchValue(
                "SELECT COALESCE(SUM(amount), 0) FROM payments WHERE tenant_id = ? AND invoice_id = ?",
                [$tenantId, $existingInvoiceId]
            );
        }

        $laterPaid = (float)$this->db->fetchValue(
            "SELECT COALESCE(SUM(p.amount), 0)
             FROM payments p
             JOIN invoices i ON i.id = p.invoice_id
             WHERE p.tenant_id = ? AND p.customer_id = ? AND ((i.billing_year * 12) + i.billing_month) > ?",
            [$tenantId, $customerId, $periodKey]
        );

        $effectivePaid = min($totalPayable, round($directPaid + $laterPaid, 2));
        $balanceDue = max(0.0, round($totalPayable - $effectivePaid, 2));

        // Determine payment status
        $paymentStatus = 'unpaid';
        if ($totalPayable <= 0.009 || $effectivePaid >= $totalPayable - 0.009) {
            $paymentStatus = 'paid';
        } elseif ($effectivePaid > 0.009) {
            $paymentStatus = 'partial';
        }

        $matrixData = buildCalendarMatrix([
            'itemized_deliveries' => $itemizedDeliveries,
            'days_in_month' => $daysInMonth,
        ], $year, $month);
        $dayCounts = summarizeCalendarMatrixDays($matrixData['matrix']);

        return [
            'tenant_id' => $tenantId,
            'customer_id' => $customerId,
            'customer' => $customer,
            'year' => $year,
            'month' => $month,
            'billing_period' => sprintf('%02d/%04d', $month, $year),
            'start_date' => $startDate,
            'end_date' => $endDate,
            'days_in_month' => $daysInMonth,
            'delivered_days' => $dayCounts['delivered_days'],
            'distinct_delivered_days' => $distinctDeliveredDays,
            'skipped_days' => $dayCounts['skipped_days'],
            'leave_days' => $dayCounts['leave_days'],
            'delivered_shifts' => $deliveredCount,
            'skipped_shifts' => $skippedCount,
            'leave_shifts' => $leaveCount,
            'total_units' => round($totalUnits, 2),
            'customer_rate' => $customerRate,
            'milk_subtotal' => $milkSubtotal,
            'products' => array_values($productSummaries),
            'charges' => $chargeLineItems,
            'additional_charges_total' => $additionalChargesTotal,
            'taxable_charges_total' => $taxableChargesTotal,
            'tax_enabled' => $taxEnabled,
            'tax_label' => $taxLabel,
            'tax_percentage' => $taxRate,
            'tax_number' => $taxNumber,
            'taxable_base' => $taxableBase,
            'tax_amount' => $taxAmount,
            'opening_balance' => $openingBalance,
            'previous_balance' => $previousBalance,
            'payments_received' => $paymentsReceived,
            'final_amount' => $totalPayable,
            'paid_amount' => $effectivePaid,
            'balance_due' => $balanceDue,
            'payment_status' => $paymentStatus,
            'itemized_deliveries' => $itemizedDeliveries,
            'calendar_matrix' => $matrixData['matrix'],
            'first_day_of_week' => $matrixData['first_day_of_week'],
            'tenant_settings' => $tenantSettings,
        ];
    }

    public function generateOrUpdateInvoice(int $tenantId, int $customerId, int $year, int $month): array
    {
        $bill = $this->calculateCustomerBill($tenantId, $customerId, $year, $month);

        $breakdownJson = json_encode($bill, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        $sql = "INSERT INTO invoices (
                    tenant_id, customer_id, billing_month, billing_year,
                    total_units, milk_subtotal, additional_charges_total, tax_amount,
                    previous_balance, final_amount, payment_status, breakdown_json
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    total_units = VALUES(total_units),
                    milk_subtotal = VALUES(milk_subtotal),
                    additional_charges_total = VALUES(additional_charges_total),
                    tax_amount = VALUES(tax_amount),
                    previous_balance = VALUES(previous_balance),
                    final_amount = VALUES(final_amount),
                    payment_status = VALUES(payment_status),
                    breakdown_json = VALUES(breakdown_json),
                    generated_at = CURRENT_TIMESTAMP";

        $this->db->execute($sql, [
            $tenantId,
            $customerId,
            $month,
            $year,
            $bill['total_units'],
            $bill['milk_subtotal'],
            $bill['additional_charges_total'],
            $bill['tax_amount'],
            $bill['previous_balance'],
            $bill['final_amount'],
            $bill['payment_status'],
            $breakdownJson
        ]);

        $invoiceId = (int)$this->db->fetchValue(
            "SELECT id FROM invoices WHERE tenant_id = ? AND customer_id = ? AND billing_year = ? AND billing_month = ?",
            [$tenantId, $customerId, $year, $month]
        );

        // Keep prior/subsequent invoices reconciled whenever any invoice is generated or recalculated
        $this->reconcileCustomerInvoices($tenantId, $customerId);

        $bill['invoice_id'] = $invoiceId;
        return $bill;
    }

    public function generateBatchInvoices(int $tenantId, int $year, int $month): array
    {
        $customers = $this->db->fetchAll(
            "SELECT id FROM customers WHERE tenant_id = ? AND status = 'active'",
            [$tenantId]
        );

        $results = [];
        foreach ($customers as $c) {
            $results[] = $this->generateOrUpdateInvoice($tenantId, (int)$c['id'], $year, $month);
        }

        return $results;
    }

    /**
     * Reconcile previous_balance, final_amount, and payment_status across all invoices
     * of a customer in chronological order so partial payments, unpaid carry-forwards,
     * and payment deletions remain consistent across all billing periods.
     */
    public function reconcileCustomerInvoices(int $tenantId, int $customerId): void
    {
        $invoices = $this->db->fetchAll(
            "SELECT id, billing_year, billing_month, milk_subtotal, additional_charges_total,
                    tax_amount, previous_balance, final_amount, payment_status, breakdown_json
             FROM invoices
             WHERE tenant_id = ? AND customer_id = ?
             ORDER BY billing_year ASC, billing_month ASC",
            [$tenantId, $customerId]
        );

        if (empty($invoices)) {
            return;
        }

        $payments = $this->db->fetchAll(
            "SELECT id, invoice_id, amount, payment_date
             FROM payments
             WHERE tenant_id = ? AND customer_id = ?",
            [$tenantId, $customerId]
        );

        $directPaidByInvoice = [];
        $unallocatedPayments = [];
        foreach ($payments as $p) {
            $invId = (int)($p['invoice_id'] ?? 0);
            $amt = (float)$p['amount'];
            if ($invId > 0) {
                $directPaidByInvoice[$invId] = ($directPaidByInvoice[$invId] ?? 0.0) + $amt;
            } else {
                $unallocatedPayments[] = [
                    'amount' => $amt,
                    'payment_date' => (string)$p['payment_date'],
                ];
            }
        }

        $openingBalance = max(0.0, round((float)$this->db->fetchValue(
            "SELECT opening_balance FROM customers WHERE id = ? AND tenant_id = ?",
            [$customerId, $tenantId]
        ), 2));

        $computed = [];
        $cumNewCharges = $openingBalance;
        $cumDirectPaid = 0.0;

        foreach ($invoices as $idx => $inv) {
            $invId = (int)$inv['id'];
            $y = (int)$inv['billing_year'];
            $m = (int)$inv['billing_month'];
            $daysInMonth = (int)cal_days_in_month(CAL_GREGORIAN, $m, $y);
            $startDate = sprintf('%04d-%02d-01', $y, $m);
            $endDate = sprintf('%04d-%02d-%02d', $y, $m, $daysInMonth);

            $priorUnalloc = 0.0;
            $curUnalloc = 0.0;
            foreach ($unallocatedPayments as $up) {
                if ($up['payment_date'] < $startDate) {
                    $priorUnalloc += $up['amount'];
                } elseif ($up['payment_date'] <= $endDate) {
                    $curUnalloc += $up['amount'];
                }
            }

            $netPrior = round($cumNewCharges - $cumDirectPaid - $priorUnalloc, 2);
            $prevBal = $netPrior > 0 ? $netPrior : 0.0;
            $priorAdvance = $netPrior < 0 ? abs($netPrior) : 0.0;
            $paymentsReceived = round($priorAdvance + $curUnalloc, 2);

            $newCharges = round(
                (float)$inv['milk_subtotal'] + (float)$inv['additional_charges_total'] + (float)$inv['tax_amount'],
                2
            );
            $finalAmount = max(0.0, round($newCharges + $prevBal - $paymentsReceived, 2));

            $computed[$idx] = [
                'row' => $inv,
                'id' => $invId,
                'previous_balance' => $prevBal,
                'payments_received' => $paymentsReceived,
                'final_amount' => $finalAmount,
                'direct_paid' => round($directPaidByInvoice[$invId] ?? 0.0, 2),
            ];

            $cumNewCharges += $newCharges;
            $cumDirectPaid += ($directPaidByInvoice[$invId] ?? 0.0);
        }

        $count = count($computed);
        for ($i = 0; $i < $count; $i++) {
            $item = $computed[$i];
            $laterPaid = 0.0;
            for ($j = $i + 1; $j < $count; $j++) {
                $laterPaid += $computed[$j]['direct_paid'];
            }

            $finalAmt = $item['final_amount'];
            $effectivePaid = min($finalAmt, round($item['direct_paid'] + $laterPaid, 2));
            $balanceDue = max(0.0, round($finalAmt - $effectivePaid, 2));

            $newStatus = 'unpaid';
            if ($finalAmt <= 0.009 || $effectivePaid >= $finalAmt - 0.009) {
                $newStatus = 'paid';
            } elseif ($effectivePaid > 0.009) {
                $newStatus = 'partial';
            }

            $row = $item['row'];
            $changed = abs((float)$row['previous_balance'] - $item['previous_balance']) > 0.009
                || abs((float)$row['final_amount'] - $finalAmt) > 0.009
                || $row['payment_status'] !== $newStatus;

            if ($changed) {
                $breakdownJson = $row['breakdown_json'] ?? null;
                if (!empty($breakdownJson)) {
                    $decoded = json_decode((string)$breakdownJson, true);
                    if (is_array($decoded)) {
                        $decoded['opening_balance'] = $openingBalance;
                        $decoded['previous_balance'] = $item['previous_balance'];
                        $decoded['payments_received'] = $item['payments_received'];
                        $decoded['final_amount'] = $finalAmt;
                        $decoded['paid_amount'] = $effectivePaid;
                        $decoded['balance_due'] = $balanceDue;
                        $decoded['payment_status'] = $newStatus;
                        $breakdownJson = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
                    }
                }

                $this->db->execute(
                    "UPDATE invoices
                     SET previous_balance = ?, final_amount = ?, payment_status = ?, breakdown_json = ?
                     WHERE id = ? AND tenant_id = ?",
                    [
                        $item['previous_balance'],
                        $finalAmt,
                        $newStatus,
                        $breakdownJson,
                        $item['id'],
                        $tenantId,
                    ]
                );
            }
        }
    }

    /**
     * Compute live payment summary for a specific invoice, accounting for direct payments
     * and any carried-forward dues already paid on subsequent invoices.
     *
     * @return array{final_amount: float, direct_paid: float, carried_covered: float, paid_amount: float, balance_due: float, payment_status: string}
     */
    public function getInvoicePaymentSummary(int $tenantId, int $invoiceId): array
    {
        $invoice = $this->db->fetchOne(
            "SELECT id, customer_id, billing_year, billing_month, final_amount, payment_status
             FROM invoices WHERE id = ? AND tenant_id = ?",
            [$invoiceId, $tenantId]
        );
        if (!$invoice) {
            return [
                'final_amount' => 0.0,
                'direct_paid' => 0.0,
                'carried_covered' => 0.0,
                'paid_amount' => 0.0,
                'balance_due' => 0.0,
                'payment_status' => 'unpaid',
            ];
        }

        $finalAmt = (float)$invoice['final_amount'];
        $periodKey = ((int)$invoice['billing_year'] * 12) + (int)$invoice['billing_month'];

        $directPaid = (float)$this->db->fetchValue(
            "SELECT COALESCE(SUM(amount), 0) FROM payments WHERE tenant_id = ? AND invoice_id = ?",
            [$tenantId, $invoiceId]
        );

        $laterPaid = (float)$this->db->fetchValue(
            "SELECT COALESCE(SUM(p.amount), 0)
             FROM payments p
             JOIN invoices i ON i.id = p.invoice_id
             WHERE p.tenant_id = ? AND p.customer_id = ? AND ((i.billing_year * 12) + i.billing_month) > ?",
            [$tenantId, (int)$invoice['customer_id'], $periodKey]
        );

        $effectivePaid = min($finalAmt, round($directPaid + $laterPaid, 2));
        $carriedCovered = max(0.0, round($effectivePaid - $directPaid, 2));
        $balanceDue = max(0.0, round($finalAmt - $effectivePaid, 2));

        $status = 'unpaid';
        if ($finalAmt <= 0.009 || $effectivePaid >= $finalAmt - 0.009) {
            $status = 'paid';
        } elseif ($effectivePaid > 0.009) {
            $status = 'partial';
        }

        return [
            'final_amount' => round($finalAmt, 2),
            'direct_paid' => round($directPaid, 2),
            'carried_covered' => $carriedCovered,
            'paid_amount' => $effectivePaid,
            'balance_due' => $balanceDue,
            'payment_status' => $status,
        ];
    }

    /**
     * Compute batch payment summaries for a list of invoice IDs of a tenant.
     *
     * @param int[] $invoiceIds
     * @return array<int, array{final_amount: float, direct_paid: float, carried_covered: float, paid_amount: float, balance_due: float, payment_status: string}>
     */
    public function getInvoicePaymentSummariesBatch(int $tenantId, array $invoiceIds): array
    {
        if (empty($invoiceIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($invoiceIds), '?'));
        $targetInvoices = $this->db->fetchAll(
            "SELECT id, customer_id, billing_year, billing_month, final_amount, payment_status
             FROM invoices WHERE tenant_id = ? AND id IN ({$placeholders})",
            array_merge([$tenantId], $invoiceIds)
        );

        $customerIds = array_values(array_unique(array_map(fn($r) => (int)$r['customer_id'], $targetInvoices)));
        if (empty($customerIds)) {
            return [];
        }

        $custPlaceholders = implode(',', array_fill(0, count($customerIds), '?'));
        $allCustInvoices = $this->db->fetchAll(
            "SELECT id, customer_id, billing_year, billing_month, final_amount
             FROM invoices WHERE tenant_id = ? AND customer_id IN ({$custPlaceholders})
             ORDER BY billing_year ASC, billing_month ASC",
            array_merge([$tenantId], $customerIds)
        );

        $paidRows = $this->db->fetchAll(
            "SELECT invoice_id, COALESCE(SUM(amount), 0) AS total_paid
             FROM payments
             WHERE tenant_id = ? AND customer_id IN ({$custPlaceholders}) AND invoice_id IS NOT NULL
             GROUP BY invoice_id",
            array_merge([$tenantId], $customerIds)
        );

        $directPaidMap = [];
        foreach ($paidRows as $pr) {
            $directPaidMap[(int)$pr['invoice_id']] = (float)$pr['total_paid'];
        }

        $byCustomer = [];
        foreach ($allCustInvoices as $ci) {
            $byCustomer[(int)$ci['customer_id']][] = $ci;
        }

        $summaries = [];
        foreach ($byCustomer as $custInvs) {
            $cnt = count($custInvs);
            for ($i = 0; $i < $cnt; $i++) {
                $invId = (int)$custInvs[$i]['id'];
                $finalAmt = (float)$custInvs[$i]['final_amount'];
                $directPaid = round($directPaidMap[$invId] ?? 0.0, 2);
                $laterPaid = 0.0;
                for ($j = $i + 1; $j < $cnt; $j++) {
                    $laterPaid += ($directPaidMap[(int)$custInvs[$j]['id']] ?? 0.0);
                }

                $effectivePaid = min($finalAmt, round($directPaid + $laterPaid, 2));
                $carriedCovered = max(0.0, round($effectivePaid - $directPaid, 2));
                $balanceDue = max(0.0, round($finalAmt - $effectivePaid, 2));

                $status = 'unpaid';
                if ($finalAmt <= 0.009 || $effectivePaid >= $finalAmt - 0.009) {
                    $status = 'paid';
                } elseif ($effectivePaid > 0.009) {
                    $status = 'partial';
                }

                $summaries[$invId] = [
                    'final_amount' => round($finalAmt, 2),
                    'direct_paid' => $directPaid,
                    'carried_covered' => $carriedCovered,
                    'paid_amount' => $effectivePaid,
                    'balance_due' => $balanceDue,
                    'payment_status' => $status,
                ];
            }
        }

        return $summaries;
    }

    /**
     * Compute a customer's overall unpaid balance across all invoices and payments.
     */
    public function getCustomerBalanceSummary(int $tenantId, int $customerId): array
    {
        $openingBalance = max(0.0, round((float)$this->db->fetchValue(
            "SELECT opening_balance FROM customers WHERE id = ? AND tenant_id = ?",
            [$tenantId, $customerId]
        ), 2));
        $invoiceCharges = (float)$this->db->fetchValue(
            "SELECT COALESCE(SUM(milk_subtotal + additional_charges_total + tax_amount), 0)
             FROM invoices WHERE tenant_id = ? AND customer_id = ?",
            [$tenantId, $customerId]
        );
        $totalBilledCharges = $openingBalance + $invoiceCharges;
        $totalPaid = (float)$this->db->fetchValue(
            "SELECT COALESCE(SUM(amount), 0)
             FROM payments WHERE tenant_id = ? AND customer_id = ?",
            [$tenantId, $customerId]
        );

        $balanceDue = max(0.0, round($totalBilledCharges - $totalPaid, 2));

        return [
            'opening_balance' => $openingBalance,
            'total_billed' => round($totalBilledCharges, 2),
            'total_paid' => round($totalPaid, 2),
            'balance_due' => $balanceDue,
        ];
    }
}
