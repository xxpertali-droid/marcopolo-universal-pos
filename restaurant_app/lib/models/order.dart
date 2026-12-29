import 'cart_item.dart';

enum OrderStatus { preparing, ready, delivered, cancelled }

enum OrderType { delivery, pickup }

enum PaymentMethod { card, cash, mobileWallet }

/// A placed order with a full price breakdown.
class Order {
  const Order({
    required this.id,
    required this.items,
    required this.subtotal,
    required this.tax,
    required this.deliveryFee,
    required this.total,
    required this.status,
    required this.type,
    required this.paymentMethod,
    required this.createdAt,
    this.customerName = '',
    this.address = '',
  });

  final String id;
  final List<CartItem> items;
  final double subtotal;
  final double tax;
  final double deliveryFee;
  final double total;
  final OrderStatus status;
  final OrderType type;
  final PaymentMethod paymentMethod;
  final DateTime createdAt;
  final String customerName;
  final String address;
}
