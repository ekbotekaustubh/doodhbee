import 'package:flutter/material.dart';
import '../core/api/api_client.dart';
import '../core/constants/api_constants.dart';
import '../core/utils/customer_actions.dart';
import '../core/utils/json_parsers.dart';
import '../models/customer.dart';
import '../models/delivery_route.dart';
import '../models/product.dart';
import 'subscription_screen.dart';

class _ProductSubDraft {
  final Product product;
  bool isActive;
  String shift;
  final TextEditingController qtyController;
  final TextEditingController rateController;

  _ProductSubDraft({
    required this.product,
    required this.isActive,
    required this.shift,
    required double quantity,
    required double? customRate,
  })  : qtyController = TextEditingController(
          text: quantity > 0 ? _formatNum(quantity) : '1',
        ),
        rateController = TextEditingController(
          text: (customRate ?? product.defaultRate) > 0
              ? _formatNum(customRate ?? product.defaultRate)
              : '',
        );

  static String _formatNum(double value) {
    if (value == value.roundToDouble()) {
      return value.toStringAsFixed(1);
    }
    return value.toString();
  }

  double get quantity => double.tryParse(qtyController.text.trim()) ?? 0.0;

  double? get customRate {
    final raw = rateController.text.trim();
    if (raw.isEmpty) return null;
    final parsed = double.tryParse(raw);
    if (parsed == null || parsed <= 0) return null;
    return parsed;
  }

  double get effectiveRate => customRate ?? product.defaultRate;

  void dispose() {
    qtyController.dispose();
    rateController.dispose();
  }
}

class CustomerFormScreen extends StatefulWidget {
  final Customer? customer;
  final Map<String, dynamic>? quota;

  const CustomerFormScreen({super.key, this.customer, this.quota});

  @override
  State<CustomerFormScreen> createState() => _CustomerFormScreenState();
}

class _CustomerFormScreenState extends State<CustomerFormScreen> {
  final ApiClient _api = ApiClient();

  final _nameController = TextEditingController();
  final _phoneController = TextEditingController();
  final _addressController = TextEditingController();
  final _openingBalanceController = TextEditingController();
  final _openingBalanceNoteController = TextEditingController();

  List<DeliveryRoute> _routes = [];
  int? _selectedRouteId;
  bool _isLoadingRoutes = false;

  List<_ProductSubDraft> _productDrafts = [];
  bool _isLoadingProducts = false;

  Map<String, dynamic>? _quota;
  String _status = 'active';
  bool _isSaving = false;
  bool _isQuotaError = false;
  String? _errorMessage;

  @override
  void initState() {
    super.initState();
    _quota = widget.quota != null ? Map<String, dynamic>.from(widget.quota!) : null;
    if (widget.customer != null) {
      final c = widget.customer!;
      _nameController.text = c.name;
      _phoneController.text = c.phone;
      _addressController.text = c.address;
      _selectedRouteId = c.routeId;
      _status = c.status == 'inactive' ? 'inactive' : 'active';
      _openingBalanceController.text = c.openingBalance > 0 ? c.openingBalance.toStringAsFixed(2) : '';
      _openingBalanceNoteController.text = c.openingBalanceNote ?? '';
    }
    _loadRoutes();
    _loadProducts();
    if (_quota == null) {
      _loadQuota();
    }
  }

  @override
  void dispose() {
    _nameController.dispose();
    _phoneController.dispose();
    _addressController.dispose();
    _openingBalanceController.dispose();
    _openingBalanceNoteController.dispose();
    for (final d in _productDrafts) {
      d.dispose();
    }
    super.dispose();
  }

  Future<void> _loadQuota() async {
    try {
      final res = await _api.get(ApiConstants.subscription);
      if (!mounted) return;
      if (res.success && res.data is Map) {
        final data = Map<String, dynamic>.from(res.data as Map);
        if (data['quota'] is Map) {
          setState(() {
            _quota = Map<String, dynamic>.from(data['quota'] as Map);
          });
        }
      }
    } catch (_) {}
  }

