export function BrandMark({ size = 30 }: { size?: number }) {
  return (
    <span className="brand__mark" style={{ width: size, height: size }} aria-hidden="true">
      <svg
        viewBox="0 0 32 32"
        fill="none"
        stroke="currentColor"
        strokeWidth={2.1}
        strokeLinecap="round"
        strokeLinejoin="round"
      >
        <path d="M7 25 15.5 7 25 25" />
        <path d="M11.5 18h9" />
        <path className="brand__mark-cut" d="m21 5-5.5 9" />
        <circle className="brand__mark-spark" cx="26" cy="7" r="1.8" />
      </svg>
    </span>
  );
}

export function Brand({ subtitle, compact = false }: { subtitle?: string; compact?: boolean }) {
  return (
    <a className="brand" href="/" aria-label="Axumatic RebarCut — home">
      <BrandMark />
      <span className="brand__wordmark">
        Axumatic <strong>RebarCut</strong>
      </span>
      {!compact && subtitle ? <span className="brand__sub">{subtitle}</span> : null}
    </a>
  );
}
