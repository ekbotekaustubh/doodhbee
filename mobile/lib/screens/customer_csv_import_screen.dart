import 'dart:io';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:path/path.dart' as p;
import 'package:path_provider/path_provider.dart';
import '../core/api/api_client.dart';
import '../core/constants/api_constants.dart';
import '../core/utils/json_parsers.dart';
import 'subscription_screen.dart';

class CustomerCsvImportScreen extends StatefulWidget {
  final Map<String, dynamic>? initialQuota;

  const CustomerCsvImportScreen({super.key, this.initialQuota});

  @override
  State<CustomerCsvImportScreen> createState() => _CustomerCsvImportScreenState();
}

class _CustomerCsvImportScreenState extends State<CustomerCsvImportScreen> {
  final ApiClient _api = ApiClient();
  final TextEditingController _csvController = TextEditingController();

  Map<String, dynamic>? _quota;
  List<String> _columns = const [
    'Name',
    'Phone',
    'Address',
    'Route',
    'Cow Qty (L)',
    'Cow Rate',
    'Cow Shift',
    'Buffalo Qty (L)',
    'Buffalo Rate',
    'Buffalo Shift',
    'Pending Balance',
    'Pending Balance Note',
    'Status',
  ];
  String _sampleCsv = '';
  bool _updateExisting = true;
  bool _isLoadingMeta = true;
  bool _isImporting = false;
  bool _hasImportedChanges = false;
  String? _errorMessage;
  String? _successMessage;
  List<String> _skipReasons = [];

  @override
  void initState() {
    super.initState();
    _quota = widget.initialQuota != null ? Map<String, dynamic>.from(widget.initialQuota!) : null;
    _loadSampleAndQuota();
  }

  @override
  void dispose() {
    _csvController.dispose();
    super.dispose();
  }

  Future<void> _loadSampleAndQuota() async {
    setState(() => _isLoadingMeta = true);
    try {
      final res = await _api.get(ApiConstants.customerSampleCsv);
      if (!mounted) return;
      if (res.success && res.data is Map) {
        final data = Map<String, dynamic>.from(res.data as Map);
        final cols = (data['columns'] is List)
            ? (data['columns'] as List).map((e) => e.toString()).toList()
            : _columns;
        setState(() {
          _columns = cols;
          _sampleCsv = data['csv']?.toString() ?? '';
          if (data['quota'] is Map) {
            _quota = Map<String, dynamic>.from(data['quota'] as Map);
          }
        });
      }
    } catch (_) {
    } finally {
      if (mounted) {
        setState(() => _isLoadingMeta = false);
      }
    }
  }

  Future<void> _openUpgradeScreen() async {
    await Navigator.push(
      context,
      MaterialPageRoute(builder: (_) => const SubscriptionScreen()),
    );
    await _loadSampleAndQuota();
  }

