import 'menu_item.dart';

/// A [MenuItem] as it sits in the shopping cart, with a quantity.
class CartItem {
  const CartItem({
    required this.menuItem,
    this.quantity = 1,
    this.notes = '',
  });

  final MenuItem menuItem;
  final int quantity;
  final String notes;

  double get lineTotal => menuItem.price * quantity;

  CartItem copyWith({int? quantity, String? notes}) => CartItem(
        menuItem: menuItem,
        quantity: quantity ?? this.quantity,
        notes: notes ?? this.notes,
      );
}
