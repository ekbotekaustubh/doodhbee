import 'package:flutter/material.dart';
import '../core/api/api_client.dart';
import '../core/api/auth_service.dart';
import '../core/constants/api_constants.dart';
import '../core/utils/external_links.dart';
import '../core/utils/json_parsers.dart';
import '../models/whatsapp_settings.dart';
import 'whatsapp_embedded_signup_screen.dart';

class SettingsScreen extends StatefulWidget {
  const SettingsScreen({super.key});

  @override
  State<SettingsScreen> createState() => _SettingsScreenState();
}

class _SettingsScreenState extends State<SettingsScreen> with SingleTickerProviderStateMixin {
  final ApiClient _api = ApiClient();
  late TabController _tabController;

  bool _isLoading = true;
  String? _errorMessage;

  // Profile controllers
  final _businessNameCtrl = TextEditingController();
  final _ownerNameCtrl = TextEditingController();
  final _phoneCtrl = TextEditingController();
  final _emailCtrl = TextEditingController();
  final _invoiceFooterCtrl = TextEditingController();

  // Change password controllers
  final _currentPasswordCtrl = TextEditingController();
  final _newPasswordCtrl = TextEditingController();
  final _confirmPasswordCtrl = TextEditingController();
  bool _changingPassword = false;
  bool _obscureCurrentPass = true;
  bool _obscureNewPass = true;
  bool _obscureConfirmPass = true;

  // Taxes controllers
  bool _taxEnabled = false;
  final _taxLabelCtrl = TextEditingController(text: 'GST');
  final _taxPercentageCtrl = TextEditingController(text: '5.0');
  final _taxNumberCtrl = TextEditingController();

  // UPI controllers
  final _upiIdCtrl = TextEditingController();

  // WhatsApp & Meta Embedded Signup state
  WhatsAppSettings _waSettings = const WhatsAppSettings();
  MetaEmbeddedSignupConfig _metaConfig = const MetaEmbeddedSignupConfig();
  String _waProvider = 'browser';
  String _waTemplateHeaderType = 'document';
  bool _waBusy = false;
  final _waPhoneIdCtrl = TextEditingController();
  final _waTokenCtrl = TextEditingController();
  final _waTemplateNameCtrl = TextEditingController();
  final _waTemplateLangCtrl = TextEditingController(text: 'en');
  final _waTestPhoneCtrl = TextEditingController();

  @override
  void initState() {
    super.initState();
    _tabController = TabController(length: 4, vsync: this);
    _loadSettings();
  }

  @override
  void dispose() {
    _tabController.dispose();
    _businessNameCtrl.dispose();
    _ownerNameCtrl.dispose();
    _phoneCtrl.dispose();
    _emailCtrl.dispose();
    _invoiceFooterCtrl.dispose();
    _currentPasswordCtrl.dispose();
    _newPasswordCtrl.dispose();
    _confirmPasswordCtrl.dispose();
    _taxLabelCtrl.dispose();
    _taxPercentageCtrl.dispose();
    _taxNumberCtrl.dispose();
    _upiIdCtrl.dispose();
    _waPhoneIdCtrl.dispose();
    _waTokenCtrl.dispose();
    _waTemplateNameCtrl.dispose();
    _waTemplateLangCtrl.dispose();
    _waTestPhoneCtrl.dispose();
    super.dispose();
  }

