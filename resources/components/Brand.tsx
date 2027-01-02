import { AppLink } from './AppLink';
import { BrandGlyph, BrandWordmark } from './BrandGlyph';

export function BrandMark({ size = 30 }: { size?: number }) {
  return (
    <span
      className="brand__mark brand__mark--vector"
      style={{ width: size, height: size }}
      aria-hidden="true"
    >
      <BrandGlyph />
    </span>
  );
}

export function Brand({ subtitle, compact = false }: { subtitle?: string; compact?: boolean }) {
  return (
    <AppLink to="/" className="brand" ariaLabel="Axumatic RebarCut — home">
      <BrandMark />
      <BrandWordmark />
      {!compact && subtitle ? <span className="brand__sub">{subtitle}</span> : null}
    </AppLink>
  );
}
