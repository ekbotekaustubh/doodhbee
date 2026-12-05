import '../core/utils/json_parsers.dart';

class Invoice {
  final int id;
  final int customerId;
  final String customerName;
  final String customerPhone;
  final String? customerAddress;
  final int month;
  final int year;
  final double totalUnits;
  final double subtotalAmount;
  final double taxAmount;
  final double extraCharges;
  final double previousBalance;
  final double finalAmount;
  final double paidAmount;
  final double balanceDue;
  final String paymentStatus;
  final String? generatedAt;

  Invoice({
    required this.id,
    required this.customerId,
    required this.customerName,
    required this.customerPhone,
    this.customerAddress,
    required this.month,
    required this.year,
    required this.totalUnits,
    required this.subtotalAmount,
    required this.taxAmount,
    required this.extraCharges,
    this.previousBalance = 0.0,
    required this.finalAmount,
    required this.paidAmount,
    required this.balanceDue,
    required this.paymentStatus,
    this.generatedAt,
  });

  bool get isPaid => paymentStatus == 'paid';
  bool get isPartial => paymentStatus == 'partial';

  factory Invoice.fromJson(Map<String, dynamic> json) {
    final finalAmt = parseDouble(json['final_amount']);
    final paidAmt = parseDouble(json['paid_amount']);
    final rawBal = json['balance_due'] ?? json['balance_remaining'];
    final balDue = rawBal != null
        ? parseDouble(rawBal)
        : (finalAmt - paidAmt > 0 ? finalAmt - paidAmt : 0.0);

    return Invoice(
      id: parseInt(json['id']),
      customerId: parseInt(json['customer_id']),
      customerName: json['customer_name']?.toString() ?? 'Customer',
      customerPhone: json['customer_phone']?.toString() ?? '',
      customerAddress: json['customer_address']?.toString(),
      month: parseInt(json['billing_month'], 1),
      year: parseInt(json['billing_year'], 2026),
      totalUnits: parseDouble(json['total_units']),
      subtotalAmount: parseDouble(json['milk_subtotal'] ?? json['subtotal_amount']),
      taxAmount: parseDouble(json['tax_amount']),
      extraCharges: parseDouble(json['additional_charges_total'] ?? json['extra_charges']),
      previousBalance: parseDouble(json['previous_balance']),
      finalAmount: finalAmt,
      paidAmount: paidAmt,
      balanceDue: balDue,
      paymentStatus: json['payment_status']?.toString() ?? 'unpaid',
      generatedAt: json['generated_at']?.toString(),
    );
  }
}
