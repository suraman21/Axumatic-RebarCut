/// Display fallbacks for the mobile Clerk account summary.
///
/// These helpers do not read or write account data; Clerk remains the source of
/// truth for the signed-in user's profile.
String accountDisplayName(String? name, String? email) {
  final trimmedName = name?.trim() ?? '';
  if (trimmedName.isNotEmpty) return trimmedName;

  final emailName = email == null ? '' : email.split('@').first.trim();
  return emailName.isEmpty ? 'RebarCut user' : emailName;
}

String accountInitials(String value) {
  final parts = value
      .trim()
      .split(RegExp(r'\s+'))
      .where((part) => part.isNotEmpty)
      .take(2);
  final initials = parts
      .map((part) => part.substring(0, 1).toUpperCase())
      .join();
  return initials.isEmpty ? 'RC' : initials;
}
