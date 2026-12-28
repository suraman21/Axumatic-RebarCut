import type { Segment, SegmentKind } from '../lib/layout';

/**
 * Static class names: the front-end check (`tools/check_frontend.py`) insists
 * every class in the TSX exists in the stylesheet, which is a good rule and
 * cannot be satisfied by an interpolated one.
 */
const KIND_CLASS: Record<SegmentKind, string> = {
  trim: 'bar-line__seg--trim',
  piece: 'bar-line__seg--piece',
  kerf: 'bar-line__seg--kerf',
  remainder: 'bar-line__seg--remainder',
};

/**
 * One stock bar drawn to scale, left to right.
 *
 * Plain divs with percentage widths rather than SVG: the widths stay exact, the
 * bar prints cleanly, and each segment can carry a real tooltip (`title`) and an
 * accessible label. Prescribed exactly by the plan: a 6 m piece on a 12 m bar
 * fills half the line, to the pixel.
 */
export function BarLine({
  segments,
  stock,
  height = 14,
  label,
}: {
  segments: Segment[];
  stock: number;
  height?: number;
  label: string;
}) {
  return (
    <span className="bar-line" role="img" aria-label={label}>
      <span className="bar-line__track" style={{ height }}>
        {segments.map((segment) => {
          const width = stock > 0 ? (segment.mm / stock) * 100 : 0;
          if (width <= 0) return null;

          return (
            <span
              key={segment.key}
              className={`bar-line__seg ${KIND_CLASS[segment.kind]}`}
              style={{ width: `${width}%`, background: segment.colour }}
              title={segment.title}
            />
          );
        })}
      </span>
    </span>
  );
}

/** A colour dot and a length: the key that makes the drawing readable. */
export function LengthKey({
  entries,
}: {
  entries: Array<{ length: number; colour: string; pieces: number }>;
}) {
  return (
    <div className="length-key">
      {entries.map((entry) => (
        <span className="length-key__item" key={entry.length}>
          <span className="length-key__swatch" style={{ background: entry.colour }} />
          <strong>{entry.length.toLocaleString('en-GB').replace(/,/g, ' ')}</strong>
          <span className="muted">mm</span>
          <span className="length-key__count">×{entry.pieces}</span>
        </span>
      ))}
      <span className="length-key__item length-key__item--muted">
        <span className="length-key__swatch length-key__swatch--reusable" />
        reusable offcut
      </span>
      <span className="length-key__item length-key__item--muted">
        <span className="length-key__swatch length-key__swatch--scrap" />
        scrap
      </span>
    </div>
  );
}
