export function BrandMark({ size = 30 }: { size?: number }) {
  return (
    <span className="brand__mark" style={{ width: size, height: size }} aria-hidden="true">
      <svg
        viewBox="0 0 40 40"
        fill="none"
        stroke="currentColor"
        strokeWidth={3.4}
        strokeLinecap="square"
        strokeLinejoin="round"
        shapeRendering="geometricPrecision"
      >
        <path d="M11 32V8h10c6 0 9 3 9 8s-3 8-9 8h-10M21 24l9 8" />
        <path className="brand__mark-cut" d="M7 28 33 12" strokeWidth={3} />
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
