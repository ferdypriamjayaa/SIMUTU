<?php

namespace Tests\Feature;

use App\Models\Indicator;
use App\Models\IndicatorField;
use App\Models\IndicatorFormVersion;
use App\Models\Observation;
use App\Models\Unit;
use App\Models\User;
use App\Support\ObservationAnswers;
use App\Support\ObservationForms;
use App\Support\ObservationReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesInmIndicators;
use Tests\TestCase;

/**
 * The observation report page: category, exactly one indicator, period and
 * unit, with every form answer in its own column.
 */
class ObservationReportPageTest extends TestCase
{
    use CreatesInmIndicators, RefreshDatabase;

    private const PERIOD = ['start_date' => '2026-11-01', 'end_date' => '2026-11-30'];

    /** @var array<string, Indicator> */
    private array $inm;

    private Unit $ns3a;

    private Unit $igd;

    private User $admin;

    private User $picMutu;

    private User $picUnit;

    private Indicator $impRs;

    private Indicator $impUnit;

    private Indicator $draftOnly;

    protected function setUp(): void
    {
        parent::setUp();

        $this->inm = $this->createInmIndicators();
        $this->ns3a = Unit::create(['code' => 'NS3A', 'name' => 'Rawat Inap NS3A', 'is_active' => true]);
        $this->igd = Unit::create(['code' => 'IGD', 'name' => 'Instalasi Gawat Darurat', 'is_active' => true]);
        $this->assignIndicators($this->ns3a, $this->inm);
        $this->assignIndicators($this->igd, $this->inm);

        $this->admin = User::factory()->admin()->create(['name' => 'Admin Mutu']);
        $this->picMutu = User::factory()->picMutu()->create();
        $this->picUnit = User::factory()->picUnit($this->ns3a)->create(['name' => 'Perawat NS3A']);

        $this->impRs = $this->indicator('IMP_RS', 'imp-rs', 'Indikator Mutu Pelayanan Rumah Sakit', 'Kepatuhan Surgical Safety Checklist');
        $this->form($this->impRs, [
            'nama_pasien' => ['type' => 'text', 'label' => 'Nama Pasien'],
            'ruang' => ['type' => 'select', 'label' => 'Ruangan', 'options' => ['ok' => 'Ruang OK', 'icu' => 'ICU']],
            'nama_petugas' => ['type' => 'text', 'label' => 'Nama Petugas'],
            'sign_in' => ['type' => 'yes_no', 'label' => 'Sign In', 'section' => 'Checklist'],
            'catatan' => ['type' => 'textarea', 'label' => 'Catatan'],
        ]);
        $this->impRs->assignedUnits()->attach([$this->ns3a->id, $this->igd->id]);

        $this->impUnit = $this->indicator('IMP_UNIT', 'imp-unit', 'Indikator Mutu Pelayanan Unit', 'Waktu Tanggap Perawat');
        $this->form($this->impUnit, ['menit' => ['type' => 'number', 'label' => 'Waktu Tanggap (menit)']]);
        $this->impUnit->assignedUnits()->attach($this->ns3a->id);

        // A form that was never published cannot be reported on.
        $this->draftOnly = $this->indicator('IMP_RS', 'imp-rs', 'Indikator Mutu Pelayanan Rumah Sakit', 'Indikator Draf Saja');
        $this->form($this->draftOnly, ['x' => ['type' => 'text', 'label' => 'X']], IndicatorFormVersion::STATUS_DRAFT);
    }

    // --- helpers -------------------------------------------------------------------------

