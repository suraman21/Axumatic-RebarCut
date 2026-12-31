/** Display fallbacks for the shared Clerk account summary. */

export function accountDisplayName(
  fullName: string | null | undefined,
  email: string | null | undefined,
): string {
  const name = fullName?.trim();
  if (name) return name;

  const emailName = email?.split('@', 1)[0]?.trim();
  return emailName || 'RebarCut user';
}

/** Two initials are enough for a compact avatar; never throw on empty input. */
export function accountInitials(value: string): string {
  const parts = value.trim().split(/\s+/).filter(Boolean).slice(0, 2);
  const initials = parts
    .map((part) => part.charAt(0).toUpperCase())
    .join('');
  return initials || 'RC';
}
