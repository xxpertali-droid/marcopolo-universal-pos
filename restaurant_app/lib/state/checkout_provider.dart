import 'package:flutter/foundation.dart';

import '../models/order.dart';

/// Holds the in-progress checkout draft (order type, address, payment method)
/// shared across the checkout → payment → confirmation flow.
class CheckoutProvider extends ChangeNotifier {
  OrderType _orderType = OrderType.delivery;
  String _address = '';
  PaymentMethod _paymentMethod = PaymentMethod.card;

  OrderType get orderType => _orderType;
  String get address => _address;
  PaymentMethod get paymentMethod => _paymentMethod;

  void setOrderType(OrderType type) {
    _orderType = type;
    notifyListeners();
  }

  void setAddress(String address) {
    _address = address;
    notifyListeners();
  }

  void setPaymentMethod(PaymentMethod method) {
    _paymentMethod = method;
    notifyListeners();
  }

  void reset() {
    _orderType = OrderType.delivery;
    _address = '';
    _paymentMethod = PaymentMethod.card;
    notifyListeners();
  }
}
