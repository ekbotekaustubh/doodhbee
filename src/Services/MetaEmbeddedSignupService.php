<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Env;

final class MetaEmbeddedSignupService
{
    private const ENCRYPTED_PREFIX = 'enc:v1:';
    private const DEFAULT_GRAPH_VERSION = 'v21.0';
    private const DEFAULT_TEMPLATE_NAME = 'doodhbee_monthly_bill';
    private const DEFAULT_TEMPLATE_LANG = 'en';

    private Database $db;
    /** @var callable */
    private $httpClient;

    public function __construct(?Database $db = null, ?callable $httpClient = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->httpClient = $httpClient ?? [$this, 'defaultHttpClient'];
    }

    /**
     * Derive a 32-byte encryption key from APP_KEY (with fallback to app secret).
     */
    private static function encryptionKey(): string
    {
        $secret = trim((string)Env::get('APP_KEY', ''));
        if ($secret === '') {
            $secret = trim((string)(Env::get('META_APP_SECRET') ?: Env::get('WHATSAPP_APP_SECRET', '')));
        }
        if ($secret === '') {
            $secret = 'doodhbee_saas_secure_bill_token_key_2026';
        }
        return hash('sha256', $secret, true);
    }

    /**
     * Encrypt a WhatsApp API token using AES-256-GCM.
     */
    public static function encryptToken(string $plainToken): string
    {
        $plainToken = trim($plainToken);
        if ($plainToken === '') {
            return '';
        }

        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plainToken,
            'aes-256-gcm',
            self::encryptionKey(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new \RuntimeException('Failed to encrypt WhatsApp API token.');
        }

        return self::ENCRYPTED_PREFIX . base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Decrypt a stored WhatsApp API token, supporting legacy plaintext fallback.
     */
    public static function decryptToken(?string $storedToken, int $isEncrypted = 0): string
    {
        $stored = trim((string)$storedToken);
        if ($stored === '') {
            return '';
        }

        if (!str_starts_with($stored, self::ENCRYPTED_PREFIX)) {
            if ($isEncrypted === 1) {
                throw new \RuntimeException('Encrypted WhatsApp token payload is malformed.');
            }
            return $stored;
        }

        $raw = base64_decode(substr($stored, strlen(self::ENCRYPTED_PREFIX)), true);
        if ($raw === false || strlen($raw) <= 28) {
            throw new \RuntimeException('Failed to decode encrypted WhatsApp API token.');
        }

        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);

        $plain = openssl_decrypt(
            $ciphertext,
            'aes-256-gcm',
            self::encryptionKey(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if ($plain === false) {
            throw new \RuntimeException('Failed to decrypt WhatsApp API token.');
        }

        return $plain;
    }

    /**
     * Build a safe masked preview of a token for UI/API responses.
     */
    public static function maskToken(?string $plainToken): ?string
    {
        $token = trim((string)$plainToken);
        if ($token === '') {
            return null;
        }
        $len = strlen($token);
        if ($len <= 10) {
            return str_repeat('•', $len);
        }
        return substr($token, 0, 4) . '••••••••' . substr($token, -4);
    }

    public static function getGraphVersion(): string
    {
        $ver = trim((string)Env::get('META_GRAPH_API_VERSION', self::DEFAULT_GRAPH_VERSION));
        return $ver !== '' ? $ver : self::DEFAULT_GRAPH_VERSION;
    }

    private static function getAppId(): string
    {
        return trim((string)Env::get('META_APP_ID', ''));
    }

    private static function getAppSecret(): string
    {
        $secret = trim((string)Env::get('META_APP_SECRET', ''));
        if ($secret === '') {
            $secret = trim((string)Env::get('WHATSAPP_APP_SECRET', ''));
        }
        return $secret;
    }

    private static function getConfigId(): string
    {
        return trim((string)Env::get('META_EMBEDDED_SIGNUP_CONFIG_ID', ''));
    }

    /**
     * Return public non-secret Meta Embedded Signup config for frontend JS SDK.
     */
    public function getPublicConfig(): array
    {
        $appId = self::getAppId();
        $appSecret = self::getAppSecret();
        $configId = self::getConfigId();

        return [
            'enabled' => ($appId !== '' && $appSecret !== '' && $configId !== ''),
            'app_id' => $appId,
            'config_id' => $configId,
            'graph_version' => self::getGraphVersion(),
        ];
    }

    /**
     * Complete Meta Embedded Signup OAuth & WABA onboarding for a tenant.
     *
     * @param int $tenantId
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function completeSignup(int $tenantId, array $input): array
    {
        $code = trim((string)($input['code'] ?? ''));
        $wabaId = trim((string)($input['waba_id'] ?? ''));
        $phoneNumberId = trim((string)($input['phone_number_id'] ?? ''));
        $businessId = trim((string)($input['business_id'] ?? ''));
        $pin = trim((string)($input['pin'] ?? ''));

        if ($code === '' || $wabaId === '' || $phoneNumberId === '') {
            throw new \InvalidArgumentException('code, waba_id, and phone_number_id are required to complete Embedded Signup.');
        }

        if (!ctype_digit($wabaId) || !ctype_digit($phoneNumberId)) {
            throw new \InvalidArgumentException('waba_id and phone_number_id must be numeric Meta IDs.');
        }

        if ($pin !== '' && !preg_match('/^\d{6}$/', $pin)) {
            throw new \InvalidArgumentException('Registration PIN must be a 6-digit numeric string.');
        }

        $appId = self::getAppId();
        $appSecret = self::getAppSecret();
        if ($appId === '' || $appSecret === '') {
            throw new \RuntimeException('Meta App credentials (META_APP_ID / META_APP_SECRET) are not configured on the server.');
        }

        $version = self::getGraphVersion();

        // 1. Exchange short-lived OAuth code for access token
        $tokenUrl = "https://graph.facebook.com/{$version}/oauth/access_token?" . http_build_query([
            'client_id' => $appId,
            'client_secret' => $appSecret,
            'code' => $code,
        ]);
        $tokenRes = $this->request('GET', $tokenUrl);
        $accessToken = trim((string)($tokenRes['json']['access_token'] ?? ''));
        if ($tokenRes['status'] < 200 || $tokenRes['status'] >= 300 || $accessToken === '') {
            $err = $this->extractGraphError($tokenRes, 'Failed to exchange Meta OAuth authorization code.');
            throw new \RuntimeException($err);
        }

        // 2. Subscribe our Meta App to the tenant's WABA webhooks
        $subUrl = "https://graph.facebook.com/{$version}/{$wabaId}/subscribed_apps";
        $subRes = $this->request('POST', $subUrl, [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json',
        ], []);
        if ($subRes['status'] < 200 || $subRes['status'] >= 300) {
            $err = $this->extractGraphError($subRes, 'Failed to subscribe DoodhBee app to the WhatsApp Business Account.');
            throw new \RuntimeException($err);
        }

        // 3. Fetch phone number metadata (display number, verified name, quality rating)
        $phoneMeta = $this->fetchPhoneMetadata($phoneNumberId, $accessToken);

        // 4. Register phone number on Cloud API if a 6-digit PIN was supplied
        $registrationWarning = null;
        if ($pin !== '') {
            $regUrl = "https://graph.facebook.com/{$version}/{$phoneNumberId}/register";
            $regRes = $this->request('POST', $regUrl, [
                'Authorization: Bearer ' . $accessToken,
                'Content-Type: application/json',
            ], [
                'messaging_product' => 'whatsapp',
                'pin' => $pin,
            ]);
            if ($regRes['status'] < 200 || $regRes['status'] >= 300) {
                $registrationWarning = $this->extractGraphError($regRes, 'Phone registration returned a warning.');
            }
        }

        // 5. Auto-provision default Utility template (doodhbee_monthly_bill) on WABA
        $templateResult = $this->ensureDefaultUtilityTemplate(
            $wabaId,
            $accessToken,
            self::DEFAULT_TEMPLATE_NAME,
            self::DEFAULT_TEMPLATE_LANG
        );

        // 6. Encrypt token & persist in tenant_settings
        // Clear any stale assignment of this phone_number_id on another tenant so webhooks route strictly to the current owner
        $this->db->execute(
            "UPDATE tenant_settings
             SET whatsapp_provider = 'browser',
                 whatsapp_api_token = NULL,
                 whatsapp_token_encrypted = 0,
                 whatsapp_phone_number_id = NULL,
                 whatsapp_connection_status = 'disconnected'
             WHERE tenant_id != ? AND whatsapp_phone_number_id = ?",
            [$tenantId, $phoneNumberId]
        );

        $encryptedToken = self::encryptToken($accessToken);
        $this->ensureTenantSettingsRow($tenantId);

        $now = date('Y-m-d H:i:s');
        $this->db->execute(
            "UPDATE tenant_settings
             SET whatsapp_provider = 'meta_cloud',
                 whatsapp_api_token = ?,
                 whatsapp_token_encrypted = 1,
                 whatsapp_phone_number_id = ?,
                 whatsapp_waba_id = ?,
                 whatsapp_meta_business_id = ?,
                 whatsapp_display_phone = ?,
                 whatsapp_verified_name = ?,
                 whatsapp_quality_rating = ?,
                 whatsapp_connection_type = 'embedded_signup',
                 whatsapp_connection_status = 'connected',
                 whatsapp_connected_at = ?,
                 whatsapp_template_name = COALESCE(NULLIF(whatsapp_template_name, ''), ?),
                 whatsapp_template_lang = COALESCE(NULLIF(whatsapp_template_lang, ''), ?),
                 whatsapp_template_status = ?,
                 whatsapp_template_header_type = ?
             WHERE tenant_id = ?",
            [
                $encryptedToken,
                $phoneNumberId,
                $wabaId,
                $businessId !== '' ? $businessId : null,
                $phoneMeta['display_phone_number'] ?: null,
                $phoneMeta['verified_name'] ?: null,
                $phoneMeta['quality_rating'] ?: null,
                $now,
                $templateResult['template_name'],
                $templateResult['template_lang'],
                $templateResult['template_status'],
                $templateResult['header_type'],
                $tenantId,
            ]
        );

        return [
            'whatsapp_provider' => 'meta_cloud',
            'whatsapp_connection_type' => 'embedded_signup',
            'whatsapp_connection_status' => 'connected',
            'whatsapp_waba_id' => $wabaId,
            'whatsapp_phone_number_id' => $phoneNumberId,
            'whatsapp_meta_business_id' => $businessId !== '' ? $businessId : null,
            'whatsapp_display_phone' => $phoneMeta['display_phone_number'] ?: null,
            'whatsapp_verified_name' => $phoneMeta['verified_name'] ?: null,
            'whatsapp_quality_rating' => $phoneMeta['quality_rating'] ?: null,
            'whatsapp_connected_at' => $now,
            'whatsapp_template_name' => $templateResult['template_name'],
            'whatsapp_template_lang' => $templateResult['template_lang'],
            'whatsapp_template_status' => $templateResult['template_status'],
            'whatsapp_template_header_type' => $templateResult['header_type'],
            'template_warning' => $templateResult['warning'],
            'registration_warning' => $registrationWarning,
        ];
    }

    /**
     * Refresh phone metadata, WABA webhook subscription, and template approval status.
     *
     * @return array<string, mixed>
     */
    public function syncConnectionStatus(int $tenantId): array
    {
        $settings = $this->getTenantWhatsAppSettings($tenantId);
        $token = self::decryptToken($settings['whatsapp_api_token'] ?? null, (int)($settings['whatsapp_token_encrypted'] ?? 0));
        $phoneNumberId = trim((string)($settings['whatsapp_phone_number_id'] ?? ''));
        $wabaId = trim((string)($settings['whatsapp_waba_id'] ?? ''));

        if ($token === '' || $phoneNumberId === '') {
            throw new \RuntimeException('WhatsApp Business Account is not connected.');
        }

        $phoneMeta = $this->fetchPhoneMetadata($phoneNumberId, $token);
        $version = self::getGraphVersion();

        $subscribed = null;
        $templateStatus = $settings['whatsapp_template_status'] ?? null;
        $headerType = $settings['whatsapp_template_header_type'] ?? 'document';
        $templateName = trim((string)($settings['whatsapp_template_name'] ?? ''));

        if ($wabaId !== '') {
            $subRes = $this->request('GET', "https://graph.facebook.com/{$version}/{$wabaId}/subscribed_apps", [
                'Authorization: Bearer ' . $token,
            ]);
            if ($subRes['status'] >= 200 && $subRes['status'] < 300) {
                $subscribed = !empty($subRes['json']['data']);
            }

            if ($templateName !== '') {
                $existingTpl = $this->findTemplate($wabaId, $token, $templateName);
                if ($existingTpl !== null) {
                    $templateStatus = strtoupper((string)($existingTpl['status'] ?? $templateStatus));
                    $headerType = $this->detectHeaderType($existingTpl['components'] ?? []);
                }
            }
        }

        $this->db->execute(
            "UPDATE tenant_settings
             SET whatsapp_display_phone = COALESCE(?, whatsapp_display_phone),
                 whatsapp_verified_name = COALESCE(?, whatsapp_verified_name),
                 whatsapp_quality_rating = COALESCE(?, whatsapp_quality_rating),
                 whatsapp_connection_status = 'connected',
                 whatsapp_template_status = ?,
                 whatsapp_template_header_type = ?
             WHERE tenant_id = ?",
            [
                $phoneMeta['display_phone_number'] ?: null,
                $phoneMeta['verified_name'] ?: null,
                $phoneMeta['quality_rating'] ?: null,
                $templateStatus,
                $headerType,
                $tenantId,
            ]
        );

        return [
            'whatsapp_connection_status' => 'connected',
            'whatsapp_display_phone' => $phoneMeta['display_phone_number'] ?: ($settings['whatsapp_display_phone'] ?? null),
            'whatsapp_verified_name' => $phoneMeta['verified_name'] ?: ($settings['whatsapp_verified_name'] ?? null),
            'whatsapp_quality_rating' => $phoneMeta['quality_rating'] ?: ($settings['whatsapp_quality_rating'] ?? null),
            'webhook_subscribed' => $subscribed,
            'whatsapp_template_name' => $templateName !== '' ? $templateName : null,
            'whatsapp_template_status' => $templateStatus,
            'whatsapp_template_header_type' => $headerType,
        ];
    }

    /**
     * Create or sync the tenant's utility bill template on their WABA.
     *
     * @return array<string, mixed>
     */
    public function provisionUtilityTemplate(int $tenantId, ?string $templateName = null, string $lang = self::DEFAULT_TEMPLATE_LANG): array
    {
        $settings = $this->getTenantWhatsAppSettings($tenantId);
        $token = self::decryptToken($settings['whatsapp_api_token'] ?? null, (int)($settings['whatsapp_token_encrypted'] ?? 0));
        $wabaId = trim((string)($settings['whatsapp_waba_id'] ?? ''));

        if ($token === '' || $wabaId === '') {
            throw new \RuntimeException('WABA ID and access token are required to provision a WhatsApp utility template.');
        }

        $name = trim((string)($templateName ?: ($settings['whatsapp_template_name'] ?? self::DEFAULT_TEMPLATE_NAME)));
        if ($name === '') {
            $name = self::DEFAULT_TEMPLATE_NAME;
        }
        $lang = trim($lang) !== '' ? trim($lang) : self::DEFAULT_TEMPLATE_LANG;

        $res = $this->ensureDefaultUtilityTemplate($wabaId, $token, $name, $lang);

        $this->db->execute(
            "UPDATE tenant_settings
             SET whatsapp_template_name = ?,
                 whatsapp_template_lang = ?,
                 whatsapp_template_status = ?,
                 whatsapp_template_header_type = ?
             WHERE tenant_id = ?",
            [
                $res['template_name'],
                $res['template_lang'],
                $res['template_status'],
                $res['header_type'],
                $tenantId,
            ]
        );

        return $res;
    }

    /**
     * Disconnect WABA, unsubscribe app webhook, and revert provider to browser.
     *
     * @return array<string, mixed>
     */
    public function disconnect(int $tenantId): array
    {
        $settings = $this->getTenantWhatsAppSettings($tenantId);
        $wabaId = trim((string)($settings['whatsapp_waba_id'] ?? ''));
        $rawToken = trim((string)($settings['whatsapp_api_token'] ?? ''));
        $isEncrypted = (int)($settings['whatsapp_token_encrypted'] ?? 0);

        $unsubscribed = false;
        if ($wabaId !== '' && $rawToken !== '') {
            try {
                $token = self::decryptToken($rawToken, $isEncrypted);
                if ($token !== '') {
                    $version = self::getGraphVersion();
                    $res = $this->request('DELETE', "https://graph.facebook.com/{$version}/{$wabaId}/subscribed_apps", [
                        'Authorization: Bearer ' . $token,
                    ]);
                    $unsubscribed = ($res['status'] >= 200 && $res['status'] < 300);
                }
            } catch (\Throwable $ignored) {
                // Best-effort remote unsubscribe; always clear local credentials
            }
        }

        $this->ensureTenantSettingsRow($tenantId);
        $this->db->execute(
            "UPDATE tenant_settings
             SET whatsapp_provider = 'browser',
                 whatsapp_api_token = NULL,
                 whatsapp_token_encrypted = 0,
                 whatsapp_phone_number_id = NULL,
                 whatsapp_waba_id = NULL,
                 whatsapp_meta_business_id = NULL,
                 whatsapp_display_phone = NULL,
                 whatsapp_verified_name = NULL,
                 whatsapp_quality_rating = NULL,
                 whatsapp_connection_type = 'manual',
                 whatsapp_connection_status = 'disconnected',
                 whatsapp_connected_at = NULL,
                 whatsapp_template_status = NULL
             WHERE tenant_id = ?",
            [$tenantId]
        );

        return [
            'whatsapp_provider' => 'browser',
            'whatsapp_connection_status' => 'disconnected',
            'remote_unsubscribed' => $unsubscribed,
        ];
    }

    /**
     * Send a test message through the tenant's connected Meta Cloud API number.
     *
     * @return array<string, mixed>
     */
    public function sendTestMessage(int $tenantId, string $phone, bool $useTemplate = false): array
    {
        $cleanPhone = WhatsAppService::sanitizePhone($phone);
        if ($cleanPhone === '' || strlen($cleanPhone) < 10) {
            throw new \InvalidArgumentException('Please enter a valid recipient phone number with country code or 10-digit mobile number.');
        }

        $settings = $this->getTenantWhatsAppSettings($tenantId);
        $token = self::decryptToken($settings['whatsapp_api_token'] ?? null, (int)($settings['whatsapp_token_encrypted'] ?? 0));
        $phoneNumberId = trim((string)($settings['whatsapp_phone_number_id'] ?? ''));

        if ($token === '' || $phoneNumberId === '') {
            throw new \RuntimeException('WhatsApp Cloud API credentials are not configured for this dairy.');
        }

        $tenant = $this->db->fetchOne("SELECT business_name FROM tenants WHERE id = ?", [$tenantId]);
        $businessName = trim((string)($tenant['business_name'] ?? 'DoodhBee Dairy'));

        $version = self::getGraphVersion();
        $url = "https://graph.facebook.com/{$version}/{$phoneNumberId}/messages";

        if ($useTemplate) {
            $payload = [
                'messaging_product' => 'whatsapp',
                'to' => $cleanPhone,
                'type' => 'template',
                'template' => [
                    'name' => 'hello_world',
                    'language' => ['code' => 'en_US'],
                ],
            ];
        } else {
            $payload = [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $cleanPhone,
                'type' => 'text',
                'text' => [
                    'preview_url' => false,
                    'body' => "DoodhBee WhatsApp Business connection verified for {$businessName}.",
                ],
            ];
        }

        $res = $this->request('POST', $url, [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ], $payload);

        $msgId = $res['json']['messages'][0]['id'] ?? null;
        if ($res['status'] >= 200 && $res['status'] < 300 && $msgId) {
            return [
                'success' => true,
                'message_id' => (string)$msgId,
                'recipient_phone' => $cleanPhone,
            ];
        }

        $err = $this->extractGraphError($res, 'Failed to send test WhatsApp message.');
        throw new \RuntimeException($err);
    }

    /**
     * Verify Meta Data Deletion Callback signed_request parameter.
     *
     * @return array<string, mixed>|null
     */
    public function verifyMetaSignedRequest(string $signedRequest): ?array
    {
        $parts = explode('.', $signedRequest, 2);
        if (count($parts) !== 2) {
            return null;
        }

        [$encodedSig, $encodedPayload] = $parts;
        $sig = $this->base64UrlDecode($encodedSig);
        $payloadJson = $this->base64UrlDecode($encodedPayload);
        if ($sig === null || $payloadJson === null) {
            return null;
        }

        $data = json_decode($payloadJson, true);
        if (!is_array($data)) {
            return null;
        }

        $secret = self::getAppSecret();
        if ($secret === '') {
            return null;
        }

        $expectedSig = hash_hmac('sha256', $encodedPayload, $secret, true);
        if (!hash_equals($expectedSig, $sig)) {
            return null;
        }

        return $data;
    }

    private function base64UrlDecode(string $input): ?string
    {
        $remainder = strlen($input) % 4;
        if ($remainder > 0) {
            $input .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($input, '-_', '+/'), true);
        return $decoded === false ? null : $decoded;
    }

    /**
     * @return array{display_phone_number: string, verified_name: string, quality_rating: string, code_verification_status: string}
     */
    private function fetchPhoneMetadata(string $phoneNumberId, string $accessToken): array
    {
        $version = self::getGraphVersion();
        $url = "https://graph.facebook.com/{$version}/{$phoneNumberId}?fields=display_phone_number,verified_name,quality_rating,code_verification_status";
        $res = $this->request('GET', $url, [
            'Authorization: Bearer ' . $accessToken,
        ]);

        if ($res['status'] < 200 || $res['status'] >= 300 || !is_array($res['json'])) {
            $err = $this->extractGraphError($res, 'Failed to fetch WhatsApp phone number details from Meta.');
            throw new \RuntimeException($err);
        }

        return [
            'display_phone_number' => trim((string)($res['json']['display_phone_number'] ?? '')),
            'verified_name' => trim((string)($res['json']['verified_name'] ?? '')),
            'quality_rating' => strtoupper(trim((string)($res['json']['quality_rating'] ?? ''))),
            'code_verification_status' => trim((string)($res['json']['code_verification_status'] ?? '')),
        ];
    }

    /**
     * Ensure the default UTILITY bill template exists on the WABA (best-effort, non-blocking on signup).
     *
     * @return array{template_name: string, template_lang: string, template_status: ?string, header_type: string, warning: ?string}
     */
    private function ensureDefaultUtilityTemplate(
        string $wabaId,
        string $accessToken,
        string $templateName,
        string $lang
    ): array {
        $existing = $this->findTemplate($wabaId, $accessToken, $templateName);
        if ($existing !== null) {
            return [
                'template_name' => $templateName,
                'template_lang' => (string)($existing['language'] ?? $lang),
                'template_status' => strtoupper((string)($existing['status'] ?? 'PENDING')),
                'header_type' => $this->detectHeaderType($existing['components'] ?? []),
                'warning' => null,
            ];
        }

        $version = self::getGraphVersion();
        $headerHandle = $this->uploadSamplePdfHandle($accessToken);

        $components = [];
        $headerType = 'text';
        if ($headerHandle !== null) {
            $headerType = 'document';
            $components[] = [
                'type' => 'HEADER',
                'format' => 'DOCUMENT',
                'example' => [
                    'header_handle' => [$headerHandle],
                ],
            ];
            $components[] = [
                'type' => 'BODY',
                'text' => 'Namaste {{1}}, your milk bill for {{2}} is ready. Total Payable: {{3}}. Payment / UPI: {{4}}. Please find your PDF bill attached.',
                'example' => [
                    'body_text' => [['Rahul Sharma', 'December 2026', '₹2,730.00', 'dairy@okaxis']],
                ],
            ];
        } else {
            $components[] = [
                'type' => 'HEADER',
                'format' => 'TEXT',
                'text' => 'Monthly Milk Bill - {{1}}',
                'example' => [
                    'header_text' => ['December 2026'],
                ],
            ];
            $components[] = [
                'type' => 'BODY',
                'text' => 'Namaste {{1}}, your milk bill for {{2}} is ready. Total Payable: {{3}}. Payment / UPI: {{4}}. Download PDF: {{5}}',
                'example' => [
                    'body_text' => [['Rahul Sharma', 'December 2026', '₹2,730.00', 'dairy@okaxis', 'https://app.doodhbee.com/bill/1/pdf']],
                ],
            ];
        }

        $components[] = [
            'type' => 'FOOTER',
            'text' => 'Thank you for choosing fresh milk daily.',
        ];

        $createRes = $this->request(
            'POST',
            "https://graph.facebook.com/{$version}/{$wabaId}/message_templates",
            [
                'Authorization: Bearer ' . $accessToken,
                'Content-Type: application/json',
            ],
            [
                'name' => $templateName,
                'language' => $lang,
                'category' => 'UTILITY',
                'components' => $components,
            ]
        );

        if ($createRes['status'] >= 200 && $createRes['status'] < 300) {
            return [
                'template_name' => $templateName,
                'template_lang' => $lang,
                'template_status' => strtoupper((string)($createRes['json']['status'] ?? 'PENDING')),
                'header_type' => $headerType,
                'warning' => null,
            ];
        }

        return [
            'template_name' => $templateName,
            'template_lang' => $lang,
            'template_status' => null,
            'header_type' => $headerType,
            'warning' => $this->extractGraphError($createRes, 'Could not auto-create default utility template.'),
        ];
    }

    /**
     * Upload a minimal sample PDF via Meta Resumable Upload API for DOCUMENT header template examples.
     */
    private function uploadSamplePdfHandle(string $accessToken): ?string
    {
        $appId = self::getAppId();
        if ($appId === '') {
            return null;
        }

        $samplePdf = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Count 1/Kids[3 0 R]>>endobj\n3 0 obj<</Type/Page/MediaBox[0 0 200 200]/Parent 2 0 R>>endobj\nxref\n0 4\n0000000000 65535 f \ntrailer<</Size 4/Root 1 0 R>>\nstartxref\n145\n%%EOF";
        $version = self::getGraphVersion();

        $initUrl = "https://graph.facebook.com/{$version}/{$appId}/uploads?" . http_build_query([
            'file_length' => strlen($samplePdf),
            'file_type' => 'application/pdf',
            'file_name' => 'sample_milk_bill.pdf',
        ]);
        $initRes = $this->request('POST', $initUrl, [
            'Authorization: Bearer ' . $accessToken,
        ]);

        $sessionId = trim((string)($initRes['json']['id'] ?? ''));
        if ($initRes['status'] < 200 || $initRes['status'] >= 300 || $sessionId === '') {
            return null;
        }

        $uploadRes = $this->request(
            'POST',
            "https://graph.facebook.com/{$version}/{$sessionId}",
            [
                'Authorization: OAuth ' . $accessToken,
                'file_offset: 0',
                'Content-Type: application/pdf',
            ],
            $samplePdf
        );

        $handle = trim((string)($uploadRes['json']['h'] ?? ''));
        return ($uploadRes['status'] >= 200 && $uploadRes['status'] < 300 && $handle !== '') ? $handle : null;
    }

    private function findTemplate(string $wabaId, string $accessToken, string $templateName): ?array
    {
        $version = self::getGraphVersion();
        $url = "https://graph.facebook.com/{$version}/{$wabaId}/message_templates?" . http_build_query([
            'name' => $templateName,
        ]);
        $res = $this->request('GET', $url, [
            'Authorization: Bearer ' . $accessToken,
        ]);

        if ($res['status'] < 200 || $res['status'] >= 300 || empty($res['json']['data']) || !is_array($res['json']['data'])) {
            return null;
        }

        foreach ($res['json']['data'] as $tpl) {
            if (is_array($tpl) && ($tpl['name'] ?? '') === $templateName) {
                return $tpl;
            }
        }

        return null;
    }

    private function detectHeaderType(array $components): string
    {
        foreach ($components as $comp) {
            if (!is_array($comp)) {
                continue;
            }
            if (strtoupper((string)($comp['type'] ?? '')) === 'HEADER') {
                $fmt = strtolower((string)($comp['format'] ?? 'text'));
                return $fmt === 'document' ? 'document' : 'text';
            }
        }
        return 'none';
    }

    private function getTenantWhatsAppSettings(int $tenantId): array
    {
        $row = $this->db->fetchOne(
            "SELECT * FROM tenant_settings WHERE tenant_id = ?",
            [$tenantId]
        );
        return $row ?? [];
    }

    private function ensureTenantSettingsRow(int $tenantId): void
    {
        $exists = $this->db->fetchOne("SELECT id FROM tenant_settings WHERE tenant_id = ?", [$tenantId]);
        if (!$exists) {
            $this->db->execute(
                "INSERT INTO tenant_settings (tenant_id, tax_enabled, tax_label, tax_percentage) VALUES (?, 0, 'GST', 5.00)",
                [$tenantId]
            );
        }
    }

    private function extractGraphError(array $res, string $fallback): string
    {
        $msg = trim((string)($res['json']['error']['error_user_msg'] ?? $res['json']['error']['message'] ?? ''));
        if ($msg !== '') {
            $code = $res['json']['error']['code'] ?? null;
            return $code ? "{$msg} (Meta code {$code})" : $msg;
        }
        if (!empty($res['error'])) {
            return (string)$res['error'];
        }
        return "{$fallback} (HTTP {$res['status']})";
    }

    /**
     * @param array<int, string> $headers
     * @param array<string, mixed>|string|null $body
     * @return array{status: int, body: string, json: ?array<string, mixed>, error: ?string}
     */
    private function request(string $method, string $url, array $headers = [], array|string|null $body = null): array
    {
        return ($this->httpClient)($method, $url, $headers, $body);
    }

    /**
     * @param array<int, string> $headers
     * @param array<string, mixed>|string|null $body
     * @return array{status: int, body: string, json: ?array<string, mixed>, error: ?string}
     */
    private function defaultHttpClient(string $method, string $url, array $headers = [], array|string|null $body = null): array
    {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $headers,
        ];

        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = is_array($body) ? json_encode($body) : $body;
        }

        curl_setopt_array($ch, $opts);
        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError !== '') {
            return [
                'status' => 0,
                'body' => '',
                'json' => null,
                'error' => 'cURL error: ' . $curlError,
            ];
        }

        $decoded = json_decode((string)$response, true);
        return [
            'status' => $httpCode,
            'body' => (string)$response,
            'json' => is_array($decoded) ? $decoded : null,
            'error' => null,
        ];
    }
}
