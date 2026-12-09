<?php

namespace App\Support;

use App\Models\Indicator;
use App\Models\IndicatorField;
use App\Models\IndicatorFormVersion;
use App\Models\Observation;
use App\Support\Xlsx\XlsxSheet;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Report layout of one indicator: a fixed set of leading columns, then one
 * column per form field. Nothing is hard-coded: the field columns come from
 * the indicator's Form Builder definitions.
 *
 * An indicator's form can change over time, so the columns are the fields
 * of every non-draft version, matched by field key: the newest version
 * decides order and headings, and fields that only exist in older versions
 * follow. Each answer is read and formatted with the field of the version
 * the observation itself was recorded on (or the first form, for records
 * from before form versions), so answers never move between columns.
 */
class ObservationReport
{
    /** Leading columns of every indicator's table. */
    public const LEADING = ['No', 'Tanggal Observasi', 'Unit', 'Diinput Oleh'];

    /** Report marks for a "Ya" / "Tidak" answer: yes/no fields and choices labelled Ya or Tidak. */
    public const YES = '✓';

    public const NO = '✗';

    public const ACHIEVED = 'Tercapai';

    public const NOT_ACHIEVED = 'Tidak Tercapai';

    /**
     * Result columns: "Tercapai" only when every listed yes/no field is
     * answered Ya (`all_yes`; with `min_yes`, at least that many) or every listed field is filled in
     * (`all_filled`), or the second datetime is at most `hours` after the first
     * (`within`), placed right after the last of them. A rule applies to the
     * INM form type, or (forms without one) to the indicator of that name;
     * `replaces` drops a manually entered result field from the report.
     */
    private const RESULTS = [
        'result:identification' => [
            'form_type' => ObservationForms::IDENTIFICATION,
            'heading' => 'Kriteria Identifikasi Pasien — Hasil',
            'all_yes' => ['patient_name_verified', 'birth_date_verified'],
        ],
        'result:fall_prevention' => [
            'form_type' => ObservationForms::FALL_PREVENTION,
            'heading' => 'Upaya Pencegahan Risiko Jatuh — Hasil',
            'all_yes' => ['initial_screening', 'follow_up_screening', 'education'],
        ],
        // shortcut: matched by indicator name, so renaming the indicator drops the column; add a stable code to indicators if names start changing.
        'result:cppt' => [
            'indicator' => 'Kelengkapan Pengisian CPPT SIMGOS Oleh PPA',
            'heading' => 'Pengisian CPPT — Hasil',
            'all_yes' => ['dokter', 'perawatbidan', 'gizi'],
            'replaces' => 'keterangan',
        ],
        'result:simgos_specialist' => [
            'indicator' => 'Kepatuhan Kelengkapan Pengisian SIMGOS Oleh Dokter Spesialis',
            'heading' => 'CPPT — Hasil',
            'all_yes' => ['subjective', 'objective', 'assessment', 'plan'],
            'replaces' => 'keterangan',
        ],
        'result:medication_identification' => [
            'indicator' => 'Identifikasi Pasien Sebelum Pemberian Obat/Produk Darah',
            'heading' => 'Identifikasi — Hasil',
            'all_yes' => ['nama', 'tanggal_lahir'],
        ],
        'result:hand_hygiene_outpatient' => [
            'indicator' => 'Kepatuhan Hand Hygiene Di Pelayanan Rawat Jalan',
            'heading' => '5 MOMEN CUCI TANGAN — HASIL',
            'all_yes' => [
                'sebelum_kontak_dengan_pasien',
                'sebelum_melakukan_tindakan_aseptik',
                'sesudah_kontak_dengan_pasien',
                'sesudah_kontak_dengan_cairan_tubuh_pasien',
                'sesudah_kontak_dengan_lingkungan_pasien',
            ],
        ],
        'result:turp_irrigation' => [
            'indicator' => 'Kepatuhan Irigasi Pada Pasien Post TURP Oleh Perawat Ruang Rawat Inap',
            'heading' => 'Hasil Irigasi',
            'all_filled' => [
                'nama_perawat_yang_memastikan_tetesan_irigasi_awal_lancar',
                'nama_perawat_yang_mengurangi_balon_fiksasi',
                'nama_perawat_yang_mengatur_tetesan_irigasi_fc_60tpm',
                'nama_perawat_yang_mengatur_tetesan_irigasi_fc_20tpm',
                'nama_perawat_yang_menghentikan_irigasi',
            ],
        ],
        'result:surgical_safety_checklist' => [
            'indicator' => 'Kepatuhan Pelaksanaan dan Pengisian Formulir Rekam Medik Surgical Safety Checklist',
            'heading' => 'Surgical Safety Checklist — Hasil',
            'all_yes' => ['anestesisign_in', 'perawattime_out', 'dpjpsign_out'],
        ],
        'result:shift_handover' => [
            'indicator' => 'Kepatuhan Pelaksanaan SPO Serah Terima Tugas Perawat/Bidan Antar Shift',
            'heading' => 'Shift — Hasil',
            'all_yes' => ['pagi', 'siang', 'malam'],
            'replaces' => 'keterangan_sesuai_spo',
        ],
        'result:fall_risk_marking' => [
            'indicator' => 'Kepatuhan Penandaan Risiko Pasien Jatuh',
            'heading' => 'Penandaan Risiko Jatuh — Hasil',
            'all_yes' => ['penandaan_risiko_jatuh'],
        ],
        'result:fall_risk_reassessment' => [
            'indicator' => 'Kepatuhan Pengkajian Ulang Risiko Jatuh Pasien Rawat Inap',
            'heading' => 'Pengkajian Risiko Jatuh — Hasil',
            'all_yes' => ['screning_awal', 'screning_ulang'],
        ],
        'result:high_alert_double_check' => [
            'indicator' => 'Kepatuhan SPO Double Check Sebelum Pemberian Obat High Alert Pada Pasien Ranap',
            'heading' => 'SPO Double Check — Hasil',
            'all_yes' => ['keterangan', 'keterangan_2'],
        ],
        'result:sbar' => [
            'indicator' => 'Kepatuhan System SBAR Dalam Regulasi Penerimaan Informasi',
            'heading' => 'SBAR — Hasil',
            'all_filled' => ['nama_pemberi_informasi', 'nama_penerima_informasi', 'keterangan_informasi'],
        ],
        'result:visite_24h' => [
            'indicator' => 'Kepatuhan Visite Dokter Spesialis 1x24 Jam Terhadap Pasien Rawat Inap',
            'heading' => 'Visite 1x24 Jam — Hasil',
            'within' => ['jam_pasien_masuk_rawat_inap', 'jam_visite_dokter_spesialis'],
            'hours' => 24,
            'replaces' => 'tercapai',
        ],
        'result:ppe' => [
            'form_type' => ObservationForms::PPE,
            'heading' => 'Jenis APD yang Digunakan — Hasil',
            'all_yes' => ['mask', 'gloves', 'gown', 'cap', 'closed_footwear'],
            'min_yes' => 2, // user rule (2026-12-08): any 2 of the 5 APD
        ],
        'result:specialist_visit' => [
            'form_type' => ObservationForms::SPECIALIST_VISIT,
            'heading' => 'Tepat Waktu — Hasil',
            'all_yes' => ['tepat_waktu'],
        ],
        'result:simgos_inpatient' => [
            'indicator' => 'Kelengkapan Pengisian SIMGOS Bagi Setiap Pasien Rawat Inap',
            'heading' => 'Kelengkapan SIMGOS — Hasil',
            'all_yes' => ['ttl', 'nama_penanggung_jawab_pasien', 'no_telp_penanggug_jawab_pasien', 'alamat_penanggung_jawab_pasien'],
        ],
        // Hide-only, on user request (2026-12-07): no Tercapai column for VAS for now.
        // shortcut: was "Tercapai when VAS Akhir < VAS Awal"; re-add a rule when the user decides.
        'result:vas' => [
            'indicator' => 'Angka Penurunan VAS Terhadap Pasien Yang Mendapatkan Fisioterapi Di Unit Rehabilitasi Medik',
            'replaces' => 'keterangan',
        ],
    ];

