<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Env;

final class WhatsAppService
{
    private Database $db;
    /** @var ?callable */
    private $httpClient;

    public function __construct(?Database $db = null, ?callable $httpClient = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->httpClient = $httpClient;
    }

    /**
     * Sanitize phone number to international format without + or spaces (e.g. 919876543210).
     */
    public static function sanitizePhone(mixed $phone): string
    {
        $digits = preg_replace('/[^\d]/', '', (string)($phone ?? '')) ?? '';

        // Handle Indian 10-digit numbers
        if (strlen($digits) === 10) {
            return '91' . $digits;
        }

        // Handle 0-prefixed 10-digit numbers (e.g. 09876543210 -> 919876543210)
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            return '91' . substr($digits, 1);
        }

        return $digits;
    }

    /**
     * Generate a cryptographic verification token for public customer bill access.
     */
    public static function generateInvoiceToken(int $invoiceId, int $tenantId): string
    {
        $secret = (string)Env::get('APP_KEY', 'doodhbee_saas_secure_bill_token_key_2026');
        return substr(hash_hmac('sha256', "doodhbee_bill_{$invoiceId}_{$tenantId}", $secret), 0, 32);
    }

    /**
     * Verify whether a token matches the invoice and tenant.
     */
    public static function verifyInvoiceToken(int $invoiceId, int $tenantId, string $token): bool
    {
        if (empty($token) || strlen($token) !== 32) {
            return false;
        }
        return hash_equals(self::generateInvoiceToken($invoiceId, $tenantId), $token);
    }

    /**
     * Build the public signed PDF URL for customer direct access without login.
     */
    public static function getPublicPdfUrl(int $invoiceId, int $tenantId): string
    {
        $token = self::generateInvoiceToken($invoiceId, $tenantId);
        return publicWebUrl("/bill/{$invoiceId}/pdf") . "?token={$token}";
    }

    /**
     * Format a complete, professional WhatsApp invoice message text.
     */
    public function formatInvoiceMessage(array $invoice, array $tenant, array $settings): string
    {
        $monthName = date('F Y', mktime(0, 0, 0, (int)$invoice['billing_month'], 10, (int)$invoice['billing_year']));
        $finalAmtNum = (float)$invoice['final_amount'];
        $finalAmt = number_format($finalAmtNum, 2);
        $paidNum = isset($invoice['paid_amount']) ? (float)$invoice['paid_amount'] : 0.0;
        $balNum = isset($invoice['balance_due']) ? (float)$invoice['balance_due'] : $finalAmtNum;

        if (!isset($invoice['paid_amount']) && !empty($invoice['tenant_id']) && !empty($invoice['id'])) {
            $summary = (new BillingService())->getInvoicePaymentSummary((int)$invoice['tenant_id'], (int)$invoice['id']);
            $paidNum = $summary['paid_amount'];
            $balNum = $summary['balance_due'];
        }

        $totalUnits = formatQty($invoice['total_units']);
        $chargesNum = (float)($invoice['additional_charges_total'] ?? 0);
        $taxNum = (float)($invoice['tax_amount'] ?? 0);
        $prevBalNum = max(0.0, (float)($invoice['previous_balance'] ?? 0));
        $milkSubtotalNum = isset($invoice['milk_subtotal'])
            ? (float)$invoice['milk_subtotal']
            : max(0.0, $finalAmtNum - $prevBalNum - $chargesNum - $taxNum);
        $milkSubtotalFmt = number_format($milkSubtotalNum, 2);
        $prevBalFmt = number_format($prevBalNum, 2);
        $businessName = !empty($tenant['business_name']) ? $tenant['business_name'] : 'DoodhBee Dairy';
        $customerName = !empty($invoice['customer_name']) ? $invoice['customer_name'] : 'Valued Customer';
        $statusLabel = match ($invoice['payment_status'] ?? 'unpaid') {
            'paid' => 'Paid in Full ✓',
            'partial' => 'Partially Paid',
            default => 'Payment Pending ⏳',
        };

        $lines = [
            "🥛 *{$businessName}*",
            "━━━━━━━━━━━━━━━━━━━━",
            "Namaste *{$customerName}*,",
            "",
            "Your milk delivery bill for *{$monthName}* is ready:",
            "",
            "• Total Delivered: *{$totalUnits} L*",
            "• Milk Amount: *₹{$milkSubtotalFmt}*",
        ];

        if ($chargesNum > 0) {
            $lines[] = "• Additional Charges: *₹" . number_format($chargesNum, 2) . "*";
        }
        if ($taxNum > 0) {
            $lines[] = "• Tax / GST: *₹" . number_format($taxNum, 2) . "*";
        }

        if ($prevBalNum > 0) {
            $lines[] = "• Pending Amount (Previous Outstanding): *₹{$prevBalFmt}*";
        }
        $lines[] = "• Total Amount: *₹{$finalAmt}*";

        if ($paidNum > 0) {
            $paidFmt = number_format($paidNum, 2);
            $balFmt = number_format($balNum, 2);
            $lines[] = "• Paid So Far: *₹{$paidFmt}*";
            $lines[] = "• Balance Due: *₹{$balFmt}*";
        }

        $lines[] = "• Bill Status: *{$statusLabel}*";

        // UPI Payment details if available and balance remains
        if (!empty($settings['upi_id']) && $balNum > 0) {
            $upiId = $settings['upi_id'];
            $upiAmt = number_format($balNum, 2, '.', '');
            $upiLink = "upi://pay?pa={$upiId}&pn=" . urlencode($businessName) . "&am={$upiAmt}&cu=INR&tn=" . urlencode("Milk Bill #{$invoice['id']}");
            $lines[] = "";
            $lines[] = "💳 *Instant UPI Payment:*";
            $lines[] = "UPI ID: *{$upiId}*";
            $lines[] = "Tap to Pay: {$upiLink}";
        }

        // Public secure PDF download link for customer one-tap access without login
        $pdfUrl = self::getPublicPdfUrl((int)$invoice['id'], (int)($invoice['tenant_id'] ?? 1));
        $lines[] = "";
        $lines[] = "📄 *Download Full Bill PDF:*";
        $lines[] = $pdfUrl;

        $lines[] = "";
        $lines[] = "Thank you for choosing pure & fresh milk daily!";
        $lines[] = "━━━━━━━━━━━━━━━━━━━━";

        return implode("\n", $lines);
    }

    /**
     * Generate the direct wa.me / WhatsApp Web Click-to-Chat URL.
     */
    public function getDirectWhatsAppUrl(string $phone, string $messageText): string
    {
        $cleanPhone = self::sanitizePhone($phone);
        return "https://api.whatsapp.com/send?phone=" . $cleanPhone . "&text=" . urlencode($messageText);
    }

    /**
     * Build invoice share payload for an invoice ID.
     */
    public function getInvoiceSharePayload(int $tenantId, int $invoiceId): ?array
    {
        $invoice = $this->db->fetchOne(
            "SELECT i.*, c.name as customer_name, c.phone as customer_phone, r.name as route_name
             FROM invoices i
             JOIN customers c ON c.id = i.customer_id
             JOIN routes r ON r.id = c.route_id
             WHERE i.id = ? AND i.tenant_id = ?",
            [$invoiceId, $tenantId]
        );

        if (!$invoice) {
            return null;
        }

        $tenant = $this->db->fetchOne("SELECT * FROM tenants WHERE id = ?", [$tenantId]) ?? [];
        $settings = $this->db->fetchOne("SELECT * FROM tenant_settings WHERE tenant_id = ?", [$tenantId]) ?? [];

        $messageText = $this->formatInvoiceMessage($invoice, $tenant, $settings);
        $cleanPhone = self::sanitizePhone((string)$invoice['customer_phone']);
        $whatsappUrl = $this->getDirectWhatsAppUrl($cleanPhone, $messageText);

        return [
            'invoice_id' => $invoice['id'],
            'customer_id' => $invoice['customer_id'],
            'customer_name' => $invoice['customer_name'],
            'phone' => $cleanPhone,
            'amount' => (float)$invoice['final_amount'],
            'units' => (float)$invoice['total_units'],
            'payment_status' => $invoice['payment_status'],
            'message_text' => $messageText,
            'whatsapp_url' => $whatsappUrl,
        ];
    }

    /**
     * Enqueue a batch of invoices into the whatsapp_messages queue.
     *
     * @param int $tenantId
     * @param int[] $invoiceIds
     * @return array{enqueued_count: int, skipped_count: int, message_ids: int[]}
     */
    public function enqueueInvoices(int $tenantId, array $invoiceIds): array
    {
        if (empty($invoiceIds)) {
            return ['enqueued_count' => 0, 'skipped_count' => 0, 'message_ids' => []];
        }

        $tenant = $this->db->fetchOne("SELECT * FROM tenants WHERE id = ?", [$tenantId]) ?? [];
        $settings = $this->db->fetchOne("SELECT * FROM tenant_settings WHERE tenant_id = ?", [$tenantId]) ?? [];
        $provider = !empty($settings['whatsapp_provider']) ? $settings['whatsapp_provider'] : 'browser';

        $placeholders = implode(',', array_fill(0, count($invoiceIds), '?'));
        $params = array_merge([$tenantId], $invoiceIds);

        $invoices = $this->db->fetchAll(
            "SELECT i.*, c.name as customer_name, c.phone as customer_phone
             FROM invoices i
             JOIN customers c ON c.id = i.customer_id AND c.tenant_id = i.tenant_id
             WHERE i.tenant_id = ? AND i.id IN ({$placeholders})",
            $params
        );

        $enqueuedCount = 0;
        $skippedCount = 0;
        $enqueuedIds = [];

        foreach ($invoices as $inv) {
            $phone = self::sanitizePhone((string)$inv['customer_phone']);
            if (empty($phone)) {
                $skippedCount++;
                continue;
            }

            // Check if there is already a pending message for this invoice to prevent duplicates
            $existing = $this->db->fetchOne(
                "SELECT id FROM whatsapp_messages 
                 WHERE tenant_id = ? AND invoice_id = ? AND status IN ('pending', 'processing')",
                [$tenantId, (int)$inv['id']]
            );

            if ($existing) {
                $skippedCount++;
                continue;
            }

            $messageText = $this->formatInvoiceMessage($inv, $tenant, $settings);

            $this->db->execute(
                "INSERT INTO whatsapp_messages (tenant_id, invoice_id, customer_id, recipient_phone, recipient_name, message_body, status, attempts, provider, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, 'pending', 0, ?, ?)",
                [
                    $tenantId,
                    (int)$inv['id'],
                    (int)$inv['customer_id'],
                    $phone,
                    (string)$inv['customer_name'],
                    $messageText,
                    $provider,
                    date('Y-m-d H:i:s'),
                ]
            );

            $id = $this->db->lastInsertId();
            $enqueuedCount++;
            $enqueuedIds[] = (int)$id;
        }

        return [
            'enqueued_count' => $enqueuedCount,
            'skipped_count' => $skippedCount,
            'message_ids' => $enqueuedIds,
        ];
    }

    /**
     * Dispatch a single queued message record immediately through the provider pipeline.
     * Shared by both the background cron loop and real-time single-send actions.
     *
     * @param int $messageId
     * @param string|null $overrideProvider Optional provider override (e.g. 'meta_cloud')
     * @return array{success: bool, message_id?: string, status?: string, error?: string, provider?: string}
     */
    public function processSingleMessage(int $messageId, ?string $overrideProvider = null): array
    {
        $msg = $this->db->fetchOne(
            "SELECT wm.*,
                    ts.whatsapp_provider, ts.whatsapp_api_token, ts.whatsapp_token_encrypted,
                    ts.whatsapp_phone_number_id, ts.whatsapp_connection_status,
                    ts.whatsapp_template_name, ts.whatsapp_template_lang,
                    ts.whatsapp_template_status, ts.whatsapp_template_header_type, ts.upi_id,
                    i.billing_month, i.billing_year, i.final_amount, i.total_units,
                    t.business_name, t.status as tenant_status
             FROM whatsapp_messages wm
             LEFT JOIN tenant_settings ts ON ts.tenant_id = wm.tenant_id
             LEFT JOIN invoices i ON i.id = wm.invoice_id AND i.tenant_id = wm.tenant_id
             LEFT JOIN tenants t ON t.id = wm.tenant_id
             WHERE wm.id = ?",
            [$messageId]
        );

        if (!$msg) {
            return ['success' => false, 'error' => 'WhatsApp message record not found.'];
        }

        if (($msg['tenant_status'] ?? 'active') === 'suspended') {
            $this->db->execute(
                "UPDATE whatsapp_messages SET status = 'failed', error_message = ? WHERE id = ?",
                ['Tenant account is suspended.', $messageId]
            );
            return ['success' => false, 'status' => 'failed', 'error' => 'Tenant account is suspended.'];
        }

        $provider = $overrideProvider ?: ($msg['whatsapp_provider'] ?: ($msg['provider'] ?: 'browser'));

        // Mark as processing and increment attempts
        $this->db->execute(
            "UPDATE whatsapp_messages SET status = 'processing', provider = ?, attempts = attempts + 1 WHERE id = ?",
            [$provider, $messageId]
        );

        // Update local array for dispatch
        $msg['provider'] = $provider;

        try {
            $sendResult = $this->dispatchToProvider($msg, $provider);

            if ($sendResult['success']) {
                $this->db->execute(
                    "UPDATE whatsapp_messages SET status = 'sent', provider_message_id = ?, sent_at = ?, error_message = NULL WHERE id = ?",
                    [$sendResult['message_id'] ?? null, date('Y-m-d H:i:s'), $messageId]
                );
                return [
                    'success' => true,
                    'message_id' => $sendResult['message_id'] ?? null,
                    'status' => 'sent',
                    'provider' => $provider,
                ];
            } else {
                $newStatus = ((int)$msg['attempts'] + 1 >= (int)$msg['max_attempts']) ? 'failed' : 'pending';
                $this->db->execute(
                    "UPDATE whatsapp_messages SET status = ?, error_message = ? WHERE id = ?",
                    [$newStatus, $sendResult['error'] ?? 'Delivery failed.', $messageId]
                );
                return [
                    'success' => false,
                    'error' => $sendResult['error'] ?? 'Delivery failed.',
                    'status' => $newStatus,
                    'provider' => $provider,
                ];
            }
        } catch (\Throwable $e) {
            $newStatus = ((int)$msg['attempts'] + 1 >= (int)$msg['max_attempts']) ? 'failed' : 'pending';
            $this->db->execute(
                "UPDATE whatsapp_messages SET status = ?, error_message = ? WHERE id = ?",
                [$newStatus, $e->getMessage(), $messageId]
            );
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'status' => $newStatus,
                'provider' => $provider,
            ];
        }
    }

    /**
     * Enqueue and immediately send a single invoice using the exact same cron pipeline.
     *
     * @param int $tenantId
     * @param int $invoiceId
     * @param string|null $forceProvider Force 'meta_cloud', 'browser', etc.
     * @return array{success: bool, message_id?: string, status?: string, error?: string, provider?: string, recipient_phone?: string}
     */
    public function sendSingleInvoiceNow(int $tenantId, int $invoiceId, ?string $forceProvider = null): array
    {
        // 1. Enqueue using existing enqueueInvoices()
        $enqueueRes = $this->enqueueInvoices($tenantId, [$invoiceId]);

        $messageId = $enqueueRes['message_ids'][0] ?? null;
        if (!$messageId) {
            // Check if there is an existing message for this invoice
            $existing = $this->db->fetchOne(
                "SELECT id, status, attempts, max_attempts FROM whatsapp_messages 
                 WHERE tenant_id = ? AND invoice_id = ? 
                 ORDER BY id DESC LIMIT 1",
                [$tenantId, $invoiceId]
            );

            if ($existing) {
                $messageId = (int)$existing['id'];
                // Reset failed message so it can be dispatched again immediately
                if ($existing['status'] === 'failed' || (int)$existing['attempts'] >= (int)$existing['max_attempts']) {
                    $this->db->execute(
                        "UPDATE whatsapp_messages SET status = 'pending', attempts = 0, error_message = NULL WHERE id = ?",
                        [$messageId]
                    );
                }
            }
        }

        if (!$messageId) {
            return [
                'success' => false,
                'error' => 'Unable to queue invoice. Please check that the customer has a valid phone number.',
            ];
        }

        // 2. Immediately process through the exact same engine
        return $this->processSingleMessage($messageId, $forceProvider);
    }

    /**
     * Get the latest WhatsApp message status for a specific invoice.
     *
     * @param int $tenantId
     * @param int $invoiceId
     * @return array|null
     */
    public function getInvoiceMessageStatus(int $tenantId, int $invoiceId): ?array
    {
        return $this->db->fetchOne(
            "SELECT id, status, provider, provider_message_id, sent_at, delivered_at, read_at, error_message, created_at, attempts
             FROM whatsapp_messages
             WHERE tenant_id = ? AND invoice_id = ?
             ORDER BY id DESC LIMIT 1",
            [$tenantId, $invoiceId]
        );
    }

    /**
     * Process pending messages in the queue (invoked by Cron or CLI).
     *
     * @param int $limit Maximum messages to process per run
     * @param int|null $tenantId Optional tenant filter
     * @param bool $dryRun If true, does not send or change status
     * @return array{processed: int, sent: int, failed: int, details: array}
     */
    public function processQueue(int $limit = 50, ?int $tenantId = null, bool $dryRun = false): array
    {
        if (!$dryRun) {
            // Recover any rows left stuck in 'processing' if a previous worker crashed
            $staleSql = "UPDATE whatsapp_messages
                         SET status = CASE WHEN attempts >= max_attempts THEN 'failed' ELSE 'pending' END,
                             error_message = COALESCE(error_message, 'Previous worker timed out while processing.')
                         WHERE status = 'processing'
                           AND updated_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE)";
            $staleParams = [];
            if ($tenantId !== null) {
                $staleSql .= " AND tenant_id = ?";
                $staleParams[] = $tenantId;
            }
            $this->db->execute($staleSql, $staleParams);
        }

        $where = "wm.status = 'pending' AND wm.attempts < wm.max_attempts";
        $params = [];

        if ($tenantId !== null) {
            $where .= " AND wm.tenant_id = ?";
            $params[] = $tenantId;
        }

        $limit = max(1, min(500, $limit));

        $messages = $this->db->fetchAll(
            "SELECT wm.*, ts.whatsapp_provider, ts.whatsapp_api_token, ts.whatsapp_phone_number_id,
                    ts.whatsapp_connection_status, ts.whatsapp_template_name, ts.whatsapp_template_status
             FROM whatsapp_messages wm
             LEFT JOIN tenant_settings ts ON ts.tenant_id = wm.tenant_id
             WHERE {$where}
             ORDER BY wm.id ASC
             LIMIT {$limit}",
            $params
        );

        $sentCount = 0;
        $failedCount = 0;
        $details = [];

        foreach ($messages as $msg) {
            $msgId = (int)$msg['id'];
            $provider = $msg['whatsapp_provider'] ?: $msg['provider'] ?: 'browser';

            if ($dryRun) {
                $tplName = trim((string)($msg['whatsapp_template_name'] ?? ''));
                $tplStatus = strtoupper(trim((string)($msg['whatsapp_template_status'] ?? '')));
                $usesTemplate = ($provider === 'meta_cloud' && $tplName !== '' && !in_array($tplStatus, ['PENDING', 'REJECTED', 'PAUSED', 'DISABLED'], true));
                $details[] = [
                    'id' => $msgId,
                    'phone' => $msg['recipient_phone'],
                    'provider' => $provider,
                    'mode' => $provider === 'meta_cloud'
                        ? ($usesTemplate ? "template:{$tplName}" : 'document')
                        : $provider,
                    'connection_status' => $msg['whatsapp_connection_status'] ?? 'disconnected',
                    'action' => 'dry_run_simulated',
                ];
                continue;
            }

            $res = $this->processSingleMessage($msgId);

            if ($res['success']) {
                $sentCount++;
                $details[] = ['id' => $msgId, 'status' => 'sent', 'provider' => $res['provider'] ?? $provider];
            } else {
                $failedCount++;
                $details[] = [
                    'id' => $msgId,
                    'status' => $res['status'] ?? 'failed',
                    'provider' => $res['provider'] ?? $provider,
                    'error' => $res['error'] ?? 'Delivery failed.',
                ];
            }

            // Throttle between messages to protect gateway limits
            if ($provider !== 'browser') {
                usleep(500000); // 0.5s pause
            }
        }

        return [
            'processed' => count($messages),
            'sent' => $sentCount,
            'failed' => $failedCount,
            'details' => $details,
        ];
    }

    /**
     * Dispatch a message via the selected provider.
     */
    private function dispatchToProvider(array $message, string $provider): array
    {
        switch ($provider) {
            case 'meta_cloud':
                return $this->sendViaMetaCloud($message);

            case 'custom_webhook':
                return $this->sendViaWebhook($message);

            case 'browser':
            default:
                // In browser/local mode, background queue simulation marks message as queued/sent
                // with audit trail.
                return [
                    'success' => true,
                    'message_id' => 'BROWSER-' . uniqid(),
                ];
        }
    }

    /**
     * Sanitize a single-line parameter for Meta WhatsApp Message Templates.
     */
    public static function sanitizeTemplateParam(string $value, string $fallback = '-'): string
    {
        $clean = preg_replace('/[\r\n\t]+/', ' ', trim($value)) ?? '';
        $clean = preg_replace('/ {2,}/', ' ', $clean) ?? '';
        $clean = trim($clean);
        return $clean !== '' ? mb_strimwidth($clean, 0, 200, '...') : $fallback;
    }

    /**
     * Build the Meta Cloud API message payload (Utility Template when configured & active, or Document fallback).
     *
     * @return array<string, mixed>
     */
    public function buildMetaCloudPayload(array $message): array
    {
        $tenantId = (int)($message['tenant_id'] ?? 1);
        $invoiceId = (int)($message['invoice_id'] ?? 0);
        $pdfUrl = self::getPublicPdfUrl($invoiceId, $tenantId);
        $custNameClean = preg_replace('/[^a-zA-Z0-9_-]/', '_', (string)($message['recipient_name'] ?? 'Bill'));

        if (!empty($message['billing_month']) && !empty($message['billing_year'])) {
            $ts = mktime(0, 0, 0, (int)$message['billing_month'], 10, (int)$message['billing_year']);
            $monthLabel = date('F Y', $ts);
            $monthFile = date('M_Y', $ts);
        } else {
            $monthLabel = date('F Y');
            $monthFile = date('M_Y');
        }
        $filename = "Milk_Bill_{$custNameClean}_{$monthFile}.pdf";

        $templateName = trim((string)($message['whatsapp_template_name'] ?? ''));
        $templateStatus = strtoupper(trim((string)($message['whatsapp_template_status'] ?? '')));

        if ($templateName !== '' && !in_array($templateStatus, ['PENDING', 'REJECTED', 'PAUSED', 'DISABLED'], true)) {
            $templateLang = trim((string)($message['whatsapp_template_lang'] ?? 'en')) ?: 'en';
            $headerType = strtolower(trim((string)($message['whatsapp_template_header_type'] ?? 'document'))) ?: 'document';

            $customerParam = self::sanitizeTemplateParam((string)($message['recipient_name'] ?? 'Customer'), 'Customer');
            $periodParam = self::sanitizeTemplateParam($monthLabel, date('F Y'));
            $amountParam = isset($message['final_amount'])
                ? ('₹' . number_format((float)$message['final_amount'], 2))
                : 'See attached bill';
            $upiOrDairy = !empty($message['upi_id'])
                ? (string)$message['upi_id']
                : (!empty($message['business_name']) ? (string)$message['business_name'] : 'DoodhBee Dairy');
            $paymentParam = self::sanitizeTemplateParam($upiOrDairy, 'DoodhBee Dairy');

            $components = [];
            if ($headerType === 'document') {
                $components[] = [
                    'type' => 'header',
                    'parameters' => [
                        [
                            'type' => 'document',
                            'document' => [
                                'link' => $pdfUrl,
                                'filename' => $filename,
                            ],
                        ],
                    ],
                ];
            } elseif ($headerType === 'text') {
                $components[] = [
                    'type' => 'header',
                    'parameters' => [
                        [
                            'type' => 'text',
                            'text' => $periodParam,
                        ],
                    ],
                ];
            }

            $bodyParams = [
                ['type' => 'text', 'text' => $customerParam],
                ['type' => 'text', 'text' => $periodParam],
                ['type' => 'text', 'text' => $amountParam],
                ['type' => 'text', 'text' => $paymentParam],
            ];
            if ($headerType !== 'document') {
                $bodyParams[] = ['type' => 'text', 'text' => $pdfUrl];
            }

            $components[] = [
                'type' => 'body',
                'parameters' => $bodyParams,
            ];

            return [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $message['recipient_phone'],
                'type' => 'template',
                'template' => [
                    'name' => $templateName,
                    'language' => [
                        'code' => $templateLang,
                    ],
                    'components' => $components,
                ],
            ];
        }

        // Fallback: direct PDF document attachment (for in-window messages or manual setup without template)
        return [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $message['recipient_phone'],
            'type' => 'document',
            'document' => [
                'link' => $pdfUrl,
                'caption' => mb_strimwidth((string)($message['message_body'] ?? ''), 0, 1024, '...'),
                'filename' => $filename,
            ],
        ];
    }

    /**
     * Send via Meta WhatsApp Cloud API (Graph API).
     */
    private function sendViaMetaCloud(array $message): array
    {
        if (($message['whatsapp_connection_status'] ?? '') === 'error') {
            return [
                'success' => false,
                'error' => 'WhatsApp Business Account is restricted or disabled on Meta. Please check Settings -> WhatsApp.',
            ];
        }

        // Strict multi-tenant isolation: never fall back to global .env credentials for tenant customer messages
        $rawToken = trim((string)($message['whatsapp_api_token'] ?? ''));
        $isEncrypted = (int)($message['whatsapp_token_encrypted'] ?? 0);
        $token = '';
        if ($rawToken !== '') {
            try {
                $token = MetaEmbeddedSignupService::decryptToken($rawToken, $isEncrypted);
            } catch (\Throwable $e) {
                return [
                    'success' => false,
                    'error' => 'Unable to decrypt Meta Cloud API token. Please reconnect WhatsApp Business Account in Settings.',
                ];
            }
        }

        $phoneId = trim((string)($message['whatsapp_phone_number_id'] ?? ''));

        if ($token === '' || $phoneId === '') {
            return [
                'success' => false,
                'error' => 'Meta Cloud API credentials missing (Token or Phone Number ID). Please connect your WhatsApp Business Account in Settings -> WhatsApp Gateway, or use "WhatsApp Web" to send manually.',
            ];
        }

        $graphVersion = MetaEmbeddedSignupService::getGraphVersion();
        $url = "https://graph.facebook.com/{$graphVersion}/{$phoneId}/messages";
        $payload = $this->buildMetaCloudPayload($message);

        if ($this->httpClient !== null) {
            $res = ($this->httpClient)('POST', $url, [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json',
            ], $payload);
            if (!empty($res['error'])) {
                return ['success' => false, 'error' => (string)$res['error']];
            }
            $httpCode = (int)($res['status'] ?? 0);
            $data = $res['json'] ?? json_decode((string)($res['body'] ?? ''), true);
        } else {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($payload),
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $token,
                    'Content-Type: application/json',
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($curlError) {
                return ['success' => false, 'error' => 'cURL error: ' . $curlError];
            }
            $data = json_decode((string)$response, true);
        }

        if ($httpCode >= 200 && $httpCode < 300 && !empty($data['messages'][0]['id'])) {
            return [
                'success' => true,
                'message_id' => $data['messages'][0]['id'],
            ];
        }

        $errMsg = $data['error']['message'] ?? "Meta API returned HTTP {$httpCode}";
        return ['success' => false, 'error' => $errMsg];
    }

    /**
     * Send via custom HTTP webhook gateway.
     */
    private function sendViaWebhook(array $message): array
    {
        $webhookUrl = Env::get('WHATSAPP_WEBHOOK_URL');
        if (empty($webhookUrl)) {
            return ['success' => false, 'error' => 'WHATSAPP_WEBHOOK_URL not configured.'];
        }

        $payload = [
            'phone' => $message['recipient_phone'],
            'recipient_name' => $message['recipient_name'],
            'message' => $message['message_body'],
            'invoice_id' => $message['invoice_id'],
        ];

        $ch = curl_init($webhookUrl);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            return ['success' => false, 'error' => 'Webhook error: ' . $curlError];
        }

        return ($httpCode >= 200 && $httpCode < 300)
            ? ['success' => true, 'message_id' => 'WH-' . uniqid()]
            : ['success' => false, 'error' => "Webhook responded with HTTP {$httpCode}: {$response}"];
    }

    /**
     * Fetch WhatsApp Queue Statistics for a tenant.
     */
    public function getQueueStats(int $tenantId): array
    {
        $counts = $this->db->fetchAll(
            "SELECT status, COUNT(*) as cnt FROM whatsapp_messages WHERE tenant_id = ? GROUP BY status",
            [$tenantId]
        );

        $stats = [
            'pending' => 0,
            'processing' => 0,
            'sent' => 0,
            'failed' => 0,
            'total' => 0,
        ];

        foreach ($counts as $c) {
            $status = $c['status'];
            $cnt = (int)$c['cnt'];
            if (isset($stats[$status])) {
                $stats[$status] = $cnt;
            }
            $stats['total'] += $cnt;
        }

        return $stats;
    }

    /**
     * Retry a failed message.
     */
    public function retryMessage(int $messageId, int $tenantId): bool
    {
        return $this->db->execute(
            "UPDATE whatsapp_messages SET status = 'pending', attempts = 0, error_message = NULL WHERE id = ? AND tenant_id = ?",
            [$messageId, $tenantId]
        ) > 0;
    }

    /**
     * Format & dispatch (or build direct link for) a SaaS Subscription GST Invoice via WhatsApp.
     *
     * @return array{status: string, whatsapp_url: string, error?: string}
     */
    public function sendSubscriptionInvoiceNotification(array $subInvoice, string $pdfUrl): array
    {
        $phone = self::sanitizePhone($subInvoice['buyer_phone'] ?? '');
        $sellerName = (string)($subInvoice['seller_name'] ?? 'Shri Ram Open Source Technologies');
        $sellerGstin = (string)($subInvoice['seller_gstin'] ?? '27AARPE1865G1ZJ');
        $buyerName = (string)($subInvoice['buyer_business_name'] ?? 'Dairy Partner');
        $invNo = (string)($subInvoice['invoice_number'] ?? '');
        $planName = (string)($subInvoice['plan_name'] ?? 'Paid');
        $cycle = ucfirst((string)($subInvoice['billing_cycle'] ?? 'monthly'));
        $baseAmt = number_format((float)($subInvoice['base_amount'] ?? 0), 2);
        $gstPct = number_format((float)($subInvoice['gst_percentage'] ?? 18), 0);
        $gstAmt = number_format((float)($subInvoice['gst_amount'] ?? 0), 2);
        $totalAmt = number_format((float)($subInvoice['total_amount'] ?? 0), 2);
        $periodStart = (string)($subInvoice['period_start'] ?? '');
        $periodEnd = (string)($subInvoice['period_end'] ?? '');
        $limit = (int)($subInvoice['customer_limit'] ?? 100);

        $lines = [
            "🧾 *{$sellerName}* (GST Tax Invoice)",
            "GSTIN: *{$sellerGstin}*",
            "━━━━━━━━━━━━━━━━━━━━",
            "Namaste *{$buyerName}*,",
            "",
            "Thank you! Your DoodhBee SaaS subscription invoice is ready:",
            "",
            "• Invoice No: *{$invNo}*",
            "• Plan: *{$planName} ({$cycle})* — up to {$limit} customers",
            "• Validity: *{$periodStart}* to *{$periodEnd}*",
            "• Base Amount: ₹{$baseAmt}",
            "• GST ({$gstPct}%): ₹{$gstAmt}",
            "• *Total Paid: ₹{$totalAmt}*",
            "",
            "📄 *Download GST Tax Invoice PDF:*",
            $pdfUrl,
            "",
            "All rights reserved to {$sellerName}.",
        ];

        $text = implode("\n", $lines);
        $waUrl = $this->getDirectWhatsAppUrl($phone, $text);

        if ($phone === '') {
            return ['status' => 'failed', 'whatsapp_url' => $waUrl, 'error' => 'Tenant phone number missing.'];
        }

        if (defined('DOODHBEE_TEST_RUNNER') && DOODHBEE_TEST_RUNNER === true) {
            return ['status' => 'queued_link', 'whatsapp_url' => $waUrl];
        }

        $token = (string)Env::get('WHATSAPP_CLOUD_API_TOKEN', '');
        $phoneId = (string)Env::get('WHATSAPP_PHONE_NUMBER_ID', '');
        if ($token !== '' && $phoneId !== '') {
            $url = "https://graph.facebook.com/v21.0/{$phoneId}/messages";
            $payload = [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $phone,
                'type' => 'document',
                'document' => [
                    'link' => $pdfUrl,
                    'caption' => mb_strimwidth($text, 0, 1024, '...'),
                    'filename' => "{$invNo}.pdf",
                ],
            ];
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($payload),
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $token,
                    'Content-Type: application/json',
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
            ]);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);

            if (!$curlErr && $httpCode >= 200 && $httpCode < 300) {
                return ['status' => 'sent', 'whatsapp_url' => $waUrl];
            }
            return [
                'status' => 'queued_link',
                'whatsapp_url' => $waUrl,
                'error' => $curlErr ?: "Meta API HTTP {$httpCode}: {$response}",
            ];
        }

        $webhookUrl = (string)Env::get('WHATSAPP_WEBHOOK_URL', '');
        if ($webhookUrl !== '') {
            $ch = curl_init($webhookUrl);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode([
                    'phone' => $phone,
                    'recipient_name' => $buyerName,
                    'message' => $text,
                    'pdf_url' => $pdfUrl,
                    'subscription_invoice_id' => $subInvoice['id'] ?? null,
                ]),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 10,
            ]);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_exec($ch);
            curl_close($ch);
            if (!$curlErr && $httpCode >= 200 && $httpCode < 300) {
                return ['status' => 'sent', 'whatsapp_url' => $waUrl];
            }
        }

        return ['status' => 'queued_link', 'whatsapp_url' => $waUrl];
    }
}
