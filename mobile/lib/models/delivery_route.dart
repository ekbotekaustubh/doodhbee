import '../core/utils/json_parsers.dart';

class DeliveryRoute {
  final int id;
  final int tenantId;
  final String name;
  final String? description;
  final int sortOrder;
  final bool isActive;
  final int customerCount;
  final int activeCustomerCount;
  final bool isDefault;

  DeliveryRoute({
    required this.id,
    required this.tenantId,
    required this.name,
    this.description,
    this.sortOrder = 0,
    this.isActive = true,
    this.customerCount = 0,
    this.activeCustomerCount = 0,
    this.isDefault = false,
  });

  factory DeliveryRoute.fromJson(Map<String, dynamic> json) {
    final name = json['name']?.toString() ?? '';
    return DeliveryRoute(
      id: parseInt(json['id']),
      tenantId: parseInt(json['tenant_id']),
      name: name,
      description: json['description']?.toString(),
      sortOrder: parseInt(json['sort_order']),
      isActive: parseBool(json['is_active'], true),
      customerCount: parseInt(json['customer_count']),
      activeCustomerCount: parseInt(json['active_customer_count']),
      isDefault: parseBool(json['is_default']) || name == 'Main Route',
    );
  }

  Map<String, dynamic> toJson() {
    return {
      'id': id,
      'tenant_id': tenantId,
      'name': name,
      'description': description,
      'sort_order': sortOrder,
      'is_active': isActive,
      'is_default': isDefault,
    };
  }
}