    private function indicator(string $code, string $slug, string $categoryName, string $name): Indicator
    {
        $categoryId = DB::table('indicator_categories')->where('code', $code)->value('id')
            ?? DB::table('indicator_categories')->insertGetId(['code' => $code, 'slug' => $slug, 'name' => $categoryName, 'created_at' => now(), 'updated_at' => now()]);

        return Indicator::create(['indicator_category_id' => $categoryId, 'name' => $name, 'is_active' => true]);
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     */
    private function form(Indicator $indicator, array $fields, string $status = IndicatorFormVersion::STATUS_PUBLISHED): IndicatorFormVersion
    {
        $version = IndicatorFormVersion::create(['indicator_id' => $indicator->id, 'version' => 1, 'status' => $status]);

        foreach (array_keys($fields) as $order => $key) {
            $spec = $fields[$key];
            $field = IndicatorField::create([
                'indicator_form_version_id' => $version->id, 'key' => $key, 'label' => $spec['label'], 'type' => $spec['type'],
                'section' => $spec['section'] ?? null, 'is_required' => false, 'is_active' => true, 'sort_order' => $order,
            ]);
            foreach (array_keys($spec['options'] ?? []) as $i => $value) {
                $field->options()->create(['value' => (string) $value, 'label' => $spec['options'][$value], 'sort_order' => $i]);
            }
        }

        return $version->load('fields.options');
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    private function observe(Indicator $indicator, Unit $unit, string $date, array $answers): Observation
    {
        $version = $indicator->formVersions()->with('fields.options')->first();
        $observation = Observation::create([
            'indicator_id' => $indicator->id, 'indicator_form_version_id' => $version->id,
            'unit_id' => $unit->id, 'user_id' => $this->picUnit->id, 'observation_date' => $date,
        ]);
        ObservationAnswers::sync($observation, $version, $answers);

        return $observation;
    }

    private function report(User $user, array $query = [])
    {
        return $this->actingAs($user)->get(route('observations.index', $query));
    }

    // --- categories ----------------------------------------------------------------------

    public function test_three_categories_each_list_only_their_own_indicators(): void
    {
        $response = $this->report($this->admin)->assertOk()
            ->assertSee('Laporan Observasi Mutu')
            ->assertSeeInOrder(['data-report-category="inm"', 'data-report-category="imp-rs"', 'data-report-category="imp-unit"'], false);

        // INM by default; nothing is reported until one indicator is chosen.
        $this->assertSame('inm', $response->viewData('report')->category);
        $this->assertEqualsCanonicalizing(collect($this->inm)->pluck('id')->all(), $response->viewData('indicators')->pluck('id')->all());
        $this->assertSame(['inm' => 4, 'imp-rs' => 1, 'imp-unit' => 1], $response->viewData('categories')->map->count->all());
        $this->assertNull($response->viewData('result'));
        $response->assertSee('Pilih satu indikator untuk menampilkan laporan.')
            ->assertDontSee('data-report-table', false)
            ->assertDontSee('Semua indikator');

        $this->report($this->admin, ['kategori' => 'imp-rs'])
            ->assertViewHas('indicators', fn ($list) => $list->pluck('id')->all() === [$this->impRs->id]);
        $this->report($this->admin, ['kategori' => 'imp-unit'])
            ->assertViewHas('indicators', fn ($list) => $list->pluck('id')->all() === [$this->impUnit->id]);

        // An unknown category is refused.
        $this->report($this->admin, ['kategori' => 'semua'])->assertSessionHasErrors('kategori');
    }

    public function test_every_category_reports_its_indicator_with_one_column_per_answer(): void
    {
        $this->observe($this->inm[ObservationForms::IDENTIFICATION], $this->ns3a, '2026-11-10', [
            'officer_name' => 'Taufik', 'patient_name' => 'Norbayah', 'medication_compliant' => '1', 'procedure_compliant' => '0',
            'patient_name_verified' => '1', 'birth_date_verified' => '1',
        ]);
        $this->observe($this->impRs, $this->igd, '2026-11-11', ['nama_pasien' => 'Tn. Budi', 'ruang' => 'icu', 'nama_petugas' => 'Rina', 'sign_in' => '1', 'catatan' => 'Lengkap']);
        $this->observe($this->impUnit, $this->ns3a, '2026-11-12', ['menit' => '7']);

        // INM
        $inm = $this->report($this->picMutu, ['kategori' => 'inm', 'indicator_id' => $this->inm[ObservationForms::IDENTIFICATION]->id, ...self::PERIOD])->assertOk();
        $inm->assertSee('Kepatuhan Identifikasi Pasien')
            ->assertSee('class="table-base table-report text-sm"', false)
            ->assertSeeInOrder(['<th class="w-14 whitespace-nowrap tabular-nums">No</th>', 'Tanggal Observasi', 'Unit', 'Diinput Oleh', 'Nama Petugas yang Diobservasi', 'Nama Pasien'], false)
            ->assertSee('Norbayah')->assertSee('Taufik')->assertSee('10-11-2026')->assertSee('Perawat NS3A')
            ->assertDontSee('<th>Ringkasan</th>', false)
            ->assertDontSee('>Detail</th>', false);

        // IMP RS: every field a column, the officer's name right after "Diinput Oleh", choices as labelled.
        $rs = $this->report($this->picMutu, ['kategori' => 'imp-rs', 'indicator_id' => $this->impRs->id, ...self::PERIOD])->assertOk();
        $rs->assertSeeInOrder(['Diinput Oleh', 'Nama Petugas', 'Nama Pasien', 'Ruangan', 'Checklist — Sign In', 'Catatan'])
            ->assertSeeInOrder(['Instalasi Gawat Darurat', 'Rina', 'Tn. Budi', 'ICU', '✓', 'Lengkap'])
            ->assertDontSee('Versi Formulir')
            ->assertDontSee('Versi 1')
            ->assertDontSee('Norbayah');

        // IMP Unit
        $this->report($this->picMutu, ['kategori' => 'imp-unit', 'indicator_id' => $this->impUnit->id, ...self::PERIOD])->assertOk()
            ->assertSee('Waktu Tanggap (menit)')
            ->assertSee('Waktu Tanggap Perawat')
            ->assertViewHas('result', fn ($result) => $result['total'] === 1)
            ->assertDontSee('Tn. Budi');
    }

    // --- indicator filter -------------------------------------------------------------------

    public function test_identification_criteria_are_achieved_only_when_both_are_ya(): void
    {
        $indicator = $this->inm[ObservationForms::IDENTIFICATION];
        $rows = collect([['1', '1'], ['1', '0'], ['0', '1'], ['0', '0'], ['1', null]])
            ->map(fn (array $answers) => $this->observe($indicator, $this->ns3a, '2026-11-10', [
                'patient_name_verified' => $answers[0], 'birth_date_verified' => $answers[1],
            ]));

        $layout = new ObservationReport($indicator->fresh());
        $headings = $layout->headings();
        $column = array_search('Kriteria Identifikasi Pasien — Hasil', $headings, true);

        // Right after the two criteria.
        $this->assertSame('Kriteria Identifikasi Pasien — Tanggal lahir', $headings[$column - 1]);
        $this->assertSame(
            ['Tercapai', 'Tidak Tercapai', 'Tidak Tercapai', 'Tidak Tercapai', '-'],
            $rows->map(fn (Observation $o) => $layout->row($o->fresh(), 1)[$column])->all(),
        );
        $this->assertSame('Tidak Tercapai', $layout->cells($rows[1]->fresh(), 1)[$column]['value']);

        $this->report($this->picMutu, ['kategori' => 'inm', 'indicator_id' => $indicator->id, ...self::PERIOD])
            ->assertOk()
            ->assertSee('Kriteria Identifikasi Pasien — Hasil')
            ->assertSee('Tidak Tercapai');
    }

    public function test_fall_prevention_is_achieved_only_when_all_three_are_ya(): void
    {
        $indicator = $this->inm[ObservationForms::FALL_PREVENTION];
        $rows = collect([['1', '1', '1'], ['1', '1', '0'], ['0', '1', '1'], ['0', '0', '0'], ['1', '1', null]])
            ->map(fn (array $answers) => $this->observe($indicator, $this->ns3a, '2026-11-10', [
                'initial_screening' => $answers[0], 'follow_up_screening' => $answers[1], 'education' => $answers[2],
            ]));

        $layout = new ObservationReport($indicator->fresh());
        $headings = $layout->headings();
        $column = array_search('Upaya Pencegahan Risiko Jatuh — Hasil', $headings, true);

        $this->assertSame('Upaya Pencegahan Risiko Jatuh — Edukasi', $headings[$column - 1]);
        $this->assertSame(
            ['Tercapai', 'Tidak Tercapai', 'Tidak Tercapai', 'Tidak Tercapai', '-'],
            $rows->map(fn (Observation $o) => $layout->row($o->fresh(), 1)[$column])->all(),
        );
    }

    public function test_cppt_result_replaces_the_manual_keterangan_column(): void
    {
        $indicator = $this->indicator('IMP_RS', 'imp-rs', 'Indikator Mutu Pelayanan Rumah Sakit', 'Kelengkapan Pengisian CPPT SIMGOS Oleh PPA');
        $this->form($indicator, [
            'nama_pasien' => ['type' => 'text', 'label' => 'Nama Pasien'],
            'dokter' => ['type' => 'yes_no', 'label' => 'Dokter', 'section' => 'Pengisian CPPT'],
            'perawatbidan' => ['type' => 'yes_no', 'label' => 'Perawat/Bidan', 'section' => 'Pengisian CPPT'],
            'gizi' => ['type' => 'yes_no', 'label' => 'Gizi', 'section' => 'Pengisian CPPT'],
            'keterangan' => ['type' => 'radio', 'label' => 'Keterangan', 'options' => ['lengkap' => 'Lengkap', 'tidak_lengkap' => 'Tidak Lengkap']],
        ]);
        // The manual answer is ignored: the result follows the three criteria.
        $rows = collect([['1', '1', '1', 'tidak_lengkap'], ['1', '0', '1', 'lengkap']])
            ->map(fn (array $a) => $this->observe($indicator, $this->ns3a, '2026-11-10', [
                'dokter' => $a[0], 'perawatbidan' => $a[1], 'gizi' => $a[2], 'keterangan' => $a[3],
            ]));

        $layout = new ObservationReport($indicator->fresh());

        $this->assertSame(
            [...ObservationReport::LEADING, 'Nama Pasien', 'Pengisian CPPT — Dokter', 'Pengisian CPPT — Perawat/Bidan', 'Pengisian CPPT — Gizi', 'Pengisian CPPT — Hasil'],
            $layout->headings(),
        );
        $this->assertSame(['Tercapai', 'Tidak Tercapai'], $rows->map(fn (Observation $o) => $layout->row($o->fresh(), 1)[8])->all());
    }

    public function test_simgos_specialist_is_achieved_only_when_all_soap_are_ya(): void
    {
        $indicator = $this->indicator('IMP_RS', 'imp-rs', 'Indikator Mutu Pelayanan Rumah Sakit', 'Kepatuhan Kelengkapan Pengisian SIMGOS Oleh Dokter Spesialis');
        $soap = ['subjective' => 'Subjective', 'objective' => 'Objective', 'assessment' => 'Assessment', 'plan' => 'Plan'];
        $this->form($indicator, [
            ...array_map(fn (string $label) => ['type' => 'yes_no', 'label' => $label, 'section' => 'CPPT'], $soap),
            'keterangan' => ['type' => 'radio', 'label' => 'Keterangan', 'options' => ['lengkap' => 'Lengkap']],
        ]);
        $rows = collect([['1', '1', '1', '1'], ['1', '1', '1', '0'], ['0', '0', '0', '0']])
            ->map(fn (array $a) => $this->observe($indicator, $this->ns3a, '2026-11-10', array_combine(array_keys($soap), $a)));

        $layout = new ObservationReport($indicator->fresh());
        $column = array_search('CPPT — Hasil', $layout->headings(), true);

        $this->assertSame('CPPT — Plan', $layout->headings()[$column - 1]);
        $this->assertNotContains('Keterangan', $layout->headings());
        $this->assertSame(['Tercapai', 'Tidak Tercapai', 'Tidak Tercapai'], $rows->map(fn (Observation $o) => $layout->row($o->fresh(), 1)[$column])->all());
    }

    public function test_medication_identification_is_achieved_only_when_both_are_ya_or_ticked(): void
    {
        $indicator = $this->indicator('IMP_RS', 'imp-rs', 'Indikator Mutu Pelayanan Rumah Sakit', 'Identifikasi Pasien Sebelum Pemberian Obat/Produk Darah');
        $choice = fn (string $label) => ['type' => 'radio', 'label' => $label, 'section' => 'Identifikasi', 'options' => ['ya' => 'Ya', 'tidak' => 'Tidak', 'opsi' => '√']];
        $this->form($indicator, ['nama' => $choice('Nama'), 'tanggal_lahir' => $choice('Tanggal Lahir')]);
        $rows = collect([['ya', 'ya'], ['ya', 'tidak'], ['tidak', 'tidak'], ['opsi', 'opsi']])
            ->map(fn (array $a) => $this->observe($indicator, $this->ns3a, '2026-11-10', ['nama' => $a[0], 'tanggal_lahir' => $a[1]]));

        $layout = new ObservationReport($indicator->fresh());

        $this->assertSame([...ObservationReport::LEADING, 'Identifikasi — Nama', 'Identifikasi — Tanggal Lahir', 'Identifikasi — Hasil'], $layout->headings());
        $this->assertSame(
            [['✓', '✓', 'Tercapai'], ['✓', '✗', 'Tidak Tercapai'], ['✗', '✗', 'Tidak Tercapai'], ['✓', '✓', 'Tercapai']],
            $rows->map(fn (Observation $o) => array_slice($layout->row($o->fresh(), 1), 4))->all(),
        );
    }

    public function test_outpatient_hand_hygiene_is_achieved_only_when_all_five_moments_are_ya(): void
    {
        $indicator = $this->indicator('IMP_RS', 'imp-rs', 'Indikator Mutu Pelayanan Rumah Sakit', 'Kepatuhan Hand Hygiene Di Pelayanan Rawat Jalan');
        $moments = ['sebelum_kontak_dengan_pasien', 'sebelum_melakukan_tindakan_aseptik', 'sesudah_kontak_dengan_pasien', 'sesudah_kontak_dengan_cairan_tubuh_pasien', 'sesudah_kontak_dengan_lingkungan_pasien'];
        $this->form($indicator, array_fill_keys($moments, ['type' => 'radio', 'label' => 'Momen', 'section' => '5 MOMEN CUCI TANGAN', 'options' => ['ya' => 'Ya', 'tidak' => 'Tidak']]));
        $rows = collect([array_fill(0, 5, 'ya'), [...array_fill(0, 4, 'ya'), 'tidak']])
            ->map(fn (array $a) => $this->observe($indicator, $this->ns3a, '2026-11-10', array_combine($moments, $a)));

        $layout = new ObservationReport($indicator->fresh());
        $column = array_search('5 MOMEN CUCI TANGAN — HASIL', $layout->headings(), true);

        $this->assertSame(9, $column); // after the five moments
        $this->assertSame(['Tercapai', 'Tidak Tercapai'], $rows->map(fn (Observation $o) => $layout->row($o->fresh(), 1)[$column])->all());
    }

    public function test_turp_irrigation_is_achieved_only_when_every_step_has_a_nurse(): void
    {
        $indicator = $this->indicator('IMP_RS', 'imp-rs', 'Indikator Mutu Pelayanan Rumah Sakit', 'Kepatuhan Irigasi Pada Pasien Post TURP Oleh Perawat Ruang Rawat Inap');
        $steps = ['nama_perawat_yang_memastikan_tetesan_irigasi_awal_lancar', 'nama_perawat_yang_mengurangi_balon_fiksasi', 'nama_perawat_yang_mengatur_tetesan_irigasi_fc_60tpm', 'nama_perawat_yang_mengatur_tetesan_irigasi_fc_20tpm', 'nama_perawat_yang_menghentikan_irigasi'];
        $this->form($indicator, ['nama_pasien' => ['type' => 'text', 'label' => 'Nama Pasien'], ...array_fill_keys($steps, ['type' => 'text', 'label' => 'Nama Perawat'])]);
        $rows = collect([array_fill(0, 5, 'Ns. Rina'), [...array_fill(0, 4, 'Ns. Rina'), null]])
            ->map(fn (array $a) => $this->observe($indicator, $this->ns3a, '2026-11-10', ['nama_pasien' => 'Tn. Budi', ...array_combine($steps, $a)]));

        $layout = new ObservationReport($indicator->fresh());

        $this->assertSame('Hasil Irigasi', $layout->headings()[10]); // after the five steps
        $this->assertSame(['Tercapai', 'Tidak Tercapai'], $rows->map(fn (Observation $o) => $layout->row($o->fresh(), 1)[10])->all());
        $this->assertSame('Tidak Tercapai', $layout->cells($rows[1]->fresh(), 1)[10]['value']);
    }

    public function test_surgical_safety_checklist_is_achieved_only_when_all_three_are_ya(): void
    {
        $indicator = $this->indicator('IMP_RS', 'imp-rs', 'Indikator Mutu Pelayanan Rumah Sakit', 'Kepatuhan Pelaksanaan dan Pengisian Formulir Rekam Medik Surgical Safety Checklist');
        $checks = ['anestesisign_in' => 'Anestesi/Sign In', 'perawattime_out' => 'Perawat/Time Out', 'dpjpsign_out' => 'DPJP/Sign Out'];
        $this->form($indicator, ['nama_pasien' => ['type' => 'text', 'label' => 'Nama Pasien'], ...array_map(fn (string $label) => ['type' => 'yes_no', 'label' => $label], $checks)]);
        $rows = collect([['1', '1', '1'], ['1', '0', '1'], ['0', '0', '0']])
            ->map(fn (array $a) => $this->observe($indicator, $this->ns3a, '2026-11-10', ['nama_pasien' => 'Tn. Budi', ...array_combine(array_keys($checks), $a)]));

        $layout = new ObservationReport($indicator->fresh());
        $column = array_search('Surgical Safety Checklist — Hasil', $layout->headings(), true);

        $this->assertSame('DPJP/Sign Out', $layout->headings()[$column - 1]);
        $this->assertSame(['Tercapai', 'Tidak Tercapai', 'Tidak Tercapai'], $rows->map(fn (Observation $o) => $layout->row($o->fresh(), 1)[$column])->all());
    }

    public function test_shift_handover_result_replaces_the_manual_keterangan_column(): void
    {
        $indicator = $this->indicator('IMP_RS', 'imp-rs', 'Indikator Mutu Pelayanan Rumah Sakit', 'Kepatuhan Pelaksanaan SPO Serah Terima Tugas Perawat/Bidan Antar Shift');
        $shifts = ['pagi' => 'Pagi', 'siang' => 'Siang', 'malam' => 'Malam'];
        $this->form($indicator, [
            ...array_map(fn (string $label) => ['type' => 'yes_no', 'label' => $label, 'section' => 'Shift'], $shifts),
            'keterangan_sesuai_spo' => ['type' => 'yes_no', 'label' => 'Keterangan Sesuai SPO'],
        ]);
        $rows = collect([['1', '1', '1'], ['1', '0', '1'], ['0', '0', '0']])
            ->map(fn (array $a) => $this->observe($indicator, $this->ns3a, '2026-11-10', [...array_combine(array_keys($shifts), $a), 'keterangan_sesuai_spo' => '1']));

        $layout = new ObservationReport($indicator->fresh());
        $column = array_search('Shift — Hasil', $layout->headings(), true);

        $this->assertSame('Shift — Malam', $layout->headings()[$column - 1]);
        $this->assertNotContains('Keterangan Sesuai SPO', $layout->headings());
        $this->assertSame(['Tercapai', 'Tidak Tercapai', 'Tidak Tercapai'], $rows->map(fn (Observation $o) => $layout->row($o->fresh(), 1)[$column])->all());
    }

    public function test_fall_risk_marking_is_achieved_only_when_marked_ya(): void
    {
        $indicator = $this->indicator('IMP_RS', 'imp-rs', 'Indikator Mutu Pelayanan Rumah Sakit', 'Kepatuhan Penandaan Risiko Pasien Jatuh');
        $this->form($indicator, ['nama_pasien' => ['type' => 'text', 'label' => 'Nama Pasien'], 'penandaan_risiko_jatuh' => ['type' => 'yes_no', 'label' => 'Penandaan Risiko Jatuh']]);
        $rows = collect(['1', '0'])->map(fn (string $a) => $this->observe($indicator, $this->ns3a, '2026-11-10', ['nama_pasien' => 'Tn. Budi', 'penandaan_risiko_jatuh' => $a]));

        $layout = new ObservationReport($indicator->fresh());
        $column = array_search('Penandaan Risiko Jatuh — Hasil', $layout->headings(), true);

        $this->assertSame('Penandaan Risiko Jatuh', $layout->headings()[$column - 1]);
        $this->assertSame(['Tercapai', 'Tidak Tercapai'], $rows->map(fn (Observation $o) => $layout->row($o->fresh(), 1)[$column])->all());
    }

    public function test_fall_risk_reassessment_is_achieved_only_when_both_screenings_are_ya(): void
    {
        $indicator = $this->indicator('IMP_RS', 'imp-rs', 'Indikator Mutu Pelayanan Rumah Sakit', 'Kepatuhan Pengkajian Ulang Risiko Jatuh Pasien Rawat Inap');
        $this->form($indicator, [
            'nama_pasien' => ['type' => 'text', 'label' => 'Nama Pasien'],
            'screning_awal' => ['type' => 'yes_no', 'label' => 'Screning Awal'],
            'screning_ulang' => ['type' => 'yes_no', 'label' => 'Screning Ulang'],
        ]);
        $rows = collect([['1', '1'], ['1', '0'], ['0', '0']])
            ->map(fn (array $a) => $this->observe($indicator, $this->ns3a, '2026-11-10', ['nama_pasien' => 'Tn. Budi', 'screning_awal' => $a[0], 'screning_ulang' => $a[1]]));

        $layout = new ObservationReport($indicator->fresh());
        $column = array_search('Pengkajian Risiko Jatuh — Hasil', $layout->headings(), true);

        $this->assertSame('Screning Ulang', $layout->headings()[$column - 1]);
        $this->assertSame(['Tercapai', 'Tidak Tercapai', 'Tidak Tercapai'], $rows->map(fn (Observation $o) => $layout->row($o->fresh(), 1)[$column])->all());
    }

    public function test_high_alert_double_check_is_achieved_only_when_both_officers_are_ya(): void
    {
        $indicator = $this->indicator('IMP_RS', 'imp-rs', 'Indikator Mutu Pelayanan Rumah Sakit', 'Kepatuhan SPO Double Check Sebelum Pemberian Obat High Alert Pada Pasien Ranap');
        $this->form($indicator, [
            'petugas_1' => ['type' => 'text', 'label' => 'Petugas 1'],
            'keterangan' => ['type' => 'yes_no', 'label' => 'Keterangan', 'section' => 'Sudah melakukan SPO Double Check'],
            'petugas_2' => ['type' => 'text', 'label' => 'Petugas 2'],
            'keterangan_2' => ['type' => 'yes_no', 'label' => 'Keterangan', 'section' => 'Sudah melakukan SPO Double Check'],
        ]);
        $rows = collect([['1', '1'], ['1', '0'], ['0', '0']])
            ->map(fn (array $a) => $this->observe($indicator, $this->ns3a, '2026-11-10', ['petugas_1' => 'Ns. Rina', 'keterangan' => $a[0], 'petugas_2' => 'Ns. Sari', 'keterangan_2' => $a[1]]));

        $layout = new ObservationReport($indicator->fresh());
        $column = array_search('SPO Double Check — Hasil', $layout->headings(), true);

        $this->assertSame('Sudah melakukan SPO Double Check — Keterangan', $layout->headings()[$column - 1]);
        $this->assertSame(['Tercapai', 'Tidak Tercapai', 'Tidak Tercapai'], $rows->map(fn (Observation $o) => $layout->row($o->fresh(), 1)[$column])->all());
    }

    public function test_sbar_is_achieved_only_when_giver_receiver_and_information_are_filled(): void
    {
        $indicator = $this->indicator('IMP_RS', 'imp-rs', 'Indikator Mutu Pelayanan Rumah Sakit', 'Kepatuhan System SBAR Dalam Regulasi Penerimaan Informasi');
        $this->form($indicator, [
            'nama_pemberi_informasi' => ['type' => 'text', 'label' => 'Nama Pemberi Informasi'],
            'nama_penerima_informasi' => ['type' => 'text', 'label' => 'Nama Penerima Informasi'],
            'keterangan_informasi' => ['type' => 'textarea', 'label' => 'Keterangan Informasi'],
        ]);
        $rows = collect([['Ns. Rina', 'dr. Budi', 'Hasil lab kritis'], ['Ns. Rina', 'dr. Budi', null]])
            ->map(fn (array $a) => $this->observe($indicator, $this->ns3a, '2026-11-10', array_combine(['nama_pemberi_informasi', 'nama_penerima_informasi', 'keterangan_informasi'], $a)));

        $layout = new ObservationReport($indicator->fresh());
        $column = array_search('SBAR — Hasil', $layout->headings(), true);

        $this->assertSame('Keterangan Informasi', $layout->headings()[$column - 1]);
        $this->assertSame(['Tercapai', 'Tidak Tercapai'], $rows->map(fn (Observation $o) => $layout->row($o->fresh(), 1)[$column])->all());
    }

    public function test_specialist_visit_is_achieved_only_within_24_hours_of_admission(): void
    {
        $indicator = $this->indicator('IMP_RS', 'imp-rs', 'Indikator Mutu Pelayanan Rumah Sakit', 'Kepatuhan Visite Dokter Spesialis 1x24 Jam Terhadap Pasien Rawat Inap');
        $this->form($indicator, [
            'jam_pasien_masuk_rawat_inap' => ['type' => 'datetime', 'label' => 'JAM PASIEN MASUK RAWAT INAP'],
            'jam_visite_dokter_spesialis' => ['type' => 'datetime', 'label' => 'JAM VISITE DOKTER SPESIALIS'],
            'tercapai' => ['type' => 'yes_no', 'label' => 'Tercapai'],
        ]);
        $rows = collect([
            ['2026-11-10T08:00', '2026-11-10T20:00'], // 12 hours
            ['2026-11-10T08:00', '2026-11-11T08:00'], // exactly 24 hours
            ['2026-11-10T08:00', '2026-11-11T08:01'], // just over
            ['2026-11-10T08:00', '2026-11-10T07:00'], // before admission
        ])->map(fn (array $a) => $this->observe($indicator, $this->ns3a, '2026-11-10', ['jam_pasien_masuk_rawat_inap' => $a[0], 'jam_visite_dokter_spesialis' => $a[1], 'tercapai' => '1']));

        $layout = new ObservationReport($indicator->fresh());
        $column = array_search('Visite 1x24 Jam — Hasil', $layout->headings(), true);

        $this->assertSame('JAM VISITE DOKTER SPESIALIS', $layout->headings()[$column - 1]);
        $this->assertNotContains('Tercapai', $layout->headings());
        $this->assertSame(['Tercapai', 'Tercapai', 'Tidak Tercapai', 'Tidak Tercapai'], $rows->map(fn (Observation $o) => $layout->row($o->fresh(), 1)[$column])->all());
    }

    public function test_ppe_is_achieved_when_at_least_two_are_ya(): void
    {
        $indicator = $this->inm[ObservationForms::PPE];
        $ppe = ['mask', 'gloves', 'gown', 'cap', 'closed_footwear'];
        $rows = collect([['1', '1', '1', '1', '1'], ['1', '0', '0', '1', '0'], ['0', '0', '1', '0', '0'], ['0', '0', '0', '0', '0']])
            ->map(fn (array $a) => $this->observe($indicator, $this->ns3a, '2026-11-10', array_combine($ppe, $a)));

        $layout = new ObservationReport($indicator->fresh());
        $column = array_search('Jenis APD yang Digunakan — Hasil', $layout->headings(), true);

        $this->assertSame('Jenis APD yang Digunakan — Alas Kaki Tertutup', $layout->headings()[$column - 1]);
        $this->assertSame(['Tercapai', 'Tercapai', 'Tidak Tercapai', 'Tidak Tercapai'], $rows->map(fn (Observation $o) => $layout->row($o->fresh(), 1)[$column])->all());
    }

    public function test_specialist_visit_is_achieved_only_when_on_time(): void
    {
        $indicator = $this->indicator('INM', 'inm', 'Indikator Nasional Mutu', 'Kepatuhan Visite Dokter Spesialis (uji)');
        $indicator->forceFill(['form_type' => ObservationForms::SPECIALIST_VISIT])->save();
        $this->form($indicator, ['doctor_name' => ['type' => 'text', 'label' => 'Nama Dokter Spesialis'], 'tepat_waktu' => ['type' => 'yes_no', 'label' => 'Tepat Waktu']]);
        $rows = collect(['1', '0'])->map(fn (string $a) => $this->observe($indicator, $this->ns3a, '2026-11-10', ['doctor_name' => 'dr. Budi', 'tepat_waktu' => $a]));

        $layout = new ObservationReport($indicator->fresh());
        $column = array_search('Tepat Waktu — Hasil', $layout->headings(), true);

        $this->assertSame('Tepat Waktu', $layout->headings()[$column - 1]);
        $this->assertSame(['Tercapai', 'Tidak Tercapai'], $rows->map(fn (Observation $o) => $layout->row($o->fresh(), 1)[$column])->all());
    }

    public function test_inpatient_simgos_is_achieved_only_when_all_four_are_ya(): void
    {
        $indicator = $this->indicator('IMP_RS', 'imp-rs', 'Indikator Mutu Pelayanan Rumah Sakit', 'Kelengkapan Pengisian SIMGOS Bagi Setiap Pasien Rawat Inap');
        $items = ['ttl' => 'TTL', 'nama_penanggung_jawab_pasien' => 'Nama Penanggung Jawab Pasien', 'no_telp_penanggug_jawab_pasien' => 'No. Telp Penanggug Jawab Pasien', 'alamat_penanggung_jawab_pasien' => 'Alamat Penanggung Jawab Pasien'];
        $this->form($indicator, array_map(fn (string $label) => ['type' => 'yes_no', 'label' => $label], $items));
        $rows = collect([['1', '1', '1', '1'], ['1', '1', '0', '1']])
            ->map(fn (array $a) => $this->observe($indicator, $this->ns3a, '2026-11-10', array_combine(array_keys($items), $a)));

        $layout = new ObservationReport($indicator->fresh());
        $column = array_search('Kelengkapan SIMGOS — Hasil', $layout->headings(), true);

        $this->assertSame('Alamat Penanggung Jawab Pasien', $layout->headings()[$column - 1]);
        $this->assertSame(['Tercapai', 'Tidak Tercapai'], $rows->map(fn (Observation $o) => $layout->row($o->fresh(), 1)[$column])->all());
    }

    public function test_vas_report_shows_no_tercapai_for_now(): void
    {
        $indicator = $this->indicator('IMP_RS', 'imp-rs', 'Indikator Mutu Pelayanan Rumah Sakit', 'Angka Penurunan VAS Terhadap Pasien Yang Mendapatkan Fisioterapi Di Unit Rehabilitasi Medik');
        $scale = array_combine(range(1, 10), array_map('strval', range(1, 10)));
        $this->form($indicator, [
            'nilai' => ['type' => 'radio', 'label' => 'Nilai', 'section' => 'VAS Awal', 'options' => $scale],
            'nilai_2' => ['type' => 'radio', 'label' => 'Nilai', 'section' => 'VAS Akhir', 'options' => $scale],
            'keterangan' => ['type' => 'radio', 'label' => 'Keterangan', 'options' => ['tercapai' => 'Tercapai', 'tidak_tercapai' => 'Tidak Tercapai']],
        ]);
        $observation = $this->observe($indicator, $this->ns3a, '2026-11-10', ['nilai' => '8', 'nilai_2' => '3', 'keterangan' => 'tercapai']);

        $layout = new ObservationReport($indicator->fresh());

        $this->assertSame('VAS Akhir — Nilai', last($layout->headings()));
        $this->assertNotContains('Tercapai', $layout->row($observation->fresh(), 1));
    }

    public function test_patient_survey_ratings_are_reported_as_scores_1_to_4(): void
    {
        $indicator = $this->indicator('INM', 'inm', 'Indikator Nasional Mutu', 'Survei Kepuasan Pasien');
        $this->form($indicator, [
            'jenis_kelamin' => ['type' => 'radio', 'label' => 'Jenis Kelamin', 'options' => ['l' => 'Laki-Laki', 'p' => 'Perempuan']],
            'nilai_biaya' => ['type' => 'radio', 'label' => 'Biaya', 'section' => 'Penilaian Pelayanan',
                'options' => ['a' => 'Sangat Mahal', 'b' => 'Cukup Mahal', 'c' => 'Murah', 'd' => 'Gratis']],
        ]);
        $rows = collect(['a', 'c', 'd'])->map(fn (string $a) => $this->observe($indicator, $this->ns3a, '2026-11-10', ['jenis_kelamin' => 'p', 'nilai_biaya' => $a]));

        $layout = new ObservationReport($indicator->fresh());
        $column = array_search('Penilaian Pelayanan — Biaya (Nilai 1–4)', $layout->headings(), true);

        $this->assertNotFalse($column);
        $this->assertSame(['1', '3', '4'], $rows->map(fn (Observation $o) => $layout->row($o->fresh(), 1)[$column])->all());
        // Excel gets a number; other choices keep their label.
        $this->assertSame(4, $layout->cells($rows[2]->fresh(), 1)[$column]['value']);
        $this->assertContains('Perempuan', $layout->row($rows[0]->fresh(), 1));

        // The total follows the last scored question.
        $this->assertSame('Total Nilai', $layout->headings()[$column + 1]);
        $this->assertSame('4', $layout->row($rows[2]->fresh(), 1)[$column + 1]);
        $this->assertSame(4, $layout->cells($rows[2]->fresh(), 1)[$column + 1]['value']);
    }

    public function test_patient_survey_total_adds_all_scores_and_needs_every_answer(): void
    {
        $indicator = $this->indicator('INM', 'inm', 'Indikator Nasional Mutu', 'Survei Kepuasan Pasien');
        $scale = ['a' => 'Buruk', 'b' => 'Cukup', 'c' => 'Baik', 'd' => 'Sangat Baik'];
        $this->form($indicator, [
            'nilai_sarana' => ['type' => 'radio', 'label' => 'Sarana', 'options' => $scale],
            'nilai_perilaku' => ['type' => 'radio', 'label' => 'Perilaku', 'options' => $scale],
        ]);
        $full = $this->observe($indicator, $this->ns3a, '2026-11-10', ['nilai_sarana' => 'd', 'nilai_perilaku' => 'b']);
        $partial = $this->observe($indicator, $this->ns3a, '2026-11-10', ['nilai_sarana' => 'd']);

        $layout = new ObservationReport($indicator->fresh());
        $column = array_search('Total Nilai', $layout->headings(), true);

        $this->assertSame('6', $layout->row($full->fresh(), 1)[$column]);
        $this->assertSame('-', $layout->row($partial->fresh(), 1)[$column]);
    }

    public function test_indicator_must_be_one_reportable_indicator_of_the_category(): void
    {
        foreach ([
            ['kategori' => 'imp-rs', 'indicator_id' => $this->inm[ObservationForms::PPE]->id], // another category
            ['kategori' => 'imp-rs', 'indicator_id' => $this->draftOnly->id],                  // never published
            ['kategori' => 'inm', 'indicator_id' => 999999],
            ['kategori' => 'inm', 'indicator_id' => 'semua'],
        ] as $query) {
            $this->report($this->admin, $query)->assertRedirect()->assertSessionHasErrors('indicator_id');
        }

        // Older links name only the indicator: its own category is used.
        $this->report($this->admin, ['indicator_id' => $this->impRs->id])->assertOk()
            ->assertViewHas('report', fn ($report) => $report->category === 'imp-rs' && $report->indicator->is($this->impRs));
    }

    public function test_counts_and_rows_cover_only_the_chosen_indicator_and_period(): void
    {
        $this->observe($this->impRs, $this->ns3a, '2026-11-02', ['nama_pasien' => 'Pasien Satu']);
        $this->observe($this->impRs, $this->ns3a, '2026-11-20', ['nama_pasien' => 'Pasien Dua']);
        $this->observe($this->impRs, $this->igd, '2026-11-21', ['nama_pasien' => 'Pasien IGD']);
        $this->observe($this->impRs, $this->igd, '2026-10-30', ['nama_pasien' => 'Pasien Oktober']);
        $this->observe($this->impUnit, $this->ns3a, '2026-11-05', ['menit' => '3']);

        $this->report($this->admin, ['kategori' => 'imp-rs', 'indicator_id' => $this->impRs->id, ...self::PERIOD])
            ->assertViewHas('result', fn ($result) => $result['total'] === 3 && $result['units'] === 2)
            ->assertSee('data-report-total>3</dd>', false)
            ->assertSee('data-report-units>2</dd>', false)
            ->assertSeeInOrder(['Pasien Satu', 'Pasien Dua', 'Pasien IGD'])
            ->assertDontSee('Pasien Oktober');

        // The period: start and end are both checked.
        $this->report($this->admin, ['indicator_id' => $this->impRs->id, 'start_date' => '2026-11-30', 'end_date' => '2026-11-01'])
            ->assertSessionHasErrors('end_date');
        $this->report($this->admin, ['indicator_id' => $this->impRs->id, 'start_date' => 'kemarin'])
            ->assertSessionHasErrors('start_date');
    }

    // --- unit filter -------------------------------------------------------------------------

    public function test_all_units_combine_one_indicator_and_a_unit_narrows_it(): void
    {
        $this->observe($this->impRs, $this->ns3a, '2026-11-02', ['nama_pasien' => 'Pasien NS3A']);
        $this->observe($this->impRs, $this->igd, '2026-11-03', ['nama_pasien' => 'Pasien IGD']);
        $this->observe($this->impUnit, $this->igd, '2026-11-03', ['menit' => '9']);
        $query = ['kategori' => 'imp-rs', 'indicator_id' => $this->impRs->id, ...self::PERIOD];

        foreach ([$this->admin, $this->picMutu] as $user) {
            $this->report($user, [...$query, 'unit_id' => 'semua'])
                ->assertSee('Pasien NS3A')->assertSee('Pasien IGD')
                ->assertViewHas('result', fn ($result) => $result['total'] === 2 && $result['units'] === 2);

            $this->report($user, [...$query, 'unit_id' => $this->igd->id])
                ->assertSee('Pasien IGD')->assertDontSee('Pasien NS3A')
                ->assertViewHas('result', fn ($result) => $result['total'] === 1 && $result['units'] === 1);
        }

        $this->report($this->admin, [...$query, 'unit_id' => 999999])->assertSessionHasErrors('unit_id');
    }

    // --- access ------------------------------------------------------------------------------

    public function test_pic_unit_sees_only_their_own_unit(): void
    {
        $this->observe($this->impRs, $this->ns3a, '2026-11-02', ['nama_pasien' => 'Pasien NS3A']);
        $other = $this->observe($this->impRs, $this->igd, '2026-11-03', ['nama_pasien' => 'Pasien IGD']);
        $query = ['kategori' => 'imp-rs', 'indicator_id' => $this->impRs->id, ...self::PERIOD];

        // Pinned to the own unit, also when asking for every unit.
        foreach ([[], ['unit_id' => 'semua'], ['unit_id' => $this->ns3a->id]] as $unit) {
            $this->report($this->picUnit, [...$query, ...$unit])->assertOk()
                ->assertSee('Pasien NS3A')->assertDontSee('Pasien IGD')
                ->assertViewHas('result', fn ($result) => $result['total'] === 1 && $result['units'] === 1)
                ->assertViewHas('units', fn ($units) => $units->isEmpty());
        }

        // Another unit is refused, not silently answered.
        $this->report($this->picUnit, [...$query, 'unit_id' => $this->igd->id])
            ->assertSessionHasErrors(['unit_id' => 'Anda hanya dapat melihat laporan unit Anda sendiri.']);

        // Only indicators of their unit; no export; the other unit's record stays closed.
        $igdOnly = $this->indicator('IMP_RS', 'imp-rs', 'Indikator Mutu Pelayanan Rumah Sakit', 'Khusus IGD');
        $this->form($igdOnly, ['y' => ['type' => 'text', 'label' => 'Y']]);
        $igdOnly->assignedUnits()->attach($this->igd->id);
        $this->report($this->picUnit, ['kategori' => 'imp-rs'])
            ->assertViewHas('indicators', fn ($list) => $list->pluck('id')->all() === [$this->impRs->id]);
        $this->report($this->picUnit, ['kategori' => 'imp-rs', 'indicator_id' => $igdOnly->id])->assertSessionHasErrors('indicator_id');
        $this->report($this->picUnit, $query)->assertDontSee(route('observations.export', 'excel'));
        $this->actingAs($this->picUnit)->get(route('observations.show', $other))->assertForbidden();
    }

    public function test_actions_follow_the_existing_rules(): void
    {
        $observation = $this->observe($this->impRs, $this->ns3a, '2026-11-02', ['nama_pasien' => 'Pasien NS3A']);
        $query = ['kategori' => 'imp-rs', 'indicator_id' => $this->impRs->id, ...self::PERIOD];
        $export = fn (string $format) => route('observations.export', ['format' => $format, ...$query]);

        // PIC Mutu reads and exports, never edits.
        $this->report($this->picMutu, $query)
            ->assertSee(route('observations.show', $observation))
            ->assertDontSee(route('observations.edit', $observation))
            ->assertSee($export('excel'))
            ->assertSee($export('pdf'));

        // Admin: every unit, edit and export.
        $this->report($this->admin, $query)
            ->assertSee(route('observations.edit', $observation))
            ->assertSee($export('excel'));

        // PIC Unit: edits their own unit's record, no export.
        $this->report($this->picUnit, $query)
            ->assertSee(route('observations.edit', $observation))
            ->assertDontSee($export('excel'));

        // Roles without access to observations never get the report.
        \App\Models\Role::create(['slug' => 'tamu', 'name' => 'Tamu']);
        $this->actingAs(User::factory()->create(['role' => 'tamu']))->get(route('observations.index'))->assertForbidden();
    }

    public function test_pages_number_rows_continuously_and_reading_changes_no_data(): void
    {
        foreach (range(1, 27) as $day) {
            $this->observe($this->impUnit, $this->ns3a, sprintf('2026-11-%02d', $day), ['menit' => (string) $day]);
        }
        $snapshot = fn () => [DB::table('observations')->get()->toArray(), DB::table('observation_values')->get()->toArray(), DB::table('indicator_unit')->get()->toArray()];
        $before = $snapshot();

        $query = ['kategori' => 'imp-unit', 'indicator_id' => $this->impUnit->id, ...self::PERIOD];
        $this->report($this->admin, $query)->assertViewHas('result', fn ($result) => $result['total'] === 27 && $result['observations']->count() === 25);
        $this->report($this->admin, [...$query, 'page' => 2])
            ->assertViewHas('result', fn ($result) => $result['observations']->count() === 2)
            ->assertSeeInOrder(['<span class="cell-text">26</span>', '<span class="cell-text">27</span>'], false)
            // Actions centred in their own column; long answers wrap, nothing is cut off.
            ->assertSee('<th class="w-28">Aksi</th>', false)
            ->assertSee('flex items-center justify-center gap-1', false)
            ->assertDontSee('line-clamp', false);

        $this->assertEquals($before, $snapshot());
    }
}
