import 'package:flutter/material.dart';
import 'package:qr_flutter/qr_flutter.dart';
import 'package:url_launcher/url_launcher.dart';
import '../core/api/api_client.dart';
import '../core/constants/api_constants.dart';
import '../core/utils/json_parsers.dart';
import 'thermal_receipt_screen.dart';

class InvoiceDetailScreen extends StatefulWidget {
  final int invoiceId;
  const InvoiceDetailScreen({super.key, required this.invoiceId});

  @override
  State<InvoiceDetailScreen> createState() => _InvoiceDetailScreenState();
}

class _InvoiceDetailScreenState extends State<InvoiceDetailScreen> {
  final ApiClient _api = ApiClient();

  Map<String, dynamic>? _invoice;
  Map<String, dynamic>? _summary;
  List<dynamic> _payments = [];
  Map<String, dynamic>? _settings;
  bool _isLoading = true;
  String? _errorMessage;

  double _toDouble(dynamic val) {
    if (val == null) return 0.0;
    if (val is num) return val.toDouble();
    return double.tryParse(val.toString()) ?? 0.0;
  }

  int _toInt(dynamic val) {
    if (val == null) return 0;
    if (val is int) return val;
    return int.tryParse(val.toString()) ?? 0;
  }

  double get _finalAmount => _toDouble(_summary?['final_amount'] ?? _invoice?['final_amount']);
  double get _paidAmount => _toDouble(_summary?['paid_amount'] ?? _invoice?['paid_amount']);
  double get _carriedCovered => _toDouble(_summary?['carried_covered'] ?? _invoice?['carried_covered']);
  bool get _isMetaCloudEnabled => (_settings?['whatsapp_provider']?.toString() ?? 'browser') == 'meta_cloud';
  double get _balanceDue {
    if (_summary != null && (_summary!['balance_remaining'] != null || _summary!['balance_due'] != null)) {
      return _toDouble(_summary!['balance_remaining'] ?? _summary!['balance_due']);
    }
    if (_invoice?['balance_due'] != null) {
      return _toDouble(_invoice?['balance_due']);
    }
    final rem = _finalAmount - _paidAmount;
    return rem > 0 ? rem : 0.0;
  }

  String _todayIso() {
    final now = DateTime.now();
    return '${now.year.toString().padLeft(4, '0')}-${now.month.toString().padLeft(2, '0')}-${now.day.toString().padLeft(2, '0')}';
  }

  @override
  void initState() {
    super.initState();
    _loadInvoiceDetail();
  }

  Future<void> _loadInvoiceDetail() async {
    setState(() {
      _isLoading = true;
      _errorMessage = null;
    });

    try {
      final res = await _api.get('${ApiConstants.invoices}/${widget.invoiceId}');
      if (!mounted) return;

      if (res.success && res.data is Map) {
        final data = Map<String, dynamic>.from(res.data as Map);
        setState(() {
          _invoice = data['invoice'] is Map ? Map<String, dynamic>.from(data['invoice'] as Map) : null;
          _summary = data['summary'] is Map ? Map<String, dynamic>.from(data['summary'] as Map) : null;
          _payments = data['payments'] is List ? (data['payments'] as List) : [];
          _settings = data['settings'] is Map ? Map<String, dynamic>.from(data['settings'] as Map) : null;
        });
      } else {
        setState(() {
          _errorMessage = res.error ?? res.message ?? 'Invoice not found or could not be loaded.';
        });
      }
    } catch (e) {
      if (mounted) {
        setState(() {
          _errorMessage = 'Network error or unable to reach server: $e';
        });
      }
    } finally {
      if (mounted) {
        setState(() => _isLoading = false);
      }
    }
  }

