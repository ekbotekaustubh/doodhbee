import '../core/utils/json_parsers.dart';

class Product {
  final int id;
  final String name;
  final String code;
  final String unit;
  final double defaultRate;
  final int sortOrder;
  final bool isActive;

  Product({
    required this.id,
    required this.name,
    required this.code,
    required this.unit,
    required this.defaultRate,
    this.sortOrder = 0,
    required this.isActive,
  });

  factory Product.fromJson(Map<String, dynamic> json) {
    return Product(
      id: parseInt(json['id']),
      name: json['name']?.toString() ?? '',
      code: json['code']?.toString() ?? '',
      unit: json['unit']?.toString() ?? 'L',
      defaultRate: parseDouble(json['default_rate']),
      sortOrder: parseInt(json['sort_order']),
      isActive: parseBool(json['is_active']),
    );
  }

  Map<String, dynamic> toJson() {
    return {
      'id': id,
      'name': name,
      'code': code,
      'unit': unit,
      'default_rate': defaultRate,
      'sort_order': sortOrder,
      'is_active': isActive ? 1 : 0,
    };
  }

  Product copyWith({
    int? id,
    String? name,
    String? code,
    String? unit,
    double? defaultRate,
    int? sortOrder,
    bool? isActive,
  }) {
    return Product(
      id: id ?? this.id,
      name: name ?? this.name,
      code: code ?? this.code,
      unit: unit ?? this.unit,
      defaultRate: defaultRate ?? this.defaultRate,
      sortOrder: sortOrder ?? this.sortOrder,
      isActive: isActive ?? this.isActive,
    );
  }
}
