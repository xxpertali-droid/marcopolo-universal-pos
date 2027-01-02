import 'package:flutter/foundation.dart';

import '../data/mock_data.dart';
import '../models/user.dart';

/// Holds authentication state and the intro-walkthrough flag.
///
/// With no backend, [login] authenticates against a mock credential rule:
/// any non-empty email with a password of 6+ characters succeeds.
class AuthProvider extends ChangeNotifier {
  User? _user;
  bool _isLoading = false;
  String? _error;
  bool _hasSeenIntro = false;

  User? get user => _user;
  bool get isAuthenticated => _user != null;
  bool get isLoading => _isLoading;
  String? get error => _error;
  bool get hasSeenIntro => _hasSeenIntro;

  Future<bool> login(String email, String password) async {
    _isLoading = true;
    _error = null;
    notifyListeners();

    await Future<void>.delayed(const Duration(milliseconds: 1000));

    final emailValid = email.trim().isNotEmpty && email.contains('@');
    final passwordValid = password.length >= 6;

    _isLoading = false;
    if (emailValid && passwordValid) {
      _user = MockData.demoUser;
      _error = null;
    } else {
      _error = emailValid
          ? 'Password must be at least 6 characters.'
          : 'Enter a valid email address.';
    }
    notifyListeners();
    return _user != null;
  }

  Future<void> logout() async {
    _user = null;
    _error = null;
    notifyListeners();
  }

  void completeIntro() {
    _hasSeenIntro = true;
    notifyListeners();
  }
}
