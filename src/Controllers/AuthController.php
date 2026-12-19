<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiClient;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;

final class AuthController
{
    public function loginView(Request $request): void
    {
        if (Auth::isTenant()) {
            Response::redirect(url('/'));
        }
        View::render('auth/login', [
            'error' => Auth::flash('error'),
            'success' => Auth::flash('success'),
        ], 'auth');
    }

    public function login(Request $request): void
    {
        $loginInput = trim((string)$request->post('login', ''));
        $password = (string)$request->post('password', '');

        if (empty($loginInput) || empty($password)) {
            Auth::flash('error', 'Please enter your phone/email and password.');
            Response::redirect(url('/login'));
        }

        // Authenticate via REST API
        $res = ApiClient::post('/api/auth/login', [
            'login' => $loginInput,
            'password' => $password,
            'device_name' => 'Web Browser',
        ]);

        if (!$res['success'] || empty($res['data']['tenant'])) {
            Auth::flash('error', $res['error'] ?? 'Invalid login credentials. Please try again.');
            Response::redirect(url('/login'));
        }

        $tenant = $res['data']['tenant'];
        $user = $res['data']['user'] ?? null;
        Auth::loginTenant($tenant, $user);
        if (!empty($res['data']['token'])) {
            $_SESSION['api_token'] = $res['data']['token'];
        }

        $greetingName = $user ? $user['name'] : $tenant['owner_name'];
        Auth::flash('success', "Welcome back, {$greetingName}!");
        if (Auth::isDeliveryBoy()) {
            Response::redirect(url('/deliveries'));
        } else {
            Response::redirect(url('/'));
        }
    }

    public function registerView(Request $request): void
    {
        if (Auth::isTenant()) {
            Auth::resetApiState();
            unset($_SESSION['tenant'], $_SESSION['api_token']);
        }
        View::render('auth/register', [
            'error' => Auth::flash('error')
        ], 'auth');
    }

    public function register(Request $request): void
    {
        $businessName = trim((string)$request->post('business_name', ''));
        $ownerName = trim((string)$request->post('owner_name', ''));
        $phone = trim((string)$request->post('phone', ''));
        $email = trim((string)$request->post('email', ''));
        $password = (string)$request->post('password', '');
        $website = (string)$request->post('website', '');

        // Register via REST API
        $res = ApiClient::post('/api/auth/register', [
            'business_name' => $businessName,
            'owner_name' => $ownerName,
            'phone' => $phone,
            'email' => $email,
            'password' => $password,
            'website' => $website,
            'device_name' => 'Web Browser',
        ]);

        if (!$res['success'] || empty($res['data']['tenant'])) {
            $errMsg = $res['error'] ?? 'Registration failed. Please check your details.';
            $details = $res['body']['details'] ?? null;
            if (is_array($details) && !empty($details)) {
                $firstDetail = reset($details);
                if (is_string($firstDetail) && $firstDetail !== '') {
                    $errMsg = $firstDetail;
                }
            }
            Auth::flash('error', $errMsg);
            Response::redirect(url('/register'));
        }

        $tenant = $res['data']['tenant'];
        Auth::loginTenant($tenant);
        if (!empty($res['data']['token'])) {
            $_SESSION['api_token'] = $res['data']['token'];
        }

        Auth::flash('success', "Welcome to DoodhBee! Your free account is ready.");
        Response::redirect(url('/'));
    }

    public function forgotPasswordView(Request $request): void
    {
        View::render('auth/forgot_password', [
            'error' => Auth::flash('error'),
            'success' => Auth::flash('success'),
        ], 'auth');
    }

    public function forgotPassword(Request $request): void
    {
        $email = trim((string)$request->post('email', ''));
        $res = ApiClient::post('/api/auth/forgot-password', [
            'email' => $email,
        ]);

        if ($res['success']) {
            Auth::flash('success', $res['message'] ?? 'If an account matches, reset instructions have been sent.');
            Response::redirect(url('/reset-password?email=' . urlencode($email)));
        }

        Auth::flash('error', $res['error'] ?? 'Unable to process password reset request.');
        Response::redirect(url('/forgot-password'));
    }

    public function resetPasswordView(Request $request): void
    {
        View::render('auth/reset_password', [
            'email' => trim((string)$request->get('email', '')),
            'token' => trim((string)$request->get('token', '')),
            'error' => Auth::flash('error'),
            'success' => Auth::flash('success'),
        ], 'auth');
    }

