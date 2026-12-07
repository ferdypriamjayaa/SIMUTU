<?php

namespace App\Http\Controllers;

use App\Models\Indicator;
use App\Models\Observation;
use App\Models\ObservationImport;
use App\Support\ObservationAnswers;
use App\Support\ObservationImporter;
use App\Support\ObservationImportException;
use App\Support\ObservationImportTemplate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Observations imported from the Excel template: download the template,
 * upload it for a check and preview, then save every row at once. Unit and
 * author always come from the importing account. Each saved upload is kept
 * in the import history, where it can be cancelled as a whole.
 */
class ObservationImportController extends Controller
{
    /** Uploads waiting for confirmation; they hold patient names, so they stay private and short-lived. */
    private const PENDING_DIR = 'observation-imports';

    private const PENDING_HOURS = 24;

    public function __construct(
        private readonly ObservationImporter $importer,
        private readonly ObservationImportTemplate $template,
    ) {}

    public function show(Request $request, Indicator $indicator): View
    {
        return $this->page($request, $indicator);
    }

    public function template(Request $request, Indicator $indicator): StreamedResponse
    {
        $version = $this->authorizeIndicator($request, $indicator);
        $path = tempnam(sys_get_temp_dir(), 'simutu-template-');

        try {
            $this->template->build($indicator, $version, $request->user()->activeUnit())->save($path);
        } catch (Throwable $exception) {
            @unlink($path);

            throw $exception;
        }

        $filename = 'template-import-'.Str::slug(Str::limit($indicator->name, 60, '')).'-v'.$version->version.'.xlsx';

        return response()->streamDownload(function () use ($path) {
            readfile($path);
            @unlink($path);
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Length' => (string) filesize($path),
        ]);
    }

    /**
     * Check the upload and show what would be saved. A clean file is kept
     * until it is confirmed; a file with errors is discarded.
     */
    public function preview(Request $request, Indicator $indicator): View|RedirectResponse
    {
        $this->authorizeIndicator($request, $indicator);

        $request->validate(
            ['file' => ['required', 'file', 'max:2048', 'extensions:xlsx']],
            ['file.extensions' => 'Unggah berkas Excel (.xlsx) dari template.'],
            ['file' => 'Berkas'],
        );

        $this->forgetExpired();
        $upload = $request->file('file');

        try {
            $result = $this->importer->read($upload->getRealPath(), $indicator, $request->user());
        } catch (ObservationImportException $exception) {
            return back()->withErrors(['file' => $exception->getMessage()]);
        }

        $token = null;

        if ($result['errors'] === []) {
            $token = (string) Str::uuid();
            Storage::disk('local')->putFileAs(self::PENDING_DIR, $upload, $token.'.xlsx');
            $request->session()->put('observation_imports.'.$token, [
                'indicator_id' => $indicator->id,
                'name' => Str::limit($upload->getClientOriginalName(), 250, ''),
            ]);
        }

        return $this->page($request, $indicator, [...$result, 'token' => $token, 'name' => $upload->getClientOriginalName()]);
    }

    /**
     * Save every row of a checked upload in one transaction, after reading
     * and checking it again: the form or the HRIS list may have changed.
     */
    public function store(Request $request, Indicator $indicator, string $token): View|RedirectResponse
    {
        $this->authorizeIndicator($request, $indicator);

        $pending = Str::isUuid($token) ? $request->session()->get('observation_imports.'.$token) : null;
        $path = self::PENDING_DIR.'/'.$token.'.xlsx';

        if (($pending['indicator_id'] ?? null) !== $indicator->id || ! Storage::disk('local')->exists($path)) {
            return redirect()->route('observations.import', $indicator)
                ->with('error', 'Data unggahan sudah kedaluwarsa. Unggah berkas Excel sekali lagi.');
        }

        $user = $request->user();

        try {
            $result = $this->importer->read(Storage::disk('local')->path($path), $indicator, $user);
        } catch (ObservationImportException $exception) {
            $this->discard($request, $token);

            return redirect()->route('observations.import', $indicator)->with('error', $exception->getMessage());
        }

        if ($result['errors'] !== []) {
            $this->discard($request, $token);

            return $this->page($request, $indicator, [...$result, 'token' => null, 'name' => $pending['name']]);
        }

        $import = DB::transaction(function () use ($indicator, $user, $result, $pending) {
            $import = ObservationImport::create([
                'user_id' => $user->id,
                'unit_id' => $user->activeUnit()->id,
                'indicator_id' => $indicator->id,
                'indicator_form_version_id' => $result['version']->id,
                'original_name' => $pending['name'],
                'file_hash' => $result['hash'],
                'row_count' => count($result['rows']),
            ]);

            foreach ($result['rows'] as $row) {
                ObservationAnswers::record($indicator, $result['version'], $user, $row['values'], $import->id);
            }

            return $import;
        });

        $this->discard($request, $token);

        return redirect()->route('observations.imports.index')
            ->with('success', "{$import->row_count} observasi \"{$indicator->name}\" berhasil diimpor.");
    }

