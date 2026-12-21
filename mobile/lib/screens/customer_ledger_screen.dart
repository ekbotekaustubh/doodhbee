import 'package:flutter/material.dart';
import '../core/api/api_client.dart';
import '../core/constants/api_constants.dart';
import '../models/ledger_entry.dart';
import 'invoice_detail_screen.dart';

class CustomerLedgerScreen extends StatefulWidget {
  final int customerId;
  final String customerName;

  const CustomerLedgerScreen({
    super.key,
    required this.customerId,
    required this.customerName,
  });

  @override
  State<CustomerLedgerScreen> createState() => _CustomerLedgerScreenState();
}

class _CustomerLedgerScreenState extends State<CustomerLedgerScreen> {
  final ApiClient _api = ApiClient();

  Map<String, dynamic>? _customer;
  double _currentBalanceDue = 0.0;
  List<LedgerEntry> _ledger = [];
  bool _isLoading = true;
  String? _errorMessage;

  @override
  void initState() {
    super.initState();
    _loadLedger();
  }

  double _toDouble(dynamic val) {
    if (val == null) return 0.0;
    if (val is num) return val.toDouble();
    return double.tryParse(val.toString()) ?? 0.0;
  }

  String _todayIso() {
    final now = DateTime.now();
    return '${now.year.toString().padLeft(4, '0')}-${now.month.toString().padLeft(2, '0')}-${now.day.toString().padLeft(2, '0')}';
  }

