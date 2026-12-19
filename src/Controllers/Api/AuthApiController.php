<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Auth;
use App\Core\Env;
use App\Core\InputValidator;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Services\MailService;
use App\Services\ProductService;
use App\Services\QuotaService;
use App\Services\RouteService;

final class AuthApiController extends ApiBaseController
{
    private QuotaService $quotaService;
    private ProductService $productService;
    private RouteService $routeService;

    public function __construct()
    {
        parent::__construct();
        $this->quotaService = new QuotaService();
        $this->productService = new ProductService();
        $this->routeService = new RouteService();
    }

    public function login(Request $request): void
    {
        $login = trim((string)$request->input('login', ''));
        $password = (string)$request->input('password', '');
        $deviceName = trim((string)$request->input('device_name', 'Mobile App'));

        $errors = $this->validate(['login' => $login, 'password' => $password], [
            'login' => 'required',
            'password' => 'required'
        ]);

        if (!empty($errors)) {
            $this->jsonError('Validation failed', 422, 'VALIDATION_ERROR', $errors);
        }

        // Rate Limiting Guard: Max 5 failed attempts per 15 minutes
        $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $throttleKey = "api_login:{$clientIp}:" . strtolower($login);
        $rateStatus = RateLimiter::check($throttleKey, 5, 900);
        if ($rateStatus['limited']) {
            if (!headers_sent()) {
                header("Retry-After: {$rateStatus['retry_after']}");
            }
            $this->jsonError("Too many failed login attempts. Please try again in {$rateStatus['retry_after']} seconds.", 429, 'TOO_MANY_REQUESTS', [
                'retry_after' => $rateStatus['retry_after']
            ]);
        }

        $phoneCandidates = InputValidator::phoneLookupCandidates($login);
        $emailLookup = strtolower($login);

        $tenant = null;
        if (!empty($phoneCandidates)) {
            $phPlaceholders = implode(', ', array_fill(0, count($phoneCandidates), '?'));
            $tenant = $this->db->fetchOne(
                "SELECT * FROM tenants WHERE phone IN ({$phPlaceholders}) OR LOWER(email) = ?",
                array_merge($phoneCandidates, [$emailLookup])
            );
        } else {
            $tenant = $this->db->fetchOne(
                "SELECT * FROM tenants WHERE LOWER(email) = ?",
                [$emailLookup]
            );
        }

        $staffUser = null;
        $isOwnerLogin = false;

        if ($tenant && password_verify($password, $tenant['password_hash'])) {
            $isOwnerLogin = true;
        } else {
            // Check if it's a staff/delivery user
            if (!empty($phoneCandidates)) {
                $phPlaceholders = implode(', ', array_fill(0, count($phoneCandidates), '?'));
                $staffUser = $this->db->fetchOne(
                    "SELECT u.*, t.business_name, t.owner_name, t.status AS tenant_status, r.name AS assigned_route_name
                     FROM tenant_users u
                     JOIN tenants t ON t.id = u.tenant_id
                     LEFT JOIN routes r ON r.id = u.assigned_route_id
                     WHERE (u.phone IN ({$phPlaceholders}) OR LOWER(u.email) = ?) AND u.is_active = 1",
                    array_merge($phoneCandidates, [$emailLookup])
                );
            } else {
                $staffUser = $this->db->fetchOne(
                    "SELECT u.*, t.business_name, t.owner_name, t.status AS tenant_status, r.name AS assigned_route_name
                     FROM tenant_users u
                     JOIN tenants t ON t.id = u.tenant_id
                     LEFT JOIN routes r ON r.id = u.assigned_route_id
                     WHERE LOWER(u.email) = ? AND u.is_active = 1",
                    [$emailLookup]
                );
            }

            if ($staffUser && password_verify($password, $staffUser['password_hash'])) {
                $tenant = $this->db->fetchOne("SELECT * FROM tenants WHERE id = ?", [$staffUser['tenant_id']]);
            } else {
                $staffUser = null;
            }
        }

        if (!$tenant || (!$isOwnerLogin && !$staffUser)) {
            RateLimiter::hit($throttleKey, 900);
            $this->jsonError('Invalid phone/email or password.', 401, 'INVALID_CREDENTIALS');
        }

        // Reset throttle on successful credentials
        RateLimiter::reset($throttleKey);

        if ($tenant['status'] === 'suspended') {
            $this->jsonError('Account is suspended. Please contact platform administration.', 403, 'ACCOUNT_SUSPENDED');
        }

        // Generate Bearer token
        $userId = $staffUser ? (int)$staffUser['id'] : null;
        $token = Auth::createApiToken((int)$tenant['id'], 'tenant', $deviceName, 90, $userId);
        $quota = $this->quotaService->getTenantQuota((int)$tenant['id']);

        $userPayload = [
            'id' => (int)$tenant['id'],
            'user_id' => $userId,
            'name' => $staffUser ? (string)$staffUser['name'] : (string)$tenant['owner_name'],
            'owner_name' => (string)$tenant['owner_name'],
            'business_name' => (string)$tenant['business_name'],
            'phone' => $staffUser ? (string)$staffUser['phone'] : (string)$tenant['phone'],
            'email' => $staffUser ? (string)($staffUser['email'] ?? '') : (string)($tenant['email'] ?? ''),
            'role' => $staffUser ? (string)$staffUser['role'] : 'admin',
            'assigned_route_id' => ($staffUser && $staffUser['assigned_route_id']) ? (int)$staffUser['assigned_route_id'] : null,
            'assigned_route_name' => $staffUser ? ($staffUser['assigned_route_name'] ?? null) : null,
            'is_owner' => $isOwnerLogin,
            'status' => $tenant['status'],
            'created_at' => $staffUser ? $staffUser['created_at'] : $tenant['created_at'],
        ];

        $this->jsonSuccess([
            'token' => $token,
            'token_type' => 'Bearer',
            'expires_in_days' => 90,
            'tenant' => $userPayload,
            'user' => $userPayload,
            'quota' => $quota,
        ], 'Login successful');
    }

