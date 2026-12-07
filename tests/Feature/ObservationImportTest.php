<?php

namespace Tests\Feature;

use App\Models\HrisUnitMapping;
use App\Models\Indicator;
use App\Models\Observation;
use App\Models\ObservationImport;
use App\Models\Unit;
use App\Models\User;
use App\Services\EmployeeService;
use App\Support\ObservationForms;
use App\Support\ObservationImportTemplate;
use App\Support\Xlsx\XlsxReader;
use App\Support\Xlsx\XlsxSheet;
use App\Support\Xlsx\ZipWriter;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\Concerns\BuildsIndicatorForms;
use Tests\Concerns\CreatesInmIndicators;
use Tests\Concerns\ReadsXlsx;
use Tests\TestCase;

class ObservationImportTest extends TestCase
{
    use BuildsIndicatorForms, CreatesInmIndicators, ReadsXlsx, RefreshDatabase;

    /** @var array<string, Indicator> */
    private array $inm;

    private Unit $igd;

    private User $picUnit;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->inm = $this->createInmIndicators();
        $this->igd = Unit::create(['code' => 'IGD', 'name' => 'Instalasi Gawat Darurat', 'is_active' => true]);
        $this->assignIndicators($this->igd, $this->inm);
        $this->picUnit = User::factory()->picUnit($this->igd)->create(['name' => 'Muhammad Rizki']);
    }

    /** A filled template of the PPE form: Tanggal, Nama Petugas, Tindakan, five Ya/Tidak, Keterangan. */
    private function ppeFile(array $rows, ?Indicator $indicator = null): UploadedFile
    {
        $indicator ??= $this->inm[ObservationForms::PPE];
        $version = $indicator->publishedFormVersion()->with('fields.options')->first();
        $workbook = app(ObservationImportTemplate::class)->build($indicator, $version, $this->igd);

        foreach ($rows as $row) {
            $workbook->sheet(ObservationImportTemplate::DATA_SHEET)->addRow($row);
        }

        $path = tempnam(sys_get_temp_dir(), 'import-test-');
        $workbook->save($path);

        return new UploadedFile($path, 'observasi-apd.xlsx', null, null, true);
    }

    private function preview(UploadedFile $file, ?Indicator $indicator = null)
    {
        return $this->actingAs($this->picUnit)->post(
            route('observations.import.preview', $indicator ?? $this->inm[ObservationForms::PPE]),
            ['file' => $file],
        );
    }

    private function confirm(?Indicator $indicator = null)
    {
        $token = array_key_last(session('observation_imports', []));
        $this->assertNotNull($token, 'The upload was not kept for confirmation.');

        return $this->actingAs($this->picUnit)->post(route('observations.import.store', [$indicator ?? $this->inm[ObservationForms::PPE], $token]));
    }

    private function yesterday(): string
    {
        return now()->subDay()->format('d-m-Y');
    }

    public function test_template_has_a_column_per_answer_and_hidden_metadata(): void
    {
        $indicator = $this->inm[ObservationForms::PPE];
        $response = $this->actingAs($this->picUnit)->get(route('observations.import.template', $indicator))->assertOk();
        $bytes = $response->streamedContent();
        $sheets = $this->xlsxSheets($bytes);

        // Row 1: the indicator as a title across the table, in the app's green; headings in purple.
        $this->assertSame($indicator->name, $sheets['Data'][1]['A']['value']);
        $this->assertSame(18, $sheets['Data'][1]['A']['style']);
        $this->assertSame(19, $sheets['Data'][2]['A']['style']);
        $headers = $this->xlsxValues($sheets['Data'][2]);
        $this->assertSame('Tanggal Observasi *', $headers[0]);
        $this->assertContains('Nama Petugas *', $headers);
        $this->assertContains('Jenis APD yang Digunakan — Masker *', $headers);
        $this->assertNotContains('Unit', $headers);
        $this->assertSame(ObservationImportTemplate::MARKER, $sheets['_meta'][1]['A']['value']);
        $this->assertSame((float) $indicator->id, $sheets['_meta'][1]['C']['value']);

        $workbook = $this->xlsxParts($bytes)['xl/workbook.xml'];
        $this->assertStringContainsString('name="_meta" sheetId="4" state="veryHidden"', $workbook);
        $data = $this->xlsxSheetXml($bytes, 'Data');
        $this->assertSame('A1:I1', (string) $data->mergeCells->mergeCell['ref']);
        $this->assertStringContainsString('"Ya,Tidak"', (string) $data->dataValidations->dataValidation[0]->formula1);
        $this->assertStringStartsWith('D3:D1002', (string) $data->dataValidations->dataValidation[0]['sqref']);
    }

    public function test_rows_are_saved_on_the_importing_account_and_its_unit(): void
    {
        $other = Unit::create(['code' => 'ICU', 'name' => 'Intensive Care Unit', 'is_active' => true]);

        $file = $this->ppeFile([
            [$this->yesterday(), 'Nadia Contoh', 'Insersi AV shunt', 'Ya', 'ya', 'TIDAK', 'Ya', 'Tidak', 'Tanpa nursecap', $other->name],
            // A date typed into a date cell arrives as an Excel serial number.
            [XlsxSheet::cell(new DateTimeImmutable('2026-11-30'), 'date'), 'Budi', 'Pemasangan infus', 'Tidak', 'Ya', 'Ya', 'Ya', 'Ya', null],
            [null, null, null, null, null, null, null, null, null],
        ]);

        $this->preview($file)->assertOk()->assertSee('2 baris siap disimpan')->assertSee('Simpan 2 Observasi');
        $this->assertSame(0, Observation::count());

        $this->confirm()->assertRedirect(route('observations.imports.index'));

        $import = ObservationImport::sole();
        $this->assertSame([$this->picUnit->id, $this->igd->id, 2, 'observasi-apd.xlsx'], [$import->user_id, $import->unit_id, $import->row_count, $import->original_name]);

        $observations = Observation::orderBy('id')->get();
        $this->assertCount(2, $observations);
        foreach ($observations as $observation) {
            // Never the unit typed into the file.
            $this->assertSame([$this->igd->id, $this->picUnit->id, $import->id], [$observation->unit_id, $observation->user_id, $observation->observation_import_id]);
        }
        $this->assertSame('Nadia Contoh', $observations[0]->officer_name);
        $this->assertSame([true, true, false, true, false], [$observations[0]->data['mask'], $observations[0]->data['gloves'], $observations[0]->data['gown'], $observations[0]->data['cap'], $observations[0]->data['closed_footwear']]);
        $this->assertSame('2026-11-30', $observations[1]->observation_date->format('Y-m-d'));
        $this->assertSame([], session('observation_imports'));
        $this->assertSame([], Storage::disk('local')->files('observation-imports'));
    }

    public function test_one_invalid_row_saves_nothing_and_names_row_and_column(): void
    {
        $file = $this->ppeFile([
            [$this->yesterday(), 'Nadia', 'Insersi', 'Ya', 'Ya', 'Ya', 'Ya', 'Ya', null],
            [now()->addDay()->format('d-m-Y'), 'Budi', 'Infus', 'Mungkin', 'Ya', 'Ya', 'Ya', 'Ya', null],
        ]);

        $this->preview($file)->assertOk()
            ->assertSee('Belum ada data yang disimpan')
            ->assertSee('Tanggal Observasi')
            ->assertSee('Masker')
            ->assertDontSee('Simpan 1 Observasi');

        $this->assertNull(session('observation_imports'));
        $this->assertSame([], Storage::disk('local')->files('observation-imports'));
        $this->assertSame(0, Observation::count());
    }

    public function test_template_of_an_older_form_version_or_another_indicator_is_refused(): void
    {
        $old = $this->ppeFile([[$this->yesterday(), 'Nadia', 'Insersi', 'Ya', 'Ya', 'Ya', 'Ya', 'Ya', null]]);
        $this->publishNewVersion(User::factory()->admin()->create(), $this->inm[ObservationForms::PPE]);

        $this->preview($old)->assertSessionHasErrors(['file' => 'Template ini dibuat untuk versi formulir yang lama. Formulir yang berlaku sekarang versi 2: unduh template terbaru, salin isinya, lalu unggah kembali.']);

        $this->preview($this->ppeFile([[$this->yesterday()]]), $this->inm[ObservationForms::IDENTIFICATION])
            ->assertSessionHasErrors('file');
        $this->assertStringContainsString('Template ini untuk indikator lain', session('errors')->first('file'));
        $this->assertSame(0, Observation::count());
    }

    public function test_files_that_are_not_the_template_are_refused(): void
    {
        $this->preview(UploadedFile::fake()->createWithContent('data.xlsx', 'bukan zip'))
            ->assertSessionHasErrors('file');
        $this->assertStringContainsString('bukan file Excel', session('errors')->first('file'));

        $this->preview(UploadedFile::fake()->createWithContent('data.csv', 'a;b'))
            ->assertSessionHasErrors(['file' => 'Unggah berkas Excel (.xlsx) dari template.']);
    }

    public function test_officer_names_take_the_hris_spelling_and_unknown_names_are_kept_with_a_warning(): void
    {
        HrisUnitMapping::create(['unit_id' => $this->igd->id, 'company_code' => '0001', 'division' => 'Pelayanan', 'department' => 'Keperawatan']);
        $this->mock(EmployeeService::class, function (MockInterface $mock) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('forUnit')->andReturn([['id' => 'e1', 'name' => 'Muhammad Rizki, A. Md. Ft']]);
        });

        $file = $this->ppeFile([
            [$this->yesterday(), 'muhammad rizki, a.md.ft', 'Insersi', 'Ya', 'Ya', 'Ya', 'Ya', 'Ya', null],
            [$this->yesterday(), 'Perawat Magang', 'Infus', 'Ya', 'Ya', 'Ya', 'Ya', 'Ya', null],
        ]);

        $this->preview($file)->assertOk()
            ->assertSee('Baris 4: Nama Petugas &quot;Perawat Magang&quot; tidak ada di daftar HRIS unit; disimpan sesuai ketikan.', false);
        $this->confirm()->assertRedirect();

        $this->assertSame(['Muhammad Rizki, A. Md. Ft', 'Perawat Magang'], Observation::orderBy('id')->pluck('officer_name')->all());
    }

    public function test_names_are_kept_as_typed_when_hris_cannot_be_used(): void
    {
        $this->preview($this->ppeFile([[$this->yesterday(), 'Nadia Contoh', 'Insersi', 'Ya', 'Ya', 'Ya', 'Ya', 'Ya', null]]))
            ->assertOk()
            ->assertSee('Nama tidak dapat dicocokkan ke HRIS unit');
        $this->confirm()->assertRedirect();

        $this->assertSame('Nadia Contoh', Observation::sole()->officer_name);
    }

    public function test_the_same_file_twice_is_flagged_and_an_import_can_be_cancelled(): void
    {
        $file = $this->ppeFile([[$this->yesterday(), 'Nadia', 'Insersi', 'Ya', 'Ya', 'Ya', 'Ya', 'Ya', null]]);
        $copy = tempnam(sys_get_temp_dir(), 'import-copy-');
        copy($file->getRealPath(), $copy);

        $this->preview($file)->assertOk()->assertDontSee('sudah pernah diimpor');
        $this->confirm();

        $this->preview(new UploadedFile($copy, 'observasi-apd.xlsx', null, null, true))->assertOk()->assertSee('Berkas yang sama persis sudah pernah diimpor');

        $import = ObservationImport::sole();
        $this->actingAs($this->picUnit)->get(route('observations.imports.index'))->assertOk()->assertSee('observasi-apd.xlsx');

        // Another PIC Unit cannot cancel someone else's upload.
        $this->actingAs(User::factory()->picUnit($this->igd)->create())
            ->delete(route('observations.imports.destroy', $import))->assertForbidden();

        // Cancelling needs the right to delete each observation, as one by one.
        $this->picUnit->permissionOverrides()->updateOrCreate(['permission' => 'inm.delete'], ['is_granted' => false]);
        $this->actingAs($this->picUnit->fresh())->delete(route('observations.imports.destroy', $import))
            ->assertSessionHas('error', 'Anda tidak dapat menghapus 1 observasi dari import ini, sehingga import tidak dapat dibatalkan.');
        $this->assertSame(1, Observation::count());

        $this->picUnit->permissionOverrides()->updateOrCreate(['permission' => 'inm.delete'], ['is_granted' => true]);
        $this->actingAs($this->picUnit->fresh())->delete(route('observations.imports.destroy', $import))
            ->assertSessionHas('success', 'Import dibatalkan: 1 observasi dihapus.');
        $this->assertSame(0, Observation::count());
        $this->assertSame($this->picUnit->id, $import->fresh()->cancelled_by);
    }

    public function test_only_indicators_of_the_accounts_unit_can_be_imported(): void
    {
        $lab = Unit::create(['code' => 'LAB', 'name' => 'Laboratorium', 'is_active' => true]);
        $this->assignIndicators($lab, $this->inm, [ObservationForms::IDENTIFICATION]);
        $labUser = User::factory()->picUnit($lab)->create();

        $this->actingAs($labUser)->get(route('observations.import.template', $this->inm[ObservationForms::PPE]))->assertForbidden();
        $this->actingAs($labUser)->get(route('observations.import', $this->inm[ObservationForms::IDENTIFICATION]))
            ->assertOk()
            ->assertSee('Unit dan nama penginput diisi otomatis');
    }

    public function test_reader_follows_relationships_and_shared_strings_as_excel_writes_them(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'reader-');
        $main = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
        $zip = new ZipWriter($path);
        $zip->add('xl/workbook.xml', '<workbook '.$main.'><sheets><sheet name="Data" sheetId="1" r:id="rId7"/></sheets></workbook>');
        $zip->add('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId7" Type="x" Target="/xl/worksheets/data.xml"/></Relationships>');
        $zip->add('xl/sharedStrings.xml', '<sst '.$main.'><si><t>Nama</t></si><si><r><t>Nadia </t></r><r><t>Contoh</t></r><rPh><t>x</t></rPh></si></sst>');
        $zip->add('xl/worksheets/data.xml', '<worksheet '.$main.'><sheetData>'
            .'<row r="1"><c r="A1" t="s"><v>0</v></c><c r="C1" t="b"><v>1</v></c></row>'
            .'<row r="3"><c t="s"><v>1</v></c><c><v>46356</v></c><c t="str"><f>A1</f><v>Nama</v></c></row>'
            .'</sheetData></worksheet>');
        $zip->close();

        $this->assertSame(['Data' => [
            1 => [1 => 'Nama', 3 => true],
            3 => [1 => 'Nadia Contoh', 2 => 46356.0, 3 => 'Nama'],
        ]], XlsxReader::read($path));
    }
}