    /**
     * Choice questions the report shows as a score, by indicator name: the
     * chosen option's place in the list (options run worst to best), so 1–4.
     * The form itself still shows the option labels.
     */
    private const SCORED = [
        // shortcut: matched by indicator name, so renaming the indicator shows the labels again.
        'Survei Kepuasan Pasien' => [
            'nilai_persyaratan', 'nilai_prosedur', 'nilai_kecepatan', 'nilai_biaya', 'nilai_produk',
            'nilai_kompetensi', 'nilai_perilaku', 'nilai_sarana', 'nilai_pengaduan',
        ],
    ];

    /** @var array<string, string> field key (or result key) => column heading */
    private array $columns = [];

    /** Column key of the sum of the SCORED answers. */
    private const TOTAL = 'score:total';

    /** @var list<string> field keys shown as a score (SCORED) */
    private array $scored = [];

    /** @var array<string, array<string, mixed>> result key => rule, the RESULTS that apply here */
    private array $results = [];

    public function __construct(public readonly Indicator $indicator)
    {
        $versions = $indicator->formVersions()->with('fields.options')->get();
        $published = $versions->where('status', '!=', IndicatorFormVersion::STATUS_DRAFT);

        // Newest first (formVersions is ordered by version, descending).
        foreach ($published->isNotEmpty() ? $published : $versions as $version) {
            foreach ($version->activeFields() as $field) {
                $this->columns[$field->key] ??= self::heading($field);
            }
        }

        $this->scored = array_values(array_intersect(self::SCORED[$indicator->name] ?? [], array_keys($this->columns)));
        foreach ($this->scored as $key) {
            $this->columns[$key] .= ' (Nilai 1–4)';
        }
        if ($this->scored !== []) {
            // The sum of the scores, right after the last scored question.
            $at = max(array_map(fn (string $key) => array_search($key, array_keys($this->columns), true), $this->scored)) + 1;
            $this->columns = array_slice($this->columns, 0, $at, true) + [self::TOTAL => 'Total Nilai'] + array_slice($this->columns, $at, null, true);
        }

        // The observed officer's name, when the form asks for it, comes right after "Diinput Oleh".
        if (($officer = $this->officerKey()) !== null) {
            $this->columns = [$officer => $this->columns[$officer]] + $this->columns;
        }

        foreach (self::RESULTS as $key => $result) {
            $applies = isset($result['form_type'])
                ? $result['form_type'] === $indicator->form_type
                : $result['indicator'] === $indicator->name;

            $fields = $result['all_yes'] ?? $result['all_filled'] ?? $result['within'] ?? [];

            if (! $applies || array_diff($fields, array_keys($this->columns)) !== []) {
                continue;
            }

            unset($this->columns[$result['replaces'] ?? '']);

            if ($fields === []) {
                continue; // hide-only rule
            }
            $keys = array_keys($this->columns);
            $at = max(array_map(fn (string $field) => array_search($field, $keys, true), $fields)) + 1;
            $this->columns = array_slice($this->columns, 0, $at, true) + [$key => $result['heading']] + array_slice($this->columns, $at, null, true);
            $this->results[$key] = $result;
        }
    }

