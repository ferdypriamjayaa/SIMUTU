<?php

namespace App\Support;

use App\Models\Indicator;
use App\Models\IndicatorField;
use App\Models\IndicatorFormVersion;
use App\Models\Unit;
use App\Support\Xlsx\XlsxSheet;
use App\Support\Xlsx\XlsxWorkbook;

/**
 * The Excel template for importing observations of one indicator, built
 * from its published form version:
 *  - Data: the indicator as title, then one column per answer, filled from row 3;
 *  - Petunjuk: what each column accepts;
 *  - _lists (very hidden): dropdown choices and the unit's HRIS names;
 *  - _meta (very hidden): indicator, form version and field key per column,
 *    so an upload is matched by key and a template of an older version is refused.
 * Unit and author are not columns: the importing account supplies them.
 */
class ObservationImportTemplate
{
    public const DATA_SHEET = 'Data';

    public const META_SHEET = '_meta';

    public const MARKER = 'SIMUTU-IMPORT-OBSERVASI';

    /** Most observations one upload may hold. */
    public const MAX_ROWS = 1000;

    public const DATE_KEY = 'observation_date';

    /** Row 1 is the indicator title; column headings are on row 2, data from row 3. */
    public const HEADER_ROW = 2;

    private const LISTS_SHEET = '_lists';

    /**
     * Cell format of a column by field type; everything else is text. Dates
     * and times are text too: Excel reads a typed "01-12-2026" by the
     * computer's regional setting (12 January on a US setting), while SIMUTU
     * always reads text as DD-MM-YYYY. Pasted date cells still arrive as
     * date serials and are read as well.
     */
    private const STYLES = [
        IndicatorField::TYPE_NUMBER => 'number',
    ];

    public function __construct(
        private readonly EmployeePicker $employees,
        private readonly DoctorPicker $doctors,
    ) {}

    /**
     * The Data sheet's columns in order. `names` says which list a name
     * column is checked against: employee (HRIS) or doctor (Dokter API).
     *
     * @return list<array{key: string, header: string, field: ?IndicatorField, names: ?string}>
     */
    public static function columns(Indicator $indicator, IndicatorFormVersion $version): array
    {
        $columns = [['key' => self::DATE_KEY, 'header' => 'Tanggal Observasi *', 'field' => null, 'names' => null]];

        foreach ($version->activeFields() as $field) {
            $columns[] = [
                'key' => $field->key,
                'header' => ($field->section ? $field->section.' — ' : '').$field->label.($field->is_required ? ' *' : ''),
                'field' => $field,
                'names' => self::nameSource($indicator, $field),
            ];
        }

        return $columns;
    }

