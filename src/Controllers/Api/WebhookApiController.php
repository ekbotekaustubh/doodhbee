<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Env;
use App\Core\Request;
use App\Core\Response;
use App\Services\MetaEmbeddedSignupService;
use App\Services\RazorpayService;

final class WebhookApiController extends ApiBaseController
{
    public function razorpay(Request $request): void
    {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || $rawBody === '') {
            $rawBody = json_encode($request->all()) ?: '';
        }

        $signature = (string)($_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? $request->getHeader('x-razorpay-signature') ?? '');

        $razorpay = new RazorpayService();
        try {
            $result = $razorpay->handleWebhook($rawBody, $signature);
        } catch (\InvalidArgumentException $e) {
            $this->jsonError($e->getMessage(), 400, 'INVALID_WEBHOOK');
            return;
        } catch (\Throwable $e) {
            $this->jsonError('Webhook processing failed: ' . $e->getMessage(), 500, 'SERVER_ERROR');
            return;
        }

        $this->jsonSuccess($result, 'Webhook processed.');
    }

    /**
     * Meta WhatsApp Cloud API Webhook Verification (GET).
     * Meta sends hub.mode=subscribe, hub.verify_token, and hub.challenge (normalized to underscores by PHP).
     */
    public function whatsappVerify(Request $request): void
    {
        $mode = (string)($request->get('hub_mode') ?? $request->get('hub.mode') ?? '');
        $token = (string)($request->get('hub_verify_token') ?? $request->get('hub.verify_token') ?? '');
        $challenge = (string)($request->get('hub_challenge') ?? $request->get('hub.challenge') ?? '');

        $expectedToken = trim((string)Env::get('WHATSAPP_WEBHOOK_VERIFY_TOKEN', ''));
        if ($expectedToken === '') {
            $this->jsonError('WHATSAPP_WEBHOOK_VERIFY_TOKEN is not configured.', 403, 'WEBHOOK_VERIFY_TOKEN_NOT_CONFIGURED');
            return;
        }

        if ($mode === 'subscribe' && $token !== '' && hash_equals($expectedToken, $token)) {
            Response::text($challenge, 200);
            return;
        }

        $this->jsonError('Invalid webhook verification token or mode.', 403, 'INVALID_VERIFY_TOKEN');
    }

    /**
     * Meta WhatsApp Cloud API Webhook Event Receiver (POST).
     * Processes delivery status updates, quality/account updates, template updates, and logs inbound notifications.
     */
    public function whatsappEvent(Request $request): void
    {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || $rawBody === '') {
            $jsonData = $request->json();
            $rawBody = is_array($jsonData) ? (json_encode($jsonData) ?: '') : '';
        }

        $appSecret = trim((string)(Env::get('META_APP_SECRET') ?: Env::get('WHATSAPP_APP_SECRET', '')));
        if (Env::isProduction() && $appSecret === '') {
            $this->jsonError('META_APP_SECRET / WHATSAPP_APP_SECRET is not configured.', 403, 'WEBHOOK_SECRET_NOT_CONFIGURED');
            return;
        }

        if ($appSecret !== '') {
            $sigHeader = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? $request->getHeader('x-hub-signature-256') ?? '');
            $expectedSig = 'sha256=' . hash_hmac('sha256', $rawBody, $appSecret);
            if ($sigHeader === '' || !hash_equals($expectedSig, $sigHeader)) {
                $this->jsonError('Invalid Meta webhook signature.', 403, 'INVALID_SIGNATURE');
                return;
            }
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            $this->jsonError('Invalid webhook JSON payload.', 400, 'INVALID_PAYLOAD');
            return;
        }

        $statusUpdates = 0;
        $inboundMessages = 0;
        $accountUpdates = 0;

        if (($payload['object'] ?? '') === 'whatsapp_business_account' && !empty($payload['entry']) && is_array($payload['entry'])) {
            foreach ($payload['entry'] as $entry) {
                $wabaId = trim((string)($entry['id'] ?? ''));
                $changes = $entry['changes'] ?? [];
                if (!is_array($changes)) {
                    continue;
                }
                foreach ($changes as $change) {
                    $field = trim((string)($change['field'] ?? 'messages'));
                    $value = $change['value'] ?? [];
                    if (!is_array($value)) {
                        continue;
                    }

                    $phoneNumberId = trim((string)($value['metadata']['phone_number_id'] ?? ''));
                    $tenantId = $this->resolveTenantId($wabaId, $phoneNumberId);

                    if ($field === 'phone_number_quality_update') {
                        if ($this->applyPhoneQualityUpdate($tenantId, $wabaId, $value)) {
                            $accountUpdates++;
                        }
                        continue;
                    }

                    if ($field === 'account_update') {
                        if ($this->applyAccountUpdate($tenantId, $wabaId, $value)) {
                            $accountUpdates++;
                        }
                        continue;
                    }

                    if ($field === 'message_template_status_update') {
                        if ($this->applyTemplateStatusUpdate($tenantId, $wabaId, $value)) {
                            $accountUpdates++;
                        }
                        continue;
                    }

                    if (!empty($value['statuses']) && is_array($value['statuses'])) {
                        foreach ($value['statuses'] as $statusItem) {
                            if (!is_array($statusItem)) {
                                continue;
                            }
                            if ($this->applyWhatsAppStatusUpdate($statusItem, $tenantId)) {
                                $statusUpdates++;
                            }
                        }
                    }

                    if (!empty($value['messages']) && is_array($value['messages'])) {
                        $inboundMessages += count($value['messages']);
                    }
                }
            }
        }

        $this->logWhatsAppWebhookEvent($statusUpdates, $inboundMessages, $payload, $accountUpdates);

        $this->jsonSuccess([
            'status_updates' => $statusUpdates,
            'inbound_messages' => $inboundMessages,
            'account_updates' => $accountUpdates,
        ], 'WhatsApp webhook processed.');
    }

    /**
     * Meta App Review Data Deletion Callback (POST).
     */
    public function metaDataDeletion(Request $request): void
    {
        $signedRequest = trim((string)$request->input('signed_request', ''));
        if ($signedRequest === '') {
            $this->jsonError('Missing signed_request.', 400, 'INVALID_PAYLOAD');
            return;
        }

        $service = new MetaEmbeddedSignupService($this->db);
        $data = $service->verifyMetaSignedRequest($signedRequest);
        if ($data === null) {
            $this->jsonError('Invalid signed_request signature.', 403, 'INVALID_SIGNATURE');
            return;
        }

        $userId = (string)($data['user_id'] ?? 'unknown');
        $confirmationCode = substr(hash('sha256', $userId . '|' . time()), 0, 16);

        $logDir = dirname(__DIR__, 3) . '/storage/logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        @file_put_contents(
            $logDir . '/meta_data_deletion.log',
            sprintf("[%s] meta_user_id=%s confirmation_code=%s\n", date('Y-m-d H:i:s'), $userId, $confirmationCode),
            FILE_APPEND
        );

        $baseUrl = rtrim((string)Env::get('APP_URL', 'https://app.doodhbee.com'), '/');
        Response::json([
            'url' => "{$baseUrl}/privacy-policy?deletion_code={$confirmationCode}",
            'confirmation_code' => $confirmationCode,
        ], 200);
    }

    private function resolveTenantId(string $wabaId, string $phoneNumberId): ?int
    {
        if ($phoneNumberId !== '') {
            $id = $this->db->fetchValue(
                "SELECT tenant_id FROM tenant_settings
                 WHERE whatsapp_phone_number_id = ?
                 ORDER BY (whatsapp_connection_status = 'connected') DESC, whatsapp_connected_at DESC
                 LIMIT 1",
                [$phoneNumberId]
            );
            if ($id) {
                return (int)$id;
            }
        }

        if ($wabaId !== '') {
            $id = $this->db->fetchValue(
                "SELECT tenant_id FROM tenant_settings
                 WHERE whatsapp_waba_id = ?
                 ORDER BY (whatsapp_connection_status = 'connected') DESC, whatsapp_connected_at DESC
                 LIMIT 1",
                [$wabaId]
            );
            if ($id) {
                return (int)$id;
            }
        }

        return null;
    }

    private function applyPhoneQualityUpdate(?int $tenantId, string $wabaId, array $value): bool
    {
        $event = strtoupper(trim((string)($value['event'] ?? '')));
        $quality = '';
        if (in_array($event, ['GREEN', 'YELLOW', 'RED'], true)) {
            $quality = $event;
        } elseif (!empty($value['quality_score'])) {
            $quality = strtoupper(trim((string)$value['quality_score']));
        } elseif ($event === 'FLAGGED') {
            $quality = 'RED';
        } elseif ($event === 'UNFLAGGED') {
            $quality = 'GREEN';
        }

        if ($quality === '') {
            return false;
        }

        if ($tenantId !== null) {
            $this->db->execute(
                "UPDATE tenant_settings SET whatsapp_quality_rating = ? WHERE tenant_id = ?",
                [$quality, $tenantId]
            );
            return true;
        }

        if ($wabaId !== '') {
            return $this->db->execute(
                "UPDATE tenant_settings SET whatsapp_quality_rating = ? WHERE whatsapp_waba_id = ?",
                [$quality, $wabaId]
            ) > 0;
        }

        return false;
    }

    private function applyAccountUpdate(?int $tenantId, string $wabaId, array $value): bool
    {
        $event = strtoupper(trim((string)($value['event'] ?? '')));
        if ($event === '' && empty($value['ban_info'])) {
            return false;
        }

        $newStatus = match ($event) {
            'PARTNER_REMOVED' => 'disconnected',
            'DISABLED_UPDATE', 'ACCOUNT_VIOLATION', 'ACCOUNT_RESTRICTION' => 'error',
            'VERIFIED_ACCOUNT', 'PARTNER_ADDED' => 'connected',
            default => !empty($value['ban_info']) ? 'error' : null,
        };

        if ($newStatus === null) {
            return false;
        }

        if ($tenantId !== null) {
            $this->db->execute(
                "UPDATE tenant_settings SET whatsapp_connection_status = ? WHERE tenant_id = ?",
                [$newStatus, $tenantId]
            );
            return true;
        }

        if ($wabaId !== '') {
            return $this->db->execute(
                "UPDATE tenant_settings SET whatsapp_connection_status = ? WHERE whatsapp_waba_id = ?",
                [$newStatus, $wabaId]
            ) > 0;
        }

        return false;
    }

    private function applyTemplateStatusUpdate(?int $tenantId, string $wabaId, array $value): bool
    {
        $event = strtoupper(trim((string)($value['event'] ?? '')));
        $tplName = trim((string)($value['message_template_name'] ?? ''));
        if ($event === '' || $tplName === '') {
            return false;
        }

        if ($tenantId !== null) {
            return $this->db->execute(
                "UPDATE tenant_settings SET whatsapp_template_status = ? WHERE tenant_id = ? AND (whatsapp_template_name = ? OR whatsapp_template_name IS NULL)",
                [$event, $tenantId, $tplName]
            ) > 0;
        }

        if ($wabaId !== '') {
            return $this->db->execute(
                "UPDATE tenant_settings SET whatsapp_template_status = ? WHERE whatsapp_waba_id = ? AND (whatsapp_template_name = ? OR whatsapp_template_name IS NULL)",
                [$event, $wabaId, $tplName]
            ) > 0;
        }

        return false;
    }

    private function applyWhatsAppStatusUpdate(array $statusItem, ?int $tenantId = null): bool
    {
        $wamid = trim((string)($statusItem['id'] ?? ''));
        $waStatus = trim((string)($statusItem['status'] ?? ''));
        if ($wamid === '' || $waStatus === '') {
            return false;
        }

        $tenantFilter = $tenantId !== null ? ' AND tenant_id = ?' : '';
        $extraParams = $tenantId !== null ? [$tenantId] : [];

        if ($waStatus === 'failed') {
            $firstErr = is_array($statusItem['errors'][0] ?? null) ? $statusItem['errors'][0] : [];
            $errorDetail = trim((string)($firstErr['error_data']['details'] ?? $firstErr['message'] ?? $firstErr['title'] ?? ''));
            $errorMsg = $errorDetail !== '' ? $errorDetail : 'WhatsApp delivery failed via Meta Cloud API.';

            $this->db->execute(
                "UPDATE whatsapp_messages SET status = 'failed', error_message = ? WHERE provider_message_id = ?{$tenantFilter}",
                array_merge([$errorMsg, $wamid], $extraParams)
            );
            return true;
        }

        if (in_array($waStatus, ['sent', 'delivered', 'read'], true)) {
            $ts = !empty($statusItem['timestamp']) ? date('Y-m-d H:i:s', (int)$statusItem['timestamp']) : date('Y-m-d H:i:s');
            if ($waStatus === 'delivered') {
                $this->db->execute(
                    "UPDATE whatsapp_messages SET status = 'sent', sent_at = COALESCE(sent_at, ?), delivered_at = COALESCE(delivered_at, ?), error_message = NULL WHERE provider_message_id = ? AND status != 'failed'{$tenantFilter}",
                    array_merge([$ts, $ts, $wamid], $extraParams)
                );
            } elseif ($waStatus === 'read') {
                $this->db->execute(
                    "UPDATE whatsapp_messages SET status = 'sent', sent_at = COALESCE(sent_at, ?), delivered_at = COALESCE(delivered_at, ?), read_at = COALESCE(read_at, ?), error_message = NULL WHERE provider_message_id = ? AND status != 'failed'{$tenantFilter}",
                    array_merge([$ts, $ts, $ts, $wamid], $extraParams)
                );
            } else {
                $this->db->execute(
                    "UPDATE whatsapp_messages SET status = 'sent', sent_at = COALESCE(sent_at, ?), error_message = NULL WHERE provider_message_id = ? AND status != 'failed'{$tenantFilter}",
                    array_merge([$ts, $wamid], $extraParams)
                );
            }
            return true;
        }

        return false;
    }

    private function logWhatsAppWebhookEvent(int $statusUpdates, int $inboundMessages, array $payload, int $accountUpdates = 0): void
    {
        $logDir = dirname(__DIR__, 3) . '/storage/logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        $logLine = sprintf(
            "[%s] object=%s status_updates=%d inbound_messages=%d account_updates=%d\n",
            date('Y-m-d H:i:s'),
            (string)($payload['object'] ?? 'unknown'),
            $statusUpdates,
            $inboundMessages,
            $accountUpdates
        );
        @file_put_contents($logDir . '/whatsapp_webhook.log', $logLine, FILE_APPEND);
    }
}
