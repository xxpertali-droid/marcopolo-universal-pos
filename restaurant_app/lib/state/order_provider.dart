import 'package:flutter/foundation.dart';

import '../models/order.dart';
import 'cart_provider.dart';

/// Holds placed orders and places new ones from the cart.
class OrderProvider extends ChangeNotifier {
  final List<Order> _orders = [];

  List<Order> get orders => List.unmodifiable(_orders);

  /// Builds an [Order] from the cart, clears the cart, and returns the order.
  ///
  /// Price breakdown: 5% tax, plus a delivery fee for delivery orders.
  Order placeOrder({
    required CartProvider cart,
    required OrderType type,
    required PaymentMethod paymentMethod,
    String address = '',
    String customerName = '',
  }) {
    final subtotal = cart.subtotal;
    final tax = subtotal * 0.05;
    final deliveryFee = type == OrderType.delivery ? 2.99 : 0.0;
    final total = subtotal + tax + deliveryFee;

    final order = Order(
      id: _generateId(),
      items: cart.items,
      subtotal: subtotal,
      tax: tax,
      deliveryFee: deliveryFee,
      total: total,
      status: OrderStatus.preparing,
      type: type,
      paymentMethod: paymentMethod,
      createdAt: DateTime.now(),
      customerName: customerName,
      address: address,
    );

    _orders.insert(0, order);
    cart.clear();
    notifyListeners();
    return order;
  }

  String _generateId() {
    final now = DateTime.now();
    final stamp = now.millisecondsSinceEpoch % 100000;
    return 'ORD-${now.month.toString().padLeft(2, '0')}-$stamp';
  }
}