    public function build(Indicator $indicator, IndicatorFormVersion $version, Unit $unit): XlsxWorkbook
    {
        $columns = self::columns($indicator, $version);
        $workbook = new XlsxWorkbook('Template Import '.$indicator->name);
        $data = $workbook->addSheet(self::DATA_SHEET);
        $guide = $workbook->addSheet('Petunjuk');
        $lists = $workbook->addSheet(self::LISTS_SHEET);
        $meta = $workbook->addSheet(self::META_SHEET);
        $lists->hide(veryHidden: true);
        $meta->hide(veryHidden: true);

        // Names offered per source, and why there are none (HRIS down, unit not mapped).
        $names = ['employee' => $this->employees->forForm($indicator, $version, $unit), 'doctor' => $this->doctors->forForm($indicator, $version, $unit)];

        $last = XlsxSheet::columnName(count($columns));
        $data->addRow([XlsxSheet::cell($indicator->name, 'title_band'), ...array_fill(0, count($columns) - 1, XlsxSheet::cell(null, 'title_band'))], false, height: 30);
        $data->merge('A1:'.$last.'1');
        $data->addRow(array_map(fn (array $column) => XlsxSheet::cell($column['header'], 'header_brand'), $columns), header: true);
        $data->freezeRows(self::HEADER_ROW);

        $listColumns = [];
        $notices = [];
        $first = self::HEADER_ROW + 1;
        $range = fn (int $column) => XlsxSheet::columnName($column).$first.':'.XlsxSheet::columnName($column).(self::HEADER_ROW + self::MAX_ROWS);

        foreach ($columns as $index => $column) {
            $number = $index + 1;
            $field = $column['field'];
            $type = $field?->type ?? IndicatorField::TYPE_DATE;
            $data->setColumnStyle($number, self::STYLES[$type] ?? 'text');
            $data->setWidth($number, $type === IndicatorField::TYPE_TEXTAREA ? 40 : 22);

            if ($type === IndicatorField::TYPE_YES_NO) {
                $data->listValidation($range($number), '"Ya,Tidak"', true, 'Isi Ya atau Tidak.');
            } elseif (in_array($type, IndicatorField::CONDITION_TYPES, true)) {
                $listColumns[] = $field->options->pluck('label')->all();
                $data->listValidation($range($number), $this->listReference($lists, $listColumns), true, 'Pilih salah satu isian dari daftar.');
            } elseif ($column['names'] !== null) {
                $entry = $names[$column['names']][$field->key] ?? null;
                $people = $column['names'] === 'employee'
                    ? array_column($entry['employees'] ?? [], 'name')
                    : array_values(array_unique(array_merge([], ...array_map(fn (array $group) => array_column($group, 'name'), array_values($entry['groups'] ?? [])))));

                if ($people !== []) {
                    $listColumns[] = $people;
                    $data->listValidation($range($number), $this->listReference($lists, $listColumns), false, 'Nama tidak ada di daftar. Nama tetap disimpan sesuai ketikan.');
                } elseif ($entry['notice'] ?? null) {
                    $notices[] = $field->label.': '.$entry['notice'];
                }
            }
        }

        $this->fillLists($lists, $listColumns);
        $this->fillGuide($guide, $indicator, $version, $unit, $columns, $notices);

        $meta->addRow([self::MARKER, 1, $indicator->id, $version->id], false);
        $meta->addRow(array_column($columns, 'key'), false);

        return $workbook;
    }

    /**
     * Whether a field names a person checked against a list: the INM officer
     * (HRIS) or doctor (Dokter API) text fields, as on the observation form.
     */
    public static function nameSource(Indicator $indicator, IndicatorField $field): ?string
    {
        if ($indicator->form_type === null || $field->type !== IndicatorField::TYPE_TEXT) {
            return null;
        }

        return match (true) {
            in_array($field->key, EmployeePicker::FIELDS, true) => 'employee',
            in_array($field->key, DoctorPicker::FIELDS, true) => 'doctor',
            default => null,
        };
    }

    /**
     * Range of the list just added as the last column of _lists.
     *
     * @param  list<list<string>>  $listColumns
     */
    private function listReference(XlsxSheet $lists, array $listColumns): string
    {
        $letter = XlsxSheet::columnName(count($listColumns));

        return $lists->reference($letter.'1:'.$letter.max(1, count(end($listColumns))));
    }

    /**
     * @param  list<list<string>>  $listColumns
     */
    private function fillLists(XlsxSheet $lists, array $listColumns): void
    {
        $height = $listColumns === [] ? 0 : max(array_map('count', $listColumns));

        for ($row = 0; $row < $height; $row++) {
            $lists->addRow(array_map(fn (array $values) => $values[$row] ?? null, $listColumns), false);
        }
    }

