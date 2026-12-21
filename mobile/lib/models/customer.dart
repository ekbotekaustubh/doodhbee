import '../core/utils/json_parsers.dart';

class CustomerSubscription {
  final int id;
  final int productId;
  final String productName;
  final String productCode;
  final String unit;
  final double defaultQuantity;
  final double? customRate;
  final double effectiveRate;
  final String shift;

  CustomerSubscription({
    required this.id,
    required this.productId,
    required this.productName,
    required this.productCode,
    required this.unit,
    required this.defaultQuantity,
    this.customRate,
    required this.effectiveRate,
    required this.shift,
  });

  factory CustomerSubscription.fromJson(Map<String, dynamic> json) {
    return CustomerSubscription(
      id: parseInt(json['id']),
      productId: parseInt(json['product_id']),
      productName: json['product_name']?.toString() ?? 'Milk',
      productCode: json['product_code']?.toString() ?? 'cow',
      unit: json['unit']?.toString() ?? 'L',
      defaultQuantity: parseDouble(json['default_quantity'], 1.0),
      customRate: parseNullableDouble(json['custom_rate']),
      effectiveRate: parseDouble(json['effective_rate'], 60.0),
      shift: json['shift']?.toString() ?? 'both',
    );
  }
}

class Customer {
  final int id;
  final int? routeId;
  final String name;
  final String phone;
  final String address;
  final String routeName;
  final String milkTypes;
  final String status;
  final List<CustomerSubscription> subscriptions;
  final double totalDailyQuantity;
  final double openingBalance;
  final String? openingBalanceNote;
  final double balanceDue;

  Customer({
    required this.id,
    this.routeId,
    required this.name,
    required this.phone,
    required this.address,
    required this.routeName,
    required this.milkTypes,
    required this.status,
    required this.subscriptions,
    required this.totalDailyQuantity,
    this.openingBalance = 0.0,
    this.openingBalanceNote,
    this.balanceDue = 0.0,
  });

  factory Customer.fromJson(Map<String, dynamic> json) {
    final rawSubs = json['subscriptions'] is List ? (json['subscriptions'] as List) : [];
    final subs = rawSubs
        .whereType<Map>()
        .map((s) => CustomerSubscription.fromJson(Map<String, dynamic>.from(s)))
        .toList();

    final rawNote = json['opening_balance_note']?.toString().trim();
    return Customer(
      id: parseInt(json['id']),
      routeId: parseNullableInt(json['route_id']),
      name: json['name']?.toString() ?? '',
      phone: json['phone']?.toString() ?? '',
      address: json['address']?.toString() ?? '',
      routeName: json['route_name']?.toString() ?? 'Main Route',
      milkTypes: json['milk_types']?.toString() ?? 'cow',
      status: json['status']?.toString() ?? 'active',
      subscriptions: subs,
      totalDailyQuantity: json['total_daily_quantity'] != null
          ? parseDouble(json['total_daily_quantity'])
          : subs.fold(0.0, (sum, s) => sum + s.defaultQuantity),
      openingBalance: parseDouble(json['opening_balance']),
      openingBalanceNote: (rawNote != null && rawNote.isNotEmpty) ? rawNote : null,
      balanceDue: parseDouble(json['balance_due']),
    );
  }
}
