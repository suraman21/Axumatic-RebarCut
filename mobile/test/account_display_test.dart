import 'package:axumatic_rebarcut_mobile/account_display.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('account display prefers the Clerk name and falls back to email', () {
    expect(accountDisplayName('  Ada Lovelace  ', 'ada@example.com'), 'Ada Lovelace');
    expect(accountDisplayName(' ', 'ada@example.com'), 'ada');
    expect(accountDisplayName(null, null), 'RebarCut user');
  });

  test('account initials are compact and safe for empty values', () {
    expect(accountInitials('Ada Lovelace'), 'AL');
    expect(accountInitials('ada'), 'A');
    expect(accountInitials('  '), 'RC');
  });
}
