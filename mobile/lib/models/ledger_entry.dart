import '../core/utils/json_parsers.dart';

class LedgerEntry {
  final int id;
  final String type; // 'opening_balance', 'invoice', or 'payment'
  final String date;
  final String description;
  final double debit;
  final double credit;
  final String status;
  final double balanceAfter;

  LedgerEntry({
    required this.id,
    required this.type,
    required this.date,
    required this.description,
    required this.debit,
    required this.credit,
    required this.status,
    required this.balanceAfter,
  });

  factory LedgerEntry.fromJson(Map<String, dynamic> json) {
    return LedgerEntry(
      id: parseInt(json['id']),
      type: json['type']?.toString() ?? 'invoice',
      date: json['date']?.toString() ?? '',
      description: json['description']?.toString() ?? '',
      debit: parseDouble(json['debit']),
      credit: parseDouble(json['credit']),
      status: json['status']?.toString() ?? '',
      balanceAfter: parseDouble(json['balance_after']),
    );
  }

  bool get isOpeningBalance => type == 'opening_balance';
  bool get isInvoice => type == 'invoice';
  bool get isPayment => type == 'payment';
}
