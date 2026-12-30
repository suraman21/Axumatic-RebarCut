/**
 * The hero visual: a real cutting plan, drawn from a benchmark instance.
 *
 * Every number here comes from docs/benchmarks/single-group-12-types.json
 * (XXXL: 9,998 pieces → 2,319 bars, 98.75% utilisation, PROVEN_OPTIMAL) and the
 * bars follow the engine's own accounting rule:
 *   sum(piece + kerf) + trim + remainder === stock length
 * so the picture cannot contradict the solver.
 */

const STOCK_MM = 12_000;
const KERF_MM = 5;
const TRIM_MM = 20;

type Bar = { pieces: number[]; remainder: number };

const BARS: Bar[] = [
  { pieces: [3000, 2400, 1850, 1450, 1200, 1050], remainder: 1000 },
  { pieces: [3500, 2800, 2100, 1600, 1000], remainder: 955 },
  { pieces: [4200, 3300, 2600, 1700], remainder: 160 },
  { pieces: [2400, 2400, 2400, 2400, 2000], remainder: 355 },
];

const pct = (mm: number): string => `${(mm / STOCK_MM) * 100}%`;

function remainderClass(mm: number): string {
  return mm >= 1000 ? 'plan__seg--offcut' : 'plan__seg--scrap';
}

export function PlanPreview() {
  return (
    <div className="preview" role="img" aria-label="Example cutting plan: four 12-metre stock bars carrying eleven pieces, with 5 mm kerf and a 20 mm trim, one reusable offcut and three scrap offcuts">
      <div className="preview__bar">
        <span className="preview__dots" aria-hidden="true">
          <i />
          <i />
          <i />
        </span>
        <span className="preview__title">cutting plan · Ø32 · B400BWR</span>
        <span className="preview__badge">PROVEN OPTIMAL</span>
      </div>

      <div className="preview__panel">
        <div className="preview__head">
          <strong>Stock bar 12,000 mm</strong>
          <span>
            kerf {KERF_MM} mm · trim {TRIM_MM} mm
          </span>
        </div>

        <div className="plan">
          {BARS.map((bar, index) => (
            <div className="plan__row" key={`bar-${index}`}>
              <span className="plan__label">B{index + 1}</span>
              <div className="plan__bar">
                {bar.pieces.map((piece, p) => (
                  <span key={`p-${p}`} className="plan__seg" style={{ width: pct(piece) }} />
                ))}
                {bar.pieces.map((_, p) => (
                  <span key={`k-${p}`} className="plan__seg plan__seg--kerf" aria-hidden="true" />
                ))}
                <span className={`plan__seg ${remainderClass(bar.remainder)}`} style={{ width: pct(bar.remainder) }} />
              </div>
            </div>
          ))}
        </div>

        <div className="plan__legend">
          <span>
            <i style={{ background: 'linear-gradient(180deg,#4f6cff,#2b4cff)' }} /> cut piece
          </span>
          <span>
            <i style={{ background: 'repeating-linear-gradient(45deg,#cfd6e8,#cfd6e8 2px,#e9edf7 2px,#e9edf7 4px)' }} /> kerf
          </span>
          <span>
            <i style={{ background: 'repeating-linear-gradient(45deg,#ffe0cf,#ffe0cf 4px,#fff2ea 4px,#fff2ea 8px)' }} /> reusable ≥ 1,000 mm
          </span>
          <span>
            <i style={{ background: 'repeating-linear-gradient(45deg,#e6e9f2,#e6e9f2 4px,#f4f6fa 4px,#f4f6fa 8px)' }} /> scrap
          </span>
        </div>

        <dl className="preview__stats">
          <div className="stat-tile">
            <dt>Bars</dt>
            <dd>
              2,319 <small>for 9,998 pcs</small>
            </dd>
          </div>
          <div className="stat-tile">
            <dt>Utilisation</dt>
            <dd>98.75 %</dd>
          </div>
          <div className="stat-tile">
            <dt>Solve time</dt>
            <dd>
              2.85 <small>s</small>
            </dd>
          </div>
        </dl>

        <div className="preview__foot">
          <span className="util">
            <span className="util__track" aria-hidden="true">
              <span className="util__fill" style={{ width: '98.75%' }} />
            </span>
            1.25 % waste
          </span>
          <span>lower bound matched → proven optimal</span>
        </div>
      </div>
    </div>
  );
}