    private function isResult(string $key): bool
    {
        return isset($this->results[$key]);
    }

    /**
     * Tercapai / Tidak Tercapai for a result column. An all_yes rule gives
     * null while a listed field is unanswered; for an all_filled rule an
     * unanswered field is the step not done.
     *
     * @param  array<string, array{field: IndicatorField, raw: mixed}>  $answers
     */
    private function result(string $key, array $answers): ?string
    {
        $rule = $this->results[$key];

        if (isset($rule['within'])) {
            // A visit before admission is not a visit within the window.
            try {
                [$from, $to] = array_map(fn (string $field) => filled($answers[$field]['raw'] ?? null) ? Carbon::parse($answers[$field]['raw']) : null, $rule['within']);
            } catch (Throwable) {
                return null;
            }

            return ! $from || ! $to ? null
                : ($to->gte($from) && $to->lte($from->copy()->addHours($rule['hours'])) ? self::ACHIEVED : self::NOT_ACHIEVED);
        }

        $marks = array_map(
            fn (string $field) => isset($answers[$field]) ? self::display($answers[$field]['field'], $answers[$field]['raw']) : null,
            $rule['all_yes'] ?? $rule['all_filled'],
        );

        if (isset($rule['all_filled'])) {
            return array_intersect($marks, [null, '-']) === [] ? self::ACHIEVED : self::NOT_ACHIEVED;
        }

        if (isset($rule['min_yes'])) {
            $yes = count(array_keys($marks, self::YES, true));

            return match (true) {
                $yes >= $rule['min_yes'] => self::ACHIEVED,
                in_array(self::NO, $marks, true) || $yes > 0 => self::NOT_ACHIEVED,
                default => null,
            };
        }

        return match (true) {
            in_array(self::NO, $marks, true) => self::NOT_ACHIEVED,
            in_array(self::YES, $marks, true) && count(array_unique($marks)) === 1 => self::ACHIEVED,
            default => null,
        };
    }

