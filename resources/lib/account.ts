import type { ComponentProps } from 'react';
import type { UserProfile } from '@clerk/react';

/** Display fallbacks for the shared Clerk account summary. */

/**
 * Constrain Clerk's profile containers through its public appearance API.
 * Its desktop profile card otherwise keeps a fixed width and can be clipped by
 * the surrounding account panel, especially at narrow viewport widths.
 */
export const accountProfileAppearance: ComponentProps<typeof UserProfile>['appearance'] = {
  elements: {
    rootBox: { width: '100%', maxWidth: '100%', minWidth: 0 },
    cardBox: { width: '100%', maxWidth: '100%', minWidth: 0 },
    card: { width: '100%', maxWidth: '100%', minWidth: 0, marginInline: 0 },
    scrollBox: { width: '100%', maxWidth: '100%', minWidth: 0 },
    pageScrollBox: { width: '100%', maxWidth: '100%', minWidth: 0 },
    page: { minWidth: 0 },
    profilePage: { minWidth: 0, maxWidth: '100%' },
    profilePageContent: { minWidth: 0, maxWidth: '100%' },
    profileSection: { minWidth: 0, maxWidth: '100%' },
    profileSectionHeader: { minWidth: 0, maxWidth: '100%' },
    profileSectionContent: { minWidth: 0, maxWidth: '100%' },
    profileSectionItem: { minWidth: 0, flexWrap: 'wrap' },
    profileSectionPrimaryButton: { whiteSpace: 'normal' },
    actionCard: { minWidth: 0, maxWidth: '100%' },
    formContainer: { minWidth: 0, maxWidth: '100%' },
    form: { width: '100%', minWidth: 0 },
    formField: { minWidth: 0 },
    formFieldRow: { minWidth: 0, flexWrap: 'wrap' },
    formFieldInput: { width: '100%', minWidth: 0 },
    formButtonPrimary: { whiteSpace: 'normal' },
    formButtonReset: { whiteSpace: 'normal' },
    userPreview: { minWidth: 0, maxWidth: '100%' },
    userPreviewTextContainer: { minWidth: 0 },
  },
};

/**
 * Clerk's optional API Keys page is not a RebarCut account surface. Keep old
 * bookmarks useful without mounting that page (or leaving its route stuck in
 * the authentication loading state).
 */
export function normalizeAccountPath(path: string): string {
  return path === '/account/api-keys' || path === '/account/api-keys/' ? '/account' : path;
}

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
