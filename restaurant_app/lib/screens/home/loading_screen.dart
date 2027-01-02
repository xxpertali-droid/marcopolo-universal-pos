import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/theme/app_theme.dart';
import '../../state/auth_provider.dart';
import '../auth/intro_screen.dart';
import '../auth/login_screen.dart';
import '../root/main_shell.dart';

/// Splash / bootstrap screen. Waits briefly, then routes based on auth state
/// and whether the intro walkthrough has been seen.
class LoadingScreen extends StatefulWidget {
  const LoadingScreen({super.key});

  static const route = '/';

  @override
  State<LoadingScreen> createState() => _LoadingScreenState();
}

class _LoadingScreenState extends State<LoadingScreen> {
  @override
  void initState() {
    super.initState();
    _route();
  }

  Future<void> _route() async {
    await Future<void>.delayed(const Duration(milliseconds: 1200));
    if (!mounted) return;

    final auth = context.read<AuthProvider>();
    final String next;
    if (auth.isAuthenticated) {
      next = MainShell.route;
    } else if (!auth.hasSeenIntro) {
      next = IntroScreen.route;
    } else {
      next = LoginScreen.route;
    }
    Navigator.of(context).pushReplacementNamed(next);
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: AppTheme.primary,
      body: Center(
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            Container(
              width: 96,
              height: 96,
              decoration: BoxDecoration(
                color: Colors.white,
                borderRadius: BorderRadius.circular(28),
              ),
              child: const Icon(
                Icons.restaurant,
                color: AppTheme.primary,
                size: 48,
              ),
            ),
            const SizedBox(height: 28),
            const Text(
              'TasteBite',
              style: TextStyle(
                color: Colors.white,
                fontSize: 26,
                fontWeight: FontWeight.w800,
                letterSpacing: 0.5,
              ),
            ),
            const SizedBox(height: 40),
            const SizedBox(
              width: 28,
              height: 28,
              child: CircularProgressIndicator(
                strokeWidth: 3,
                color: Colors.white,
              ),
            ),
          ],
        ),
      ),
    );
  }
}
