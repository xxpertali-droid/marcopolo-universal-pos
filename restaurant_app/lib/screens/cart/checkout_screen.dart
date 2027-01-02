import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/theme/app_theme.dart';
import '../../core/utils/formatting.dart';
import '../../models/cart_item.dart';
import '../../models/order.dart';
import '../../state/cart_provider.dart';
import '../../state/checkout_provider.dart';
import 'payment_screen.dart';

/// Checkout: choose delivery or pickup, enter an address, review the summary.
class CheckoutScreen extends StatefulWidget {
  const CheckoutScreen({super.key});

  static const route = '/checkout';

  @override
  State<CheckoutScreen> createState() => _CheckoutScreenState();
}

class _CheckoutScreenState extends State<CheckoutScreen> {
  final _addressController = TextEditingController();

  @override
  void dispose() {
    _addressController.dispose();
    super.dispose();
  }

  void _continue() {
    final checkout = context.read<CheckoutProvider>();
    final address = _addressController.text.trim();
    if (checkout.orderType == OrderType.delivery && address.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Enter a delivery address.')),
      );
      return;
    }
    checkout.setAddress(address);
    Navigator.of(context).push(
      MaterialPageRoute<void>(builder: (_) => const PaymentScreen()),
    );
  }

  @override
  Widget build(BuildContext context) {
    final cart = context.watch<CartProvider>();
    final checkout = context.watch<CheckoutProvider>();

    final deliveryFee =
        checkout.orderType == OrderType.delivery ? 2.99 : 0.0;
    final subtotal = cart.subtotal;
    final tax = subtotal * 0.05;
    final total = subtotal + tax + deliveryFee;

    return Scaffold(
      appBar: AppBar(title: const Text('Checkout')),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          _OrderTypeSelector(
            orderType: checkout.orderType,
            onChanged: checkout.setOrderType,
          ),
          const SizedBox(height: 16),
          if (checkout.orderType == OrderType.delivery) ...[
            TextField(
              controller: _addressController,
              decoration: const InputDecoration(
                labelText: 'Delivery address',
                hintText: '123 Main St, Apt 4B',
                prefixIcon: Icon(Icons.location_on_outlined),
              ),
            ),
            const SizedBox(height: 16),
          ],
          _SummaryCard(
            items: cart.items,
            subtotal: subtotal,
            tax: tax,
            deliveryFee: deliveryFee,
            total: total,
          ),
        ],
      ),
      bottomNavigationBar: SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(20, 8, 20, 16),
          child: ElevatedButton(
            onPressed: _continue,
            child: Text('Continue to Payment  •  ${formatMoney(total)}'),
          ),
        ),
      ),
    );
  }
}

class _OrderTypeSelector extends StatelessWidget {
  const _OrderTypeSelector({
    required this.orderType,
    required this.onChanged,
  });

  final OrderType orderType;
  final ValueChanged<OrderType> onChanged;

  @override
  Widget build(BuildContext context) {
    return Row(
      children: [
        Expanded(
          child: _TypeOption(
            label: 'Delivery',
            icon: Icons.delivery_dining,
            selected: orderType == OrderType.delivery,
            onTap: () => onChanged(OrderType.delivery),
          ),
        ),
        const SizedBox(width: 12),
        Expanded(
          child: _TypeOption(
            label: 'Pickup',
            icon: Icons.storefront,
            selected: orderType == OrderType.pickup,
            onTap: () => onChanged(OrderType.pickup),
          ),
        ),
      ],
    );
  }
}

class _TypeOption extends StatelessWidget {
  const _TypeOption({
    required this.label,
    required this.icon,
    required this.selected,
    required this.onTap,
  });

  final String label;
  final IconData icon;
  final bool selected;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    return GestureDetector(
      onTap: onTap,
      child: AnimatedContainer(
        duration: const Duration(milliseconds: 200),
        padding: const EdgeInsets.symmetric(vertical: 18),
        decoration: BoxDecoration(
          color: selected ? AppTheme.primary : AppTheme.surface,
          borderRadius: BorderRadius.circular(16),
          border: Border.all(
            color: selected ? AppTheme.primary : AppTheme.border,
          ),
        ),
        child: Column(
          children: [
            Icon(
              icon,
              color: selected ? Colors.white : AppTheme.textPrimary,
            ),
            const SizedBox(height: 6),
            Text(
              label,
              style: TextStyle(
                color: selected ? Colors.white : AppTheme.textPrimary,
                fontWeight: FontWeight.w700,
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _SummaryCard extends StatelessWidget {
  const _SummaryCard({
    required this.items,
    required this.subtotal,
    required this.tax,
    required this.deliveryFee,
    required this.total,
  });

  final List<CartItem> items;
  final double subtotal;
  final double tax;
  final double deliveryFee;
  final double total;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: AppTheme.surface,
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: AppTheme.border),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Text(
            'Order summary',
            style: TextStyle(fontSize: 16, fontWeight: FontWeight.w700),
          ),
          const SizedBox(height: 12),
          for (final item in items)
            Padding(
              padding: const EdgeInsets.only(bottom: 6),
              child: Row(
                children: [
                  Text(
                    '${item.quantity}×',
                    style: const TextStyle(
                      color: AppTheme.primaryDark,
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    child: Text(
                      item.menuItem.name,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
                  Text(formatMoney(item.lineTotal)),
                ],
              ),
            ),
          const Divider(height: 20),
          _SummaryRow(label: 'Subtotal', value: formatMoney(subtotal)),
          const SizedBox(height: 4),
          _SummaryRow(label: 'Tax (5%)', value: formatMoney(tax)),
          const SizedBox(height: 4),
          _SummaryRow(label: 'Delivery fee', value: formatMoney(deliveryFee)),
          const Divider(height: 20),
          _SummaryRow(
            label: 'Total',
            value: formatMoney(total),
            bold: true,
          ),
        ],
      ),
    );
  }
}

class _SummaryRow extends StatelessWidget {
  const _SummaryRow({
    required this.label,
    required this.value,
    this.bold = false,
  });

  final String label;
  final String value;
  final bool bold;

  @override
  Widget build(BuildContext context) {
    final style = TextStyle(
      fontSize: bold ? 17 : 14,
      fontWeight: bold ? FontWeight.w800 : FontWeight.w500,
      color: bold ? AppTheme.textPrimary : AppTheme.textMuted,
    );
    return Row(
      mainAxisAlignment: MainAxisAlignment.spaceBetween,
      children: [Text(label, style: style), Text(value, style: style)],
    );
  }
}
