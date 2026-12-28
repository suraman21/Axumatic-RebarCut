import type { BarPlan, PlanDetail, PlanGroup } from '../api/client';

/**
 * The colours a cut length is drawn in — the same list, in the same order, as
 * `App\Spreadsheet\Palette` in PHP, so a 2 350 mm piece is brand blue on screen
 * and brand blue in the workbook. Twelve entries is enough for a real schedule
 * and still distinguishable in greyscale.
 */
export const PIECE_COLOURS = [
  '#2B4CFF',
  '#FF6A2B',
  '#0F9D8A',
  '#8A4FFF',
  '#C2185B',
  '#1565C0',
  '#7CB342',
  '#EF6C00',
  '#00838F',
  '#6A1B9A',
  '#5D4037',
  '#546E7A',
];

export const TRIM_COLOUR = '#D9DEEA';
export const REUSABLE_COLOUR = '#B9EBDD';
export const SCRAP_COLOUR = '#F7C9C9';

export type SegmentKind = 'trim' | 'piece' | 'kerf' | 'remainder';

export type Segment = {
  key: string;
  kind: SegmentKind;
  /** Millimetres along the stock bar. Zero-width segments are drawn as gaps. */
  mm: number;
  colour: string;
  title: string;
};

export type ColourEntry = { length: number; colour: string; pieces: number };

/** Every distinct cut length in the plan, ascending, with its colour. */
export function lengthColours(plan: PlanDetail): Map<number, string> {
  const lengths = new Set<number>();
  for (const group of plan.groups) {
    for (const bar of group.bars) {
      for (const piece of bar.pieces_mm) lengths.add(piece);
    }
  }

  const colours = new Map<number, string>();
  [...lengths]
    .sort((a, b) => a - b)
    .forEach((length, index) => colours.set(length, PIECE_COLOURS[index % PIECE_COLOURS.length] as string));

  return colours;
}

/** The legend: each length, its colour, and how many pieces are cut from it. */
export function legend(plan: PlanDetail): ColourEntry[] {
  const colours = lengthColours(plan);
  const pieces = new Map<number, number>();

  for (const group of plan.groups) {
    for (const bar of group.bars) {
      for (const piece of bar.pieces_mm) pieces.set(piece, (pieces.get(piece) ?? 0) + 1);
    }
  }

  return [...colours.entries()]
    .map(([length, colour]) => ({ length, colour, pieces: pieces.get(length) ?? 0 }))
    .sort((a, b) => a.length - b.length);
}

export function groupColours(group: PlanGroup): Map<number, string> {
  const lengths = new Set<number>();
  for (const bar of group.bars) for (const piece of bar.pieces_mm) lengths.add(piece);
  const colours = new Map<number, string>();
  [...lengths]
    .sort((a, b) => a - b)
    .forEach((length, index) => colours.set(length, PIECE_COLOURS[index % PIECE_COLOURS.length] as string));
  return colours;
}

export function barTotalMm(bar: BarPlan): number {
  return bar.pieces_mm.reduce((total, piece) => total + piece, 0);
}

/**
 * One stock bar, left to right: end trim, pieces separated by saw kerf, then
 * whatever is left over — reusable offcut or scrap. This is the 1-D drawing the
 * shop reads, and it is derived from the same `pieces_mm` array the optimiser
 * verified, never from a separate summary.
 */
export function segments(
  bar: BarPlan,
  stock: number,
  trim: number,
  kerf: number,
  colours: Map<number, string>,
): Segment[] {
  const out: Segment[] = [];
  const pieces = bar.pieces_mm;
  let position = trim;

  if (trim > 0) {
    out.push({
      key: 'trim',
      kind: 'trim',
      mm: trim,
      colour: TRIM_COLOUR,
      title: `End trim ${trim} mm`,
    });
  }

  pieces.forEach((piece, index) => {
    out.push({
      key: `p${index}`,
      kind: 'piece',
      mm: piece,
      colour: colours.get(piece) ?? PIECE_COLOURS[0]!,
      title: `${piece} mm (piece ${index + 1} of ${pieces.length})`,
    });
    position += piece;

    if (index < pieces.length - 1 && kerf > 0) {
      out.push({
        key: `k${index}`,
        kind: 'kerf',
        mm: kerf,
        colour: 'transparent',
        title: `Saw kerf ${kerf} mm`,
      });
      position += kerf;
    }
  });

  const remainder = Math.max(0, Math.min(bar.remainder_mm, stock - position));
  if (remainder > 0) {
    out.push({
      key: 'rem',
      kind: 'remainder',
      mm: remainder,
      colour: bar.reusable ? REUSABLE_COLOUR : SCRAP_COLOUR,
      title: `${bar.reusable ? 'Reusable offcut' : 'Scrap'} ${bar.remainder_mm} mm`,
    });
  }

  return out;
}

/** Used share of a bar, 0–100, for the compact overview. */
export function fillPct(bar: BarPlan, stock: number): number {
  if (stock <= 0) return 0;
  return Math.min(100, (barTotalMm(bar) / stock) * 100);
}