  Future<void> _copySampleCsv() async {
    if (_sampleCsv.isEmpty) return;
    await Clipboard.setData(ClipboardData(text: _sampleCsv));
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      const SnackBar(content: Text('Sample CSV copied to clipboard')),
    );
  }

  Future<void> _saveCsvToAppDocs(String filename, String content) async {
    try {
      final dir = await getApplicationDocumentsDirectory();
      final file = File(p.join(dir.path, filename));
      await file.writeAsString(content);
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text('Saved to ${file.path}')),
      );
    } catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text('Failed to save file: $e')),
      );
    }
  }

  Future<void> _exportCustomersCsv() async {
    final res = await _api.get(ApiConstants.customerExportCsv);
    if (!mounted) return;
    if (res.success && res.data is Map) {
      final data = Map<String, dynamic>.from(res.data as Map);
      final csv = data['csv']?.toString() ?? '';
      final filename = data['filename']?.toString() ?? 'customers_export.csv';
      await Clipboard.setData(ClipboardData(text: csv));
      await _saveCsvToAppDocs(filename, csv);
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text('Exported $filename & copied to clipboard')),
      );
    } else {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(res.error ?? 'Failed to export customers')),
      );
    }
  }

  Future<void> _pasteFromClipboard() async {
    final clip = await Clipboard.getData('text/plain');
    final text = clip?.text ?? '';
    if (text.trim().isEmpty) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Clipboard is empty')),
      );
      return;
    }
    setState(() {
      _csvController.text = text;
    });
  }

  Future<void> _loadSavedCsvFile() async {
    try {
      final dir = await getApplicationDocumentsDirectory();
      final files = dir
          .listSync()
          .whereType<File>()
          .where((f) => f.path.toLowerCase().endsWith('.csv'))
          .toList();

      if (!mounted) return;
      if (files.isEmpty) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('No saved .csv files found in app documents')),
        );
        return;
      }

      final selected = await showModalBottomSheet<File>(
        context: context,
        builder: (ctx) => SafeArea(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const ListTile(
                title: Text('Select Saved CSV File', style: TextStyle(fontWeight: FontWeight.bold)),
              ),
              ...files.map((f) => ListTile(
                    leading: const Icon(Icons.description_outlined),
                    title: Text(p.basename(f.path)),
                    onTap: () => Navigator.pop(ctx, f),
                  )),
            ],
          ),
        ),
      );

      if (selected != null) {
        final content = await selected.readAsString();
        if (mounted) {
          setState(() => _csvController.text = content);
        }
      }
    } catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text('Unable to read saved files: $e')),
      );
    }
  }

  Future<void> _runImport() async {
    final csvText = _csvController.text.trim();
    if (csvText.isEmpty) {
      setState(() {
        _errorMessage = 'Please paste CSV content or load a saved CSV file.';
        _successMessage = null;
      });
      return;
    }

    setState(() {
      _isImporting = true;
      _errorMessage = null;
      _successMessage = null;
      _skipReasons = [];
    });

    final res = await _api.post(ApiConstants.customerImportCsv, data: {
      'csv_content': csvText,
      'update_existing': _updateExisting,
    });

    if (!mounted) return;
    setState(() => _isImporting = false);

    if (res.success && res.data is Map) {
      final data = Map<String, dynamic>.from(res.data as Map);
      final created = parseInt(data['created']);
      final updated = parseInt(data['updated']);
      final skipped = parseInt(data['skipped']);
      final reasons = (data['skip_reasons'] is List)
          ? (data['skip_reasons'] as List).map((e) => e.toString()).toList()
          : <String>[];

      setState(() {
        _hasImportedChanges = _hasImportedChanges || created > 0 || updated > 0;
        _quota = data['quota'] is Map ? Map<String, dynamic>.from(data['quota'] as Map) : _quota;
        _skipReasons = reasons;
        _successMessage =
            'Import completed: $created created, $updated updated${skipped > 0 ? ' ($skipped skipped)' : ''}.';
      });
      return;
    }

    if (res.statusCode == 403) {
      final msg = res.error ?? 'Customer quota exceeded for your current subscription plan.';
      setState(() => _errorMessage = msg);
      showDialog(
        context: context,
        builder: (ctx) => AlertDialog(
          title: const Text('⚡ Subscription Quota Reached'),
          content: Text(msg),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(ctx),
              child: const Text('Close'),
            ),
            ElevatedButton(
              onPressed: () {
                Navigator.pop(ctx);
                _openUpgradeScreen();
              },
              child: const Text('Upgrade Plan'),
            ),
          ],
        ),
      );
      return;
    }

    setState(() {
      _errorMessage = res.error ?? 'Failed to import CSV.';
    });
  }

  @override
  Widget build(BuildContext context) {
    final activeCount = parseInt(_quota?['active_customers']);
    final maxAllowed = parseInt(_quota?['max_allowed'], 5);
    final remainingSlots = parseInt(_quota?['remaining_slots'], (maxAllowed - activeCount).clamp(0, maxAllowed));
    final planName = _quota?['plan_name']?.toString() ?? 'Free';
    final isExpired = parseBool(_quota?['is_expired']);

    return PopScope(
      canPop: false,
      onPopInvokedWithResult: (didPop, _) {
        if (!didPop) {
          Navigator.pop(context, _hasImportedChanges);
        }
      },
      child: Scaffold(
        appBar: AppBar(
          title: const Text('📥 Import / Export CSV'),
          leading: IconButton(
            icon: const Icon(Icons.arrow_back),
            onPressed: () => Navigator.pop(context, _hasImportedChanges),
          ),
        ),
        body: _isLoadingMeta
            ? const Center(child: CircularProgressIndicator())
            : SingleChildScrollView(
                padding: const EdgeInsets.all(16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    // Subscription & Quota Banner
                    Container(
                      padding: const EdgeInsets.all(12),
                      decoration: BoxDecoration(
                        color: (isExpired || remainingSlots <= 0)
                            ? const Color(0xFFFEF2F2)
                            : const Color(0xFFEFF6FF),
                        borderRadius: BorderRadius.circular(12),
                        border: Border.all(
                          color: (isExpired || remainingSlots <= 0)
                              ? const Color(0xFFFCA5A5)
                              : const Color(0xFFBFDBFE),
                        ),
                      ),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Row(
                            mainAxisAlignment: MainAxisAlignment.spaceBetween,
                            children: [
                              Expanded(
                                child: Text(
                                  isExpired
                                      ? '⚠️ Subscription Expired ($planName)'
                                      : 'Plan: $planName • $activeCount / $maxAllowed Active ($remainingSlots left)',
                                  style: TextStyle(
                                    fontWeight: FontWeight.bold,
                                    fontSize: 13,
                                    color: (isExpired || remainingSlots <= 0)
                                        ? const Color(0xFF991B1B)
                                        : const Color(0xFF1E40AF),
                                  ),
                                ),
                              ),
                              TextButton(
                                onPressed: _openUpgradeScreen,
                                child: Text(isExpired ? 'Renew ⚡' : 'Upgrade ⚡'),
                              ),
                            ],
                          ),
                          if (isExpired || remainingSlots <= 0)
                            const Text(
                              'New active customers cannot be added until you upgrade/renew. You can still update existing customers or import inactive records.',
                              style: TextStyle(fontSize: 11, color: Color(0xFF7F1D1D)),
                            ),
                        ],
                      ),
                    ),
                    const SizedBox(height: 14),

                    // Supported Columns & Sample Actions
                    Card(
                      child: Padding(
                        padding: const EdgeInsets.all(12),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            const Text(
                              'Sample Template & Customer Form Columns',
                              style: TextStyle(fontWeight: FontWeight.bold, fontSize: 13),
                            ),
                            const SizedBox(height: 6),
                            Text(
                              _columns.join(', '),
                              style: const TextStyle(fontFamily: 'monospace', fontSize: 11, color: Color(0xFF475569)),
                            ),
                            const SizedBox(height: 10),
                            Wrap(
                              spacing: 8,
                              runSpacing: 8,
                              children: [
                                OutlinedButton.icon(
                                  onPressed: _copySampleCsv,
                                  icon: const Icon(Icons.copy, size: 16),
                                  label: const Text('Copy Sample'),
                                ),
                                OutlinedButton.icon(
                                  onPressed: _sampleCsv.isEmpty
                                      ? null
                                      : () => setState(() => _csvController.text = _sampleCsv),
                                  icon: const Icon(Icons.playlist_add, size: 16),
                                  label: const Text('Fill Sample'),
                                ),
                                OutlinedButton.icon(
                                  onPressed: _sampleCsv.isEmpty
                                      ? null
                                      : () => _saveCsvToAppDocs('sample_customers.csv', _sampleCsv),
                                  icon: const Icon(Icons.download, size: 16),
                                  label: const Text('Save Sample'),
                                ),
                                OutlinedButton.icon(
                                  onPressed: _exportCustomersCsv,
                                  icon: const Icon(Icons.upload_file, size: 16),
                                  label: const Text('Export Customers'),
                                ),
                              ],
                            ),
                          ],
                        ),
                      ),
                    ),
                    const SizedBox(height: 12),

                    // CSV Editor Controls
                    Row(
                      children: [
                        Expanded(
                          child: OutlinedButton.icon(
                            onPressed: _pasteFromClipboard,
                            icon: const Icon(Icons.paste, size: 16),
                            label: const Text('Paste Clipboard'),
                          ),
                        ),
                        const SizedBox(width: 8),
                        Expanded(
                          child: OutlinedButton.icon(
                            onPressed: _loadSavedCsvFile,
                            icon: const Icon(Icons.folder_open, size: 16),
                            label: const Text('Load Saved CSV'),
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 10),

                    TextField(
                      controller: _csvController,
                      maxLines: 8,
                      style: const TextStyle(fontFamily: 'monospace', fontSize: 11),
                      decoration: const InputDecoration(
                        labelText: 'CSV Content',
                        hintText: 'Paste CSV rows with header here...',
                        alignLabelWithHint: true,
                        border: OutlineInputBorder(),
                      ),
                    ),
                    const SizedBox(height: 8),

                    CheckboxListTile(
                      contentPadding: EdgeInsets.zero,
                      value: _updateExisting,
                      onChanged: (val) => setState(() => _updateExisting = val ?? true),
                      title: const Text(
                        'Update existing customers (matching phone)',
                        style: TextStyle(fontSize: 13, fontWeight: FontWeight.w600),
                      ),
                    ),

                    if (_errorMessage != null) ...[
                      Container(
                        padding: const EdgeInsets.all(12),
                        decoration: BoxDecoration(
                          color: const Color(0xFFFEE2E2),
                          borderRadius: BorderRadius.circular(10),
                          border: Border.all(color: const Color(0xFFFCA5A5)),
                        ),
                        child: Text(
                          _errorMessage!,
                          style: const TextStyle(color: Color(0xFF991B1B), fontWeight: FontWeight.bold, fontSize: 12),
                        ),
                      ),
                      const SizedBox(height: 10),
                    ],

                    if (_successMessage != null) ...[
                      Container(
                        padding: const EdgeInsets.all(12),
                        decoration: BoxDecoration(
                          color: const Color(0xFFECFDF5),
                          borderRadius: BorderRadius.circular(10),
                          border: Border.all(color: const Color(0xFF6EE7B7)),
                        ),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              _successMessage!,
                              style: const TextStyle(color: Color(0xFF065F46), fontWeight: FontWeight.bold, fontSize: 12),
                            ),
                            if (_skipReasons.isNotEmpty) ...[
                              const SizedBox(height: 6),
                              ..._skipReasons.take(5).map((r) => Text(
                                    '• $r',
                                    style: const TextStyle(color: Color(0xFF92400E), fontSize: 11),
                                  )),
                            ],
                          ],
                        ),
                      ),
                      const SizedBox(height: 10),
                    ],

                    ElevatedButton.icon(
                      onPressed: _isImporting ? null : _runImport,
                      icon: _isImporting
                          ? const SizedBox(
                              width: 18,
                              height: 18,
                              child: CircularProgressIndicator(color: Colors.white, strokeWidth: 2),
                            )
                          : const Icon(Icons.cloud_upload_outlined, color: Colors.white),
                      label: Text(
                        _isImporting ? 'Importing...' : 'Import Customers from CSV',
                        style: const TextStyle(fontWeight: FontWeight.bold, color: Colors.white),
                      ),
                      style: ElevatedButton.styleFrom(
                        backgroundColor: const Color(0xFF0284C7),
                        padding: const EdgeInsets.symmetric(vertical: 14),
                      ),
                    ),
                  ],
                ),
              ),
      ),
    );
  }
}
