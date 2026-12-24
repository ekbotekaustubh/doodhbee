import 'dart:async';
import 'dart:math';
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
  Timer? _searchDebounce;
  int _requestId = 0;

  List<Customer> _customers = [];
  Map<String, dynamic>? _quota;
  int _currentPage = 1;
  int _perPage = 25;
  int _totalItems = 0;
  int _totalPages = 1;
  bool _isLoading = false;
  String? _errorMessage;

  @override
  void initState() {
    super.initState();
    _loadCustomers();
  }

  @override
  void dispose() {
    _searchDebounce?.cancel();
    _searchController.dispose();
    super.dispose();
  }

  void _onSearchChanged(String _) {
    _searchDebounce?.cancel();
    setState(() {});
    _searchDebounce = Timer(const Duration(milliseconds: 300), () {
      _loadCustomers(page: 1);
    });
  }

  void _clearSearch() {
    _searchDebounce?.cancel();
    _searchController.clear();
    _loadCustomers(page: 1);
  }

  Future<void> _loadCustomers({int? page}) async {
    final targetPage = page ?? _currentPage;
    final reqId = ++_requestId;

    setState(() {
      _isLoading = true;
      _errorMessage = null;
    });

    try {
      final res = await _api.get(ApiConstants.customers, queryParameters: {
        'q': _searchController.text.trim(),
        'page': targetPage,
        'per_page': _perPage,
      });
      if (!mounted || reqId != _requestId) return;

      if (res.success && res.data is List) {
        final list = (res.data as List)
            .whereType<Map>()
            .map((m) => Customer.fromJson(Map<String, dynamic>.from(m)))
            .toList();
        final pag = res.meta?['pagination'] is Map
            ? Map<String, dynamic>.from(res.meta!['pagination'] as Map)
            : null;
        setState(() {
          _customers = list;
          _quota = res.meta?['quota'] is Map ? Map<String, dynamic>.from(res.meta!['quota'] as Map) : null;
          _currentPage = parseInt(pag?['current_page'], targetPage);
          _totalItems = parseInt(pag?['total_items'], parseInt(res.meta?['total_count'], list.length));
          _totalPages = max(1, parseInt(pag?['total_pages'], (_totalItems / _perPage).ceil()));
        });
      } else {
        setState(() => _errorMessage = res.error ?? 'Failed to load customers');
      }
    } catch (e) {
      if (mounted && reqId == _requestId) {
        setState(() => _errorMessage = 'Failed to parse customers: $e');
      }
    } finally {
      if (mounted && reqId == _requestId) {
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

          // Search Bar (searches across all pages via API)
          Padding(
            padding: const EdgeInsets.all(12),
            child: TextField(
              controller: _searchController,
              onChanged: _onSearchChanged,
              onSubmitted: (_) {
                _searchDebounce?.cancel();
                _loadCustomers(page: 1);
              },
              textInputAction: TextInputAction.search,
              decoration: InputDecoration(
                prefixIcon: const Icon(Icons.search, size: 20),
                suffixIcon: _searchController.text.isNotEmpty
                    ? IconButton(
                        icon: const Icon(Icons.close, size: 18),
                        tooltip: 'Clear search',
                        onPressed: _clearSearch,
                      )
                    : null,
                hintText: 'Search by name, phone, address, or route...',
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
                              ElevatedButton(onPressed: () => _loadCustomers(), child: const Text('Retry')),
                            ],
                          ),
                        ),
                      )
                    : _customers.isEmpty
                        ? Center(
                            child: Column(
                              mainAxisAlignment: MainAxisAlignment.center,
                              children: [
                                Text(
                                  _searchController.text.trim().isNotEmpty
                                      ? 'No customers matching "${_searchController.text.trim()}"'
                                      : 'No customers found',
                                ),
                                if (_searchController.text.trim().isNotEmpty) ...[
                                  const SizedBox(height: 8),
                                  TextButton.icon(
                                    onPressed: _clearSearch,
                                    icon: const Icon(Icons.close, size: 16),
                                    label: const Text('Clear Search'),
                                  ),
                                ],
                              ],
                            ),
                          )
                        : RefreshIndicator(
                        onRefresh: () => _loadCustomers(),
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
                                          ? 'Daily: ${formatQty(c.totalDailyQuantity)}L (${c.milkTypes}) • Due: ₹${c.balanceDue.toStringAsFixed(0)}'
                                          : 'Daily: ${formatQty(c.totalDailyQuantity)}L (${c.milkTypes})',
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

          // Pagination Controls
          if (!_isLoading && _totalItems > 0)
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
              decoration: const BoxDecoration(
                color: Colors.white,
                border: Border(top: BorderSide(color: Color(0xFFE2E8F0))),
              ),
              child: Row(
                children: [
                  Expanded(
                    child: Text(
                      'Page $_currentPage/$_totalPages (${(_currentPage - 1) * _perPage + 1}-${min(_totalItems, _currentPage * _perPage)} of $_totalItems)',
                      style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: Color(0xFF475569)),
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
                  DropdownButtonHideUnderline(
                    child: DropdownButton<int>(
                      value: _perPage,
                      isDense: true,
                      style: const TextStyle(fontSize: 12, fontWeight: FontWeight.bold, color: Color(0xFF334155)),
                      items: const [10, 25, 50, 100]
                          .map((opt) => DropdownMenuItem(value: opt, child: Text('$opt/pg')))
                          .toList(),
                      onChanged: (val) {
                        if (val != null && val != _perPage) {
                          setState(() => _perPage = val);
                          _loadCustomers(page: 1);
                        }
                      },
                    ),
                  ),
                  const SizedBox(width: 6),
                  IconButton.outlined(
                    visualDensity: VisualDensity.compact,
                    icon: const Icon(Icons.chevron_left, size: 20),
                    onPressed: _currentPage > 1
                        ? () => _loadCustomers(page: _currentPage - 1)
                        : null,
                  ),
                  const SizedBox(width: 4),
                  IconButton.outlined(
                    visualDensity: VisualDensity.compact,
                    icon: const Icon(Icons.chevron_right, size: 20),
                    onPressed: _currentPage < _totalPages
                        ? () => _loadCustomers(page: _currentPage + 1)
                        : null,
                  ),
                ],
              ),
            ),
        ],
      ),
    );
  }
}
