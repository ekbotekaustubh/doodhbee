<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Auth;
use App\Core\InputValidator;
use App\Core\Request;
use App\Services\MetaEmbeddedSignupService;

final class SettingsApiController extends ApiBaseController
{
    private ?MetaEmbeddedSignupService $metaSignupService = null;

    public function __construct()
    {
        parent::__construct();
        Auth::requireApiTenantAdmin();
    }

    private function metaSignupService(): MetaEmbeddedSignupService
    {
        if ($this->metaSignupService === null) {
            $this->metaSignupService = new MetaEmbeddedSignupService($this->db);
        }
        return $this->metaSignupService;
    }

    public function getSettings(Request $request): void
    {
        $tenantId = $this->tenantId();

        $tenant = $this->db->fetchOne(
            "SELECT id, business_name, owner_name, phone, email FROM tenants WHERE id = ?",
            [$tenantId]
        );

        $settings = $this->db->fetchOne(
            "SELECT tax_enabled, tax_label, tax_percentage, tax_number, upi_id, upi_qr_path, invoice_footer_note,
                    whatsapp_provider, whatsapp_api_token, whatsapp_token_encrypted, whatsapp_phone_number_id,
                    whatsapp_waba_id, whatsapp_meta_business_id, whatsapp_display_phone, whatsapp_verified_name,
                    whatsapp_quality_rating, whatsapp_connection_type, whatsapp_connection_status, whatsapp_connected_at,
                    whatsapp_template_name, whatsapp_template_lang, whatsapp_template_status, whatsapp_template_header_type
             FROM tenant_settings WHERE tenant_id = ?",
            [$tenantId]
        );

        if (is_array($settings)) {
            $rawToken = (string)($settings['whatsapp_api_token'] ?? '');
            $isEncrypted = (int)($settings['whatsapp_token_encrypted'] ?? 0);
            $hasToken = $rawToken !== '';
            $preview = null;
            if ($hasToken) {
                try {
                    $plain = MetaEmbeddedSignupService::decryptToken($rawToken, $isEncrypted);
                    $preview = MetaEmbeddedSignupService::maskToken($plain);
                } catch (\Throwable $e) {
                    $preview = '••••••••';
                }
            }
            unset($settings['whatsapp_api_token']);
            $settings['whatsapp_has_token'] = $hasToken;
            $settings['whatsapp_token_preview'] = $preview;
        }

        $charges = $this->db->fetchAll(
            "SELECT * FROM tenant_additional_charges WHERE tenant_id = ? ORDER BY id ASC",
            [$tenantId]
        );

        $this->jsonSuccess([
            'profile' => $tenant,
            'settings' => $settings,
            'charges' => $charges,
            'meta_embedded_signup' => $this->metaSignupService()->getPublicConfig(),
        ]);
    }

    public function updateProfile(Request $request): void
    {
        $tenantId = $this->tenantId();
        $businessName = trim((string)$request->input('business_name', ''));
        $ownerName = trim((string)$request->input('owner_name', ''));
        $phone = trim((string)$request->input('phone', ''));
        $email = trim((string)$request->input('email', ''));
        $invoiceFooterNote = trim((string)$request->input('invoice_footer_note', ''));

        $errors = $this->validate([
            'business_name' => $businessName,
            'owner_name' => $ownerName,
            'phone' => $phone,
        ], [
            'business_name' => 'required',
            'owner_name' => 'required',
            'phone' => 'required',
        ]);

        if (!isset($errors['business_name'])) {
            $bizErr = InputValidator::validateDisplayText($businessName, 'Business name', 150);
            if ($bizErr !== null) {
                $errors['business_name'] = $bizErr;
            }
        }
        if (!isset($errors['owner_name'])) {
            $ownErr = InputValidator::validateDisplayText($ownerName, 'Owner name', 100);
            if ($ownErr !== null) {
                $errors['owner_name'] = $ownErr;
            }
        }

        if (!empty($errors)) {
            $this->jsonError('Validation failed', 422, 'VALIDATION_ERROR', $errors);
        }

        $normalizedPhone = InputValidator::normalizePhone($phone);
        $normalizedEmail = $email !== '' ? strtolower($email) : null;

        $this->db->execute(
            "UPDATE tenants SET business_name = ?, owner_name = ?, phone = ?, email = ? WHERE id = ?",
            [$businessName, $ownerName, $normalizedPhone, $normalizedEmail, $tenantId]
        );

        $this->db->execute(
            "UPDATE tenant_settings SET invoice_footer_note = ? WHERE tenant_id = ?",
            [$invoiceFooterNote, $tenantId]
        );

        $this->jsonSuccess(null, 'Profile updated successfully');
    }