  Future<void> _loadSettings() async {
    setState(() {
      _isLoading = true;
      _errorMessage = null;
    });

    try {
      final res = await _api.get(ApiConstants.settings);
      if (!mounted) return;

      if (res.success && res.data is Map) {
        final data = Map<String, dynamic>.from(res.data as Map);
        final profile = data['profile'] is Map ? Map<String, dynamic>.from(data['profile'] as Map) : <String, dynamic>{};
        final settings = data['settings'] is Map ? Map<String, dynamic>.from(data['settings'] as Map) : <String, dynamic>{};
        final metaRaw = data['meta_embedded_signup'] is Map
            ? Map<String, dynamic>.from(data['meta_embedded_signup'] as Map)
            : <String, dynamic>{};
        final wa = WhatsAppSettings.fromJson(settings);
        final metaCfg = MetaEmbeddedSignupConfig.fromJson(metaRaw);

        setState(() {
          _businessNameCtrl.text = profile['business_name']?.toString() ?? '';
          _ownerNameCtrl.text = profile['owner_name']?.toString() ?? '';
          _phoneCtrl.text = profile['phone']?.toString() ?? '';
          _emailCtrl.text = profile['email']?.toString() ?? '';
          _invoiceFooterCtrl.text = settings['invoice_footer_note']?.toString() ?? '';

          _taxEnabled = parseBool(settings['tax_enabled']);
          _taxLabelCtrl.text = settings['tax_label']?.toString() ?? 'GST';
          _taxPercentageCtrl.text = parseDouble(settings['tax_percentage'], 5.0).toString();
          _taxNumberCtrl.text = settings['tax_number']?.toString() ?? '';

          _upiIdCtrl.text = settings['upi_id']?.toString() ?? '';

          _waSettings = wa;
          _metaConfig = metaCfg;
          _waProvider = wa.provider;
          _waPhoneIdCtrl.text = wa.phoneNumberId ?? '';
          _waTokenCtrl.clear();
          _waTemplateNameCtrl.text = wa.templateName ?? '';
          _waTemplateLangCtrl.text = wa.templateLang;
          _waTemplateHeaderType = wa.templateHeaderType;
          if (_waTestPhoneCtrl.text.trim().isEmpty) {
            _waTestPhoneCtrl.text = _phoneCtrl.text;
          }
        });
      } else {
        setState(() {
          _errorMessage = res.error ?? 'Failed to load settings';
        });
      }
    } catch (e) {
      if (mounted) {
        setState(() => _errorMessage = 'Failed to parse settings: $e');
      }
    } finally {
      if (mounted) {
        setState(() => _isLoading = false);
      }
    }
  }

  Future<void> _saveProfile() async {
    final businessName = _businessNameCtrl.text.trim();
    final ownerName = _ownerNameCtrl.text.trim();
    final phone = _phoneCtrl.text.trim();

    if (businessName.isEmpty || ownerName.isEmpty || phone.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Business name, owner name, and phone are required.')),
      );
      return;
    }

    final res = await _api.put('${ApiConstants.settings}/profile', data: {
      'business_name': businessName,
      'owner_name': ownerName,
      'phone': phone,
      'email': _emailCtrl.text.trim(),
      'invoice_footer_note': _invoiceFooterCtrl.text.trim(),
    });

