import { AppLink } from './AppLink';
import { BrandGlyph, BrandWordmark } from './BrandGlyph';

export function LandingBrandMark({
  size = 34,
  inverse = false,
}: {
  size?: number;
  inverse?: boolean;
}) {
  return (
    <span
      className={`landing-brand__mark${inverse ? ' landing-brand__mark--inverse' : ''}`}
      style={{ width: size, height: size }}
      aria-hidden="true"
    >
      <BrandGlyph />
    </span>
  );
}

export function LandingBrand({ inverse = false }: { inverse?: boolean }) {
  return (
    <AppLink
      to="/"
      className={`landing-brand${inverse ? ' landing-brand--inverse' : ''}`}
      ariaLabel="Axumatic RebarCut — home"
    >
      <LandingBrandMark inverse={inverse} />
      <BrandWordmark />
    </AppLink>
  );
}
