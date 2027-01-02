import 'package:flutter/foundation.dart';

import '../models/cart_item.dart';
import '../models/menu_item.dart';

/// Holds the user's cart. Exposes totals and quantity operations.
class CartProvider extends ChangeNotifier {
  final List<CartItem> _items = [];

  List<CartItem> get items => List.unmodifiable(_items);
  bool get isEmpty => _items.isEmpty;
  int get itemCount => _items.fold(0, (sum, i) => sum + i.quantity);
  double get subtotal => _items.fold(0.0, (sum, i) => sum + i.lineTotal);

  void add(MenuItem item) {
    final index = _indexOf(item.id);
    if (index >= 0) {
      final existing = _items[index];
      _items[index] = existing.copyWith(quantity: existing.quantity + 1);
    } else {
      _items.add(CartItem(menuItem: item));
    }
    notifyListeners();
  }

  void increment(String itemId) {
    final index = _indexOf(itemId);
    if (index < 0) return;
    final existing = _items[index];
    _items[index] = existing.copyWith(quantity: existing.quantity + 1);
    notifyListeners();
  }

  /// Decrements quantity, removing the line when it reaches zero.
  void decrement(String itemId) {
    final index = _indexOf(itemId);
    if (index < 0) return;
    final existing = _items[index];
    if (existing.quantity <= 1) {
      _items.removeAt(index);
    } else {
      _items[index] = existing.copyWith(quantity: existing.quantity - 1);
    }
    notifyListeners();
  }

  void remove(String itemId) {
    final index = _indexOf(itemId);
    if (index < 0) return;
    _items.removeAt(index);
    notifyListeners();
  }

  void clear() {
    _items.clear();
    notifyListeners();
  }

  int quantityOf(String itemId) {
    final index = _indexOf(itemId);
    return index < 0 ? 0 : _items[index].quantity;
  }

  int _indexOf(String itemId) =>
      _items.indexWhere((i) => i.menuItem.id == itemId);
}
