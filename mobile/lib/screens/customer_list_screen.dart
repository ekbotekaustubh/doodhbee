import 'package:flutter/material.dart';
import '../core/api/api_client.dart';
import '../core/constants/api_constants.dart';
import '../core/utils/customer_actions.dart';
import '../core/utils/json_parsers.dart';
import '../models/customer.dart';
import 'customer_csv_import_screen.dart';
import 'customer_form_screen.dart';
import 'customer_leave_screen.dart';
import 'customer_ledger_screen.dart';
import 'customer_milk_card_screen.dart';
import 'subscription_screen.dart';

class CustomerListScreen extends StatefulWidget {
  const CustomerListScreen({super.key});

  @override
  State<CustomerListScreen> createState() => _CustomerListScreenState();
}

class _CustomerListScreenState extends State<CustomerListScreen> {
  final ApiClient _api = ApiClient();
  final TextEditingController _searchController = TextEditingController();

  List<Customer> _customers = [];
  Map<String, dynamic>? _quota;
  bool _isLoading = false;
  String? _errorMessage;

  @override
  void initState() {
    super.initState();
    _loadCustomers();
  }

  Future<void> _loadCustomers() async {
    setState(() {
      _isLoading = true;
      _errorMessage = null;
    });

    try {
      final res = await _api.get(ApiConstants.customers, queryParameters: {
        'q': _searchController.text.trim(),
      });
      if (!mounted) return;

      if (res.success && res.data is List) {
        final list = (res.data as List)
            .whereType<Map>()
            .map((m) => Customer.fromJson(Map<String, dynamic>.from(m)))
            .toList();
        setState(() {
          _customers = list;
          _quota = res.meta?['quota'] is Map ? Map<String, dynamic>.from(res.meta!['quota'] as Map) : null;
        });
      } else {
        setState(() => _errorMessage = res.error ?? 'Failed to load customers');
      }
    } catch (e) {
      if (mounted) {
        setState(() => _errorMessage = 'Failed to parse customers: $e');
      }
    } finally {
      if (mounted) {
        setState(() => _isLoading = false);
      }
    }
  }

  Future<void> _openAddCustomer() async {
    final activeCount = parseInt(_quota?['active_customers'], _customers.where((c) => c.status == 'active').length);
    final maxAllowed = parseInt(_quota?['max_allowed'], 5);
    final canAdd = _quota == null ? true : parseBool(_quota?['can_add'], activeCount < maxAllowed);
    final remainingSlots = _quota == null ? 1 : parseInt(_quota?['remaining_slots'], maxAllowed - activeCount);

    if (!canAdd || remainingSlots <= 0) {
      final isExpired = parseBool(_quota?['is_expired']);
      final planName = _quota?['plan_name']?.toString() ?? 'Free';
      final goUpgrade = await showDialog<bool>(
        context: context,
        builder: (ctx) => AlertDialog(
          title: Text(isExpired ? '⚠️ Subscription Expired' : '⚡ Customer Quota Reached'),
          content: Text(
            isExpired
                ? 'Your $planName subscription expired and reverted to the free limit ($activeCount/$maxAllowed active). Renew or upgrade to add more active customers.'
                : 'You have reached the $maxAllowed active customer limit on your $planName plan. Upgrade your plan to add more customers.',
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(ctx, false),
              child: const Text('Cancel'),
            ),
            ElevatedButton(
              onPressed: () => Navigator.pop(ctx, true),
              child: Text(isExpired ? 'Renew / Upgrade' : 'View Plans ⚡'),
            ),
          ],
        ),
      );

      if (goUpgrade == true && mounted) {
        await Navigator.push(
          context,
          MaterialPageRoute(builder: (_) => const SubscriptionScreen()),
        );
        _loadCustomers();
      }
      return;
    }

