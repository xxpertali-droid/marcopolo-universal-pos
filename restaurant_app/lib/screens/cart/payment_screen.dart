import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/theme/app_theme.dart';
import '../../core/utils/formatting.dart';
import '../../models/order.dart';
import '../../state/auth_provider.dart';
import '../../state/cart_provider.dart';
import '../../state/checkout_provider.dart';
import '../../state/order_provider.dart';
import '../orders/order_confirmation_screen.dart';

/// Payment method selection with a mock card form, then places the order.
class PaymentScreen extends StatefulWidget {
  const PaymentScreen({super.key});

  @override
  State<PaymentScreen> createState() => _PaymentScreenState();
}

class _PaymentScreenState extends State<PaymentScreen> {
  final _cardNumber = TextEditingController(text: '4242 4242 4242 4242');
  final _expiry = TextEditingController(text: '12/28');
  final _cvv = TextEditingController(text: '123');
  bool _processing = false;

  @override
  void dispose() {
    _cardNumber.dispose();
    _expiry.dispose();
    _cvv.dispose();
    super.dispose();
  }

  Future<void> _pay() async {
    final checkout = context.read<CheckoutProvider>();
    final orderProvider = context.read<OrderProvider>();
    final cart = context.read<CartProvider>();
    final auth = context.read<AuthProvider>();

    setState(() => _processing = true);

    // Simulate a payment round-trip.
    await Future<void>.delayed(const Duration(milliseconds: 1400));
    if (!mounted) return;

    final order = orderProvider.placeOrder(
      cart: cart,
      type: checkout.orderType,
      paymentMethod: checkout.paymentMethod,
      address: checkout.address,
      customerName: auth.user?.name ?? '',
    );
    checkout.reset();

    Navigator.of(context).pushAndRemoveUntil(
      MaterialPageRoute<void>(
        builder: (_) => OrderConfirmationScreen(order: order),
      ),
      (route) => false,
    );
  }

  @override
  Widget build(BuildContext context) {
    final checkout = context.watch<CheckoutProvider>();
    final cart = context.watch<CartProvider>();
    final total = cart.subtotal * 1.05 +
        (checkout.orderType == OrderType.delivery ? 2.99 : 0.0);

    return Scaffold(
      appBar: AppBar(title: const Text('Payment')),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          _PaymentMethodOption(
            method: PaymentMethod.card,
            icon: Icons.credit_card,
            title: 'Credit / Debit Card',
            subtitle: 'Visa, Mastercard, Amex',
            selected: checkout.paymentMethod == PaymentMethod.card,
            onTap: () =>
                checkout.setPaymentMethod(PaymentMethod.card),
          ),
          const SizedBox(height: 10),
          _PaymentMethodOption(
            method: PaymentMethod.mobileWallet,
            icon: Icons.account_balance_wallet_outlined,
            title: 'Mobile Wallet',
            subtitle: 'Apple Pay, Google Pay',
            selected: checkout.paymentMethod == PaymentMethod.mobileWallet,
            onTap: () =>
                checkout.setPaymentMethod(PaymentMethod.mobileWallet),
          ),
          const SizedBox(height: 10),
          _PaymentMethodOption(
            method: PaymentMethod.cash,
            icon: Icons.payments_outlined,
            title: 'Cash on Delivery',
            subtitle: 'Pay when your order arrives',
            selected: checkout.paymentMethod == PaymentMethod.cash,
            onTap: () => checkout.setPaymentMethod(PaymentMethod.cash),
          ),
          if (checkout.paymentMethod == PaymentMethod.card) ...[
            const SizedBox(height: 20),
            const Text(
              'Card details',
              style: TextStyle(fontSize: 16, fontWeight: FontWeight.w700),
            ),
            const SizedBox(height: 12),
            TextField(
              controller: _cardNumber,
              keyboardType: TextInputType.number,
              decoration: const InputDecoration(
                labelText: 'Card number',
                prefixIcon: Icon(Icons.credit_card),
              ),
            ),
            const SizedBox(height: 12),
            Row(
              children: [
                Expanded(
                  child: TextField(
                    controller: _expiry,
                    decoration: const InputDecoration(labelText: 'MM/YY'),
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: TextField(
                    controller: _cvv,
                    obscureText: true,
                    keyboardType: TextInputType.number,
                    decoration: const InputDecoration(labelText: 'CVV'),
                  ),
                ),
              ],
            ),
          ],
        ],
      ),
      bottomNavigationBar: SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(20, 8, 20, 16),
          child: ElevatedButton(
            onPressed: _processing ? null : _pay,
            child: _processing
                ? const SizedBox(
                    width: 24,
                    height: 24,
                    child: CircularProgressIndicator(
                      strokeWidth: 2.5,
                      color: Colors.white,
                    ),
                  )
                : Text('Pay  •  ${formatMoney(total)}'),
          ),
        ),
      ),
    );
  }
}

class _PaymentMethodOption extends StatelessWidget {
  const _PaymentMethodOption({
    required this.method,
    required this.icon,
    required this.title,
    required this.subtitle,
    required this.selected,
    required this.onTap,
  });

  final PaymentMethod method;
  final IconData icon;
  final String title;
  final String subtitle;
  final bool selected;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    return GestureDetector(
      onTap: onTap,
      child: AnimatedContainer(
        duration: const Duration(milliseconds: 200),
        padding: const EdgeInsets.all(16),
        decoration: BoxDecoration(
          color: AppTheme.surface,
          borderRadius: BorderRadius.circular(16),
          border: Border.all(
            color: selected ? AppTheme.primary : AppTheme.border,
            width: selected ? 1.6 : 1,
          ),
        ),
        child: Row(
          children: [
            Icon(icon, color: AppTheme.primaryDark, size: 28),
            const SizedBox(width: 14),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    title,
                    style: const TextStyle(
                      fontSize: 15,
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                  const SizedBox(height: 2),
                  Text(
                    subtitle,
                    style: const TextStyle(
                      color: AppTheme.textMuted,
                      fontSize: 13,
                    ),
                  ),
                ],
              ),
            ),
            Icon(
              selected
                  ? Icons.radio_button_checked
                  : Icons.radio_button_off,
              color: selected ? AppTheme.primary : AppTheme.border,
            ),
          ],
        ),
      ),
    );
  }
}
