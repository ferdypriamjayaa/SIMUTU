<?php

namespace App\Support;

use App\Models\Indicator;
use App\Models\Observation;
use App\Models\Unit;
use App\Support\Xlsx\XlsxSheet;
use App\Support\Xlsx\XlsxWorkbook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The report of one indicator as an Excel workbook, laid out like the
 * hospital's own sheets: the indicator name on a green band, the column
 * headings on purple, then one observation per row. Indicators are never
 * combined; "every unit" gives a sheet of all units together, then one
 * sheet per unit of the same indicator.
 */
class ObservationWorkbook
{
    /** The title band, then the column headings. */
    private const HEADER_ROW = 2;

    /** Sheet with every unit's observations together, before the per-unit sheets. */
    public const ALL_UNITS_SHEET = 'Keseluruhan';

    /**
     * @param  Builder<Observation>  $observations  already limited to what the user may see and to the filters
     */
    public function __construct(
        private readonly Builder $observations,
        private readonly ReportFilters $report,
    ) {}

    public static function categoryLabel(?Indicator $indicator): string
    {
        $category = $indicator?->category;

        return $category ? $category->name.' ('.str_replace('_', ' ', $category->code).')' : '-';
    }

    public static function periodLabel(array $filters): string
    {
        $start = isset($filters['start_date']) ? Carbon::parse($filters['start_date'])->format('d-m-Y') : null;
        $end = isset($filters['end_date']) ? Carbon::parse($filters['end_date'])->format('d-m-Y') : null;

        return match (true) {
            $start === null && $end === null => 'Semua tanggal',
            $end === null => "{$start} s.d. sekarang",
            $start === null => "s.d. {$end}",
            default => "{$start} s.d. {$end}",
        };
    }

    public function save(string $path): void
    {
        $indicator = $this->report->indicator;
        $report = new ObservationReport($indicator);
        $workbook = new XlsxWorkbook('Laporan Observasi Mutu');
        $observations = (clone $this->observations)->where('indicator_id', $indicator->id);

        if ($this->report->unit) {
            $this->fillSheet($workbook->addSheet($indicator->name), $report, $indicator->name, $observations, withUnit: false);
        } else {
            // Every unit: all units together first, then one sheet per unit, so a unit without data shows that it has none.
            $this->fillSheet($workbook->addSheet(self::ALL_UNITS_SHEET), $report, $indicator->name.' — Seluruh Unit', $observations, withUnit: true);

            foreach ($this->units($indicator, $observations) as $unit) {
                $this->fillSheet($workbook->addSheet($unit->name), $report, $indicator->name.' — '.$unit->name, (clone $observations)->where('unit_id', $unit->id), withUnit: false);
            }
        }

        $workbook->save($path);
    }

    /**
     * The active units the indicator is mapped to, plus any other unit with
     * observations in the report (a mapping removed later never hides data).
     *
     * @param  Builder<Observation>  $observations
     * @return Collection<int, Unit>
     */
    private function units(Indicator $indicator, Builder $observations): Collection
    {
        $withData = (clone $observations)->reorder()->distinct()->pluck('unit_id');

        return Unit::query()
            ->whereKey($withData)
            ->orWhere(fn (Builder $q) => $q->where('is_active', true)->whereIn('id', $indicator->assignedUnits()->select('units.id')))
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  Builder<Observation>  $observations
     */
    private function fillSheet(XlsxSheet $sheet, ObservationReport $report, string $title, Builder $observations, bool $withUnit): void
    {
        // Like the hospital's sheets: no row number or author; the unit only when several units share the sheet.
        $drop = array_flip($withUnit ? [0, 3] : [0, 2, 3]);
        $pick = fn (array $row) => array_values(array_diff_key($row, $drop));
        $headings = $pick($report->headings());

        $sheet->addRow([XlsxSheet::cell($title, 'title_band'), ...array_fill(0, count($headings) - 1, XlsxSheet::cell(null, 'title_band'))], measure: false, height: 30);
        $sheet->merge('A1:'.XlsxSheet::columnName(count($headings)).'1');
        $sheet->addRow(array_map(fn (string $heading) => XlsxSheet::cell($heading, 'header_brand'), $headings), header: true);

        $number = 0;
        $observations = (clone $observations)
            ->withAnswers()
            ->with(['unit', 'user'])
            ->reorder()
            ->orderBy('observation_date')
            ->orderBy('id');

        foreach ($observations->lazy(500) as $observation) {
            $number++;
            $sheet->addRow($pick($report->cells($observation, $number)), striped: $number % 2 === 0);
        }

        if ($number === 0) {
            $sheet->addRow([XlsxSheet::cell('Data kosong: tidak ada data observasi pada filter ini.', 'note')], measure: false);
        }

        $sheet->freezeRows(self::HEADER_ROW);
        $sheet->autoFilter(self::HEADER_ROW, count($headings), self::HEADER_ROW + $number);
    }
}
