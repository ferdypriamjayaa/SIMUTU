<?php

namespace App\Support;

use App\Models\Indicator;
use App\Models\IndicatorField;
use App\Models\IndicatorFormVersion;
use App\Models\ObservationImport;
use App\Models\Unit;
use App\Models\User;
use App\Services\DokterException;
use App\Services\DokterService;
use App\Services\EmployeeService;
use App\Services\HrisException;
use App\Support\Xlsx\XlsxReader;
use App\Support\Xlsx\XlsxReadException;
use App\Support\Xlsx\XlsxSheet;
use Illuminate\Support\Facades\Validator;

/**
 * Reads a filled observation template (ObservationImportTemplate) and checks
 * every row with the same rules as the observation form. Nothing is saved
 * here: the caller saves all rows, and only when there is no error.
 */
class ObservationImporter
{
    public function __construct(
        private readonly EmployeeService $employees,
        private readonly DokterService $doctors,
    ) {}

    /**
     * Rows ready to save (validated answers by field key), errors per row and
     * column, and warnings (unverified names, ignored cells, a file imported
     * before). The upload is for the given indicator, by the given account.
     *
     * @return array{
     *     version: IndicatorFormVersion,
     *     rows: list<array{row: int, values: array<string, mixed>}>,
     *     errors: list<array{row: int, column: string, label: string, message: string}>,
     *     warnings: list<array{row: ?int, message: string}>,
     *     hash: string,
     * }
     *
     * @throws ObservationImportException
     */
    public function read(string $path, Indicator $indicator, User $user): array
    {
        $unit = $user->activeUnit();

        if ($unit === null) {
            throw new ObservationImportException('Akun Anda belum terhubung dengan unit yang aktif. Hubungi administrator.');
        }

        try {
            $sheets = XlsxReader::read($path);
        } catch (XlsxReadException $exception) {
            throw new ObservationImportException($exception->getMessage());
        }

        $meta = $sheets[ObservationImportTemplate::META_SHEET] ?? [];

        if (($meta[1][1] ?? null) !== ObservationImportTemplate::MARKER) {
            throw new ObservationImportException('Berkas ini bukan template import observasi SIMUTU. Unduh template dari halaman ini, isi, lalu unggah kembali.');
        }

        if ((int) ($meta[1][3] ?? 0) !== $indicator->id) {
            $other = Indicator::find((int) ($meta[1][3] ?? 0));

            throw new ObservationImportException('Template ini untuk indikator lain'.($other ? ' ("'.$other->name.'")' : '').'. Unggah template indikator "'.$indicator->name.'".');
        }

        $version = $indicator->publishedFormVersion()->with('fields.options')->first();

        if ($version === null) {
            throw new ObservationImportException('Indikator ini belum memiliki formulir yang terbit.');
        }

        if ((int) ($meta[1][4] ?? 0) !== $version->id) {
            throw new ObservationImportException("Template ini dibuat untuk versi formulir yang lama. Formulir yang berlaku sekarang versi {$version->version}: unduh template terbaru, salin isinya, lalu unggah kembali.");
        }

        $columns = ObservationImportTemplate::columns($indicator, $version);
        $data = $sheets[ObservationImportTemplate::DATA_SHEET] ?? null;

        if (array_values($meta[2] ?? []) !== array_column($columns, 'key') || $data === null) {
            throw new ObservationImportException('Struktur template berubah (sheet atau kolom). Unduh template terbaru lalu salin isinya.');
        }

        // Inserted or moved columns would shift every answer: refuse them.
        $headerRow = ObservationImportTemplate::HEADER_ROW;

        foreach ($columns as $index => $column) {
            if (trim((string) ($data[$headerRow][$index + 1] ?? '')) !== $column['header']) {
                throw new ObservationImportException('Judul kolom '.XlsxSheet::columnName($index + 1).$headerRow.' di sheet "Data" harus "'.$column['header'].'". Jangan mengubah, menambah, atau memindahkan kolom.');
            }
        }

        $filled = array_filter(
            array_filter($data, fn (int $row) => $row > $headerRow, ARRAY_FILTER_USE_KEY),
            fn (array $cells) => array_filter(array_slice($cells, 0, count($columns), true), fn ($value) => $value !== null && trim((string) $value) !== '') !== [],
        );

        if ($filled === []) {
            throw new ObservationImportException('Sheet "Data" belum berisi data. Isi mulai baris '.($headerRow + 1).'.');
        }

        if (count($filled) > ObservationImportTemplate::MAX_ROWS) {
            throw new ObservationImportException('Satu berkas paling banyak '.ObservationImportTemplate::MAX_ROWS.' baris. Bagi data ke beberapa berkas.');
        }

        $result = ['version' => $version, 'rows' => [], 'errors' => [], 'warnings' => [], 'hash' => hash_file('sha256', $path)];
        $names = [];
        $attributes = ['observation_date' => 'Tanggal Observasi', ...ObservationAnswers::attributes($version)];
        $letters = [];
        foreach ($columns as $index => $column) {
            $letters[$column['key']] = XlsxSheet::columnName($index + 1);
        }

        foreach ($filled as $rowNumber => $cells) {
            $input = [];

            foreach ($columns as $index => $column) {
                $input[$column['key']] = self::convert($cells[$index + 1] ?? null, $column['field']);
            }

            foreach ($columns as $column) {
                $value = $input[$column['key']];

                if ($column['names'] === null || ! is_string($value)) {
                    continue;
                }

                $names[$column['names']] ??= $this->names($column['names'], $unit);
                $match = $names[$column['names']]['list'][self::normalize($value)] ?? null;

                if ($match !== null) {
                    $input[$column['key']] = $match;
                } elseif ($names[$column['names']]['list'] !== null) {
                    $result['warnings'][] = ['row' => $rowNumber, 'message' => $column['field']->label.' "'.$value.'" tidak ada di daftar '.$names[$column['names']]['source'].'; disimpan sesuai ketikan.'];
                } else {
                    $names[$column['names']]['used'] = true;
                }
            }

            $rules = ['observation_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], ...ObservationAnswers::rules($version, $input)];
            $validator = Validator::make($input, $rules, [], $attributes);

            foreach ($validator->errors()->messages() as $key => $messages) {
                $base = explode('.', $key)[0];
                $result['errors'][] = ['row' => $rowNumber, 'column' => $letters[$base] ?? '', 'label' => $attributes[$base] ?? $base, 'message' => $messages[0]];
            }

            foreach ($columns as $column) {
                // A conditional answer whose condition is not met is not stored, as on the form.
                if (! array_key_exists($column['key'], $rules) && $input[$column['key']] !== null && $input[$column['key']] !== []) {
                    $result['warnings'][] = ['row' => $rowNumber, 'message' => $column['field']->label.' diabaikan karena syarat pengisiannya tidak terpenuhi.'];
                }
            }

            if (! $validator->errors()->any()) {
                $result['rows'][] = ['row' => $rowNumber, 'values' => $validator->validated()];
            }
        }

        foreach ($names as $list) {
            if ($list['list'] === null && ($list['used'] ?? false)) {
                array_unshift($result['warnings'], ['row' => null, 'message' => 'Nama tidak dapat dicocokkan ke '.$list['source'].' ('.$list['reason'].'); nama disimpan sesuai ketikan.']);
            }
        }

        $previous = ObservationImport::query()
            ->where('unit_id', $unit->id)
            ->where('indicator_id', $indicator->id)
            ->where('file_hash', $result['hash'])
            ->whereNull('cancelled_at')
            ->latest()
            ->first();

        if ($previous) {
            array_unshift($result['warnings'], ['row' => null, 'message' => 'Berkas yang sama persis sudah pernah diimpor pada '.$previous->created_at->format('d-m-Y H:i').'. Pastikan data tidak tersimpan dua kali.']);
        }

        return $result;
    }

    /** Lower case, letters and digits only: "A.Md.Ft" and "a. md. ft" compare equal; titles still count. */
    public static function normalize(string $name): string
    {
        return preg_replace('/[^\pL\pN]+/u', '', mb_strtolower($name)) ?? '';
    }

    /**
     * Cell value as the observation form would submit it. Anything that
     * cannot be read is passed on as typed, so validation names the problem.
     */
    public static function convert(string|float|bool|null $value, ?IndicatorField $field): mixed
    {
        if (is_string($value)) {
            $value = trim($value);
        }

        if ($value === null || $value === '') {
            return null;
        }

        $type = $field?->type ?? IndicatorField::TYPE_DATE;

        switch ($type) {
            case IndicatorField::TYPE_DATE:
            case IndicatorField::TYPE_TIME:
            case IndicatorField::TYPE_DATETIME:
                return self::temporal($value, $type) ?? (is_float($value) ? ObservationAnswers::number($value) : (string) $value);

            case IndicatorField::TYPE_NUMBER:
                return is_float($value) ? ObservationAnswers::number($value) : preg_replace('/^(-?\d+),(\d+)$/', '$1.$2', (string) $value);

            case IndicatorField::TYPE_YES_NO:
                $text = mb_strtolower(is_bool($value) ? ($value ? 'ya' : 'tidak') : (is_float($value) ? ObservationAnswers::number($value) : $value));

                return match ($text) {
                    'ya', '1' => '1',
                    'tidak', '0' => '0',
                    default => $text,
                };

            case IndicatorField::TYPE_SELECT:
            case IndicatorField::TYPE_RADIO:
                return self::option($field, $value);

            case IndicatorField::TYPE_CHECKBOX:
                $parts = array_filter(array_map('trim', preg_split('/[;\n]+/', (string) $value)), fn (string $part) => $part !== '');

                return array_values(array_unique(array_map(fn (string $part) => self::option($field, $part), $parts)));

            default:
                return match (true) {
                    is_float($value) => ObservationAnswers::number($value),
                    is_bool($value) => $value ? 'Ya' : 'Tidak',
                    default => $value,
                };
        }
    }

    /** The option value for a label or value typed in any case; otherwise the text as typed. */
    private static function option(IndicatorField $field, string|float|bool $value): string
    {
        $text = is_float($value) ? ObservationAnswers::number($value) : (string) $value;
        $needle = mb_strtolower(trim($text));

        foreach ($field->options as $option) {
            if (mb_strtolower(trim($option->label)) === $needle || mb_strtolower((string) $option->value) === $needle) {
                return (string) $option->value;
            }
        }

        return $text;
    }

    /**
     * An Excel date/time serial or typed text in the form's format
     * (Y-m-d, H:i, Y-m-d\TH:i); null when it cannot be read.
     */
    private static function temporal(string|float|bool $value, string $type): ?string
    {
        if (is_float($value)) {
            // Days since 1899-12-30; the fraction is the time of day.
            $minutes = (int) round($value * 1440);
            $timestamp = (intdiv($minutes, 1440) - 25569) * 86400 + ($minutes % 1440) * 60;

            return $value < 0 ? null : gmdate(match ($type) {
                IndicatorField::TYPE_TIME => 'H:i',
                IndicatorField::TYPE_DATETIME => 'Y-m-d\TH:i',
                default => 'Y-m-d',
            }, $timestamp);
        }

        if (! is_string($value)) {
            return null;
        }

        $date = '(?:(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})|(\d{4})-(\d{1,2})-(\d{1,2}))';
        $time = '(\d{1,2})[:.](\d{2})(?:[:.]\d{2})?';
        $pattern = match ($type) {
            IndicatorField::TYPE_TIME => '/^'.$time.'$/',
            IndicatorField::TYPE_DATETIME => '/^'.$date.'[ T]+'.$time.'$/',
            default => '/^'.$date.'$/',
        };

        if (! preg_match($pattern, $value, $m)) {
            return null;
        }

        $clock = function (string $hour, string $minute): ?string {
            return (int) $hour < 24 && (int) $minute < 60 ? sprintf('%02d:%02d', $hour, $minute) : null;
        };

        if ($type === IndicatorField::TYPE_TIME) {
            return $clock($m[1], $m[2]);
        }

        [$day, $month, $year] = $m[1] !== '' ? [$m[1], $m[2], $m[3]] : [$m[6], $m[5], $m[4]];

        if (! checkdate((int) $month, (int) $day, (int) $year)) {
            return null;
        }

        $day = sprintf('%04d-%02d-%02d', $year, $month, $day);

        if ($type === IndicatorField::TYPE_DATE) {
            return $day;
        }

        $hours = $clock($m[7], $m[8]);

        return $hours === null ? null : $day.'T'.$hours;
    }

    /**
     * Normalized name => name as listed, or a null list and the reason when
     * the list cannot be had.
     *
     * @return array{list: ?array<string, string>, source: string, reason: ?string}
     */
    private function names(string $source, Unit $unit): array
    {
        $label = $source === 'employee' ? 'HRIS unit' : 'dokter';
        $fail = fn (string $reason) => ['list' => null, 'source' => $label, 'reason' => rtrim($reason, '.')];

        try {
            if ($source === 'employee') {
                if (! $this->employees->isConfigured()) {
                    return $fail('integrasi HRIS belum diatur');
                }

                if (! $unit->hrisMappings()->exists()) {
                    return $fail('unit belum dipetakan ke departemen HRIS');
                }

                $people = $this->employees->forUnit($unit);
            } else {
                if (! $this->doctors->isConfigured()) {
                    return $fail('API Dokter belum diatur');
                }

                $people = $this->doctors->doctors();
            }
        } catch (HrisException|DokterException $exception) {
            return $fail($exception->getMessage());
        }

        if ($people === []) {
            return $fail('daftarnya kosong');
        }

        $list = [];
        foreach ($people as $person) {
            $list[self::normalize($person['name'])] ??= $person['name'];
        }

        return ['list' => $list, 'source' => $label, 'reason' => null];
    }
}
