<div class="mt-4 rounded-lg border p-4 space-y-3 dark:border-gray-600" aria-label="Status transisi RKA">
    <div class="flex flex-wrap justify-between gap-2 items-start">
        <div class="min-w-0 flex-1">
            <h3 class="font-medium">Status transisi RKA lama</h3>
            <p class="text-xs text-gray-500">Cakupan global seluruh unit/kategori aktif legacy. Arsip tabel historis tetap dipertahankan. Tahun sumber harus dikonfirmasi pada setiap pemetaan.</p>
        </div>
        <x-filament::button type="button" color="gray" wire:click="inspectLegacyTransition" wire:loading.attr="disabled" wire:target="inspectLegacyTransition,archiveLegacy">Periksa status transisi</x-filament::button>
    </div>
    @if($legacyTransition)
        @php $labels=['pending'=>'Belum dipindahkan','review'=>'Menunggu persetujuan','blocked'=>'Perlu pemeriksaan','verified'=>'Terverifikasi']; @endphp
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
            @foreach($labels as $key=>$label)
                <div class="rounded-lg border p-3">
                    <p class="text-xs text-gray-500">{{ $label }}</p>
                    <p class="font-semibold text-xl tabular-nums">{{ $legacyTransition['counts'][$key] }}</p>
                </div>
            @endforeach
        </div>
        <p class="text-xs text-gray-500">{{ $legacyTransition['scope_count'] }} cakupan unit/kategori. Menampilkan maksimal 100 cakupan. Status seluruh cakupan tetap diperiksa.</p>
        <div class="max-h-80 overflow-auto">
            <table class="w-full text-sm" aria-label="Cakupan migrasi RKA lama">
                <thead><tr class="text-left"><th class="p-2">Unit / kategori</th><th class="p-2 text-right">Baris</th><th class="p-2">Status</th><th class="p-2">Tindakan</th></tr></thead>
                <tbody>
                    @forelse($legacyTransition['rows'] as $i=>$row)
                        <tr class="border-t dark:border-gray-700" wire:key="legacy-transition-{{ $i }}">
                            <td class="p-2">{{ $row['unit'] }}<p class="text-xs text-gray-500">{{ $row['category'] }}</p></td>
                            <td class="p-2 text-right tabular-nums">{{ $row['rows'] }}</td>
                            <td class="p-2"><span class="font-medium">{{ $labels[$row['status']] }}</span><p class="text-xs text-gray-500">{{ $row['reason'] }}</p></td>
                            <td class="p-2">
                                @if($row['status']==='pending' && isset($legacyCategories) && $row['source_unit']>0 && $row['source_category']>0)
                                    <x-filament::button size="sm" type="button" color="gray" wire:click="selectLegacyScope({{ $row['source_unit'] }},{{ $row['source_category'] }})">Petakan</x-filament::button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="p-4 text-center text-gray-500">Tidak ada anggaran aktif legacy.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($legacyTransition['ready'])
            @if(app(\App\Services\RkaPlatform\LegacyTransition::class)->archived())
                <p class="text-sm font-medium">RKA lama sudah diarsipkan. Gunakan Anggaran untuk pekerjaan baru.</p>
            @else
                <p class="text-sm">Seluruh rincian aktif telah terverifikasi atau tidak ada sumber aktif. Pengarsipan mengaktifkan Kunci Anggaran lama untuk seluruh organisasi. Menu lama disembunyikan dari pengguna Anggaran; data tetap tersedia untuk dibaca.</p>
                <label class="flex items-start gap-2 text-sm"><input type="checkbox" wire:model.live="legacyArchiveConfirmed" /> Saya telah memeriksa seluruh cakupan dan menyetujui pengarsipan global RKA lama.</label>
                <x-filament::button type="button" :disabled="!$legacyArchiveConfirmed" wire:click="archiveLegacy" wire:confirm="Kunci semua penulisan RKA lama dan arsipkan menu lama?" wire:loading.attr="disabled" wire:target="archiveLegacy,inspectLegacyTransition">Arsipkan RKA Lama</x-filament::button>
            @endif
        @else
            <p class="text-sm font-medium">Pengarsipan global belum tersedia. Selesaikan pemetaan dan pemeriksaan independen terlebih dahulu.</p>
        @endif
    @endif
    @error('legacyArchive')<p role="alert" class="text-sm text-danger-600">{{ $message }}</p>@enderror
    <div class="flex flex-wrap gap-2">
        @if(\App\Filament\Resources\RkaResource::canViewAny())<x-filament::button tag="a" color="gray" size="sm" href="{{ \App\Filament\Resources\RkaResource::getUrl('index') }}">Buka arsip anggaran</x-filament::button>@endif
        @if(\App\Filament\Resources\UnitResource::canViewAny())<x-filament::button tag="a" color="gray" size="sm" href="{{ \App\Filament\Resources\UnitResource::getUrl('index') }}">Master unit lama</x-filament::button>@endif
        @if(\App\Filament\Resources\AkunResource::canViewAny())<x-filament::button tag="a" color="gray" size="sm" href="{{ \App\Filament\Resources\AkunResource::getUrl('index') }}">Master akun lama</x-filament::button>@endif
        @if(\App\Filament\Resources\RkaCategoryResource::canViewAny())<x-filament::button tag="a" color="gray" size="sm" href="{{ \App\Filament\Resources\RkaCategoryResource::getUrl('index') }}">Kategori lama</x-filament::button>@endif
    </div>
</div>
