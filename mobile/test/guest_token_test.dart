import 'dart:async';

import 'package:axumatic_rebarcut_mobile/guest_token.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  test('a guest token is created once and reused after restart', () async {
    SharedPreferences.setMockInitialValues({});
    final store = GuestTokenStore();

    final first = await store.token();
    final second = await store.token();

    expect(first, second);
    expect(first, matches(RegExp(r'^guest_[a-f0-9]{64}$')));
  });

  test('concurrent first reads share one guest token', () async {
    SharedPreferences.setMockInitialValues({});
    final store = GuestTokenStore();

    final tokens = await Future.wait(
      List<Future<String>>.generate(20, (_) => store.token()),
    );

    expect(tokens.toSet(), hasLength(1));
    final preferences = await SharedPreferences.getInstance();
    expect(
      preferences.getString('rebarcut_guest_workspace_token'),
      tokens.single,
    );
  });

  test('an invalid stored value is replaced with a new guest token', () async {
    SharedPreferences.setMockInitialValues({
      'rebarcut_guest_workspace_token': 'not-a-guest-token',
    });
    final store = GuestTokenStore();

    final token = await store.token();

    expect(token, matches(RegExp(r'^guest_[a-f0-9]{64}$')));
    expect(token, isNot('not-a-guest-token'));
  });
}