  Future<void> _shareOnWhatsApp() async {
    final shareRes = await _api.get('${ApiConstants.invoices}/${widget.invoiceId}/share');
    if (shareRes.success && shareRes.data != null) {
      final waUrl = shareRes.data['whatsapp_url'];
      if (waUrl != null && waUrl.toString().isNotEmpty) {
        final uri = Uri.parse(waUrl.toString());
        if (await canLaunchUrl(uri)) {
          await launchUrl(uri, mode: LaunchMode.externalApplication);
          return;
        }
      }
    }

    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      const SnackBar(content: Text('Unable to launch WhatsApp')),
    );
  }

  Future<void> _sendWhatsAppPdfDirect() async {
    ScaffoldMessenger.of(context).showSnackBar(
      const SnackBar(content: Text('Dispatching invoice PDF via WhatsApp...')),
    );
    try {
      final res = await _api.post('${ApiConstants.invoices}/${widget.invoiceId}/send-whatsapp');
      if (!mounted) return;
      if (res.success) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(res.message ?? 'Invoice PDF sent successfully via WhatsApp!'),
            backgroundColor: Colors.green,
          ),
        );
        _loadInvoiceDetail();
      } else {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(res.error ?? 'Failed to send PDF. Opening WhatsApp chat...'),
            backgroundColor: Colors.orange,
          ),
        );
        await _shareOnWhatsApp();
      }
    } catch (e) {
      if (!mounted) return;
      await _shareOnWhatsApp();
    }
  }

  void _showUpiQrDialog() {
    final upiId = _settings?['upi_id'] ?? 'krushnadairy@oksbi';
    final balance = _balanceDue;
    if (balance <= 0.009) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('This invoice is already paid in full.')),
      );
      return;
    }
    final customerName = _invoice?['customer_name'] ?? 'Customer';

    final upiUri = 'upi://pay?pa=$upiId&pn=DoodhBee%20Dairy&am=${balance.toStringAsFixed(2)}&cu=INR&tn=Milk%20Bill%20for%20$customerName';

    showDialog(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('Scan & Pay via UPI', textAlign: TextAlign.center, style: TextStyle(fontWeight: FontWeight.bold)),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text('Amount Due: ₹${balance.toStringAsFixed(2)}', style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w900, color: Color(0xFF0284C7))),
            const SizedBox(height: 16),
            SizedBox(
              width: 220,
              height: 220,
              child: QrImageView(
                data: upiUri,
                version: QrVersions.auto,
                size: 220,
              ),
            ),
            const SizedBox(height: 12),
            Text('UPI ID: $upiId', style: const TextStyle(fontSize: 12, fontWeight: FontWeight.bold, color: Colors.black54)),
            const SizedBox(height: 4),
            const Text('Scan using Google Pay, PhonePe, or Paytm', style: TextStyle(fontSize: 11, color: Colors.grey)),
          ],
        ),
        actions: [
          ElevatedButton(onPressed: () => Navigator.pop(ctx), child: const Text('Done')),
        ],
      ),
    );
  }

  Future<void> _voidPayment(int paymentId, double amount) async {
    final confirm = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('Void Payment?', style: TextStyle(fontWeight: FontWeight.bold)),
        content: Text('Remove payment of ₹${amount.toStringAsFixed(2)}? Invoice balance will be recalculated.'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('Cancel')),
          ElevatedButton(
            onPressed: () => Navigator.pop(ctx, true),
            style: ElevatedButton.styleFrom(backgroundColor: Colors.red),
            child: const Text('Void Payment'),
          ),
        ],
      ),
    );

    if (confirm != true) return;

    final res = await _api.delete('${ApiConstants.payments}/$paymentId');
    if (!mounted) return;
    if (res.success) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Payment voided and balances updated.'), backgroundColor: Colors.green),
      );
      _loadInvoiceDetail();
    } else {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(res.error ?? 'Failed to void payment.'), backgroundColor: Colors.red),
      );
    }
  }

  void _showCollectPaymentDialog() {
    final balance = _balanceDue;
    if (balance <= 0.009) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Invoice is already paid in full.')),
      );
      return;
    }
    final customerId = _toInt(_invoice?['customer_id']);
    final amountController = TextEditingController(text: balance.toStringAsFixed(2));
    final refController = TextEditingController();
    final notesController = TextEditingController();
    String paymentMethod = 'cash';
    String? dialogError;
    bool isSaving = false;

    showDialog(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (modalCtx, setModalState) => AlertDialog(
          title: const Text('Record Payment', style: TextStyle(fontWeight: FontWeight.bold)),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Container(
                  padding: const EdgeInsets.all(10),
                  decoration: BoxDecoration(
                    color: const Color(0xFFF8FAFC),
                    borderRadius: BorderRadius.circular(8),
                    border: Border.all(color: const Color(0xFFE2E8F0)),
                  ),
                  child: Column(
                    children: [
                      Row(
                        mainAxisAlignment: MainAxisAlignment.spaceBetween,
                        children: [
                          const Text('Bill Total:', style: TextStyle(fontSize: 12, color: Colors.black54)),
                          Text('₹${_finalAmount.toStringAsFixed(2)}', style: const TextStyle(fontSize: 12, fontWeight: FontWeight.bold)),
                        ],
                      ),
                      const SizedBox(height: 4),
                      Row(
                        mainAxisAlignment: MainAxisAlignment.spaceBetween,
                        children: [
                          const Text('Already Paid:', style: TextStyle(fontSize: 12, color: Colors.black54)),
                          Text('₹${_paidAmount.toStringAsFixed(2)}', style: const TextStyle(fontSize: 12, fontWeight: FontWeight.bold, color: Color(0xFF15803D))),
                        ],
                      ),
                      const Divider(height: 12),
                      Row(
                        mainAxisAlignment: MainAxisAlignment.spaceBetween,
                        children: [
                          const Text('Remaining Due:', style: TextStyle(fontSize: 13, fontWeight: FontWeight.bold)),
                          Text('₹${balance.toStringAsFixed(2)}', style: const TextStyle(fontSize: 14, fontWeight: FontWeight.w900, color: Color(0xFFDC2626))),
                        ],
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: 10),
                Row(
                  children: [
                    Expanded(
                      child: OutlinedButton(
                        onPressed: () => amountController.text = balance.toStringAsFixed(2),
                        child: const Text('Full Due', style: TextStyle(fontSize: 12)),
                      ),
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      child: OutlinedButton(
                        onPressed: () => amountController.text = (balance / 2).toStringAsFixed(2),
                        child: const Text('50% Partial', style: TextStyle(fontSize: 12)),
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 10),
                TextField(
                  controller: amountController,
                  keyboardType: const TextInputType.numberWithOptions(decimal: true),
                  decoration: const InputDecoration(
                    labelText: 'Amount Received (₹)',
                    border: OutlineInputBorder(),
                    helperText: 'Partial or full amount (overpayment not allowed)',
                  ),
                ),
                const SizedBox(height: 12),
                DropdownButtonFormField<String>(
                  initialValue: paymentMethod,
                  decoration: const InputDecoration(labelText: 'Payment Method', border: OutlineInputBorder()),
                  items: const [
                    DropdownMenuItem(value: 'cash', child: Text('💵 Cash')),
                    DropdownMenuItem(value: 'upi', child: Text('📱 UPI / Google Pay')),
                    DropdownMenuItem(value: 'bank_transfer', child: Text('🏦 Bank Transfer')),
                    DropdownMenuItem(value: 'cheque', child: Text('🧾 Cheque')),
                  ],
                  onChanged: (val) => setModalState(() => paymentMethod = val ?? 'cash'),
                ),
                const SizedBox(height: 12),
                TextField(
                  controller: refController,
                  decoration: const InputDecoration(labelText: 'UTR / Reference (Optional)', border: OutlineInputBorder()),
                ),
                const SizedBox(height: 12),
                TextField(
                  controller: notesController,
                  decoration: const InputDecoration(labelText: 'Notes (Optional)', border: OutlineInputBorder()),
                ),
                if (dialogError != null) ...[
                  const SizedBox(height: 10),
                  Text(dialogError!, style: const TextStyle(color: Colors.red, fontSize: 12, fontWeight: FontWeight.bold)),
                ],
              ],
            ),
          ),
          actions: [
            TextButton(onPressed: isSaving ? null : () => Navigator.pop(ctx), child: const Text('Cancel')),
            ElevatedButton(
              onPressed: isSaving
                  ? null
                  : () async {
                      final amt = double.tryParse(amountController.text.trim()) ?? 0.0;
                      if (amt <= 0) {
                        setModalState(() => dialogError = 'Enter a valid payment amount greater than 0.');
                        return;
                      }
                      if (amt > balance + 0.009) {
                        setModalState(() => dialogError = 'Overpayment not allowed. Max payable is ₹${balance.toStringAsFixed(2)}.');
                        return;
                      }

                      setModalState(() {
                        isSaving = true;
                        dialogError = null;
                      });

                      final res = await _api.post(ApiConstants.payments, data: {
                        'customer_id': customerId,
                        'invoice_id': widget.invoiceId,
                        'amount': amt,
                        'payment_date': _todayIso(),
                        'payment_method': paymentMethod,
                        'reference_no': refController.text.trim(),
                        'notes': notesController.text.trim(),
                      });

                      if (res.success) {
                        if (ctx.mounted) Navigator.pop(ctx);
                        if (mounted) {
                          ScaffoldMessenger.of(context).showSnackBar(
                            SnackBar(content: Text('Payment of ₹${amt.toStringAsFixed(2)} recorded!'), backgroundColor: Colors.green),
                          );
                        }
                        _loadInvoiceDetail();
                      } else {
                        setModalState(() {
                          isSaving = false;
                          dialogError = res.error ?? 'Failed to save payment.';
                        });
                      }
                    },
              child: Text(isSaving ? 'Saving...' : 'Save Payment'),
            ),
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    if (_isLoading) {
      return Scaffold(
        appBar: AppBar(title: Text('Invoice #${widget.invoiceId}')),
        body: const Center(
          child: Column(
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              CircularProgressIndicator(),
              SizedBox(height: 16),
              Text('Loading invoice details...', style: TextStyle(color: Colors.black54)),
            ],
          ),
        ),
      );
    }

    if (_errorMessage != null || _invoice == null) {
      return Scaffold(
        appBar: AppBar(title: Text('Invoice #${widget.invoiceId}')),
        body: Center(
          child: Padding(
            padding: const EdgeInsets.all(24),
            child: Column(
              mainAxisAlignment: MainAxisAlignment.center,
              children: [
                const Icon(Icons.error_outline, size: 48, color: Colors.red),
                const SizedBox(height: 16),
                Text(
                  _errorMessage ?? 'Unable to display invoice.',
                  textAlign: TextAlign.center,
                  style: const TextStyle(fontSize: 15, fontWeight: FontWeight.bold, color: Colors.black87),
                ),
                const SizedBox(height: 20),
                ElevatedButton.icon(
                  onPressed: _loadInvoiceDetail,
                  icon: const Icon(Icons.refresh),
                  label: const Text('Retry'),
                ),
              ],
            ),
          ),
        ),
      );
    }

    final inv = _invoice!;
    final totalUnits = _toDouble(inv['total_units']);
    final previousBalance = _toDouble(inv['previous_balance']);
    final finalAmount = _finalAmount;
    final paidAmount = _paidAmount;
    final balanceDue = _balanceDue;
    final status = (inv['payment_status'] ?? 'unpaid').toString();
    final isPaid = status == 'paid';
    final isPartial = status == 'partial';

    final badgeBg = isPaid
        ? const Color(0xFFDCFCE7)
        : (isPartial ? const Color(0xFFE0F2FE) : const Color(0xFFFEE2E2));
    final badgeText = isPaid
        ? const Color(0xFF15803D)
        : (isPartial ? const Color(0xFF0369A1) : const Color(0xFFB91C1C));
    final badgeLabel = isPaid ? 'PAID' : (isPartial ? 'PARTIAL' : 'UNPAID');

    return Scaffold(
      appBar: AppBar(
        title: Text('Invoice #${widget.invoiceId}'),
        actions: [
          IconButton(
            icon: const Icon(Icons.receipt_outlined),
            tooltip: 'Thermal Receipt Slip',
            onPressed: () {
              Navigator.push(
                context,
                MaterialPageRoute(builder: (_) => ThermalReceiptScreen(invoiceId: widget.invoiceId)),
              );
            },
          ),
          IconButton(
            icon: const Icon(Icons.qr_code),
            tooltip: 'Show UPI QR Code',
            onPressed: _showUpiQrDialog,
          ),
          IconButton(
            icon: const Icon(Icons.share),
            tooltip: 'Share on WhatsApp',
            onPressed: _shareOnWhatsApp,
          ),
        ],
      ),
      body: SingleChildScrollView(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            // Bill Header Card
            Card(
              child: Padding(
                padding: const EdgeInsets.all(16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      mainAxisAlignment: MainAxisAlignment.spaceBetween,
                      children: [
                        Text(
                          inv['customer_name'] ?? 'Customer',
                          style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w900),
                        ),
                        Container(
                          padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
                          decoration: BoxDecoration(
                            color: badgeBg,
                            borderRadius: BorderRadius.circular(8),
                          ),
                          child: Text(
                            badgeLabel,
                            style: TextStyle(
                              fontSize: 11,
                              fontWeight: FontWeight.bold,
                              color: badgeText,
                            ),
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 4),
                    Text('Phone: ${inv['customer_phone'] ?? ''} • ${inv['route_name'] ?? ''}'),
                    const Divider(height: 24),
                    Row(
                      mainAxisAlignment: MainAxisAlignment.spaceBetween,
                      children: [
                        const Text('Total Milk Volume:'),
                        Text('${formatQty(totalUnits)} Liters', style: const TextStyle(fontWeight: FontWeight.bold)),
                      ],
                    ),
                    if (previousBalance > 0) ...[
                      const SizedBox(height: 6),
                      Row(
                        mainAxisAlignment: MainAxisAlignment.spaceBetween,
                        children: [
                          const Text('Previous Unpaid Balance:', style: TextStyle(color: Color(0xFFBE123C))),
                          Text('+ ₹${previousBalance.toStringAsFixed(2)}', style: const TextStyle(fontWeight: FontWeight.bold, color: Color(0xFFBE123C))),
                        ],
                      ),
                    ],
                    const SizedBox(height: 8),
                    Row(
                      mainAxisAlignment: MainAxisAlignment.spaceBetween,
                      children: [
                        const Text('Total Bill Amount:'),
                        Text('₹${finalAmount.toStringAsFixed(2)}', style: const TextStyle(fontWeight: FontWeight.w900, fontSize: 16, color: Color(0xFF0F172A))),
                      ],
                    ),
                    if (paidAmount > 0) ...[
                      const SizedBox(height: 6),
                      Row(
                        mainAxisAlignment: MainAxisAlignment.spaceBetween,
                        children: [
                          const Text('Paid So Far:', style: TextStyle(color: Color(0xFF15803D))),
                          Text('- ₹${paidAmount.toStringAsFixed(2)}', style: const TextStyle(fontWeight: FontWeight.bold, color: Color(0xFF15803D))),
                        ],
                      ),
                    ],
                    const Divider(height: 20),
                    Row(
                      mainAxisAlignment: MainAxisAlignment.spaceBetween,
                      children: [
                        const Text('Balance Remaining Due:', style: TextStyle(fontWeight: FontWeight.bold)),
                        Text(
                          '₹${balanceDue.toStringAsFixed(2)}',
                          style: TextStyle(
                            fontWeight: FontWeight.w900,
                            fontSize: 18,
                            color: balanceDue > 0 ? const Color(0xFFDC2626) : const Color(0xFF15803D),
                          ),
                        ),
                      ],
                    ),
                  ],
                ),
              ),
            ),
            const SizedBox(height: 16),

            // Action Buttons Bar
            Row(
              children: [
                if (_isMetaCloudEnabled) ...[
                  Expanded(
                    child: ElevatedButton.icon(
                      onPressed: _sendWhatsAppPdfDirect,
                      icon: const Icon(Icons.send, size: 18),
                      label: const Text('Send WhatsApp PDF'),
                      style: ElevatedButton.styleFrom(backgroundColor: const Color(0xFF25D366)),
                    ),
                  ),
                  const SizedBox(width: 10),
                ],
                Expanded(
                  child: ElevatedButton.icon(
                    onPressed: _showUpiQrDialog,
                    icon: const Icon(Icons.qr_code, size: 18),
                    label: const Text('Show UPI QR'),
                    style: ElevatedButton.styleFrom(backgroundColor: const Color(0xFF0284C7)),
                  ),
                ),
              ],
            ),
            if (balanceDue > 0.009) ...[
              const SizedBox(height: 10),
              ElevatedButton.icon(
                onPressed: _showCollectPaymentDialog,
                icon: const Icon(Icons.payment, size: 18),
                label: Text('Collect Payment (₹${balanceDue.toStringAsFixed(2)} Due)'),
                style: ElevatedButton.styleFrom(backgroundColor: const Color(0xFF16A34A)),
              ),
            ],
            const SizedBox(height: 10),
            OutlinedButton.icon(
              onPressed: () {
                Navigator.push(
                  context,
                  MaterialPageRoute(builder: (_) => ThermalReceiptScreen(invoiceId: widget.invoiceId)),
                );
              },
              icon: const Icon(Icons.receipt_long, size: 18),
              label: const Text('View Thermal Receipt Slip (POS)'),
            ),
            const SizedBox(height: 24),

            // Payments Received History
            const Text('Payment Transactions:', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14)),
            const SizedBox(height: 8),

            if (_carriedCovered > 0.009)
              Card(
                color: const Color(0xFFF0F9FF),
                child: Padding(
                  padding: const EdgeInsets.all(12),
                  child: Text(
                    '₹${_carriedCovered.toStringAsFixed(2)} of this bill was settled via a subsequent month\'s combined bill.',
                    style: const TextStyle(fontSize: 12, color: Color(0xFF0369A1), fontWeight: FontWeight.w600),
                  ),
                ),
              ),

            if (_payments.isEmpty)
              const Card(
                child: Padding(
                  padding: EdgeInsets.all(16),
                  child: Center(child: Text('No direct payments recorded yet')),
                ),
              )
            else
              ..._payments.map((p) {
                final method = (p['payment_method'] ?? p['payment_mode'] ?? 'cash').toString().toUpperCase();
                final ref = (p['reference_no'] ?? p['reference_number'] ?? '').toString();
                final amt = _toDouble(p['amount']);
                final pid = _toInt(p['id']);

                return Card(
                  child: ListTile(
                    leading: const CircleAvatar(
                      backgroundColor: Color(0xFFDCFCE7),
                      child: Text('✓', style: TextStyle(color: Color(0xFF15803D), fontWeight: FontWeight.bold)),
                    ),
                    title: Text('₹${amt.toStringAsFixed(2)} via $method'),
                    subtitle: Text('Date: ${p['payment_date'] ?? ''}${ref.isNotEmpty ? ' • Ref: $ref' : ''}'),
                    trailing: pid > 0
                        ? IconButton(
                            icon: const Icon(Icons.delete_outline, color: Colors.red),
                            tooltip: 'Void Payment',
                            onPressed: () => _voidPayment(pid, amt),
                          )
                        : null,
                  ),
                );
              }),
          ],
        ),
      ),
    );
  }
}
