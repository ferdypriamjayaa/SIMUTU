@php
    use App\Support\ObservationAnswers;

    $errorsList = $result['errors'] ?? [];
    $warnings = $result['warnings'] ?? [];
    $rows = $result['rows'] ?? [];
    $fieldColumns = collect($columns)->filter(fn ($column) => $column['field'] !== null);
@endphp

<x-app-layout title="Import Observasi dari Excel">
    <x-slot name="actions">
        <x-button variant="secondary" :href="route('observations.imports.index')" icon="list">Riwayat Import</x-button>
        <x-button variant="secondary" :href="route('observations.create.indicator', $indicator)" icon="arrow-left">Kembali ke Formulir</x-button>
    </x-slot>

    <div class="mx-auto max-w-5xl space-y-6">
        <x-flash />

        <section class="card">
            <header class="card-header">
                <div class="min-w-0">
                    <p class="text-xs font-semibold uppercase tracking-wide text-brand-600 dark:text-brand-300">
                        Import Excel · {{ str_replace('_', ' ', $indicator->category?->code ?? '') }}
                    </p>
                    <h2 class="card-title mt-0.5">{{ $indicator->name }}</h2>
                    <p class="mt-0.5 text-xs text-gray-500 dark:text-slate-400">{{ $unit->name }} · Formulir versi {{ $version->version }}</p>
                </div>
            </header>

            <div class="card-body space-y-5">
                <x-alert type="info">
                    Unit dan nama penginput diisi otomatis dari akun Anda ({{ auth()->user()->name }}, {{ $unit->name }}); keduanya tidak ada di template.
                </x-alert>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="rounded-xl border border-gray-200 p-4 dark:border-slate-700">
                        <p class="font-semibold text-navy-900 dark:text-slate-100">1. Unduh template</p>
                        <p class="mt-1 text-sm text-gray-600 dark:text-slate-300">Kolomnya mengikuti formulir versi {{ $version->version }}. Petunjuk pengisian ada di sheet "Petunjuk".</p>
                        <x-button class="mt-3" variant="secondary" size="sm" icon="download" :href="route('observations.import.template', $indicator)" data-no-progress>Unduh Template Excel</x-button>
                    </div>

                    <form method="POST" action="{{ route('observations.import.preview', $indicator) }}" enctype="multipart/form-data"
                        class="rounded-xl border border-gray-200 p-4 dark:border-slate-700">
                        @csrf
                        <label for="file" class="font-semibold text-navy-900 dark:text-slate-100">2. Unggah template yang sudah diisi</label>
                        <p class="mt-1 text-sm text-gray-600 dark:text-slate-300">Berkas .xlsx, paling besar 2 MB. Data diperiksa dulu sebelum disimpan.</p>
                        <input id="file" name="file" type="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required
                            class="mt-3 block w-full text-sm text-gray-700 file:mr-3 file:rounded-lg file:border-0 file:bg-navy-50 file:px-3 file:py-2 file:text-sm file:font-semibold file:text-navy-800 dark:text-slate-300 dark:file:bg-slate-800 dark:file:text-slate-200" />
                        <x-button class="mt-3" size="sm" icon="check-circle" loading-text="Memeriksa…">Periksa Berkas</x-button>
                    </form>
                </div>
            </div>
        </section>

        @if ($result)
            <section class="card">
                <header class="card-header">
                    <div class="min-w-0">
                        <h2 class="card-title">Hasil pemeriksaan</h2>
                        <p class="mt-0.5 text-xs text-gray-500 dark:text-slate-400">{{ $result['name'] }}</p>
                    </div>

                    {{-- Above the preview table, so a long upload is saved without scrolling. --}}
                    @if ($errorsList === [] && $rows !== [] && $result['token'])
                        <form method="POST" action="{{ route('observations.import.store', [$indicator, $result['token']]) }}" class="shrink-0">
                            @csrf
                            <x-button icon="check-circle" loading-text="Menyimpan…">Simpan {{ count($rows) }} Observasi</x-button>
                        </form>
                    @endif
                </header>

                <div class="card-body space-y-5">
                    @if ($errorsList !== [])
                        <x-alert type="error" title="Belum ada data yang disimpan">
                            Ditemukan {{ count($errorsList) }} kesalahan. Perbaiki di Excel, lalu unggah kembali; semua baris disimpan sekaligus setelah tidak ada kesalahan.
                        </x-alert>

                        <div class="overflow-x-auto">
                            <table class="table-base">
                                <thead>
                                    <tr><th>Baris</th><th>Kolom</th><th>Isian</th><th>Kesalahan</th></tr>
                                </thead>
                                <tbody>
                                    @foreach ($errorsList as $error)
                                        <tr>
                                            <td>{{ $error['row'] }}</td>
                                            <td>{{ $error['column'] }}</td>
                                            <td>{{ $error['label'] }}</td>
                                            <td>{{ $error['message'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <x-alert type="success">{{ count($rows) }} baris siap disimpan.</x-alert>
                    @endif

                    @if ($warnings !== [])
                        <x-alert type="warning" title="Perhatian">
                            <ul class="list-disc space-y-1 pl-4">
                                @foreach ($warnings as $warning)
                                    <li>{{ $warning['row'] ? 'Baris '.$warning['row'].': ' : '' }}{{ $warning['message'] }}</li>
                                @endforeach
                            </ul>
                        </x-alert>
                    @endif

                    @if ($errorsList === [] && $rows !== [])
                        <div class="overflow-x-auto">
                            <table class="table-base">
                                <thead>
                                    <tr>
                                        <th>Baris</th>
                                        <th>Tanggal Observasi</th>
                                        @foreach ($fieldColumns as $column)
                                            <th>{{ $column['field']->label }}</th>
                                        @endforeach
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        <tr>
                                            <td>{{ $row['row'] }}</td>
                                            <td>{{ \Illuminate\Support\Carbon::parse($row['values']['observation_date'])->format('d-m-Y') }}</td>
                                            @foreach ($fieldColumns as $column)
                                                <td>{{ ObservationAnswers::format($column['field'], $row['values'][$column['key']] ?? null) }}</td>
                                            @endforeach
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </section>
        @endif
    </div>
</x-app-layout>
