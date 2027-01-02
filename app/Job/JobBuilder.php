<?php

declare(strict_types=1);

namespace App\Job;

use App\Import\ImportException;
use App\Import\ScheduleRow;

/**
 * Turns validated schedule rows into the job document the solver reads.
 *
 * Two jobs here, and both matter for the answer being believable:
 *
 *  1. **Grouping.** Bars are only interchangeable within one diameter and
 *     grade, so each (diameter, grade) pair becomes its own group with its own
 *     stock count. Melting Ø12 and Ø16 together would produce a plan nobody
 *     can build.
 *  2. **The geometry check.** A 14 500 mm cut cannot come out of a 12 000 mm
 *     bar, and the solver's own message ("a cut does not fit") is useless to an
 *     engineer. We check first and say which rows, what length, what stock.
 *
 * The produced array is the documented job contract (docs/API.md §3) — schema 1.
 */
final class JobBuilder
{
    public function __construct(
        private readonly int $maxGroups = 20,
        private readonly int $maxPieces = 20_000,
    ) {
    }

    /**
     * @param list<ScheduleRow> $rows only rows the operator accepted
     * @return array<string,mixed>
     *
     * @throws ImportException
     */
    public function build(array $rows, JobRequest $request): array
    {
        $groups = [];
        $pieces = 0;

        foreach ($rows as $row) {
            if (!$row instanceof ScheduleRow || !$row->isValid()) {
                continue;
            }
            $length = (int) $row->lengthMm;
            $quantity = (int) $row->quantity;
            $pieces += $quantity;

            $key = $row->groupKey();
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'diameter' => (int) $row->diameterMm,
                    'grade' => $row->grade,
                    'lengths' => [],
                    'labels' => [],
                ];
            }
            $groups[$key]['lengths'][$length] = ($groups[$key]['lengths'][$length] ?? 0) + $quantity;
            if (!isset($groups[$key]['labels'][$length])) {
                $groups[$key]['labels'][$length] = $row->label();
            }
        }

        if ($groups === []) {
            throw new ImportException('E2004', 'No rows are selected for optimisation.');
        }
        if (count($groups) > $this->maxGroups) {
            throw new ImportException(
                'E2007',
                sprintf('%d diameter/grade groups is over the %d-group limit.', count($groups), $this->maxGroups)
            );
        }
        if ($pieces > $this->maxPieces) {
            throw new ImportException(
                'E2007',
                sprintf('%s pieces is over the %s-piece limit. Split the schedule.', JobRequest::format($pieces), JobRequest::format($this->maxPieces))
            );
        }

        $this->assertCutsFit($groups, $request);

        ksort($groups, SORT_NATURAL);
        $jobGroups = [];
        foreach ($groups as $group) {
            $lengths = $group['lengths'];
            krsort($lengths, SORT_NUMERIC); // longest first: easier to read, same result
            $jobGroups[] = [
                'diameter' => $group['diameter'],
                'grade' => $group['grade'],
                'lengths' => array_map('intval', array_keys($lengths)),
                'quantities' => array_map('intval', array_values($lengths)),
            ];
        }

        return [
            'schema' => 1,
            'stock_len_mm' => $request->stockLenMm,
            'kerf_mm' => $request->kerfMm,
            'trim_mm' => $request->trimMm,
            'min_reusable_offcut_mm' => $request->minReusableMm,
            'groups' => $jobGroups,
        ];
    }

    /**
     * @param array<string,array{diameter:int,grade:string,lengths:array<int,int>,labels:array<int,string>}> $groups
     *
     * @throws ImportException
     */
    private function assertCutsFit(array $groups, JobRequest $request): void
    {
        $usable = $request->usableMm();
        $offenders = [];
        $needed = 0;

        foreach ($groups as $group) {
            foreach (array_keys($group['lengths']) as $length) {
                if ($length + $request->kerfMm > $usable) {
                    $offenders[] = sprintf(
                        '%s needs %s mm + %d mm kerf, bar has %s mm',
                        $group['labels'][$length],
                        JobRequest::format($length),
                        $request->kerfMm,
                        JobRequest::format($usable)
                    );
                    $needed = max($needed, $length + $request->kerfMm + $request->trimMm);
                }
            }
        }

        if ($offenders === []) {
            return;
        }

        $shown = array_slice($offenders, 0, 5);
        $more = count($offenders) - count($shown);
        $detail = sprintf(
            'These bars are longer than one stock bar: %s%s. Choose a stock length of at least %s mm.',
            implode('; ', $shown),
            $more > 0 ? sprintf(' (and %d more)', $more) : '',
            JobRequest::format(self::roundUpTo500($needed))
        );

        throw new ImportException('E3001', $detail, [
            'chosen_stock_len_mm' => $request->stockLenMm,
            'required_stock_len_mm' => $needed,
            'minimum_stock_len_mm' => self::roundUpTo500($needed),
            'kerf_mm' => $request->kerfMm,
            'trim_mm' => $request->trimMm,
        ]);
    }

    /** Suggest a stock length an engineer would actually buy. */
    public static function roundUpTo500(int $mm): int
    {
        return (int) (ceil($mm / 500.0) * 500);
    }

    /**
     * Canonical job JSON: the same input always produces the same bytes, so a
     * fingerprint can be used to reuse a stored result instead of re-solving.
     *
     * @param array<string,mixed> $job
     */
    public static function toJson(array $job): string
    {
        return json_encode($job, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @param array<string,mixed> $job */
    public static function fingerprint(array $job): string
    {
        return hash('sha256', self::toJson($job));
    }
}