    final added = await Navigator.push(
      context,
      MaterialPageRoute(builder: (_) => CustomerFormScreen(quota: _quota)),
    );
    if (added == true) _loadCustomers();
  }

  Future<void> _openCsvImport() async {
    final changed = await Navigator.push(
      context,
      MaterialPageRoute(builder: (_) => CustomerCsvImportScreen(initialQuota: _quota)),
    );
    if (changed == true) _loadCustomers();
  }

  @override
  Widget build(BuildContext context) {
    final activeCount = parseInt(_quota?['active_customers'], _customers.where((c) => c.status == 'active').length);
    final maxAllowed = parseInt(_quota?['max_allowed'], 5);
    final remainingSlots = (_quota?['remaining_slots'] != null)
        ? parseInt(_quota?['remaining_slots'])
        : (maxAllowed - activeCount).clamp(0, maxAllowed);
    final isExpired = parseBool(_quota?['is_expired']);
    final isAtLimit = !parseBool(_quota?['can_add'], activeCount < maxAllowed) || remainingSlots <= 0;

    return Scaffold(
      appBar: AppBar(
        title: const Text('👥 Customers & Roster'),
        actions: [
          IconButton(
            icon: const Icon(Icons.upload_file_outlined),
            tooltip: 'Import / Export CSV',
            onPressed: _openCsvImport,
          ),
          IconButton(
            icon: const Icon(Icons.add),
            tooltip: 'Add Customer',
            onPressed: _openAddCustomer,
          ),
        ],
      ),
      body: Column(
        children: [
          // Quota Usage Banner
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
            color: (isExpired || isAtLimit) ? const Color(0xFFFEF2F2) : const Color(0xFFEFF6FF),
            child: Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                Expanded(
                  child: Text(
                    isExpired
                        ? 'Subscription Expired: $activeCount / $maxAllowed Active ($remainingSlots left)'
                        : 'Plan Quota: $activeCount / $maxAllowed Customers ($remainingSlots free slots)',
                    style: TextStyle(
                      fontWeight: FontWeight.bold,
                      fontSize: 12,
                      color: (isExpired || isAtLimit) ? const Color(0xFF991B1B) : const Color(0xFF1E40AF),
                    ),
                  ),
                ),
                InkWell(
                  onTap: () async {
                    await Navigator.push(
                      context,
                      MaterialPageRoute(builder: (_) => const SubscriptionScreen()),
                    );
                    _loadCustomers();
                  },
                  child: Container(
                    padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
                    decoration: BoxDecoration(
                      color: (isExpired || isAtLimit) ? const Color(0xFFDC2626) : const Color(0xFF0284C7),
                      borderRadius: BorderRadius.circular(6),
                    ),
                    child: Text(
                      isExpired ? 'Renew ⚡' : 'Upgrade ⚡',
                      style: const TextStyle(fontSize: 11, fontWeight: FontWeight.bold, color: Colors.white),
                    ),
                  ),
                ),
              ],
            ),
          ),

          // Search Bar
          Padding(
            padding: const EdgeInsets.all(12),
            child: TextField(
              controller: _searchController,
              onChanged: (_) => _loadCustomers(),
              decoration: InputDecoration(
                prefixIcon: const Icon(Icons.search, size: 20),
                hintText: 'Search by name, phone, or route...',
                border: OutlineInputBorder(borderRadius: BorderRadius.circular(12)),
                contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
              ),
            ),
          ),

          // Customer Cards
          Expanded(
            child: _isLoading
                ? const Center(child: CircularProgressIndicator())
                : _errorMessage != null
                    ? Center(
                        child: Padding(
                          padding: const EdgeInsets.all(24),
                          child: Column(
                            mainAxisAlignment: MainAxisAlignment.center,
                            children: [
                              Text(_errorMessage!, style: const TextStyle(color: Colors.red), textAlign: TextAlign.center),
                              const SizedBox(height: 12),
                              ElevatedButton(onPressed: _loadCustomers, child: const Text('Retry')),
                            ],
                          ),
                        ),
                      )
                    : _customers.isEmpty
                        ? const Center(child: Text('No customers found'))
                        : RefreshIndicator(
                        onRefresh: _loadCustomers,
                        child: ListView.builder(
                          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
                          itemCount: _customers.length,
                          itemBuilder: (context, idx) {
                            final c = _customers[idx];
                            return Card(
                              margin: const EdgeInsets.symmetric(vertical: 5),
                              child: ListTile(
                                leading: CircleAvatar(
                                  backgroundColor: c.status == 'active' ? const Color(0xFF0284C7) : Colors.grey,
                                  foregroundColor: Colors.white,
                                  child: Text(c.name.isNotEmpty ? c.name[0].toUpperCase() : 'C'),
                                ),
                                title: Text(
                                  c.name,
                                  style: const TextStyle(fontWeight: FontWeight.bold),
                                ),
                                subtitle: Column(
                                  crossAxisAlignment: CrossAxisAlignment.start,
                                  children: [
                                    Text('${c.phone} • ${c.routeName}'),
                                    const SizedBox(height: 2),
                                    Text(
                                      c.balanceDue > 0.009
                                          ? 'Daily: ${c.totalDailyQuantity.toStringAsFixed(1)}L (${c.milkTypes}) • Due: ₹${c.balanceDue.toStringAsFixed(0)}'
                                          : 'Daily: ${c.totalDailyQuantity.toStringAsFixed(1)}L (${c.milkTypes})',
                                      style: TextStyle(
                                        fontSize: 11,
                                        fontWeight: FontWeight.bold,
                                        color: c.balanceDue > 0.009 ? const Color(0xFFDC2626) : const Color(0xFF0284C7),
                                      ),
                                    ),
                                  ],
                                ),
                                trailing: PopupMenuButton<String>(
                                  onSelected: (val) async {
                                    if (val == 'edit') {
                                      final updated = await Navigator.push(
                                        context,
                                        MaterialPageRoute(builder: (_) => CustomerFormScreen(customer: c, quota: _quota)),
                                      );
                                      if (updated == true) _loadCustomers();
                                    } else if (val == 'vacation') {
                                      Navigator.push(
                                        context,
                                        MaterialPageRoute(builder: (_) => CustomerLeaveScreen(customerId: c.id, customerName: c.name)),
                                      );
                                    } else if (val == 'ledger') {
                                      await Navigator.push(
                                        context,
                                        MaterialPageRoute(builder: (_) => CustomerLedgerScreen(customerId: c.id, customerName: c.name)),
                                      );
                                      _loadCustomers();
                                    } else if (val == 'milk_card') {
                                      Navigator.push(
                                        context,
                                        MaterialPageRoute(
                                          builder: (_) => CustomerMilkCardScreen(
                                            customerId: c.id,
                                            customerName: c.name,
                                          ),
                                        ),
                                      );
                                    } else if (val == 'delete') {
                                      final deleted = await confirmAndDeleteCustomer(
                                        context: context,
                                        api: _api,
                                        customer: c,
                                      );
                                      if (deleted) _loadCustomers();
                                    }
                                  },
                                  itemBuilder: (_) => [
                                    const PopupMenuItem(value: 'milk_card', child: Text('📅 Monthly Milk Card (1–31)')),
                                    const PopupMenuItem(value: 'edit', child: Text('✏️ Edit Profile')),
                                    const PopupMenuItem(value: 'ledger', child: Text('📜 Customer Ledger')),
                                    const PopupMenuItem(value: 'vacation', child: Text('🏖 Vacation / Pause')),
                                    const PopupMenuItem(
                                      value: 'delete',
                                      child: Text('🗑️ Delete Customer', style: TextStyle(color: Color(0xFFDC2626))),
                                    ),
                                  ],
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
