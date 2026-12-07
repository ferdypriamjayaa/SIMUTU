<x-app-layout title="Riwayat Import Observasi">
    <x-slot name="actions">
        <x-button variant="secondary" :href="route('observations.create')" icon="arrow-left">Kembali ke Input Observasi</x-button>
    </x-slot>

    <div class="space-y-6">
        <section class="card">
            <header class="card-header">
                <div class="min-w-0">
                    <h2 class="card-title">Riwayat Import Excel</h2>
                    <p class="mt-0.5 text-xs text-gray-500 dark:text-slate-400">
                        Membatalkan import menghapus semua observasi dari unggahan itu, termasuk yang sudah diubah setelah diimpor.
                    </p>
                </div>
            </header>

            @if ($imports->isEmpty())
                <div class="card-body">
                    <x-empty-state icon="document" title="Belum ada import" description="Import dimulai dari tombol Import Excel pada formulir observasi." />
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="table-base">
                        <thead>
                            <tr>
                                <th>Waktu</th>
                                <th>Indikator</th>
                                <th>Unit</th>
                                <th>Diimpor Oleh</th>
                                <th>Berkas</th>
                                <th>Jumlah</th>
                                <th>Status</th>
                                <th><span class="sr-only">Aksi</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($imports as $import)
                                <tr>
                                    <td class="whitespace-nowrap">{{ $import->created_at->format('d-m-Y H:i') }}</td>
                                    <td>{{ $import->indicator?->name }} <span class="text-xs text-gray-500 dark:text-slate-400">(v{{ $import->formVersion?->version }})</span></td>
                                    <td>{{ $import->unit?->name }}</td>
                                    <td>{{ $import->user?->name }}</td>
                                    <td class="break-all">{{ $import->original_name }}</td>
                                    <td class="whitespace-nowrap">
                                        {{ $import->row_count }} baris
                                        @if (! $import->isCancelled() && $import->observations_count !== $import->row_count)
                                            <span class="block text-xs text-gray-500 dark:text-slate-400">{{ $import->observations_count }} masih tersimpan</span>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap">
                                        @if ($import->isCancelled())
                                            <x-badge color="red" dot>Dibatalkan</x-badge>
                                            <span class="mt-1 block text-xs text-gray-500 dark:text-slate-400">{{ $import->cancelled_at->format('d-m-Y H:i') }} · {{ $import->canceller?->name }}</span>
                                        @else
                                            <x-badge color="green" dot>Tersimpan</x-badge>
                                        @endif
                                    </td>
                                    <td class="text-right">
                                        @unless ($import->isCancelled())
                                            <x-delete-form :action="route('observations.imports.destroy', $import)" label="Batalkan import"
                                                :confirm="'Batalkan import ini? '.$import->observations_count.' observasi akan dihapus permanen, termasuk yang sudah diubah setelah diimpor.'" />
                                        @endunless
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($imports->hasPages())
                    <div class="card-footer">{{ $imports->links() }}</div>
                @endif
            @endif
        </section>
    </div>
</x-app-layout>
