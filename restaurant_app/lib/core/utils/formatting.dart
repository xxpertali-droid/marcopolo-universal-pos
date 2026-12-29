import 'package:intl/intl.dart';

/// Formats a double as a currency string, e.g. `$12.99`.
String formatMoney(double value) {
  final formatter = NumberFormat.currency(
    symbol: '\$',
    decimalDigits: 2,
  );
  return formatter.format(value);
}

/// Formats a [DateTime] as a friendly relative label, e.g. `Today, 7:30 PM`.
String formatOrderTime(DateTime time) {
  final now = DateTime.now();
  final today = DateTime(now.year, now.month, now.day);
  final thatDay = DateTime(time.year, time.month, time.day);
  final diff = today.difference(thatDay).inDays;
  final clock = DateFormat.jm().format(time);

  if (diff == 0) return 'Today, $clock';
  if (diff == 1) return 'Yesterday, $clock';
  return DateFormat('MMM d, h:mm a').format(time);
}
