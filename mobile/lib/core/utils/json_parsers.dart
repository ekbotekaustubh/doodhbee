/// Safe JSON conversion helpers to handle numeric strings (e.g. MySQL DECIMAL/SUM)
/// and mixed num/int/bool payloads without throwing TypeError.
double parseDouble(dynamic value, [double fallback = 0.0]) {
  if (value == null) return fallback;
  if (value is num) return value.toDouble();
  return double.tryParse(value.toString().trim()) ?? fallback;
}

double? parseNullableDouble(dynamic value) {
  if (value == null) return null;
  if (value is num) return value.toDouble();
  return double.tryParse(value.toString().trim());
}

int parseInt(dynamic value, [int fallback = 0]) {
  if (value == null) return fallback;
  if (value is int) return value;
  if (value is num) return value.toInt();
  final str = value.toString().trim();
  return int.tryParse(str) ?? double.tryParse(str)?.toInt() ?? fallback;
}

int? parseNullableInt(dynamic value) {
  if (value == null) return null;
  if (value is int) return value;
  if (value is num) return value.toInt();
  final str = value.toString().trim();
  if (str.isEmpty) return null;
  return int.tryParse(str) ?? double.tryParse(str)?.toInt();
}

bool parseBool(dynamic value, [bool fallback = false]) {
  if (value == null) return fallback;
  if (value is bool) return value;
  if (value is num) return value != 0;
  final str = value.toString().trim().toLowerCase();
  if (str == '1' || str == 'true' || str == 'yes') return true;
  if (str == '0' || str == 'false' || str == 'no') return false;
  return fallback;
}
