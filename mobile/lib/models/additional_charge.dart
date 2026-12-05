import '../core/utils/json_parsers.dart';

class AdditionalCharge {
  final int id;
  final String chargeName;
  final String chargeType; // 'flat_monthly', 'per_liter', 'per_delivery_day'
  final double amount;
  final bool isTaxable;
  final bool isActive;

  AdditionalCharge({
    required this.id,
    required this.chargeName,
    required this.chargeType,
    required this.amount,
    required this.isTaxable,
    required this.isActive,
  });

  factory AdditionalCharge.fromJson(Map<String, dynamic> json) {
    return AdditionalCharge(
      id: parseInt(json['id']),
      chargeName: json['charge_name']?.toString() ?? '',
      chargeType: json['charge_type']?.toString() ?? 'flat_monthly',
      amount: parseDouble(json['amount']),
      isTaxable: parseBool(json['is_taxable']),
      isActive: parseBool(json['is_active']),
    );
  }

  Map<String, dynamic> toJson() {
    return {
      'id': id,
      'charge_name': chargeName,
      'charge_type': chargeType,
      'amount': amount,
      'is_taxable': isTaxable ? 1 : 0,
      'is_active': isActive ? 1 : 0,
    };
  }

  String get formattedChargeType {
    switch (chargeType) {
      case 'flat_monthly':
        return 'Flat Monthly';
      case 'per_liter':
        return 'Per Liter';
      case 'per_delivery_day':
        return 'Per Delivery Day';
      default:
        return chargeType;
    }
  }
}