    if (!mounted) return;
    if (res.success) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Business profile updated successfully!')),
      );
    } else {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(res.error ?? 'Failed to update profile')),
      );
    }
  }

  Future<void> _changePassword() async {
    final currentPass = _currentPasswordCtrl.text;
    final newPass = _newPasswordCtrl.text;
    final confirmPass = _confirmPasswordCtrl.text;

    if (currentPass.isEmpty || newPass.length < 6) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Enter current password and a new password (min 6 chars).')),
      );
      return;
    }
    if (newPass != confirmPass) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('New password and confirmation do not match.')),
      );
      return;
    }

    setState(() => _changingPassword = true);
    final res = await AuthService().changePassword(
      currentPassword: currentPass,
      newPassword: newPass,
      confirmPassword: confirmPass,
    );
    if (!mounted) return;
    setState(() => _changingPassword = false);

    if (res.success) {
      _currentPasswordCtrl.clear();
      _newPasswordCtrl.clear();
      _confirmPasswordCtrl.clear();
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(res.message ?? 'Password updated successfully!'),
          backgroundColor: const Color(0xFF059669),
        ),
      );
    } else {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(res.error ?? 'Failed to change password.'),
          backgroundColor: const Color(0xFFDC2626),
        ),
      );
    }
  }

  Future<void> _saveTaxes() async {
    final taxPct = double.tryParse(_taxPercentageCtrl.text) ?? 0.0;
    final res = await _api.put('${ApiConstants.settings}/taxes', data: {
      'tax_enabled': _taxEnabled ? 1 : 0,
      'tax_label': _taxLabelCtrl.text.trim(),
      'tax_percentage': taxPct,
      'tax_number': _taxNumberCtrl.text.trim(),
    });

    if (!mounted) return;
    if (res.success) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Tax settings updated successfully!')),
      );
    } else {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(res.error ?? 'Failed to update tax settings')),
      );
    }
  }

  Future<void> _saveUpi() async {
    final upiId = _upiIdCtrl.text.trim();
    final res = await _api.put('${ApiConstants.settings}/upi', data: {
      'upi_id': upiId,
    });

    if (!mounted) return;
    if (res.success) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('UPI ID updated successfully!')),
      );
    } else {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(res.error ?? 'Failed to update UPI ID')),
      );
    }
  }

  void _showWaSnack(String message, {bool isError = false}) {
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(
        content: Text(message),
        backgroundColor: isError ? Colors.red : const Color(0xFF059669),
      ),
    );
  }

  Future<void> _saveWhatsAppSettings() async {
    setState(() => _waBusy = true);
    try {
      final res = await _api.post(ApiConstants.settingsWhatsApp, data: {
        'whatsapp_provider': _waProvider,
        'whatsapp_phone_number_id': _waPhoneIdCtrl.text.trim(),
        'whatsapp_api_token': _waTokenCtrl.text.trim(),
        'whatsapp_template_name': _waTemplateNameCtrl.text.trim(),
        'whatsapp_template_lang': _waTemplateLangCtrl.text.trim().isEmpty
            ? 'en'
            : _waTemplateLangCtrl.text.trim(),
        'whatsapp_template_header_type': _waTemplateHeaderType,
      });

      if (res.success) {
        _showWaSnack(res.message ?? 'WhatsApp settings saved!');
        await _loadSettings();
      } else {
        _showWaSnack(res.error ?? 'Failed to save WhatsApp settings', isError: true);
      }
    } finally {
      if (mounted) setState(() => _waBusy = false);
    }
  }

  Future<void> _launchEmbeddedSignup() async {
    final bridgeUrl = ApiConstants.whatsappEmbeddedSignupBridgeUrl(_api.baseUrl);
    final result = await Navigator.of(context).push<WhatsAppEmbeddedSignupResult?>(
      MaterialPageRoute(
        builder: (_) => WhatsAppEmbeddedSignupScreen(bridgeUrl: bridgeUrl),
      ),
    );

    if (result == null || !mounted) return;

    setState(() => _waBusy = true);
    try {
      final res = await _api.post(ApiConstants.settingsWhatsAppMetaConnect, data: {
        'code': result.code,
        'waba_id': result.wabaId,
        'phone_number_id': result.phoneNumberId,
        'business_id': result.businessId,
      });

      if (res.success) {
        _showWaSnack(res.message ?? 'WhatsApp Business Account connected!');
        await _loadSettings();
      } else {
        _showWaSnack(res.error ?? 'Failed to complete Meta Embedded Signup.', isError: true);
      }
    } finally {
      if (mounted) setState(() => _waBusy = false);
    }
  }

  Future<void> _syncWhatsAppStatus() async {
    setState(() => _waBusy = true);
    try {
      final res = await _api.post(ApiConstants.settingsWhatsAppMetaSync);
      if (res.success) {
        _showWaSnack(res.message ?? 'WhatsApp status refreshed!');
        await _loadSettings();
      } else {
        _showWaSnack(res.error ?? 'Failed to refresh status', isError: true);
      }
    } finally {
      if (mounted) setState(() => _waBusy = false);
    }
  }

  Future<void> _syncUtilityTemplate() async {
    setState(() => _waBusy = true);
    try {
      final res = await _api.post(ApiConstants.settingsWhatsAppMetaTemplate);
      if (res.success) {
        _showWaSnack(res.message ?? 'Utility template synced!');
        await _loadSettings();
      } else {
        _showWaSnack(res.error ?? 'Failed to sync utility template', isError: true);
      }
    } finally {
      if (mounted) setState(() => _waBusy = false);
    }
  }

  Future<void> _disconnectWhatsApp() async {
    final confirm = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('Disconnect WhatsApp?'),
        content: const Text(
          'This disconnects your WhatsApp Business Account from DoodhBee and reverts bill sharing to Browser Click-to-Chat.',
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('Cancel')),
          ElevatedButton(
            style: ElevatedButton.styleFrom(backgroundColor: Colors.red, foregroundColor: Colors.white),
            onPressed: () => Navigator.pop(ctx, true),
            child: const Text('Disconnect'),
          ),
        ],
      ),
    );
    if (confirm != true || !mounted) return;

    setState(() => _waBusy = true);
    try {
      final res = await _api.post(ApiConstants.settingsWhatsAppMetaDisconnect);
      if (res.success) {
        _showWaSnack(res.message ?? 'WhatsApp Business Account disconnected.');
        await _loadSettings();
      } else {
        _showWaSnack(res.error ?? 'Failed to disconnect', isError: true);
      }
    } finally {
      if (mounted) setState(() => _waBusy = false);
    }
  }

  Future<void> _sendTestWhatsApp() async {
    final phone = _waTestPhoneCtrl.text.trim();
    if (phone.isEmpty) {
      _showWaSnack('Enter a recipient phone number first.', isError: true);
      return;
    }

    setState(() => _waBusy = true);
    try {
      final res = await _api.post(ApiConstants.settingsWhatsAppTest, data: {
        'phone': phone,
      });
      if (res.success) {
        _showWaSnack(res.message ?? 'Test WhatsApp message sent!');
      } else {
        _showWaSnack(res.error ?? 'Failed to send test message', isError: true);
      }
    } finally {
      if (mounted) setState(() => _waBusy = false);
    }
  }

  Color _qualityBadgeBg(String? rating) {
    switch (rating) {
      case 'GREEN':
        return const Color(0xFFDCFCE7);
      case 'YELLOW':
        return const Color(0xFFFEF3C7);
      case 'RED':
        return const Color(0xFFFEE2E2);
      default:
        return const Color(0xFFF1F5F9);
    }
  }

  Color _qualityBadgeFg(String? rating) {
    switch (rating) {
      case 'GREEN':
        return const Color(0xFF166534);
      case 'YELLOW':
        return const Color(0xFF92400E);
      case 'RED':
        return const Color(0xFF991B1B);
      default:
        return const Color(0xFF475569);
    }
  }

  Widget _buildWhatsAppTab() {
    return SingleChildScrollView(
      padding: const EdgeInsets.all(20),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          const Text(
            'WhatsApp Sending Method',
            style: TextStyle(fontSize: 13, fontWeight: FontWeight.bold, color: Color(0xFF334155)),
          ),
          const SizedBox(height: 8),
          Card(
            child: RadioGroup<String>(
              groupValue: _waProvider,
              onChanged: (val) {
                if (_waBusy) return;
                setState(() => _waProvider = val ?? _waProvider);
              },
              child: const Column(
                children: [
                  RadioListTile<String>(
                    value: 'meta_cloud',
                    title: Text('Meta Cloud API (Automated PDF & Templates)', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14)),
                    subtitle: Text('Connect your own WhatsApp Business Account via Meta Embedded Signup (zero DoodhBee fee).', style: TextStyle(fontSize: 12)),
                  ),
                  Divider(height: 1),
                  RadioListTile<String>(
                    value: 'browser',
                    title: Text('WhatsApp Click-to-Chat / Manual', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14)),
                    subtitle: Text('Opens WhatsApp app with pre-filled invoice message & PDF link. No API required.', style: TextStyle(fontSize: 12)),
                  ),
                ],
              ),
            ),
          ),
          if (_waProvider == 'meta_cloud') ...[
            const SizedBox(height: 16),
            if (_waSettings.isConnected)
              Container(
                padding: const EdgeInsets.all(16),
                decoration: BoxDecoration(
                  color: const Color(0xFFECFDF5),
                  borderRadius: BorderRadius.circular(16),
                  border: Border.all(color: const Color(0xFFA7F3D0)),
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Wrap(
                      spacing: 8,
                      runSpacing: 6,
                      crossAxisAlignment: WrapCrossAlignment.center,
                      children: [
                        Container(
                          padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                          decoration: BoxDecoration(
                            color: const Color(0xFF059669),
                            borderRadius: BorderRadius.circular(20),
                          ),
                          child: const Text('✓ Connected', style: TextStyle(color: Colors.white, fontWeight: FontWeight.bold, fontSize: 11)),
                        ),
                        Text(
                          _waSettings.isEmbeddedSignup ? 'Meta Embedded Signup' : 'Manual Cloud API',
                          style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w700, color: Color(0xFF065F46)),
                        ),
                        if (_waSettings.qualityRating != null)
                          Container(
                            padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
                            decoration: BoxDecoration(
                              color: _qualityBadgeBg(_waSettings.qualityRating),
                              borderRadius: BorderRadius.circular(12),
                            ),
                            child: Text(
                              'Quality: ${_waSettings.qualityRating}',
                              style: TextStyle(fontSize: 11, fontWeight: FontWeight.bold, color: _qualityBadgeFg(_waSettings.qualityRating)),
                            ),
                          ),
                      ],
                    ),
                    const SizedBox(height: 10),
                    Text(
                      _waSettings.verifiedName ?? (_businessNameCtrl.text.isNotEmpty ? _businessNameCtrl.text : 'Connected Dairy'),
                      style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w900),
                    ),
                    if (_waSettings.displayPhone != null) ...[
                      const SizedBox(height: 2),
                      Text(_waSettings.displayPhone!, style: const TextStyle(fontFamily: 'monospace', fontWeight: FontWeight.bold, color: Color(0xFF065F46))),
                    ],
                    const SizedBox(height: 6),
                    if (_waSettings.wabaId != null)
                      Text('WABA ID: ${_waSettings.wabaId}', style: const TextStyle(fontSize: 11, fontFamily: 'monospace', color: Color(0xFF475569))),
                    if (_waSettings.phoneNumberId != null)
                      Text('Phone ID: ${_waSettings.phoneNumberId}', style: const TextStyle(fontSize: 11, fontFamily: 'monospace', color: Color(0xFF475569))),
                    if (_waSettings.templateName != null)
                      Text(
                        'Template: ${_waSettings.templateName}${_waSettings.templateStatus != null ? ' (${_waSettings.templateStatus})' : ''}',
                        style: const TextStyle(fontSize: 11, fontFamily: 'monospace', color: Color(0xFF475569)),
                      ),
                    const SizedBox(height: 12),
                    Wrap(
                      spacing: 8,
                      runSpacing: 8,
                      children: [
                        OutlinedButton.icon(
                          onPressed: _waBusy ? null : _syncWhatsAppStatus,
                          icon: const Icon(Icons.refresh, size: 16),
                          label: const Text('Refresh Status', style: TextStyle(fontSize: 12)),
                        ),
                        if (_waSettings.wabaId != null)
                          OutlinedButton.icon(
                            onPressed: _waBusy ? null : _syncUtilityTemplate,
                            icon: const Icon(Icons.article_outlined, size: 16),
                            label: const Text('Sync Template', style: TextStyle(fontSize: 12)),
                          ),
                        OutlinedButton.icon(
                          onPressed: _waBusy ? null : _disconnectWhatsApp,
                          style: OutlinedButton.styleFrom(foregroundColor: Colors.red),
                          icon: const Icon(Icons.link_off, size: 16),
                          label: const Text('Disconnect', style: TextStyle(fontSize: 12)),
                        ),
                      ],
                    ),
                    const Divider(height: 24),
                    Row(
                      children: [
                        Expanded(
                          child: TextField(
                            controller: _waTestPhoneCtrl,
                            keyboardType: TextInputType.phone,
                            decoration: const InputDecoration(
                              labelText: 'Test Phone Number',
                              hintText: '9876543210',
                              isDense: true,
                              filled: true,
                              fillColor: Colors.white,
                              border: OutlineInputBorder(),
                            ),
                          ),
                        ),
                        const SizedBox(width: 8),
                        ElevatedButton.icon(
                          onPressed: _waBusy ? null : _sendTestWhatsApp,
                          style: ElevatedButton.styleFrom(
                            backgroundColor: const Color(0xFF059669),
                            foregroundColor: Colors.white,
                            padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 14),
                          ),
                          icon: const Icon(Icons.send, size: 16),
                          label: const Text('Test', style: TextStyle(fontSize: 12, fontWeight: FontWeight.bold)),
                        ),
                      ],
                    ),
                  ],
                ),
              )
            else
              Container(
                padding: const EdgeInsets.all(16),
                decoration: BoxDecoration(
                  color: const Color(0xFFF8FAFC),
                  borderRadius: BorderRadius.circular(16),
                  border: Border.all(color: const Color(0xFFE2E8F0)),
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    const Text(
                      'Connect Your WhatsApp Business Account',
                      style: TextStyle(fontSize: 15, fontWeight: FontWeight.w900),
                    ),
                    const SizedBox(height: 6),
                    const Text(
                      'Sign in with Facebook, pick or create your WABA & phone number, and verify via OTP. Your dairy owns its WABA and pays Meta directly (zero markup from DoodhBee).',
                      style: TextStyle(fontSize: 12, color: Color(0xFF475569)),
                    ),
                    const SizedBox(height: 14),
                    if (_metaConfig.enabled)
                      ElevatedButton.icon(
                        onPressed: _waBusy ? null : _launchEmbeddedSignup,
                        style: ElevatedButton.styleFrom(
                          backgroundColor: const Color(0xFF1877F2),
                          foregroundColor: Colors.white,
                          padding: const EdgeInsets.symmetric(vertical: 14),
                        ),
                        icon: const Icon(Icons.link),
                        label: Text(
                          _waBusy ? 'Connecting...' : 'Connect WhatsApp Business Account',
                          style: const TextStyle(fontWeight: FontWeight.bold),
                        ),
                      )
                    else
                      Container(
                        padding: const EdgeInsets.all(12),
                        decoration: BoxDecoration(
                          color: const Color(0xFFFFFBEB),
                          borderRadius: BorderRadius.circular(12),
                          border: Border.all(color: const Color(0xFFFDE68A)),
                        ),
                        child: const Text(
                          'Meta App is not yet configured on the server. Use Manual Credentials below or contact support.',
                          style: TextStyle(fontSize: 12, color: Color(0xFF92400E)),
                        ),
                      ),
                  ],
                ),
              ),
            const SizedBox(height: 16),
            Card(
              child: ExpansionTile(
                title: const Text('Manual Credentials & Utility Template (Advanced)', style: TextStyle(fontSize: 13, fontWeight: FontWeight.bold)),
                childrenPadding: const EdgeInsets.fromLTRB(16, 4, 16, 16),
                children: [
                  TextField(
                    controller: _waPhoneIdCtrl,
                    decoration: const InputDecoration(
                      labelText: 'WhatsApp Phone Number ID',
                      hintText: 'e.g. 104928374928374',
                      border: OutlineInputBorder(),
                    ),
                  ),
                  const SizedBox(height: 12),
                  TextField(
                    controller: _waTokenCtrl,
                    obscureText: true,
                    decoration: InputDecoration(
                      labelText: 'Meta WhatsApp API Token',
                      hintText: _waSettings.hasToken
                          ? 'Saved (${_waSettings.tokenPreview ?? '••••••••'}) — leave blank to keep'
                          : 'EAAG...',
                      helperText: _waSettings.hasToken
                          ? 'Encrypted at rest on server. Leave blank to preserve existing token.'
                          : 'Stored encrypted with AES-256-GCM on server.',
                      border: const OutlineInputBorder(),
                    ),
                  ),
                  const SizedBox(height: 12),
                  TextField(
                    controller: _waTemplateNameCtrl,
                    decoration: const InputDecoration(
                      labelText: 'Invoice Utility Template Name',
                      hintText: 'doodhbee_monthly_bill',
                      border: OutlineInputBorder(),
                    ),
                  ),
                  const SizedBox(height: 12),
                  Row(
                    children: [
                      Expanded(
                        child: TextField(
                          controller: _waTemplateLangCtrl,
                          decoration: const InputDecoration(
                            labelText: 'Language',
                            hintText: 'en',
                            border: OutlineInputBorder(),
                          ),
                        ),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        flex: 2,
                        child: DropdownButtonFormField<String>(
                          key: ValueKey(_waTemplateHeaderType),
                          initialValue: _waTemplateHeaderType,
                          decoration: const InputDecoration(
                            labelText: 'Template Header',
                            border: OutlineInputBorder(),
                          ),
                          items: const [
                            DropdownMenuItem(value: 'document', child: Text('PDF Document')),
                            DropdownMenuItem(value: 'text', child: Text('Text + PDF Link')),
                            DropdownMenuItem(value: 'none', child: Text('No Header')),
                          ],
                          onChanged: (val) => setState(() => _waTemplateHeaderType = val ?? 'document'),
                        ),
                      ),
                    ],
                  ),
                ],
              ),
            ),
          ],
          const SizedBox(height: 20),
          ElevatedButton.icon(
            onPressed: _waBusy ? null : _saveWhatsAppSettings,
            icon: const Icon(Icons.save),
            label: Text(_waBusy ? 'Saving...' : 'Save WhatsApp Settings'),
            style: ElevatedButton.styleFrom(
              backgroundColor: const Color(0xFF059669),
              foregroundColor: Colors.white,
              padding: const EdgeInsets.symmetric(vertical: 14),
            ),
          ),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('⚙️ Dairy & Tax Settings'),
        actions: [
          IconButton(
            icon: const Icon(Icons.privacy_tip_outlined),
            tooltip: 'Privacy Policy',
            onPressed: () => openPrivacyPolicy(context),
          ),
        ],
        bottom: TabBar(
          controller: _tabController,
          labelColor: Colors.white,
          unselectedLabelColor: Colors.white70,
          indicatorColor: Colors.white,
          indicatorWeight: 3,
          dividerColor: Colors.white24,
          labelStyle: const TextStyle(fontSize: 12, fontWeight: FontWeight.bold),
          unselectedLabelStyle: const TextStyle(fontSize: 12, fontWeight: FontWeight.w500),
          tabs: const [
            Tab(icon: Icon(Icons.storefront_outlined), text: 'Profile'),
            Tab(icon: Icon(Icons.receipt_outlined), text: 'GST / Tax'),
            Tab(icon: Icon(Icons.qr_code_2), text: 'UPI'),
            Tab(icon: Icon(Icons.chat_outlined), text: 'WhatsApp'),
          ],
        ),
      ),
      body: _isLoading
          ? const Center(child: CircularProgressIndicator())
          : _errorMessage != null
              ? Center(
                  child: Column(
                    mainAxisAlignment: MainAxisAlignment.center,
                    children: [
                      Text(_errorMessage!, style: const TextStyle(color: Colors.red)),
                      const SizedBox(height: 12),
                      ElevatedButton(onPressed: _loadSettings, child: const Text('Retry')),
                    ],
                  ),
                )
              : TabBarView(
                  controller: _tabController,
                  children: [
                    // Tab 1: Profile
                    SingleChildScrollView(
                      padding: const EdgeInsets.all(20),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          TextField(
                            controller: _businessNameCtrl,
                            decoration: const InputDecoration(labelText: 'Dairy / Farm Name *', border: OutlineInputBorder()),
                          ),
                          const SizedBox(height: 16),
                          TextField(
                            controller: _ownerNameCtrl,
                            decoration: const InputDecoration(labelText: 'Owner / Contact Person *', border: OutlineInputBorder()),
                          ),
                          const SizedBox(height: 16),
                          TextField(
                            controller: _phoneCtrl,
                            keyboardType: TextInputType.phone,
                            decoration: const InputDecoration(labelText: 'Phone Number *', border: OutlineInputBorder()),
                          ),
                          const SizedBox(height: 16),
                          TextField(
                            controller: _emailCtrl,
                            keyboardType: TextInputType.emailAddress,
                            decoration: const InputDecoration(labelText: 'Email Address *', border: OutlineInputBorder()),
                          ),
                          const SizedBox(height: 16),
                          TextField(
                            controller: _invoiceFooterCtrl,
                            maxLines: 2,
                            decoration: const InputDecoration(
                              labelText: 'Invoice Footer Note',
                              hintText: 'e.g. Pure milk fresh from farm. Thank you for your support!',
                              border: OutlineInputBorder(),
                            ),
                          ),
                          const SizedBox(height: 24),
                          ElevatedButton.icon(
                            onPressed: _saveProfile,
                            icon: const Icon(Icons.save),
                            label: const Text('Save Profile Details'),
                            style: ElevatedButton.styleFrom(
                              backgroundColor: const Color(0xFF0284C7),
                              foregroundColor: Colors.white,
                              padding: const EdgeInsets.symmetric(vertical: 14),
                            ),
                          ),
                          const SizedBox(height: 28),
                          const Divider(),
                          const SizedBox(height: 16),
                          const Text(
                            '🔐 Change Password',
                            style: TextStyle(fontSize: 16, fontWeight: FontWeight.w900, color: Color(0xFF0F172A)),
                          ),
                          const SizedBox(height: 4),
                          const Text(
                            'Update your account password (minimum 6 characters).',
                            style: TextStyle(fontSize: 12, color: Color(0xFF64748B)),
                          ),
                          const SizedBox(height: 14),
                          TextField(
                            controller: _currentPasswordCtrl,
                            obscureText: _obscureCurrentPass,
                            decoration: InputDecoration(
                              labelText: 'Current Password *',
                              border: const OutlineInputBorder(),
                              suffixIcon: IconButton(
                                icon: Icon(_obscureCurrentPass ? Icons.visibility_off : Icons.visibility),
                                onPressed: () => setState(() => _obscureCurrentPass = !_obscureCurrentPass),
                              ),
                            ),
                          ),
                          const SizedBox(height: 12),
                          TextField(
                            controller: _newPasswordCtrl,
                            obscureText: _obscureNewPass,
                            decoration: InputDecoration(
                              labelText: 'New Password (min 6 chars) *',
                              border: const OutlineInputBorder(),
                              suffixIcon: IconButton(
                                icon: Icon(_obscureNewPass ? Icons.visibility_off : Icons.visibility),
                                onPressed: () => setState(() => _obscureNewPass = !_obscureNewPass),
                              ),
                            ),
                          ),
                          const SizedBox(height: 12),
                          TextField(
                            controller: _confirmPasswordCtrl,
                            obscureText: _obscureConfirmPass,
                            decoration: InputDecoration(
                              labelText: 'Confirm New Password *',
                              border: const OutlineInputBorder(),
                              suffixIcon: IconButton(
                                icon: Icon(_obscureConfirmPass ? Icons.visibility_off : Icons.visibility),
                                onPressed: () => setState(() => _obscureConfirmPass = !_obscureConfirmPass),
                              ),
                            ),
                          ),
                          const SizedBox(height: 16),
                          ElevatedButton.icon(
                            onPressed: _changingPassword ? null : _changePassword,
                            icon: _changingPassword
                                ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(color: Colors.white, strokeWidth: 2))
                                : const Icon(Icons.lock_reset),
                            label: Text(_changingPassword ? 'Updating...' : 'Update Password'),
                            style: ElevatedButton.styleFrom(
                              backgroundColor: const Color(0xFF0F172A),
                              foregroundColor: Colors.white,
                              padding: const EdgeInsets.symmetric(vertical: 14),
                            ),
                          ),
                        ],
                      ),
                    ),

                    // Tab 2: Taxes
                    SingleChildScrollView(
                      padding: const EdgeInsets.all(20),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          Card(
                            child: SwitchListTile(
                              title: const Text('Enable GST / Tax on Invoices', style: TextStyle(fontWeight: FontWeight.bold)),
                              subtitle: const Text('Calculate tax automatically on milk & surcharges'),
                              value: _taxEnabled,
                              onChanged: (val) => setState(() => _taxEnabled = val),
                            ),
                          ),
                          const SizedBox(height: 16),
                          TextField(
                            controller: _taxLabelCtrl,
                            decoration: const InputDecoration(labelText: 'Tax Label', hintText: 'GST or VAT', border: OutlineInputBorder()),
                          ),
                          const SizedBox(height: 16),
                          TextField(
                            controller: _taxPercentageCtrl,
                            keyboardType: const TextInputType.numberWithOptions(decimal: true),
                            decoration: const InputDecoration(labelText: 'Tax Percentage (%)', hintText: '5.0', border: OutlineInputBorder()),
                          ),
                          const SizedBox(height: 16),
                          TextField(
                            controller: _taxNumberCtrl,
                            decoration: const InputDecoration(labelText: 'GSTIN / Tax Registration No.', hintText: '27AAAAA0000A1Z5', border: OutlineInputBorder()),
                          ),
                          const SizedBox(height: 24),
                          ElevatedButton.icon(
                            onPressed: _saveTaxes,
                            icon: const Icon(Icons.save),
                            label: const Text('Save Tax Configuration'),
                            style: ElevatedButton.styleFrom(
                              backgroundColor: const Color(0xFF0284C7),
                              foregroundColor: Colors.white,
                              padding: const EdgeInsets.symmetric(vertical: 14),
                            ),
                          ),
                        ],
                      ),
                    ),

                    // Tab 3: UPI
                    SingleChildScrollView(
                      padding: const EdgeInsets.all(20),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          const Card(
                            color: Color(0xFFEFF6FF),
                            child: Padding(
                              padding: EdgeInsets.all(16),
                              child: Row(
                                children: [
                                  Icon(Icons.qr_code_2, color: Color(0xFF1E40AF), size: 36),
                                  SizedBox(width: 14),
                                  Expanded(
                                    child: Column(
                                      crossAxisAlignment: CrossAxisAlignment.start,
                                      children: [
                                        Text('Automated UPI Collections', style: TextStyle(fontWeight: FontWeight.bold, color: Color(0xFF1E40AF))),
                                        SizedBox(height: 4),
                                        Text(
                                          'Setting your Virtual Payment Address (VPA) enables dynamic QR codes directly on invoices & WhatsApp bills.',
                                          style: TextStyle(fontSize: 12, color: Color(0xFF1E40AF)),
                                        ),
                                      ],
                                    ),
                                  ),
                                ],
                              ),
                            ),
                          ),
                          const SizedBox(height: 20),
                          TextField(
                            controller: _upiIdCtrl,
                            decoration: const InputDecoration(
                              labelText: 'UPI ID / VPA *',
                              hintText: 'e.g. krushnadairy@oksbi or 9822000001@paytm',
                              border: OutlineInputBorder(),
                            ),
                          ),
                          const SizedBox(height: 24),
                          ElevatedButton.icon(
                            onPressed: _saveUpi,
                            icon: const Icon(Icons.save),
                            label: const Text('Save UPI ID'),
                            style: ElevatedButton.styleFrom(
                              backgroundColor: const Color(0xFF0284C7),
                              foregroundColor: Colors.white,
                              padding: const EdgeInsets.symmetric(vertical: 14),
                            ),
                          ),
                        ],
                      ),
                    ),

                    // Tab 4: WhatsApp & Meta Embedded Signup
                    _buildWhatsAppTab(),
                  ],
                ),
    );
  }
}