  Future<void> _loadProducts() async {
    setState(() => _isLoadingProducts = true);
    List<Product> catalog = [];
    try {
      final res = await _api.get(ApiConstants.products, queryParameters: {'active_only': 'true'});
      if (res.success && res.data is List) {
        catalog = (res.data as List)
            .whereType<Map>()
            .map((m) => Product.fromJson(Map<String, dynamic>.from(m)))
            .where((p) => p.id > 0)
            .toList();
      }
    } catch (_) {}

    if (catalog.isEmpty) {
      catalog = [
        Product(id: 1, name: 'Cow Milk', code: 'cow', unit: 'L', defaultRate: 60.0, isActive: true),
        Product(id: 2, name: 'Buffalo Milk', code: 'buffalo', unit: 'L', defaultRate: 70.0, isActive: true),
      ];
    }

    if (!mounted) return;

    final existingByPid = <int, CustomerSubscription>{};
    final existingByCode = <String, CustomerSubscription>{};
    if (widget.customer != null) {
      for (final s in widget.customer!.subscriptions) {
        existingByPid[s.productId] = s;
        if (s.productCode.isNotEmpty) {
          existingByCode[s.productCode.toLowerCase()] = s;
        }
      }
    }

    for (final d in _productDrafts) {
      d.dispose();
    }

    final drafts = catalog.map((p) {
      final sub = existingByPid[p.id] ?? existingByCode[p.code.toLowerCase()];
      final isEdit = widget.customer != null;
      bool isActive = false;
      double qty = 1.0;
      double? rate = p.defaultRate;
      String shift = 'both';

      if (sub != null) {
        isActive = true;
        qty = sub.defaultQuantity > 0 ? sub.defaultQuantity : 1.0;
        rate = sub.customRate ?? sub.effectiveRate;
        shift = ['morning', 'evening', 'both'].contains(sub.shift) ? sub.shift : 'both';
      } else if (!isEdit && p.code.toLowerCase() == 'cow') {
        isActive = true;
        qty = 1.0;
      }

      return _ProductSubDraft(
        product: p,
        isActive: isActive,
        shift: shift,
        quantity: qty,
        customRate: rate,
      );
    }).toList();

    setState(() {
      _productDrafts = drafts;
      _isLoadingProducts = false;
    });
  }

  Future<void> _loadRoutes() async {
    setState(() => _isLoadingRoutes = true);
    try {
      final res = await _api.get(ApiConstants.deliveryRoutes);
      if (!mounted) return;

      if (res.success && res.data is List) {
        final list = (res.data as List)
            .whereType<Map>()
            .map((m) => DeliveryRoute.fromJson(Map<String, dynamic>.from(m)))
            .toList();
        setState(() {
          _routes = list;
          if (_selectedRouteId == null || !_routes.any((r) => r.id == _selectedRouteId)) {
            final defaultR = _routes.firstWhere(
              (r) => r.isDefault,
              orElse: () => _routes.isNotEmpty
                  ? _routes.first
                  : DeliveryRoute(id: 0, tenantId: 0, name: 'Main Route'),
            );
            if (defaultR.id > 0) {
              _selectedRouteId = defaultR.id;
            }
          }
        });
      }
    } catch (_) {
    } finally {
      if (mounted) {
        setState(() => _isLoadingRoutes = false);
      }
    }
  }

