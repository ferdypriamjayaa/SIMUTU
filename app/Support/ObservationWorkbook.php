<?php

namespace App\Support;

use App\Models\Indicator;
use App\Models\Observation;
use App\Support\Xlsx\XlsxSheet;
use App\Support\Xlsx\XlsxWorkbook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The report of one indicator as an Excel workbook, laid out like the
 * hospital's own sheets: the indicator name on a green band, the column
 * headings on purple, then one observation per row. Indicators are never
 * combined; "every unit" means every observation of the same indicator.
 */
class ObservationWorkbook
{
    /** The title band, then the column headings. */
    private const HEADER_ROW = 2;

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
        $workbook = new XlsxWorkbook('Laporan Observasi Mutu');

        $this->fillIndicatorSheet($workbook->addSheet($indicator->name), $indicator);
        $workbook->save($path);
    }

    private function fillIndicatorSheet(XlsxSheet $sheet, Indicator $indicator): void
    {
        $report = new ObservationReport($indicator);
        // Like the hospital's sheets: no row number or author; the unit only when several units are listed.
        $drop = array_flip($this->report->unit ? [0, 2, 3] : [0, 3]);
        $pick = fn (array $row) => array_values(array_diff_key($row, $drop));
        $headings = $pick($report->headings());

        $sheet->addRow([XlsxSheet::cell($indicator->name, 'title_band'), ...array_fill(0, count($headings) - 1, XlsxSheet::cell(null, 'title_band'))], measure: false, height: 30);
        $sheet->merge('A1:'.XlsxSheet::columnName(count($headings)).'1');
        $sheet->addRow(array_map(fn (string $heading) => XlsxSheet::cell($heading, 'header_brand'), $headings), header: true);

        $number = 0;
        $observations = (clone $this->observations)
            ->where('indicator_id', $indicator->id)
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
            $sheet->addRow([XlsxSheet::cell('Tidak ada data observasi pada filter ini.', 'note')], measure: false);
        }

        $sheet->freezeRows(self::HEADER_ROW);
        $sheet->autoFilter(self::HEADER_ROW, count($headings), self::HEADER_ROW + $number);
    }
}