    /**
     * @param  list<array{key: string, header: string, field: ?IndicatorField, names: ?string}>  $columns
     * @param  list<string>  $notices
     */
    private function fillGuide(XlsxSheet $guide, Indicator $indicator, IndicatorFormVersion $version, Unit $unit, array $columns, array $notices): void
    {
        $note = fn (string $text) => $guide->addRow([XlsxSheet::cell($text, 'note')], false);

        $guide->addRow(array_map(fn ($text) => XlsxSheet::cell($text, 'title_band'), ['Petunjuk Import — '.$indicator->name, null, null, null]), false, height: 30);
        $guide->merge('A1:D1');
        $guide->addRow([XlsxSheet::cell('Formulir versi '.$version->version, 'subtitle')], false);
        $guide->blankRow();
        $note('1. Isi data di sheet "Data" mulai baris '.(self::HEADER_ROW + 1).', satu baris untuk satu observasi (paling banyak '.self::MAX_ROWS.' baris).');
        $note('2. Jangan mengubah, menambah, menghapus, atau memindahkan kolom. Kolom bertanda * wajib diisi.');
        $note('3. Unit dan nama penginput tidak perlu diisi: keduanya diambil dari akun yang mengimpor (unit '.$unit->name.').');
        $note('4. Tanggal ditulis DD-MM-YYYY (contoh 07-12-2026), jam HH:MM (contoh 08:30).');
        $note('5. Template ini hanya berlaku untuk formulir versi '.$version->version.'. Bila formulir diperbarui, unduh template baru.');

        foreach ($notices as $notice) {
            $note('Catatan: '.$notice);
        }

        $guide->blankRow();
        $guide->addRow(array_map(fn (string $heading) => XlsxSheet::cell($heading, 'header_brand'), ['Kolom', 'Judul Kolom', 'Wajib', 'Isian yang Diterima']), header: true);

        foreach ($columns as $index => $column) {
            $guide->addRow([
                XlsxSheet::columnName($index + 1),
                $column['header'],
                ($column['field'] === null || $column['field']->is_required) ? 'Ya' : 'Tidak',
                $this->accepted($column, $columns),
            ], striped: $index % 2 === 1);
        }

        $guide->setWidth(1, 8);
        $guide->setWidth(2, 40);
        $guide->setWidth(3, 8);
        $guide->setWidth(4, 70);
    }

    /**
     * @param  array{key: string, header: string, field: ?IndicatorField, names: ?string}  $column
     * @param  list<array{key: string, header: string, field: ?IndicatorField, names: ?string}>  $columns
     */
    private function accepted(array $column, array $columns): string
    {
        $field = $column['field'];

        if ($field === null) {
            return 'Tanggal DD-MM-YYYY, tidak boleh setelah hari ini.';
        }

        $options = $field->options->pluck('label')->implode(', ');
        $text = match ($field->type) {
            IndicatorField::TYPE_NUMBER => ($field->allow_decimal ? 'Angka' : 'Angka bulat')
                .($field->min_value !== null ? ', minimal '.ObservationAnswers::number($field->min_value) : '')
                .($field->max_value !== null ? ', maksimal '.ObservationAnswers::number($field->max_value) : '').'.',
            IndicatorField::TYPE_DATE => 'Tanggal DD-MM-YYYY.',
            IndicatorField::TYPE_TIME => 'Jam HH:MM.',
            IndicatorField::TYPE_DATETIME => 'Tanggal dan jam DD-MM-YYYY HH:MM.',
            IndicatorField::TYPE_YES_NO => 'Ya atau Tidak (pilih dari daftar).',
            IndicatorField::TYPE_SELECT, IndicatorField::TYPE_RADIO => 'Salah satu dari: '.$options.'.',
            IndicatorField::TYPE_CHECKBOX => 'Satu atau lebih dari: '.$options.'. Pisahkan dengan titik koma (;).',
            default => 'Teks, paling banyak '.$field->maxLength().' karakter'
                .(isset(IndicatorField::FORMATS[$field->format]) ? '; '.IndicatorField::FORMATS[$field->format]['label'] : '').'.',
        };

        if ($column['names'] !== null) {
            $text .= ' Pilih dari daftar '.($column['names'] === 'employee' ? 'pegawai HRIS unit' : 'dokter').'; nama lain tetap dapat diketik dan disimpan sesuai ketikan.';
        }

        if ($field->isConditional()) {
            $trigger = collect($columns)->firstWhere('key', $field->visible_when_key)['field'] ?? null;
            $values = $trigger
                ? $trigger->options->whereIn('value', array_map('strval', $field->visible_when_values))->pluck('label')->implode(' / ')
                : implode(' / ', $field->visible_when_values);
            $text .= ' Diisi hanya bila "'.($trigger?->label ?? $field->visible_when_key).'" = '.$values.'.';
        }

        return $text;
    }
}