    /** Field keys and label start that name the observed officer. */
    private const OFFICER_KEYS = ['officer_name', 'nama_petugas'];

    /**
     * The field holding the observed officer's name, if the form has one.
     */
    public function officerKey(): ?string
    {
        foreach ($this->columns as $key => $heading) {
            if (in_array($key, self::OFFICER_KEYS, true) || preg_match('/(^|— )nama petugas/i', $heading)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @return array<string, string> field key => heading
     */
    public function fieldColumns(): array
    {
        return $this->columns;
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return [...self::LEADING, ...array_values($this->columns)];
    }

    /**
     * The observation as display text, one entry per heading ("-" when empty),
     * for the PDF report.
     *
     * @return list<string>
     */
    public function row(Observation $observation, int $number): array
    {
        $answers = $this->answers($observation);

        return [
            (string) $number,
            $observation->observation_date?->format('d-m-Y') ?? '-',
            $observation->unit?->name ?? '-',
            $observation->submitterName(),
            ...array_map(
                fn (string $key) => match (true) {
                    $key === self::TOTAL => (string) ($this->total($answers) ?? '-'),
                    isset($answers[$key]) && in_array($key, $this->scored, true) => (string) ($this->score($answers[$key]) ?? '-'),
                    isset($answers[$key]) => self::display($answers[$key]['field'], $answers[$key]['raw']),
                    $this->isResult($key) => $this->result($key, $answers) ?? '-',
                    default => '-',
                },
                array_keys($this->columns),
            ),
        ];
    }

    /**
     * An answer as the report shows it: Ya/Tidak as a check or cross mark,
     * everything else as ObservationAnswers::format() gives it.
     */
    public static function display(IndicatorField $field, mixed $raw): string
    {
        $text = ObservationAnswers::format($field, $raw);

        if ($field->type !== IndicatorField::TYPE_YES_NO && ! in_array($field->type, [IndicatorField::TYPE_SELECT, IndicatorField::TYPE_RADIO], true)) {
            return $text;
        }

        return match (mb_strtolower($text)) {
            // "√" was the only (tick) option of older forms, meaning Ya.
            'ya', '√' => self::YES,
            'tidak' => self::NO,
            default => $text,
        };
    }

    /**
     * The observation as typed spreadsheet cells, one per heading: dates as
     * dates, numbers as numbers, choices and Ya/Tidak as the label shown on
     * the form. Unanswered fields are empty cells.
     *
     * @return list<array{value: mixed, style: string}>
     */
    public function cells(Observation $observation, int $number): array
    {
        $answers = $this->answers($observation);

        return [
            XlsxSheet::cell($number, 'number'),
            XlsxSheet::cell($observation->observation_date?->copy()->startOfDay(), 'date'),
            XlsxSheet::cell($observation->unit?->name),
            XlsxSheet::cell($observation->submitterName()),
            ...array_map(
                fn (string $key) => match (true) {
                    $key === self::TOTAL => XlsxSheet::cell($this->total($answers), 'number'),
                    isset($answers[$key]) && in_array($key, $this->scored, true) => XlsxSheet::cell($this->score($answers[$key]), 'number'),
                    isset($answers[$key]) => self::typedCell($answers[$key]['field'], $answers[$key]['raw']),
                    $this->isResult($key) => XlsxSheet::cell($this->result($key, $answers)),
                    default => XlsxSheet::cell(null),
                },
                array_keys($this->columns),
            ),
        ];
    }

    /**
     * A scored answer: the chosen option's place in the field's list, from 1.
     *
     * @param  array{field: IndicatorField, raw: mixed}  $answer
     */
    private function score(array $answer): ?int
    {
        $at = $answer['field']->options->sortBy('sort_order')->pluck('value')->search((string) $answer['raw'], true);

        return $at === false ? null : $at + 1;
    }

    /**
     * The sum of the scored answers; null unless every one is answered, so a
     * partial survey never looks like a low score.
     *
     * @param  array<string, array{field: IndicatorField, raw: mixed}>  $answers
     */
    private function total(array $answers): ?int
    {
        $scores = array_map(fn (string $key) => isset($answers[$key]) ? $this->score($answers[$key]) : null, $this->scored);

        return in_array(null, $scores, true) ? null : array_sum($scores);
    }

    /**
     * Stored answers with the field they belong to, by field key.
     *
     * @return array<string, array{field: IndicatorField, raw: mixed}>
     */
    private function answers(Observation $observation): array
    {
        $version = ObservationAnswers::versionFor($observation);

        if ($version === null) {
            return [];
        }

        $raw = ObservationAnswers::raw($observation);
        $answers = [];

        foreach ($version->activeFields() as $field) {
            $answers[$field->key] = ['field' => $field, 'raw' => $raw[$field->key] ?? null];
        }

        return $answers;
    }

    /**
     * @return array{value: mixed, style: string}
     */
    public static function typedCell(IndicatorField $field, mixed $raw): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return XlsxSheet::cell(null);
        }

        $temporal = fn (array $formats, string $style) => ($date = self::parse((string) $raw, $formats))
            ? XlsxSheet::cell($date, $style)
            : XlsxSheet::cell((string) $raw);

        return match ($field->type) {
            IndicatorField::TYPE_NUMBER => is_numeric($raw)
                ? XlsxSheet::cell(str_contains((string) $raw, '.') || stripos((string) $raw, 'e') !== false ? (float) $raw : (int) $raw, 'number')
                : XlsxSheet::cell((string) $raw),
            IndicatorField::TYPE_DATE => $temporal(['Y-m-d', 'Y-m-d H:i:s'], 'date'),
            IndicatorField::TYPE_DATETIME => $temporal(['Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i:s', 'Y-m-d H:i'], 'datetime'),
            // A time of day is a fraction of a day in Excel, without a date.
            IndicatorField::TYPE_TIME => ($time = self::parse((string) $raw, ['H:i', 'H:i:s']))
                ? XlsxSheet::cell(($time->hour * 3600 + $time->minute * 60 + $time->second) / 86400, 'time')
                : XlsxSheet::cell((string) $raw),
            // Choices as the form showed them; Ya/Tidak as ✓/✗.
            default => XlsxSheet::cell(self::display($field, $raw)),
        };
    }

    private static function heading(IndicatorField $field): string
    {
        return filled($field->section) ? "{$field->section} — {$field->label}" : $field->label;
    }

    /**
     * @param  list<string>  $formats
     */
    private static function parse(string $value, array $formats): ?Carbon
    {
        foreach ($formats as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value);

                if ($date !== null && $date->format($format) === $value) {
                    return $date;
                }
            } catch (Throwable) {
                // Try the next format.
            }
        }

        return null;
    }
}