    public function updateTaxes(Request $request): void
    {
        $tenantId = $this->tenantId();
        $taxEnabled = (bool)$request->input('tax_enabled', false) ? 1 : 0;
        $taxLabel = trim((string)$request->input('tax_label', 'GST'));
        $taxPercentage = (float)$request->input('tax_percentage', 5.00);
        $taxNumber = trim((string)$request->input('tax_number', ''));

        if ($taxPercentage < 0 || $taxPercentage > 100) {
            $this->jsonError('Tax percentage must be between 0 and 100.', 422, 'VALIDATION_ERROR');
        }

        $exists = $this->db->fetchOne("SELECT id FROM tenant_settings WHERE tenant_id = ?", [$tenantId]);
        if (!$exists) {
            $this->db->execute(
                "INSERT INTO tenant_settings (tenant_id, tax_enabled, tax_label, tax_percentage) VALUES (?, 0, 'GST', 5.00)",
                [$tenantId]
            );
        }

        $fields = [
            'tax_enabled = ?',
            'tax_label = ?',
            'tax_percentage = ?',
            'tax_number = ?',
        ];
        $params = [
            $taxEnabled,
            empty($taxLabel) ? 'GST' : $taxLabel,
            $taxPercentage,
            empty($taxNumber) ? null : $taxNumber,
        ];

        if ($request->has('upi_id')) {
            $upiId = trim((string)$request->input('upi_id', ''));
            $fields[] = 'upi_id = ?';
            $params[] = empty($upiId) ? null : $upiId;
        }

        if ($request->has('upi_qr_path') && $request->input('upi_qr_path') !== null) {
            $qrPath = trim((string)$request->input('upi_qr_path', ''));
            $fields[] = 'upi_qr_path = ?';
            $params[] = empty($qrPath) ? null : $qrPath;
        }

        if ($request->has('invoice_footer_note')) {
            $footerNote = trim((string)$request->input('invoice_footer_note', ''));
            $fields[] = 'invoice_footer_note = ?';
            $params[] = empty($footerNote) ? null : $footerNote;
        }

        $params[] = $tenantId;
        $this->db->execute(
            "UPDATE tenant_settings SET " . implode(', ', $fields) . " WHERE tenant_id = ?",
            $params
        );

        $this->jsonSuccess([
            'tax_enabled' => (bool)$taxEnabled,
            'tax_label' => $taxLabel,
            'tax_percentage' => $taxPercentage,
            'tax_number' => $taxNumber,
            'upi_id' => $request->has('upi_id') ? trim((string)$request->input('upi_id', '')) : null,
            'invoice_footer_note' => $request->has('invoice_footer_note') ? trim((string)$request->input('invoice_footer_note', '')) : null,
        ], 'Tax and UPI settings updated successfully');
    }

    public function updateUpi(Request $request): void
    {
        $tenantId = $this->tenantId();
        $upiId = trim((string)$request->input('upi_id', ''));
        $qrPath = $request->input('upi_qr_path', null);

        $exists = $this->db->fetchOne("SELECT id FROM tenant_settings WHERE tenant_id = ?", [$tenantId]);
        if (!$exists) {
            $this->db->execute(
                "INSERT INTO tenant_settings (tenant_id, tax_enabled, tax_label, tax_percentage) VALUES (?, 0, 'GST', 5.00)",
                [$tenantId]
            );
        }

        $fields = ['upi_id = ?'];
        $params = [empty($upiId) ? null : $upiId];
        if ($qrPath !== null) {
            $fields[] = 'upi_qr_path = ?';
            $params[] = empty($qrPath) ? null : $qrPath;
        }
        $params[] = $tenantId;

        $this->db->execute(
            "UPDATE tenant_settings SET " . implode(', ', $fields) . " WHERE tenant_id = ?",
            $params
        );

        $this->jsonSuccess(['upi_id' => $upiId], 'UPI ID updated successfully');
    }

