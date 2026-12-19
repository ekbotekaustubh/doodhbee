import 'package:flutter/material.dart';
import '../core/api/auth_service.dart';

class ForgotPasswordScreen extends StatefulWidget {
  final String initialLogin;

  const ForgotPasswordScreen({super.key, this.initialLogin = ''});

  @override
  State<ForgotPasswordScreen> createState() => _ForgotPasswordScreenState();
}

class _ForgotPasswordScreenState extends State<ForgotPasswordScreen> {
  final AuthService _authService = AuthService();

  late final TextEditingController _emailController;
  final _codeController = TextEditingController();
  final _newPasswordController = TextEditingController();
  final _confirmPasswordController = TextEditingController();

  bool _codeSent = false;
  bool _isBusy = false;
  bool _obscureNew = true;
  bool _obscureConfirm = true;
  String? _errorMessage;
  String? _infoMessage;

  @override
  void initState() {
    super.initState();
    _emailController = TextEditingController(text: widget.initialLogin);
  }

  @override
  void dispose() {
    _emailController.dispose();
    _codeController.dispose();
    _newPasswordController.dispose();
    _confirmPasswordController.dispose();
    super.dispose();
  }

  Future<void> _sendResetCode() async {
    final identifier = _emailController.text.trim();
    if (identifier.isEmpty) {
      setState(() => _errorMessage = 'Please enter your registered email or phone number.');
      return;
    }

    setState(() {
      _isBusy = true;
      _errorMessage = null;
      _infoMessage = null;
    });

    final res = await _authService.forgotPassword(identifier);
    if (!mounted) return;

    setState(() => _isBusy = false);

    if (res.success) {
      setState(() {
        _codeSent = true;
        _infoMessage = res.message ??
            'If an account matches, a 6-digit reset code has been sent from hello@doodhbee.com.';
      });
    } else {
      setState(() => _errorMessage = res.error ?? 'Failed to send reset code.');
    }
  }

  Future<void> _submitReset() async {
    final email = _emailController.text.trim();
    final code = _codeController.text.trim();
    final newPass = _newPasswordController.text;
    final confirmPass = _confirmPasswordController.text;

    if (email.isEmpty || code.length != 6) {
      setState(() => _errorMessage = 'Enter your registered email and the 6-digit code.');
      return;
    }
    if (newPass.length < 6) {
      setState(() => _errorMessage = 'New password must be at least 6 characters.');
      return;
    }
    if (newPass != confirmPass) {
      setState(() => _errorMessage = 'New password and confirmation do not match.');
      return;
    }

    setState(() {
      _isBusy = true;
      _errorMessage = null;
    });

    final res = await _authService.resetPassword(
      email: email,
      code: code,
      newPassword: newPass,
      confirmPassword: confirmPass,
    );
    if (!mounted) return;

    setState(() => _isBusy = false);

    if (res.success) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(res.message ?? 'Password reset successfully! Please sign in.'),
          backgroundColor: const Color(0xFF059669),
        ),
      );
      Navigator.pop(context);
    } else {
      setState(() => _errorMessage = res.error ?? 'Invalid or expired reset code.');
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Reset Password')),
      body: SingleChildScrollView(
        padding: const EdgeInsets.all(24),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            const Text(
              'Forgot your password?',
              style: TextStyle(fontSize: 22, fontWeight: FontWeight.w900, color: Color(0xFF0F172A)),
            ),
            const SizedBox(height: 6),
            Text(
              _codeSent
                  ? 'Enter the 6-digit verification code sent from hello@doodhbee.com to your email and choose a new password.'
                  : 'Enter your registered email address (or phone) to receive a 6-digit reset code from hello@doodhbee.com.',
              style: const TextStyle(fontSize: 13, color: Color(0xFF64748B)),
            ),
            const SizedBox(height: 20),

            if (_infoMessage != null) ...[
              Container(
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(
                  color: const Color(0xFFECFDF5),
                  borderRadius: BorderRadius.circular(12),
                  border: Border.all(color: const Color(0xFFA7F3D0)),
                ),
                child: Text(
                  _infoMessage!,
                  style: const TextStyle(color: Color(0xFF065F46), fontSize: 12, fontWeight: FontWeight.w600),
                ),
              ),
              const SizedBox(height: 16),
            ],

            if (_errorMessage != null) ...[
              Container(
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(
                  color: const Color(0xFFFEE2E2),
                  borderRadius: BorderRadius.circular(12),
                  border: Border.all(color: const Color(0xFFFCA5A5)),
                ),
                child: Text(
                  _errorMessage!,
                  style: const TextStyle(color: Color(0xFF991B1B), fontSize: 12, fontWeight: FontWeight.w600),
                ),
              ),
              const SizedBox(height: 16),
            ],

            TextField(
              controller: _emailController,
              keyboardType: TextInputType.emailAddress,
              decoration: InputDecoration(
                labelText: _codeSent ? 'Registered Email *' : 'Registered Email or Phone *',
                prefixIcon: const Icon(Icons.email_outlined, size: 20),
                border: OutlineInputBorder(borderRadius: BorderRadius.circular(12)),
              ),
            ),

            if (!_codeSent) ...[
              const SizedBox(height: 20),
              ElevatedButton(
                onPressed: _isBusy ? null : _sendResetCode,
                child: _isBusy
                    ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(color: Colors.white, strokeWidth: 2))
                    : const Text('Send Reset Code'),
              ),
              const SizedBox(height: 12),
              TextButton(
                onPressed: () => setState(() {
                  _codeSent = true;
                  _errorMessage = null;
                }),
                child: const Text('Already have a 6-digit code? Enter it here'),
              ),
            ] else ...[
              const SizedBox(height: 14),
              TextField(
                controller: _codeController,
                keyboardType: TextInputType.number,
                maxLength: 6,
                decoration: InputDecoration(
                  labelText: '6-Digit Verification Code *',
                  prefixIcon: const Icon(Icons.pin_outlined, size: 20),
                  border: OutlineInputBorder(borderRadius: BorderRadius.circular(12)),
                ),
              ),
              const SizedBox(height: 10),
              TextField(
                controller: _newPasswordController,
                obscureText: _obscureNew,
                decoration: InputDecoration(
                  labelText: 'New Password (min 6 chars) *',
                  prefixIcon: const Icon(Icons.lock_outline, size: 20),
                  suffixIcon: IconButton(
                    icon: Icon(_obscureNew ? Icons.visibility_off : Icons.visibility),
                    onPressed: () => setState(() => _obscureNew = !_obscureNew),
                  ),
                  border: OutlineInputBorder(borderRadius: BorderRadius.circular(12)),
                ),
              ),
              const SizedBox(height: 14),
              TextField(
                controller: _confirmPasswordController,
                obscureText: _obscureConfirm,
                decoration: InputDecoration(
                  labelText: 'Confirm New Password *',
                  prefixIcon: const Icon(Icons.lock_reset, size: 20),
                  suffixIcon: IconButton(
                    icon: Icon(_obscureConfirm ? Icons.visibility_off : Icons.visibility),
                    onPressed: () => setState(() => _obscureConfirm = !_obscureConfirm),
                  ),
                  border: OutlineInputBorder(borderRadius: BorderRadius.circular(12)),
                ),
              ),
              const SizedBox(height: 20),
              ElevatedButton(
                onPressed: _isBusy ? null : _submitReset,
                child: _isBusy
                    ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(color: Colors.white, strokeWidth: 2))
                    : const Text('Reset Password'),
              ),
              const SizedBox(height: 12),
              TextButton(
                onPressed: _isBusy ? null : _sendResetCode,
                child: const Text('Resend verification code'),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
