import '../core/utils/json_parsers.dart';

class DeliveryItem {
  final int? localId;
  final int? serverId;
  final int customerId;
  final String customerName;
  final String customerPhone;
  final String address;
  final String routeName;
  final int productId;
  final String productName;
  final String unit;
  final String deliveryDate;
  final String shift;
  final double quantity;
  final String status;
  final String notes;
  final bool isOnLeave;
  final bool synced;

  DeliveryItem({
    this.localId,
    this.serverId,
    required this.customerId,
    required this.customerName,
    required this.customerPhone,
    required this.address,
    required this.routeName,
    required this.productId,
    required this.productName,
    required this.unit,
    required this.deliveryDate,
    required this.shift,
    required this.quantity,
    required this.status,
    required this.notes,
    required this.isOnLeave,
    required this.synced,
  });

  factory DeliveryItem.fromMap(Map<String, dynamic> map) {
    return DeliveryItem(
      localId: parseNullableInt(map['local_id']),
      serverId: parseNullableInt(map['server_id']),
      customerId: parseInt(map['customer_id']),
      customerName: map['customer_name']?.toString() ?? 'Customer',
      customerPhone: map['customer_phone']?.toString() ?? '',
      address: map['address']?.toString() ?? '',
      routeName: map['route_name']?.toString() ?? 'Main Route',
      productId: parseInt(map['product_id'], 1),
      productName: map['product_name']?.toString() ?? 'Fresh Milk',
      unit: map['unit']?.toString() ?? 'L',
      deliveryDate: map['delivery_date']?.toString() ?? '',
      shift: map['shift']?.toString() ?? 'morning',
      quantity: parseDouble(map['quantity']),
      status: map['status']?.toString() ?? 'pending',
      notes: map['notes']?.toString() ?? '',
      isOnLeave: parseBool(map['is_on_leave']),
      synced: parseBool(map['synced']),
    );
  }

  DeliveryItem copyWith({
    String? status,
    double? quantity,
    String? notes,
    bool? synced,
  }) {
    return DeliveryItem(
      localId: localId,
      serverId: serverId,
      customerId: customerId,
      customerName: customerName,
      customerPhone: customerPhone,
      address: address,
      routeName: routeName,
      productId: productId,
      productName: productName,
      unit: unit,
      deliveryDate: deliveryDate,
      shift: shift,
      quantity: quantity ?? this.quantity,
      status: status ?? this.status,
      notes: notes ?? this.notes,
      isOnLeave: isOnLeave,
      synced: synced ?? this.synced,
    );
  }

  Map<String, dynamic> toMap() {
    return {
      if (localId != null) 'local_id': localId,
      if (serverId != null) 'server_id': serverId,
      'customer_id': customerId,
      'customer_name': customerName,
      'customer_phone': customerPhone,
      'address': address,
      'route_name': routeName,
      'product_id': productId,
      'product_name': productName,
      'unit': unit,
      'delivery_date': deliveryDate,
      'shift': shift,
      'quantity': quantity,
      'status': status,
      'notes': notes,
      'is_on_leave': isOnLeave ? 1 : 0,
      'synced': synced ? 1 : 0,
    };
  }
}
