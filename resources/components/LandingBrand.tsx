import { AppLink } from './AppLink';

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
      <svg viewBox="0 0 48 48" fill="none">
        <path
          d="M8 38 21 9c1.7-3.4 4.3-3.4 6 0l13 29"
          stroke="currentColor"
          strokeWidth="7"
          strokeLinecap="round"
          strokeLinejoin="round"
        />
        <path
          d="M17 28c2.5-3.5 11.5-3.5 14 0-2.5 4-11.5 4-14 0Z"
          fill="currentColor"
        />
      </svg>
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
      <img
        className="landing-brand__image"
        src="/assets/images/landing-logo.png"
        alt=""
        width={108}
        height={26}
      />
    </AppLink>
  );
}