    public function updateWhatsApp(Request $request): void
    {
        $tenantId = $this->tenantId();
        $provider = trim((string)$request->input('whatsapp_provider', 'browser'));
        $apiToken = trim((string)$request->input('whatsapp_api_token', ''));
        $phoneId = trim((string)$request->input('whatsapp_phone_number_id', ''));
        $clearToken = (bool)$request->input('clear_token', false);

        if (!in_array($provider, ['browser', 'meta_cloud', 'custom_webhook'], true)) {
            $provider = 'browser';
        }

        $existing = $this->db->fetchOne(
            "SELECT id, whatsapp_api_token, whatsapp_token_encrypted, whatsapp_phone_number_id,
                    whatsapp_connection_type, whatsapp_connection_status, whatsapp_template_name,
                    whatsapp_template_lang, whatsapp_template_header_type
             FROM tenant_settings WHERE tenant_id = ?",
            [$tenantId]
        );

        $tokenToSave = $existing['whatsapp_api_token'] ?? null;
        $tokenEncryptedFlag = (int)($existing['whatsapp_token_encrypted'] ?? 0);

        if ($clearToken) {
            $tokenToSave = null;
            $tokenEncryptedFlag = 0;
        } elseif ($apiToken !== '') {
            $tokenToSave = MetaEmbeddedSignupService::encryptToken($apiToken);
            $tokenEncryptedFlag = 1;
        }

        $phoneToSave = $phoneId !== '' ? $phoneId : null;
        $templateName = $request->has('whatsapp_template_name')
            ? trim((string)$request->input('whatsapp_template_name', ''))
            : (string)($existing['whatsapp_template_name'] ?? '');
        $templateLang = $request->has('whatsapp_template_lang')
            ? (trim((string)$request->input('whatsapp_template_lang', 'en')) ?: 'en')
            : ((string)($existing['whatsapp_template_lang'] ?? '') ?: 'en');
        $headerType = $request->has('whatsapp_template_header_type')
            ? trim((string)$request->input('whatsapp_template_header_type', 'document'))
            : ((string)($existing['whatsapp_template_header_type'] ?? '') ?: 'document');
        if (!in_array($headerType, ['document', 'text', 'none'], true)) {
            $headerType = 'document';
        }

        $hasToken = !empty($tokenToSave);
        $connType = $existing['whatsapp_connection_type'] ?? 'manual';
        $connStatus = $existing['whatsapp_connection_status'] ?? 'disconnected';

        $phoneChanged = ($phoneToSave !== ($existing['whatsapp_phone_number_id'] ?? null));
        if ($connType !== 'embedded_signup' || $apiToken !== '' || $phoneChanged || $clearToken) {
            if ($apiToken !== '' || $phoneChanged || $clearToken) {
                $connType = 'manual';
            }
            $connStatus = ($provider === 'meta_cloud' && $phoneToSave !== null && $hasToken) ? 'connected' : 'disconnected';
        }

        if (!$existing) {
            $this->db->execute(
                "INSERT INTO tenant_settings (
                    tenant_id, whatsapp_provider, whatsapp_api_token, whatsapp_token_encrypted,
                    whatsapp_phone_number_id, whatsapp_connection_type, whatsapp_connection_status,
                    whatsapp_template_name, whatsapp_template_lang, whatsapp_template_header_type
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $tenantId,
                    $provider,
                    $tokenToSave,
                    $tokenEncryptedFlag,
                    $phoneToSave,
                    $connType,
                    $connStatus,
                    $templateName !== '' ? $templateName : null,
                    $templateLang,
                    $headerType,
                ]
            );
        } else {
            $this->db->execute(
                "UPDATE tenant_settings
                 SET whatsapp_provider = ?,
                     whatsapp_api_token = ?,
                     whatsapp_token_encrypted = ?,
                     whatsapp_phone_number_id = ?,
                     whatsapp_connection_type = ?,
                     whatsapp_connection_status = ?,
                     whatsapp_template_name = ?,
                     whatsapp_template_lang = ?,
                     whatsapp_template_header_type = ?
                 WHERE tenant_id = ?",
                [
                    $provider,
                    $tokenToSave,
                    $tokenEncryptedFlag,
                    $phoneToSave,
                    $connType,
                    $connStatus,
                    $templateName !== '' ? $templateName : null,
                    $templateLang,
                    $headerType,
                    $tenantId,
                ]
            );
        }

