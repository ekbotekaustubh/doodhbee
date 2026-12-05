import 'package:flutter/material.dart';
import '../core/api/api_client.dart';
import '../core/constants/api_constants.dart';
import '../core/utils/json_parsers.dart';
import '../models/customer.dart';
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

  @override
  Widget build(BuildContext context) {
    final activeCount = parseInt(_quota?['active_customers'], _customers.where((c) => c.status == 'active').length);
    final maxAllowed = parseInt(_quota?['max_allowed'], 5);

    return Scaffold(
      appBar: AppBar(
        title: const Text('👥 Customers & Roster'),
        actions: [
          IconButton(
            icon: const Icon(Icons.add),
            tooltip: 'Add Customer',
            onPressed: () async {
              final added = await Navigator.push(
                context,
                MaterialPageRoute(builder: (_) => const CustomerFormScreen()),
              );
              if (added == true) _loadCustomers();
            },
          ),
        ],
      ),
      body: Column(
        children: [
          // Quota Usage Banner
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
            color: const Color(0xFFEFF6FF),
            child: Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                Expanded(
                  child: Text(
                    'Plan Quota: $activeCount / $maxAllowed Customers (${maxAllowed - activeCount} free slots)',
                    style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 12, color: Color(0xFF1E40AF)),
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
                      color: const Color(0xFF0284C7),
                      borderRadius: BorderRadius.circular(6),
                    ),
                    child: const Text(
                      'Upgrade ⚡',
                      style: TextStyle(fontSize: 11, fontWeight: FontWeight.bold, color: Colors.white),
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
                                        MaterialPageRoute(builder: (_) => CustomerFormScreen(customer: c)),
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
                                    }
                                  },
                                  itemBuilder: (_) => [
                                    const PopupMenuItem(value: 'milk_card', child: Text('📅 Monthly Milk Card (1–31)')),
                                    const PopupMenuItem(value: 'edit', child: Text('✏️ Edit Profile')),
                                    const PopupMenuItem(value: 'ledger', child: Text('📜 Customer Ledger')),
                                    const PopupMenuItem(value: 'vacation', child: Text('🏖 Vacation / Pause')),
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