  Future<void> _voidPayment(int paymentId, double amount) async {
    final confirm = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('Void Payment?', style: TextStyle(fontWeight: FontWeight.bold)),
        content: Text('Delete payment of ₹${amount.toStringAsFixed(2)}? All customer balances will be recalculated.'),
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
        const SnackBar(content: Text('Payment voided and ledger updated.'), backgroundColor: Colors.green),
      );
      _loadLedger();
    } else {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(res.error ?? 'Failed to void payment.'), backgroundColor: Colors.red),
      );
    }
  }

  void _showRecordPaymentDialog() {
    final due = _currentBalanceDue;
    if (due <= 0.009) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Customer has no pending balance due.')),
      );
      return;
    }

    final amountController = TextEditingController(text: due.toStringAsFixed(2));
    final refController = TextEditingController();
    final notesController = TextEditingController();
    String paymentMethod = 'cash';
    String? dialogError;
    bool isSaving = false;

    showDialog(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (modalCtx, setModalState) => AlertDialog(
          title: const Text('Record Customer Payment', style: TextStyle(fontWeight: FontWeight.bold)),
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
                  child: Row(
                    mainAxisAlignment: MainAxisAlignment.spaceBetween,
                    children: [
                      const Text('Total Balance Due:', style: TextStyle(fontSize: 12, fontWeight: FontWeight.bold)),
                      Text('₹${due.toStringAsFixed(2)}', style: const TextStyle(fontSize: 15, fontWeight: FontWeight.w900, color: Color(0xFFDC2626))),
                    ],
                  ),
                ),
                const SizedBox(height: 10),
                Row(
                  children: [
                    Expanded(
                      child: OutlinedButton(
                        onPressed: () => amountController.text = due.toStringAsFixed(2),
                        child: const Text('Full Due', style: TextStyle(fontSize: 12)),
                      ),
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      child: OutlinedButton(
                        onPressed: () => amountController.text = (due / 2).toStringAsFixed(2),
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
                        setModalState(() => dialogError = 'Enter a valid amount greater than 0.');
                        return;
                      }
                      if (amt > due + 0.009) {
                        setModalState(() => dialogError = 'Overpayment not allowed. Max payable is ₹${due.toStringAsFixed(2)}.');
                        return;
                      }

                      setModalState(() {
                        isSaving = true;
                        dialogError = null;
                      });

                      final res = await _api.post(ApiConstants.payments, data: {
                        'customer_id': widget.customerId,
                        'invoice_id': 0,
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
                        _loadLedger();
                      } else {
                        setModalState(() {
                          isSaving = false;
                          dialogError = res.error ?? 'Failed to record payment.';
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

  Future<void> _loadLedger() async {
    setState(() {
      _isLoading = true;
      _errorMessage = null;
    });

    try {
      final res = await _api.get('${ApiConstants.customers}/${widget.customerId}/ledger');
      if (!mounted) return;

      if (res.success && res.data is Map) {
        final data = Map<String, dynamic>.from(res.data as Map);
        final list = ((data['ledger'] ?? []) as List)
            .whereType<Map>()
            .map((m) => LedgerEntry.fromJson(Map<String, dynamic>.from(m)))
            .toList();

        setState(() {
          _customer = data['customer'] is Map ? Map<String, dynamic>.from(data['customer'] as Map) : null;
          _currentBalanceDue = _toDouble(data['current_balance_due']);
          _ledger = list;
        });
      } else {
        setState(() {
          _errorMessage = res.error ?? 'Failed to load ledger';
        });
      }
    } catch (e) {
      if (mounted) {
        setState(() => _errorMessage = 'Failed to parse ledger: $e');
      }
    } finally {
      if (mounted) {
        setState(() => _isLoading = false);
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text('${widget.customerName} - Ledger'),
        actions: [
          if (!_isLoading && _currentBalanceDue > 0.009)
            IconButton(
              icon: const Icon(Icons.payments_outlined),
              tooltip: 'Record Payment',
              onPressed: _showRecordPaymentDialog,
            ),
        ],
      ),
      floatingActionButton: (!_isLoading && _currentBalanceDue > 0.009)
          ? FloatingActionButton.extended(
              onPressed: _showRecordPaymentDialog,
              backgroundColor: const Color(0xFF16A34A),
              icon: const Icon(Icons.payment),
              label: const Text('Record Payment'),
            )
          : null,
      body: _isLoading
          ? const Center(child: CircularProgressIndicator())
          : _errorMessage != null
              ? Center(
                  child: Column(
                    mainAxisAlignment: MainAxisAlignment.center,
                    children: [
                      Text(_errorMessage!, style: const TextStyle(color: Colors.red)),
                      const SizedBox(height: 12),
                      ElevatedButton(onPressed: _loadLedger, child: const Text('Retry')),
                    ],
                  ),
                )
              : Column(
                  children: [
                    // Top Summary Card
                    Container(
                      padding: const EdgeInsets.all(16),
                      margin: const EdgeInsets.all(12),
                      decoration: BoxDecoration(
                        color: _currentBalanceDue > 0 ? const Color(0xFFFEF2F2) : const Color(0xFFF0FDF4),
                        borderRadius: BorderRadius.circular(12),
                        border: Border.all(
                          color: _currentBalanceDue > 0 ? const Color(0xFFFECACA) : const Color(0xFFBBF7D0),
                        ),
                      ),
                      child: Row(
                        mainAxisAlignment: MainAxisAlignment.spaceBetween,
                        children: [
                          Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(
                                _customer?['name'] ?? widget.customerName,
                                style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w900),
                              ),
                              const SizedBox(height: 2),
                              Text(
                                '${_customer?['phone'] ?? ''} • ${_customer?['route_name'] ?? ''}',
                                style: const TextStyle(fontSize: 12, color: Colors.black54),
                              ),
                            ],
                          ),
                          Column(
                            crossAxisAlignment: CrossAxisAlignment.end,
                            children: [
                              const Text('Balance Due', style: TextStyle(fontSize: 11, color: Colors.black54)),
                              Text(
                                '₹${_currentBalanceDue.toStringAsFixed(2)}',
                                style: TextStyle(
                                  fontSize: 20,
                                  fontWeight: FontWeight.w900,
                                  color: _currentBalanceDue > 0 ? const Color(0xFFDC2626) : const Color(0xFF16A34A),
                                ),
                              ),
                            ],
                          ),
                        ],
                      ),
                    ),

                    // Ledger entries list
                    Expanded(
                      child: _ledger.isEmpty
                          ? const Center(
                              child: Text('No ledger transactions recorded yet.'),
                            )
                          : RefreshIndicator(
                              onRefresh: _loadLedger,
                              child: ListView.builder(
                                padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 4),
                                itemCount: _ledger.length,
                                itemBuilder: (ctx, idx) {
                                  // Reverse to show most recent transaction on top
                                  final entry = _ledger[_ledger.length - 1 - idx];
                                  final isOpening = entry.isOpeningBalance;
                                  final isInvoice = entry.isInvoice;
                                  final isDebit = isInvoice || isOpening;

                                  return Card(
                                    margin: const EdgeInsets.symmetric(vertical: 4),
                                    child: InkWell(
                                      borderRadius: BorderRadius.circular(12),
                                      onTap: isInvoice && entry.id > 0
                                          ? () async {
                                              await Navigator.push(
                                                context,
                                                MaterialPageRoute(
                                                  builder: (_) => InvoiceDetailScreen(invoiceId: entry.id),
                                                ),
                                              );
                                              _loadLedger();
                                            }
                                          : null,
                                      child: Padding(
                                        padding: const EdgeInsets.all(12),
                                        child: Row(
                                        crossAxisAlignment: CrossAxisAlignment.start,
                                        children: [
                                          CircleAvatar(
                                            backgroundColor: isOpening
                                                ? const Color(0xFFFEF3C7)
                                                : (isInvoice ? const Color(0xFFFEE2E2) : const Color(0xFFDCFCE7)),
                                            foregroundColor: isOpening
                                                ? const Color(0xFFB45309)
                                                : (isInvoice ? const Color(0xFFDC2626) : const Color(0xFF16A34A)),
                                            child: Icon(
                                              isOpening
                                                  ? Icons.account_balance_wallet_outlined
                                                  : (isInvoice ? Icons.arrow_outward : Icons.arrow_downward),
                                              size: 18,
                                            ),
                                          ),
                                          const SizedBox(width: 12),
                                          Expanded(
                                            child: Column(
                                              crossAxisAlignment: CrossAxisAlignment.start,
                                              children: [
                                                Text(
                                                  entry.description,
                                                  style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 13),
                                                ),
                                                const SizedBox(height: 2),
                                                Text(
                                                  isOpening ? '${entry.date} • Opening Balance' : entry.date,
                                                  style: TextStyle(
                                                    fontSize: 11,
                                                    color: isOpening ? const Color(0xFFB45309) : Colors.grey,
                                                  ),
                                                ),
                                              ],
                                            ),
                                          ),
                                          Column(
                                            crossAxisAlignment: CrossAxisAlignment.end,
                                            children: [
                                              Text(
                                                isDebit ? '+₹${entry.debit.toStringAsFixed(2)}' : '-₹${entry.credit.toStringAsFixed(2)}',
                                                style: TextStyle(
                                                  fontWeight: FontWeight.w900,
                                                  fontSize: 14,
                                                  color: isOpening
                                                      ? const Color(0xFFB45309)
                                                      : (isInvoice ? const Color(0xFFDC2626) : const Color(0xFF16A34A)),
                                                ),
                                              ),
                                              const SizedBox(height: 2),
                                              Text(
                                                'Bal: ₹${entry.balanceAfter.toStringAsFixed(2)}',
                                                style: const TextStyle(fontSize: 11, color: Colors.black54),
                                              ),
                                              if (!isDebit && entry.id > 0)
                                                InkWell(
                                                  onTap: () => _voidPayment(entry.id, entry.credit),
                                                  child: const Padding(
                                                    padding: EdgeInsets.only(top: 4),
                                                    child: Text(
                                                      'Void',
                                                      style: TextStyle(fontSize: 11, color: Colors.red, fontWeight: FontWeight.bold),
                                                    ),
                                                  ),
                                                ),
                                            ],
                                          ),
                                        ],
                                      ),
                                    ),
                                  ),
                                );
                                },
                              ),
                            ),
                    ),
                  ],
                ),
    );
  }
}