        $preview = null;
        if ($hasToken) {
            try {
                $preview = MetaEmbeddedSignupService::maskToken(
                    MetaEmbeddedSignupService::decryptToken((string)$tokenToSave, $tokenEncryptedFlag)
                );
            } catch (\Throwable $e) {
                $preview = '••••••••';
            }
        }

        $this->jsonSuccess([
            'whatsapp_provider' => $provider,
            'whatsapp_phone_number_id' => $phoneToSave,
            'whatsapp_has_token' => $hasToken,
            'whatsapp_token_preview' => $preview,
            'whatsapp_connection_type' => $connType,
            'whatsapp_connection_status' => $connStatus,
            'whatsapp_template_name' => $templateName !== '' ? $templateName : null,
            'whatsapp_template_lang' => $templateLang,
            'whatsapp_template_header_type' => $headerType,
        ], 'WhatsApp gateway settings updated successfully.');
    }

    public function getWhatsAppMetaConfig(Request $request): void
    {
        $this->jsonSuccess($this->metaSignupService()->getPublicConfig());
    }

    public function connectWhatsAppMeta(Request $request): void
    {
        $tenantId = $this->tenantId();
        try {
            $result = $this->metaSignupService()->completeSignup($tenantId, $request->all());
            $this->jsonSuccess($result, 'WhatsApp Business Account connected successfully!');
        } catch (\InvalidArgumentException $e) {
            $this->jsonError($e->getMessage(), 422, 'VALIDATION_ERROR');
        } catch (\Throwable $e) {
            $this->jsonError($e->getMessage(), 422, 'META_EMBEDDED_SIGNUP_FAILED');
        }
    }

    public function syncWhatsAppMeta(Request $request): void
    {
        $tenantId = $this->tenantId();
        try {
            $result = $this->metaSignupService()->syncConnectionStatus($tenantId);
            $this->jsonSuccess($result, 'WhatsApp Business connection status refreshed.');
        } catch (\Throwable $e) {
            $this->jsonError($e->getMessage(), 422, 'META_SYNC_FAILED');
        }
    }

    public function provisionWhatsAppTemplate(Request $request): void
    {
        $tenantId = $this->tenantId();
        $templateName = trim((string)$request->input('template_name', '')) ?: null;
        $lang = trim((string)$request->input('language', 'en')) ?: 'en';

        try {
            $result = $this->metaSignupService()->provisionUtilityTemplate($tenantId, $templateName, $lang);
            $msg = !empty($result['warning'])
                ? 'Template sync completed with warning: ' . $result['warning']
                : 'Utility template synced with Meta (' . ($result['template_status'] ?? 'PENDING') . ').';
            $this->jsonSuccess($result, $msg);
        } catch (\Throwable $e) {
            $this->jsonError($e->getMessage(), 422, 'META_TEMPLATE_FAILED');
        }
    }

    public function disconnectWhatsAppMeta(Request $request): void
    {
        $tenantId = $this->tenantId();
        try {
            $result = $this->metaSignupService()->disconnect($tenantId);
            $this->jsonSuccess($result, 'WhatsApp Business Account disconnected.');
        } catch (\Throwable $e) {
            $this->jsonError($e->getMessage(), 422, 'META_DISCONNECT_FAILED');
        }
    }

    public function testWhatsApp(Request $request): void
    {
        $tenantId = $this->tenantId();
        $phone = trim((string)$request->input('phone', ''));
        $useTemplate = (bool)$request->input('use_template', false);

        try {
            $result = $this->metaSignupService()->sendTestMessage($tenantId, $phone, $useTemplate);
            $this->jsonSuccess($result, 'Test WhatsApp message sent successfully!');
        } catch (\InvalidArgumentException $e) {
            $this->jsonError($e->getMessage(), 422, 'VALIDATION_ERROR');
        } catch (\Throwable $e) {
            $this->jsonError($e->getMessage(), 422, 'META_TEST_SEND_FAILED');
        }
    }

    public function getCharges(Request $request): void
    {
        $tenantId = $this->tenantId();
        $charges = $this->db->fetchAll(
            "SELECT * FROM tenant_additional_charges WHERE tenant_id = ? ORDER BY id ASC",
            [$tenantId]
        );

        $this->jsonSuccess($charges);
    }

    public function addCharge(Request $request): void
    {
        $tenantId = $this->tenantId();
        $name = trim((string)$request->input('charge_name', ''));
        $type = strtolower(trim((string)$request->input('charge_type', 'flat_monthly')));
        $amount = (float)$request->input('amount', 0.0);
        $isTaxable = (bool)$request->input('is_taxable', false) ? 1 : 0;

        $errors = $this->validate([
            'charge_name' => $name,
            'charge_type' => $type,
            'amount' => $amount,
        ], [
            'charge_name' => 'required',
            'charge_type' => 'required',
            'amount' => 'required|numeric',
        ]);

        if (!in_array($type, ['flat_monthly', 'per_liter', 'per_delivery_day'], true)) {
            $errors['charge_type'] = 'Charge type must be flat_monthly, per_liter, or per_delivery_day.';
        }

        if ($amount < 0) {
            $errors['amount'] = 'Charge amount cannot be negative.';
        }

        if (!empty($errors)) {
            $this->jsonError('Validation failed', 422, 'VALIDATION_ERROR', $errors);
        }

        $this->db->execute(
            "INSERT INTO tenant_additional_charges (tenant_id, charge_name, charge_type, amount, is_taxable, is_active)
             VALUES (?, ?, ?, ?, ?, 1)",
            [$tenantId, $name, $type, $amount, $isTaxable]
        );

        $newId = (int)$this->db->lastInsertId();
        $charge = $this->db->fetchOne("SELECT * FROM tenant_additional_charges WHERE id = ?", [$newId]);

        $this->jsonSuccess($charge, 'Additional charge added successfully', 201);
    }

    public function toggleCharge(Request $request, array $params): void
    {
        $tenantId = $this->tenantId();
        $id = (int)($params['id'] ?? 0);

        $charge = $this->db->fetchOne(
            "SELECT * FROM tenant_additional_charges WHERE id = ? AND tenant_id = ?",
            [$id, $tenantId]
        );

        if (!$charge) {
            $this->jsonError('Charge not found.', 404, 'NOT_FOUND');
        }

        $newStatus = $charge['is_active'] ? 0 : 1;
        $this->db->execute(
            "UPDATE tenant_additional_charges SET is_active = ? WHERE id = ? AND tenant_id = ?",
            [$newStatus, $id, $tenantId]
        );

        $charge['is_active'] = $newStatus;
        $this->jsonSuccess($charge, 'Charge status updated successfully');
    }

    public function deleteCharge(Request $request, array $params): void
    {
        $tenantId = $this->tenantId();
        $id = (int)($params['id'] ?? 0);

        $charge = $this->db->fetchOne(
            "SELECT * FROM tenant_additional_charges WHERE id = ? AND tenant_id = ?",
            [$id, $tenantId]
        );

        if (!$charge) {
            $this->jsonError('Charge not found.', 404, 'NOT_FOUND');
        }

        $this->db->execute(
            "DELETE FROM tenant_additional_charges WHERE id = ? AND tenant_id = ?",
            [$id, $tenantId]
        );

        $this->jsonSuccess(null, 'Charge deleted successfully');
    }
}
