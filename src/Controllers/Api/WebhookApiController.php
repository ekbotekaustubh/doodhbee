<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Env;
use App\Core\Request;
use App\Core\Response;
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
     * Processes delivery status updates (sent, delivered, read, failed) and logs inbound notifications.
     */
    public function whatsappEvent(Request $request): void
    {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || $rawBody === '') {
            $jsonData = $request->json();
            $rawBody = is_array($jsonData) ? (json_encode($jsonData) ?: '') : '';
        }

        $appSecret = trim((string)Env::get('WHATSAPP_APP_SECRET', ''));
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

        if (($payload['object'] ?? '') === 'whatsapp_business_account' && !empty($payload['entry']) && is_array($payload['entry'])) {
            foreach ($payload['entry'] as $entry) {
                $changes = $entry['changes'] ?? [];
                if (!is_array($changes)) {
                    continue;
                }
                foreach ($changes as $change) {
                    $value = $change['value'] ?? [];
                    if (!is_array($value)) {
                        continue;
                    }

                    if (!empty($value['statuses']) && is_array($value['statuses'])) {
                        foreach ($value['statuses'] as $statusItem) {
                            if (!is_array($statusItem)) {
                                continue;
                            }
                            if ($this->applyWhatsAppStatusUpdate($statusItem)) {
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

        $this->logWhatsAppWebhookEvent($statusUpdates, $inboundMessages, $payload);

        $this->jsonSuccess([
            'status_updates' => $statusUpdates,
            'inbound_messages' => $inboundMessages,
        ], 'WhatsApp webhook processed.');
    }

    private function applyWhatsAppStatusUpdate(array $statusItem): bool
    {
        $wamid = trim((string)($statusItem['id'] ?? ''));
        $waStatus = trim((string)($statusItem['status'] ?? ''));
        if ($wamid === '' || $waStatus === '') {
            return false;
        }

        if ($waStatus === 'failed') {
            $firstErr = is_array($statusItem['errors'][0] ?? null) ? $statusItem['errors'][0] : [];
            $errorDetail = trim((string)($firstErr['error_data']['details'] ?? $firstErr['message'] ?? $firstErr['title'] ?? ''));
            $errorMsg = $errorDetail !== '' ? $errorDetail : 'WhatsApp delivery failed via Meta Cloud API.';

            $this->db->execute(
                "UPDATE whatsapp_messages SET status = 'failed', error_message = ? WHERE provider_message_id = ?",
                [$errorMsg, $wamid]
            );
            return true;
        }

        if (in_array($waStatus, ['sent', 'delivered', 'read'], true)) {
            $ts = !empty($statusItem['timestamp']) ? date('Y-m-d H:i:s', (int)$statusItem['timestamp']) : date('Y-m-d H:i:s');
            $this->db->execute(
                "UPDATE whatsapp_messages SET status = 'sent', sent_at = COALESCE(sent_at, ?), error_message = NULL WHERE provider_message_id = ? AND status != 'failed'",
                [$ts, $wamid]
            );
            return true;
        }

        return false;
    }

    private function logWhatsAppWebhookEvent(int $statusUpdates, int $inboundMessages, array $payload): void
    {
        $logDir = dirname(__DIR__, 3) . '/storage/logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        $logLine = sprintf(
            "[%s] object=%s status_updates=%d inbound_messages=%d\n",
            date('Y-m-d H:i:s'),
            (string)($payload['object'] ?? 'unknown'),
            $statusUpdates,
            $inboundMessages
        );
        @file_put_contents($logDir . '/whatsapp_webhook.log', $logLine, FILE_APPEND);
    }
}
