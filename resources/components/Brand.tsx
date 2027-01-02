import { AppLink } from './AppLink';

export function BrandMark({ size = 30 }: { size?: number }) {
  return (
    <span className="brand__mark" style={{ width: size, height: size }} aria-hidden="true">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.1} strokeLinecap="round">
        <path d="M4 7.5h16M4 12h9.5M4 16.5h16" />
      </svg>
    </span>
  );
}

export function Brand({ subtitle, compact = false }: { subtitle?: string; compact?: boolean }) {
  return (
    <AppLink to="/" className="brand" ariaLabel="Axumatic RebarCut — home">
      <BrandMark />
      <span>Axumatic RebarCut</span>
      {!compact && subtitle ? <span className="brand__sub">{subtitle}</span> : null}
    </AppLink>
  );
}