    public function register(Request $request): void
    {
        $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $regThrottleKey = "api_register:{$clientIp}";
        $regRateStatus = RateLimiter::check($regThrottleKey, 10, 3600);
        if ($regRateStatus['limited']) {
            if (!headers_sent()) {
                header("Retry-After: {$regRateStatus['retry_after']}");
            }
            $this->jsonError(
                "Too many registration attempts from this IP. Please try again in {$regRateStatus['retry_after']} seconds.",
                429,
                'TOO_MANY_REQUESTS',
                ['retry_after' => $regRateStatus['retry_after']]
            );
        }
        RateLimiter::hit($regThrottleKey, 3600);

        $businessName = trim((string)$request->input('business_name', ''));
        $ownerName = trim((string)$request->input('owner_name', ''));
        $rawPhone = trim((string)$request->input('phone', ''));
        $email = strtolower(trim((string)$request->input('email', '')));
        $password = (string)$request->input('password', '');
        $deviceName = trim((string)$request->input('device_name', 'Mobile App'));

        // Optional honeypot field from web form
        $honeypot = trim((string)$request->input('website', ''));
        if ($honeypot !== '') {
            $this->jsonError('Registration rejected.', 422, 'SPAM_DETECTED');
        }

        $errors = $this->validate([
            'business_name' => $businessName,
            'owner_name' => $ownerName,
            'phone' => $rawPhone,
            'email' => $email,
            'password' => $password,
        ], [
            'business_name' => 'required',
            'owner_name' => 'required',
            'phone' => 'required',
            'email' => 'required|email',
            'password' => 'required',
        ]);

        if (!isset($errors['business_name'])) {
            $bizErr = InputValidator::validateDisplayText($businessName, 'Dairy / Business name', 150);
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

        $phone = InputValidator::normalizePhone($rawPhone);
        $phoneDigits = preg_replace('/\D+/', '', $phone) ?? '';
        if (!isset($errors['phone']) && (strlen($phoneDigits) < 10 || strlen($phoneDigits) > 15)) {
            $errors['phone'] = 'Please enter a valid 10-digit phone number.';
        }

        if (strlen($password) < 6) {
            $errors['password'] = 'Password must be at least 6 characters.';
        }

        if (!empty($errors)) {
            $this->jsonError('Validation failed', 422, 'VALIDATION_ERROR', $errors);
        }

        $phoneCandidates = InputValidator::phoneLookupCandidates($rawPhone);
        $phPlaceholders = implode(', ', array_fill(0, count($phoneCandidates), '?'));
        $existing = $this->db->fetchOne(
            "SELECT id FROM tenants WHERE phone IN ({$phPlaceholders})",
            $phoneCandidates
        );
        if ($existing) {
            $this->jsonError('Phone number already registered. Please login.', 422, 'PHONE_TAKEN');
        }

        $existingEmail = $this->db->fetchOne(
            "SELECT id FROM tenants WHERE LOWER(email) = ?",
            [$email]
        );
        if ($existingEmail) {
            $this->jsonError('Email already registered.', 422, 'EMAIL_TAKEN');
        }

        $tenantId = 0;
        $this->db->transaction(function () use ($businessName, $ownerName, $phone, $email, $password, &$tenantId) {
            $passwordHash = password_hash($password, PASSWORD_BCRYPT);
            $this->db->execute(
                "INSERT INTO tenants (business_name, owner_name, phone, email, password_hash, status)
                 VALUES (?, ?, ?, ?, ?, 'active')",
                [$businessName, $ownerName, $phone, $email, $passwordHash]
            );
            $tenantId = (int)$this->db->lastInsertId();

            $this->db->execute(
                "INSERT INTO tenant_settings (tenant_id, tax_enabled, tax_label, tax_percentage)
                 VALUES (?, 0, 'GST', 5.00)",
                [$tenantId]
            );

            $freePlan = $this->quotaService->getFreePlan();
            $freePlanId = $freePlan ? (int)$freePlan['id'] : null;
            $freeLimit = $freePlan ? (int)$freePlan['customer_limit'] : $this->quotaService->getFreeCustomerLimit();
            $this->db->execute(
                "INSERT INTO tenant_subscriptions (tenant_id, plan_id, purchased_blocks, max_customers_allowed, amount_paid, payment_status)
                 VALUES (?, ?, 0, ?, 0.00, 'free')",
                [$tenantId, $freePlanId, $freeLimit]
            );

            // Default products
            $this->productService->ensureDefaultProducts($tenantId);

            // Default route (Main Route)
            $this->routeService->ensureDefaultRoute($tenantId);
        });

        $tenant = $this->db->fetchOne("SELECT * FROM tenants WHERE id = ?", [$tenantId]);
        $token = Auth::createApiToken($tenantId, 'tenant', $deviceName, 90);
        $quota = $this->quotaService->getTenantQuota($tenantId);

        $this->jsonSuccess([
            'token' => $token,
            'token_type' => 'Bearer',
            'expires_in_days' => 90,
            'tenant' => [
                'id' => (int)$tenant['id'],
                'business_name' => $tenant['business_name'],
                'owner_name' => $tenant['owner_name'],
                'phone' => $tenant['phone'],
                'email' => $tenant['email'],
                'status' => $tenant['status'],
                'created_at' => $tenant['created_at'],
            ],
            'quota' => $quota,
        ], 'Registration successful. Free plan active.', 201);
    }

    public function me(Request $request): void
    {
        $tenant = $this->tenant();
        if (!$tenant) {
            $this->jsonError('Unauthenticated', 401, 'UNAUTHENTICATED');
        }

        $tenantId = (int)$tenant['id'];
        $freshTenant = $this->db->fetchOne("SELECT id, business_name, owner_name, phone, email, status, created_at FROM tenants WHERE id = ?", [$tenantId]);
        $quota = $this->quotaService->getTenantQuota($tenantId);
        $settings = $this->db->fetchOne("SELECT tax_enabled, tax_label, tax_percentage, tax_number, upi_id, invoice_footer_note FROM tenant_settings WHERE tenant_id = ?", [$tenantId]);

        $this->jsonSuccess([
            'tenant' => $freshTenant,
            'user' => [
                'id' => $tenantId,
                'user_id' => $tenant['user_id'] ?? null,
                'name' => $tenant['user_name'] ?? $freshTenant['owner_name'],
                'role' => $tenant['role'] ?? 'admin',
                'assigned_route_id' => $tenant['assigned_route_id'] ?? null,
                'assigned_route_name' => $tenant['assigned_route_name'] ?? null,
                'is_owner' => $tenant['is_owner'] ?? true,
            ],
            'quota' => $quota,
            'settings' => $settings,
        ]);
    }

    public function logout(Request $request): void
    {
        Auth::revokeCurrentApiToken();
        Auth::logout();
        $this->jsonSuccess(null, 'Logged out successfully');
    }

    public function adminLogin(Request $request): void
    {
        $email = trim((string)$request->input('email', ''));
        $password = (string)$request->input('password', '');
        $deviceName = trim((string)$request->input('device_name', 'Admin Console'));

        $errors = $this->validate(['email' => $email, 'password' => $password], [
            'email' => 'required|email',
            'password' => 'required'
        ]);

        if (!empty($errors)) {
            $this->jsonError('Validation failed', 422, 'VALIDATION_ERROR', $errors);
        }

        // Rate Limiting Guard: Max 5 failed attempts per 15 minutes
        $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $throttleKey = "api_admin_login:{$clientIp}:" . strtolower($email);
        $rateStatus = RateLimiter::check($throttleKey, 5, 900);
        if ($rateStatus['limited']) {
            if (!headers_sent()) {
                header("Retry-After: {$rateStatus['retry_after']}");
            }
            $this->jsonError("Too many failed admin login attempts. Please try again in {$rateStatus['retry_after']} seconds.", 429, 'TOO_MANY_REQUESTS', [
                'retry_after' => $rateStatus['retry_after']
            ]);
        }

        $admin = $this->db->fetchOne("SELECT * FROM super_admins WHERE email = ?", [$email]);
        if (!$admin || !password_verify($password, $admin['password_hash'])) {
            RateLimiter::hit($throttleKey, 900);
            $this->jsonError('Invalid admin email or password.', 401, 'INVALID_CREDENTIALS');
        }

        RateLimiter::reset($throttleKey);

        $token = Auth::createApiToken((int)$admin['id'], 'admin', $deviceName, 30);

        $this->jsonSuccess([
            'token' => $token,
            'token_type' => 'Bearer',
            'expires_in_days' => 30,
            'admin' => [
                'id' => (int)$admin['id'],
                'name' => $admin['name'],
                'email' => $admin['email'],
            ]
        ], 'Admin authentication successful');
    }

    public function forgotPassword(Request $request): void
    {
        $identifier = trim((string)$request->input('email', $request->input('login', '')));
        if ($identifier === '') {
            $this->jsonError('Please enter your registered email address or phone number.', 422, 'VALIDATION_ERROR', [
                'email' => 'Email or phone number is required.',
            ]);
        }

        $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $ipKey = "api_forgot_ip:{$clientIp}";
        $ipStatus = RateLimiter::check($ipKey, 10, 900);
        if ($ipStatus['limited']) {
            $this->jsonError("Too many password reset requests. Please try again in {$ipStatus['retry_after']} seconds.", 429, 'TOO_MANY_REQUESTS', [
                'retry_after' => $ipStatus['retry_after'],
            ]);
        }
        RateLimiter::hit($ipKey, 900);

        $emailLookup = strtolower($identifier);
        $phoneCandidates = InputValidator::phoneLookupCandidates($identifier);

        $targetType = null;
        $targetId = 0;
        $targetEmail = '';
        $targetName = 'User';

        if (!empty($phoneCandidates)) {
            $phPlaceholders = implode(', ', array_fill(0, count($phoneCandidates), '?'));
            $tenant = $this->db->fetchOne(
                "SELECT id, owner_name, business_name, email FROM tenants WHERE LOWER(email) = ? OR phone IN ({$phPlaceholders}) LIMIT 1",
                array_merge([$emailLookup], $phoneCandidates)
            );
        } else {
            $tenant = $this->db->fetchOne(
                "SELECT id, owner_name, business_name, email FROM tenants WHERE LOWER(email) = ? LIMIT 1",
                [$emailLookup]
            );
        }

        if ($tenant && !empty($tenant['email']) && filter_var($tenant['email'], FILTER_VALIDATE_EMAIL)) {
            $targetType = 'tenant';
            $targetId = (int)$tenant['id'];
            $targetEmail = strtolower(trim((string)$tenant['email']));
            $targetName = (string)($tenant['owner_name'] ?: $tenant['business_name']);
        } else {
            if (!empty($phoneCandidates)) {
                $phPlaceholders = implode(', ', array_fill(0, count($phoneCandidates), '?'));
                $staff = $this->db->fetchOne(
                    "SELECT id, name, email FROM tenant_users WHERE is_active = 1 AND (LOWER(email) = ? OR phone IN ({$phPlaceholders})) LIMIT 1",
                    array_merge([$emailLookup], $phoneCandidates)
                );
            } else {
                $staff = $this->db->fetchOne(
                    "SELECT id, name, email FROM tenant_users WHERE is_active = 1 AND LOWER(email) = ? LIMIT 1",
                    [$emailLookup]
                );
            }

            if ($staff && !empty($staff['email']) && filter_var($staff['email'], FILTER_VALIDATE_EMAIL)) {
                $targetType = 'staff';
                $targetId = (int)$staff['id'];
                $targetEmail = strtolower(trim((string)$staff['email']));
                $targetName = (string)$staff['name'];
            }
        }

        if ($targetType !== null && $targetId > 0 && $targetEmail !== '') {
            $plainToken = bin2hex(random_bytes(32));
            $plainCode = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $tokenHash = hash('sha256', $plainToken);
            $codeHash = hash('sha256', $plainCode);

            $this->db->transaction(function () use ($targetType, $targetId, $targetEmail, $tokenHash, $codeHash) {
                $this->db->execute(
                    "UPDATE password_reset_tokens SET used_at = NOW() WHERE user_type = ? AND user_id = ? AND used_at IS NULL",
                    [$targetType, $targetId]
                );
                $this->db->execute(
                    "INSERT INTO password_reset_tokens (user_type, user_id, email, token_hash, code_hash, expires_at)
                     VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 30 MINUTE))",
                    [$targetType, $targetId, $targetEmail, $tokenHash, $codeHash]
                );
            });

            $baseUrl = rtrim((string)Env::get('APP_URL', 'https://www.doodhbee.com'), '/');
            $resetLink = $baseUrl . '/reset-password?token=' . urlencode($plainToken) . '&email=' . urlencode($targetEmail);

            $safeName = htmlspecialchars($targetName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safeCode = htmlspecialchars($plainCode, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safeLink = htmlspecialchars($resetLink, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            $htmlBody = <<<HTML
<div style="font-family: Arial, sans-serif; max-width: 520px; margin: 0 auto; color: #0f172a;">
  <h2 style="color: #0284c7; margin-bottom: 8px;">Reset Your DoodhBee Password</h2>
  <p>Hello {$safeName},</p>
  <p>We received a request to reset your DoodhBee password. Use the 6-digit verification code below (valid for 30 minutes):</p>
  <div style="background: #f1f5f9; border: 1px solid #cbd5e1; border-radius: 10px; padding: 16px; text-align: center; margin: 16px 0;">
    <span style="font-size: 28px; font-weight: bold; letter-spacing: 6px; color: #0f172a;">{$safeCode}</span>
  </div>
  <p>Or click the button below to reset your password in the browser:</p>
  <p style="margin: 20px 0;">
    <a href="{$safeLink}" style="background: #0284c7; color: #ffffff; text-decoration: none; padding: 12px 20px; border-radius: 8px; font-weight: bold; display: inline-block;">Reset Password</a>
  </p>
  <p style="font-size: 12px; color: #64748b;">If you did not request this, you can safely ignore this email.</p>
</div>
HTML;

            (new MailService())->send(
                $targetEmail,
                $targetName,
                'Reset Your DoodhBee Password',
                $htmlBody,
                [],
                'hello@doodhbee.com'
            );
        }

        $this->jsonSuccess(
            null,
            'If an account with that email/phone exists, password reset instructions have been sent from hello@doodhbee.com.'
        );
    }

    public function resetPassword(Request $request): void
    {
        $email = strtolower(trim((string)$request->input('email', '')));
        $token = trim((string)$request->input('token', ''));
        $code = trim((string)$request->input('code', ''));
        $newPassword = (string)$request->input('new_password', $request->input('password', ''));
        $confirmPassword = $request->input('confirm_password');

        $errors = [];
        if ($token === '' && ($email === '' || $code === '')) {
            $errors['code'] = 'Please provide your email and 6-digit reset code (or reset token).';
        }
        if ($newPassword === '') {
            $errors['new_password'] = 'New password is required.';
        } elseif (strlen($newPassword) < 6) {
            $errors['new_password'] = 'New password must be at least 6 characters.';
        }
        if ($confirmPassword !== null && (string)$confirmPassword !== $newPassword) {
            $errors['confirm_password'] = 'New password and confirmation do not match.';
        }
        if (!empty($errors)) {
            $this->jsonError('Validation failed', 422, 'VALIDATION_ERROR', $errors);
        }

        $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $throttleKey = "api_reset:{$clientIp}:" . ($email !== '' ? $email : 'token');
        $rateStatus = RateLimiter::check($throttleKey, 5, 900);
        if ($rateStatus['limited']) {
            $this->jsonError("Too many invalid reset attempts. Please try again in {$rateStatus['retry_after']} seconds.", 429, 'TOO_MANY_REQUESTS', [
                'retry_after' => $rateStatus['retry_after'],
            ]);
        }

        $row = null;
        if ($token !== '') {
            $tokenHash = hash('sha256', $token);
            if ($email !== '') {
                $row = $this->db->fetchOne(
                    "SELECT * FROM password_reset_tokens WHERE token_hash = ? AND LOWER(email) = ? AND used_at IS NULL AND expires_at > NOW() ORDER BY id DESC LIMIT 1",
                    [$tokenHash, $email]
                );
            } else {
                $row = $this->db->fetchOne(
                    "SELECT * FROM password_reset_tokens WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW() ORDER BY id DESC LIMIT 1",
                    [$tokenHash]
                );
            }
        } else {
            $codeHash = hash('sha256', $code);
            $row = $this->db->fetchOne(
                "SELECT * FROM password_reset_tokens WHERE LOWER(email) = ? AND code_hash = ? AND used_at IS NULL AND expires_at > NOW() ORDER BY id DESC LIMIT 1",
                [$email, $codeHash]
            );
        }

        if (!$row) {
            RateLimiter::hit($throttleKey, 900);
            $this->jsonError('Invalid or expired password reset code/token.', 422, 'INVALID_RESET_TOKEN');
        }

        RateLimiter::reset($throttleKey);

        $passwordHash = password_hash($newPassword, PASSWORD_BCRYPT);
        $userType = (string)$row['user_type'];
        $userId = (int)$row['user_id'];

        $this->db->transaction(function () use ($row, $userType, $userId, $passwordHash) {
            if ($userType === 'tenant') {
                $this->db->execute("UPDATE tenants SET password_hash = ? WHERE id = ?", [$passwordHash, $userId]);
                $this->db->execute("DELETE FROM api_tokens WHERE tenant_id = ? AND user_id IS NULL AND token_type = 'tenant'", [$userId]);
            } elseif ($userType === 'staff') {
                $this->db->execute("UPDATE tenant_users SET password_hash = ? WHERE id = ?", [$passwordHash, $userId]);
                $this->db->execute("DELETE FROM api_tokens WHERE user_id = ?", [$userId]);
            }

            $this->db->execute("UPDATE password_reset_tokens SET used_at = NOW() WHERE id = ?", [(int)$row['id']]);
        });

        $this->jsonSuccess(null, 'Password has been reset successfully. You can now sign in with your new password.');
    }

    public function changePassword(Request $request): void
    {
        $sessionUser = $this->tenant();
        if (!$sessionUser) {
            $this->jsonError('Unauthenticated', 401, 'UNAUTHENTICATED');
        }

        $currentPassword = (string)$request->input('current_password', '');
        $newPassword = (string)$request->input('new_password', '');
        $confirmPassword = $request->input('confirm_password');

        $errors = [];
        if ($currentPassword === '') {
            $errors['current_password'] = 'Current password is required.';
        }
        if ($newPassword === '') {
            $errors['new_password'] = 'New password is required.';
        } elseif (strlen($newPassword) < 6) {
            $errors['new_password'] = 'New password must be at least 6 characters.';
        }
        if ($confirmPassword !== null && (string)$confirmPassword !== $newPassword) {
            $errors['confirm_password'] = 'New password and confirmation do not match.';
        }

        if (!empty($errors)) {
            $this->jsonError('Validation failed', 422, 'VALIDATION_ERROR', $errors);
        }

        $tenantId = (int)$sessionUser['id'];
        $staffUserId = !empty($sessionUser['user_id']) ? (int)$sessionUser['user_id'] : null;

        if ($staffUserId !== null) {
            $account = $this->db->fetchOne(
                "SELECT id, password_hash FROM tenant_users WHERE id = ? AND tenant_id = ?",
                [$staffUserId, $tenantId]
            );
        } else {
            $account = $this->db->fetchOne(
                "SELECT id, password_hash FROM tenants WHERE id = ?",
                [$tenantId]
            );
        }

        if (!$account || !password_verify($currentPassword, (string)$account['password_hash'])) {
            $this->jsonError('Current password is incorrect.', 422, 'INVALID_CURRENT_PASSWORD');
        }

        $newHash = password_hash($newPassword, PASSWORD_BCRYPT);
        if ($staffUserId !== null) {
            $this->db->execute(
                "UPDATE tenant_users SET password_hash = ? WHERE id = ? AND tenant_id = ?",
                [$newHash, $staffUserId, $tenantId]
            );
        } else {
            $this->db->execute(
                "UPDATE tenants SET password_hash = ? WHERE id = ?",
                [$newHash, $tenantId]
            );
        }

        Auth::revokeOtherApiTokens($tenantId, $staffUserId);

        $this->jsonSuccess(null, 'Password updated successfully.');
    }
}
