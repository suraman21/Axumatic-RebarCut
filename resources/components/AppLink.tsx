import type { MouseEvent, ReactNode } from 'react';
import { navigate } from '../lib/router';

/** Client-side link for routes owned by the SPA. */
export function AppLink({
  to,
  className,
  children,
  onClick,
  ariaLabel,
}: {
  to: string;
  className?: string;
  children: ReactNode;
  onClick?: () => void;
  ariaLabel?: string;
}) {
  function follow(event: MouseEvent<HTMLAnchorElement>): void {
    // Preserve normal browser behavior for modified clicks and new tabs.
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    onClick?.();
    navigate(to);
    window.scrollTo({ top: 0 });
  }

  return (
    <a href={to} className={className} aria-label={ariaLabel} onClick={follow}>
      {children}
    </a>
  );
}
