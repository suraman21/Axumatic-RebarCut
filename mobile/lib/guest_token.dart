import 'dart:async';
import 'dart:math';

import 'package:shared_preferences/shared_preferences.dart';

/// A persistent, account-free identity for this installation of the app.
///
/// The random capability is stored locally so history remains available after
/// restarting the app. No email, password, or account is created.
class GuestTokenStore {
  static const String _preferenceKey = 'rebarcut_guest_workspace_token';
  static final RegExp _validToken = RegExp(r'^guest_[a-f0-9]{64}$');

  // History loads plans and uploads concurrently on first launch. Share the
  // in-flight operation as well as the resolved token, otherwise those requests
  // can create different capabilities before either write reaches preferences.
  Completer<String>? _tokenCompleter;

  Future<String> token() {
    final existing = _tokenCompleter;
    if (existing != null) {
      return existing.future;
    }

    final completer = Completer<String>();
    _tokenCompleter = completer;
    unawaited(_resolveToken(completer));
    return completer.future;
  }

  Future<void> _resolveToken(Completer<String> completer) async {
    try {
      final preferences = await SharedPreferences.getInstance();
      final existing = preferences.getString(_preferenceKey);
      final token = existing != null && _validToken.hasMatch(existing)
          ? existing
          : await _createToken(preferences);
      completer.complete(token);
    } catch (error, stackTrace) {
      // A failed preference read/write must not permanently poison this store.
      if (identical(_tokenCompleter, completer)) {
        _tokenCompleter = null;
      }
      completer.completeError(error, stackTrace);
    }
  }

  Future<String> _createToken(SharedPreferences preferences) async {
    final random = Random.secure();
    final bytes = List<int>.generate(32, (_) => random.nextInt(256));
    final value = bytes
        .map((byte) => byte.toRadixString(16).padLeft(2, '0'))
        .join();
    final token = 'guest_$value';
    await preferences.setString(_preferenceKey, token);

    return token;
  }
}