  void _showAddRouteDialog() {
    final nameController = TextEditingController();
    final descController = TextEditingController();
    String? localError;

    showDialog(
      context: context,
      builder: (ctx) {
        return StatefulBuilder(
          builder: (context, setDialogState) {
            return AlertDialog(
              title: const Text('Add Delivery Route'),
              content: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  if (localError != null) ...[
                    Text(localError!, style: const TextStyle(color: Colors.red, fontSize: 12)),
                    const SizedBox(height: 8),
                  ],
                  TextField(
                    controller: nameController,
                    decoration: const InputDecoration(
                      labelText: 'Route Name *',
                      border: OutlineInputBorder(),
                    ),
                  ),
                  const SizedBox(height: 12),
                  TextField(
                    controller: descController,
                    decoration: const InputDecoration(
                      labelText: 'Description (Optional)',
                      border: OutlineInputBorder(),
                    ),
                  ),
                ],
              ),
              actions: [
                TextButton(
                  onPressed: () => Navigator.pop(ctx),
                  child: const Text('Cancel'),
                ),
                ElevatedButton(
                  onPressed: () async {
                    final name = nameController.text.trim();
                    if (name.isEmpty) {
                      setDialogState(() => localError = 'Route name is required.');
                      return;
                    }

                    final res = await _api.post(ApiConstants.deliveryRoutes, data: {
                      'name': name,
                      'description': descController.text.trim(),
                    });

                    if (res.success && res.data != null) {
                      final newRoute = DeliveryRoute.fromJson(Map<String, dynamic>.from(res.data as Map));
                      if (ctx.mounted) Navigator.pop(ctx);
                      await _loadRoutes();
                      if (mounted) {
                        setState(() {
                          _selectedRouteId = newRoute.id;
                        });
                      }
                    } else {
                      setDialogState(() => localError = res.error ?? 'Failed to create route.');
                    }
                  },
                  child: const Text('Add Route'),
                ),
              ],
            );
          },
        );
      },
    );
  }

  bool get _consumesNewActiveSlot {
    if (_status != 'active') return false;
    if (widget.customer == null) return true;
    return widget.customer!.status == 'inactive';
  }

  bool get _isQuotaBlocked {
    if (_quota == null || !_consumesNewActiveSlot) return false;
    final canAdd = parseBool(_quota?['can_add'], true);
    final remaining = parseInt(_quota?['remaining_slots'], 1);
    return !canAdd || remaining <= 0;
  }

  void _selectBothMilks() {
    setState(() {
      for (final d in _productDrafts) {
        final code = d.product.code.toLowerCase();
        if (code == 'cow' || code == 'buffalo') {
          d.isActive = true;
          if (d.quantity <= 0) {
            d.qtyController.text = '1.0';
          }
        }
      }
    });
  }

  String _productIcon(String code) {
    switch (code.toLowerCase()) {
      case 'buffalo':
        return '🐃';
      case 'cow':
        return '🐄';
      case 'paneer':
        return '🧀';
      default:
        return '🥛';
    }
  }

  Future<void> _openSubscriptionScreen() async {
    await Navigator.push(
      context,
      MaterialPageRoute(builder: (_) => const SubscriptionScreen()),
    );
    await _loadQuota();
    if (mounted) {
      setState(() {
        _isQuotaError = false;
        _errorMessage = null;
      });
    }
  }

  Future<void> _saveCustomer() async {
    final name = _nameController.text.trim();
    final phone = _phoneController.text.trim();
    final address = _addressController.text.trim();

    if (name.isEmpty || phone.isEmpty) {
      setState(() {
        _isQuotaError = false;
        _errorMessage = 'Name and Phone Number are required.';
      });
      return;
    }

    final List<Map<String, dynamic>> subs = [];
    for (final d in _productDrafts) {
      if (!d.isActive) continue;
      if (d.quantity <= 0) {
        setState(() {
          _isQuotaError = false;
          _errorMessage = 'Please enter a valid quantity > 0 for ${d.product.name}.';
        });
        return;
      }
      subs.add({
        'product_id': d.product.id,
        'quantity': double.parse(d.quantity.toStringAsFixed(2)),
        'custom_rate': d.customRate,
        'shift': d.shift,
        'is_active': true,
      });
    }

    if (subs.isEmpty) {
      setState(() {
        _isQuotaError = false;
        _errorMessage = 'Please select at least one product subscription (e.g. Cow Milk or Buffalo Milk).';
      });
      return;
    }

    if (_isQuotaBlocked) {
      final planName = _quota?['plan_name']?.toString() ?? 'Free';
      final maxAllowed = parseInt(_quota?['max_allowed'], 5);
      final isExpired = parseBool(_quota?['is_expired']);
      setState(() {
        _isQuotaError = true;
        _errorMessage = isExpired
            ? 'Subscription expired ($planName reverted to $maxAllowed active customer limit). Renew/upgrade your plan or save this customer as Inactive.'
            : 'Customer quota reached ($maxAllowed active customers on $planName plan). Upgrade your plan or save this customer as Inactive.';
      });
      return;
    }

    setState(() {
      _isSaving = true;
      _isQuotaError = false;
      _errorMessage = null;
    });

    final rawOpeningBalance = _openingBalanceController.text.trim();
    double openingBalance = 0.0;
    if (rawOpeningBalance.isNotEmpty) {
      final parsed = double.tryParse(rawOpeningBalance);
      if (parsed == null || parsed < 0) {
        setState(() {
          _isQuotaError = false;
          _errorMessage = 'Pending / opening balance must be 0 or greater.';
        });
        return;
      }
      openingBalance = double.parse(parsed.toStringAsFixed(2));
    }

    final payload = {
      'name': name,
      'phone': phone,
      'address': address,
      if (_selectedRouteId != null) 'route_id': _selectedRouteId,
      'status': _status,
      'opening_balance': openingBalance,
      'opening_balance_note': _openingBalanceNoteController.text.trim(),
      'subscriptions': subs,
    };

    ApiResponse res;
    if (widget.customer == null) {
      res = await _api.post(ApiConstants.customers, data: payload);
    } else {
      res = await _api.put('${ApiConstants.customers}/${widget.customer!.id}', data: payload);
    }

    if (!mounted) return;
    setState(() => _isSaving = false);

    if (res.success || res.statusCode == 200 || res.statusCode == 201) {
      Navigator.pop(context, true);
    } else {
      setState(() {
        _isQuotaError = res.statusCode == 403;
        _errorMessage = res.error ?? 'Failed to save customer.';
      });
    }
  }

  Future<void> _deleteCustomer() async {
    final c = widget.customer;
    if (c == null || _isSaving) return;

    setState(() => _isSaving = true);
    final deleted = await confirmAndDeleteCustomer(
      context: context,
      api: _api,
      customer: c,
    );
    if (!mounted) return;
    setState(() => _isSaving = false);

    if (deleted) {
      Navigator.pop(context, true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final isEdit = widget.customer != null;
    final hasCowAndBuffalo = _productDrafts.any((d) => d.product.code.toLowerCase() == 'cow') &&
        _productDrafts.any((d) => d.product.code.toLowerCase() == 'buffalo');

    final activeSubs = _productDrafts.where((d) => d.isActive).toList();
    final totalQty = activeSubs.fold<double>(0.0, (sum, d) => sum + d.quantity);
    final totalDailyAmount = activeSubs.fold<double>(0.0, (sum, d) => sum + (d.quantity * d.effectiveRate));

    return Scaffold(
      appBar: AppBar(
        title: Text(isEdit ? 'Edit Customer' : 'Add New Customer'),
        actions: [
          if (isEdit)
            IconButton(
              icon: const Icon(Icons.delete_outline, color: Color(0xFFDC2626)),
              tooltip: 'Delete Customer',
              onPressed: _isSaving ? null : _deleteCustomer,
            ),
        ],
      ),
      body: SingleChildScrollView(
        padding: const EdgeInsets.all(20),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (_quota != null) ...[
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
                decoration: BoxDecoration(
                  color: _isQuotaBlocked ? const Color(0xFFFEF3C7) : const Color(0xFFEFF6FF),
                  borderRadius: BorderRadius.circular(10),
                  border: Border.all(
                    color: _isQuotaBlocked ? const Color(0xFFF59E0B) : const Color(0xFFBFDBFE),
                  ),
                ),
                child: Row(
                  children: [
                    Expanded(
                      child: Text(
                        _isQuotaBlocked
                            ? 'Plan Limit Reached (${parseInt(_quota?['active_customers'])}/${parseInt(_quota?['max_allowed'], 5)} active). Upgrade or set Status to Inactive.'
                            : 'Quota Slots Remaining: ${parseInt(_quota?['remaining_slots'])} (${_quota?['plan_name'] ?? 'Free'})',
                        style: TextStyle(
                          fontSize: 12,
                          fontWeight: FontWeight.bold,
                          color: _isQuotaBlocked ? const Color(0xFF92400E) : const Color(0xFF1E40AF),
                        ),
                      ),
                    ),
                    if (_isQuotaBlocked)
                      TextButton(
                        onPressed: _openSubscriptionScreen,
                        child: const Text('Upgrade ⚡', style: TextStyle(fontWeight: FontWeight.bold)),
                      ),
                  ],
                ),
              ),
              const SizedBox(height: 14),
            ],

            if (_errorMessage != null) ...[
              Container(
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(
                  color: const Color(0xFFFEE2E2),
                  borderRadius: BorderRadius.circular(10),
                  border: Border.all(color: const Color(0xFFFCA5A5)),
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      _errorMessage!,
                      style: const TextStyle(color: Color(0xFF991B1B), fontWeight: FontWeight.bold, fontSize: 13),
                    ),
                    if (_isQuotaError) ...[
                      const SizedBox(height: 8),
                      ElevatedButton.icon(
                        onPressed: _openSubscriptionScreen,
                        icon: const Icon(Icons.bolt, size: 16),
                        label: const Text('View Plans / Upgrade'),
                        style: ElevatedButton.styleFrom(
                          backgroundColor: const Color(0xFFD97706),
                          foregroundColor: Colors.white,
                        ),
                      ),
                    ],
                  ],
                ),
              ),
              const SizedBox(height: 16),
            ],

            TextField(
              controller: _nameController,
              decoration: const InputDecoration(
                labelText: 'Customer Full Name *',
                prefixIcon: Icon(Icons.person_outline),
                border: OutlineInputBorder(),
              ),
            ),
            const SizedBox(height: 14),

            TextField(
              controller: _phoneController,
              keyboardType: TextInputType.phone,
              decoration: const InputDecoration(
                labelText: 'Phone / WhatsApp Number *',
                prefixIcon: Icon(Icons.phone_outlined),
                border: OutlineInputBorder(),
              ),
            ),
            const SizedBox(height: 14),

            TextField(
              controller: _addressController,
              maxLines: 2,
              decoration: const InputDecoration(
                labelText: 'Delivery Address / Flat No',
                prefixIcon: Icon(Icons.location_on_outlined),
                border: OutlineInputBorder(),
              ),
            ),
            const SizedBox(height: 14),

            // Route Selector
            Row(
              children: [
                Expanded(
                  child: _isLoadingRoutes
                      ? const Center(child: Padding(padding: EdgeInsets.all(8), child: CircularProgressIndicator()))
                      : DropdownButtonFormField<int>(
                          initialValue: _selectedRouteId,
                          decoration: const InputDecoration(
                            labelText: 'Delivery Route / Zone *',
                            prefixIcon: Icon(Icons.alt_route),
                            border: OutlineInputBorder(),
                          ),
                          items: _routes.map((r) {
                            return DropdownMenuItem<int>(
                              value: r.id,
                              child: Text(r.isDefault ? '${r.name} (Default)' : r.name),
                            );
                          }).toList(),
                          onChanged: (val) {
                            setState(() => _selectedRouteId = val);
                          },
                        ),
                ),
                const SizedBox(width: 8),
                IconButton.filledTonal(
                  icon: const Icon(Icons.add),
                  tooltip: 'Create New Route',
                  onPressed: _showAddRouteDialog,
                ),
              ],
            ),
            const SizedBox(height: 14),

            // Status Selector
            DropdownButtonFormField<String>(
              initialValue: _status,
              decoration: const InputDecoration(
                labelText: 'Customer Status',
                prefixIcon: Icon(Icons.toggle_on_outlined),
                border: OutlineInputBorder(),
              ),
              items: const [
                DropdownMenuItem(value: 'active', child: Text('Active')),
                DropdownMenuItem(value: 'inactive', child: Text('Inactive')),
              ],
              onChanged: (val) {
                if (val != null) {
                  setState(() => _status = val);
                }
              },
            ),
            const SizedBox(height: 22),

            // Existing Pending / Opening Balance (Optional)
            Container(
              padding: const EdgeInsets.all(14),
              decoration: BoxDecoration(
                color: const Color(0xFFFFFBEB),
                borderRadius: BorderRadius.circular(12),
                border: Border.all(color: const Color(0xFFFCD34D)),
              ),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const Text(
                    'Pending / Opening Balance (Optional)',
                    style: TextStyle(fontSize: 13, fontWeight: FontWeight.w900, color: Color(0xFF78350F)),
                  ),
                  const SizedBox(height: 4),
                  const Text(
                    'Add any previous unpaid bill amount (e.g. half-paid bill from last month). It carries forward automatically to the next invoice.',
                    style: TextStyle(fontSize: 11, color: Color(0xFF92400E)),
                  ),
                  const SizedBox(height: 10),
                  TextField(
                    controller: _openingBalanceController,
                    keyboardType: const TextInputType.numberWithOptions(decimal: true),
                    decoration: const InputDecoration(
                      labelText: 'Pending Balance Amount (₹)',
                      hintText: '0.00',
                      prefixIcon: Icon(Icons.account_balance_wallet_outlined),
                      border: OutlineInputBorder(),
                      fillColor: Colors.white,
                      filled: true,
                      isDense: true,
                    ),
                  ),
                  const SizedBox(height: 10),
                  TextField(
                    controller: _openingBalanceNoteController,
                    maxLength: 255,
                    decoration: const InputDecoration(
                      labelText: 'Note / Reason (Optional)',
                      hintText: 'e.g. Half bill pending from Nov',
                      prefixIcon: Icon(Icons.notes_outlined),
                      border: OutlineInputBorder(),
                      fillColor: Colors.white,
                      filled: true,
                      isDense: true,
                      counterText: '',
                    ),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 22),

            Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                const Expanded(
                  child: Text(
                    'Product Subscriptions & Daily Quantities',
                    style: TextStyle(fontSize: 15, fontWeight: FontWeight.w900),
                  ),
                ),
                if (hasCowAndBuffalo)
                  TextButton(
                    onPressed: _selectBothMilks,
                    child: const Text('+ Both Milks', style: TextStyle(fontWeight: FontWeight.bold)),
                  ),
              ],
            ),
            const SizedBox(height: 8),

            if (_isLoadingProducts)
              const Center(child: Padding(padding: EdgeInsets.all(16), child: CircularProgressIndicator()))
            else
              ..._productDrafts.map((draft) {
                final dailyAmt = draft.quantity * draft.effectiveRate;
                return Card(
                  margin: const EdgeInsets.only(bottom: 10),
                  shape: RoundedRectangleBorder(
                    borderRadius: BorderRadius.circular(12),
                    side: BorderSide(
                      color: draft.isActive ? const Color(0xFF0284C7) : Colors.grey.shade300,
                      width: draft.isActive ? 1.5 : 1,
                    ),
                  ),
                  child: Padding(
                    padding: const EdgeInsets.all(12),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Row(
                          children: [
                            Checkbox(
                              value: draft.isActive,
                              onChanged: (val) {
                                setState(() => draft.isActive = val ?? false);
                              },
                            ),
                            Text(_productIcon(draft.product.code), style: const TextStyle(fontSize: 18)),
                            const SizedBox(width: 6),
                            Expanded(
                              child: Text(
                                '${draft.product.name} (${draft.product.unit})',
                                style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 14),
                              ),
                            ),
                            if (draft.isActive)
                              Text(
                                '₹${dailyAmt.toStringAsFixed(2)}/day',
                                style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 12, color: Color(0xFF059669)),
                              ),
                          ],
                        ),
                        if (draft.isActive) ...[
                          const Divider(height: 16),
                          Row(
                            children: [
                              Expanded(
                                child: TextField(
                                  controller: draft.qtyController,
                                  keyboardType: const TextInputType.numberWithOptions(decimal: true),
                                  decoration: InputDecoration(
                                    labelText: 'Daily Qty (${draft.product.unit}) *',
                                    border: const OutlineInputBorder(),
                                    isDense: true,
                                  ),
                                  onChanged: (_) => setState(() {}),
                                ),
                              ),
                              const SizedBox(width: 10),
                              Expanded(
                                child: TextField(
                                  controller: draft.rateController,
                                  keyboardType: const TextInputType.numberWithOptions(decimal: true),
                                  decoration: InputDecoration(
                                    labelText: 'Rate (₹/${draft.product.unit})',
                                    hintText: draft.product.defaultRate.toStringAsFixed(2),
                                    border: const OutlineInputBorder(),
                                    isDense: true,
                                  ),
                                  onChanged: (_) => setState(() {}),
                                ),
                              ),
                            ],
                          ),
                          const SizedBox(height: 10),
                          DropdownButtonFormField<String>(
                            initialValue: draft.shift,
                            decoration: const InputDecoration(
                              labelText: 'Delivery Shift',
                              border: OutlineInputBorder(),
                              isDense: true,
                            ),
                            items: const [
                              DropdownMenuItem(value: 'both', child: Text('Both Shifts (Morning & Evening)')),
                              DropdownMenuItem(value: 'morning', child: Text('Morning Shift Only')),
                              DropdownMenuItem(value: 'evening', child: Text('Evening Shift Only')),
                            ],
                            onChanged: (val) {
                              if (val != null) {
                                setState(() => draft.shift = val);
                              }
                            },
                          ),
                        ],
                      ],
                    ),
                  ),
                );
              }),

            const SizedBox(height: 8),
            Container(
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: const Color(0xFFEFF6FF),
                borderRadius: BorderRadius.circular(12),
                border: Border.all(color: const Color(0xFFBFDBFE)),
              ),
              child: Row(
                mainAxisAlignment: MainAxisAlignment.spaceBetween,
                children: [
                  Text(
                    '${activeSubs.length} product(s) • ${totalQty.toStringAsFixed(2)} units/day',
                    style: const TextStyle(fontSize: 12, fontWeight: FontWeight.bold, color: Color(0xFF1E3A8A)),
                  ),
                  Text(
                    'Est. ₹${totalDailyAmount.toStringAsFixed(2)}/day',
                    style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w900, color: Color(0xFF047857)),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 24),

            ElevatedButton(
              onPressed: _isSaving ? null : _saveCustomer,
              style: ElevatedButton.styleFrom(
                backgroundColor: const Color(0xFF0284C7),
                padding: const EdgeInsets.symmetric(vertical: 14),
              ),
              child: _isSaving
                  ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(color: Colors.white, strokeWidth: 2))
                  : Text(
                      isEdit ? 'Save Changes' : 'Create Customer',
                      style: const TextStyle(fontWeight: FontWeight.bold, color: Colors.white),
                    ),
            ),
          ],
        ),
      ),
    );
  }
}