    public function resetPassword(Request $request): void
    {
        $email = trim((string)$request->post('email', ''));
        $token = trim((string)$request->post('token', ''));
        $code = trim((string)$request->post('code', ''));
        $newPassword = (string)$request->post('new_password', '');
        $confirmPassword = (string)$request->post('confirm_password', '');

        $res = ApiClient::post('/api/auth/reset-password', [
            'email' => $email,
            'token' => $token,
            'code' => $code,
            'new_password' => $newPassword,
            'confirm_password' => $confirmPassword,
        ]);

        if ($res['success']) {
            Auth::flash('success', $res['message'] ?? 'Password reset successfully. Please sign in.');
            Response::redirect(url('/login'));
        }

        $errMsg = $res['error'] ?? 'Failed to reset password.';
        $details = $res['body']['details'] ?? null;
        if (is_array($details) && !empty($details)) {
            $firstDetail = reset($details);
            if (is_string($firstDetail) && $firstDetail !== '') {
                $errMsg = $firstDetail;
            }
        }
        Auth::flash('error', $errMsg);
        $qs = $token !== '' ? ('?token=' . urlencode($token) . '&email=' . urlencode($email)) : ('?email=' . urlencode($email));
        Response::redirect(url('/reset-password' . $qs));
    }

    public function adminLoginView(Request $request): void
    {
        if (Auth::isAdmin()) {
            Response::redirect(url('/admin'));
        }
        View::render('superadmin/login', [
            'error' => Auth::flash('error')
        ], 'auth');
    }

    public function adminLogin(Request $request): void
    {
        $email = trim((string)$request->post('email', ''));
        $password = (string)$request->post('password', '');

        // Authenticate admin via REST API
        $res = ApiClient::post('/api/admin/auth/login', [
            'email' => $email,
            'password' => $password,
            'device_name' => 'Admin Console',
        ]);

        if (!$res['success'] || empty($res['data']['admin'])) {
            Auth::flash('error', $res['error'] ?? 'Invalid admin credentials.');
            Response::redirect(url('/admin/login'));
        }

        $admin = $res['data']['admin'];
        Auth::loginAdmin($admin);
        if (!empty($res['data']['token'])) {
            $_SESSION['api_token'] = $res['data']['token'];
        }

        Response::redirect(url('/admin'));
    }

    public function demoSwitch(Request $request, array $params): void
    {
        if (!isDemoMode()) {
            Response::redirect(url('/login'));
            return;
        }

        $role = $params['role'] ?? 'tenant1';

        if ($role === 'tenant1') {
            $res = ApiClient::post('/api/auth/login', [
                'login' => '9876543210',
                'password' => 'password123',
                'device_name' => 'Demo Switcher',
            ]);
            if ($res['success'] && !empty($res['data']['tenant'])) {
                Auth::loginTenant($res['data']['tenant']);
                $_SESSION['api_token'] = $res['data']['token'] ?? null;
                Auth::flash('success', 'Logged in as Ramesh Patel (Krishna Pure Milk Dairy - Paid Tier Demo)');
            }
            Response::redirect(url('/'));
        } elseif ($role === 'tenant2') {
            $res = ApiClient::post('/api/auth/login', [
                'login' => '9876500000',
                'password' => 'password123',
                'device_name' => 'Demo Switcher',
            ]);
            if ($res['success'] && !empty($res['data']['tenant'])) {
                Auth::loginTenant($res['data']['tenant']);
                $_SESSION['api_token'] = $res['data']['token'] ?? null;
                Auth::flash('success', 'Logged in as Suresh Sharma (Radha Cow Dairy - Free Tier Demo)');
            }
            Response::redirect(url('/'));
        } elseif ($role === 'admin') {
            $res = ApiClient::post('/api/admin/auth/login', [
                'email' => 'admin@doodhbee.com',
                'password' => 'admin123',
                'device_name' => 'Demo Switcher',
            ]);
            if ($res['success'] && !empty($res['data']['admin'])) {
                Auth::loginAdmin($res['data']['admin']);
                $_SESSION['api_token'] = $res['data']['token'] ?? null;
            }
            Response::redirect(url('/admin'));
        }

        Response::redirect(url('/login'));
    }

    public function logout(Request $request): void
    {
        ApiClient::post('/api/auth/logout');
        Auth::logout();
        Response::redirect(url('/login?msg=logged_out'));
    }
}