    /**
     * Import history: one's own uploads, or every unit's for accounts that
     * see all units.
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Observation::class);

        $user = $request->user();

        return view('observations.imports', [
            'imports' => ObservationImport::query()
                ->when(! $user->canViewAllUnits(), fn ($query) => $query->where('user_id', $user->id))
                ->with(['indicator', 'unit', 'user', 'formVersion', 'canceller'])
                ->withCount('observations')
                ->latest()
                ->paginate(20),
        ]);
    }

    /**
     * Delete every observation the upload still has. Allowed only when the
     * account may delete each of them, like deleting them one by one.
     */
    public function destroy(Request $request, ObservationImport $import): RedirectResponse
    {
        $user = $request->user();

        abort_unless($import->user_id === $user->id || $user->canViewAllUnits(), 403);

        if ($import->isCancelled()) {
            return back()->with('error', 'Import ini sudah dibatalkan.');
        }

        $observations = $import->observations()->with(['indicator', 'values', 'formVersion.fields.options', 'indicator.baselineFormVersion.fields.options'])->get();
        $denied = $observations->filter(fn (Observation $observation) => Gate::denies('delete', $observation));

        if ($denied->isNotEmpty()) {
            return back()->with('error', "Anda tidak dapat menghapus {$denied->count()} observasi dari import ini, sehingga import tidak dapat dibatalkan.");
        }

        DB::transaction(function () use ($import, $observations, $user) {
            $observations->each->delete();
            $import->update(['cancelled_at' => now(), 'cancelled_by' => $user->id]);
        });

        return back()->with('success', "Import dibatalkan: {$observations->count()} observasi dihapus.");
    }

    /**
     * The indicator must be one the account's unit records, with a
     * published form; returns that form.
     */
    private function authorizeIndicator(Request $request, Indicator $indicator): \App\Models\IndicatorFormVersion
    {
        Gate::authorize('create', Observation::class);

        $user = $request->user();

        abort_unless(
            Indicator::observable()->assignedTo($user->activeUnit()->id)->creatableBy($user)->whereKey($indicator->id)->exists(),
            403,
            'Indikator ini tidak ditetapkan untuk unit Anda, atau kategorinya (INM/IMP) tidak termasuk izin Anda.'
        );

        return $indicator->publishedFormVersion()->with('fields.options')->firstOrFail();
    }

    /**
     * @param  array<string, mixed>|null  $result
     */
    private function page(Request $request, Indicator $indicator, ?array $result = null): View
    {
        $version = $this->authorizeIndicator($request, $indicator);

        return view('observations.import', [
            'indicator' => $indicator,
            'version' => $version,
            'unit' => $request->user()->activeUnit(),
            'columns' => ObservationImportTemplate::columns($indicator, $version),
            'result' => $result,
        ]);
    }

    private function discard(Request $request, string $token): void
    {
        Storage::disk('local')->delete(self::PENDING_DIR.'/'.$token.'.xlsx');
        $request->session()->forget('observation_imports.'.$token);
    }

    /** Remove uploads nobody confirmed within PENDING_HOURS. */
    private function forgetExpired(): void
    {
        $disk = Storage::disk('local');

        foreach ($disk->files(self::PENDING_DIR) as $file) {
            if ($disk->lastModified($file) < now()->subHours(self::PENDING_HOURS)->getTimestamp()) {
                $disk->delete($file);
            }
        }
    }
}
