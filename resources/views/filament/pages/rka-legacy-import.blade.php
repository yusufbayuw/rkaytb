<x-filament-panels::page>
    <div class="space-y-4 max-w-5xl">
        <div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-4 space-y-3">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-lg font-semibold">Impor Detail XLSX</h2>
                    <p class="text-sm text-gray-500">Satu unit, tanpa tahun anggaran. Untuk tahun baru dan approval, gunakan Anggaran Workspace.</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <x-filament::button color="gray" type="button" wire:click="downloadTemplate" icon="heroicon-o-arrow-down-tray">Unduh template Detail</x-filament::button>
                    <x-filament::button color="gray" tag="a" href="{{ \App\Filament\Resources\RkaResource::getUrl('index') }}">Kembali ke RKA Lama</x-filament::button>
                </div>
            </div>
            <p class="text-sm">Format lembar Detail: root, child, kode akun (kolom C), URAIAN, dan bulan 1–12. Gunakan nilai, bukan rumus. Kode akun berupa teks. Maksimal 5.000 baris/10 MB.</p>
            <div class="grid sm:grid-cols-2 gap-3">
                <label class="text-sm">Unit tujuan
                    <select aria-label="Unit tujuan" wire:model.live="unitId" wire:loading.attr="disabled" wire:target="file,inspect,importDetailWorkbook" class="block w-full rounded-lg border p-2 dark:bg-gray-900">
                        <option value="">Pilih unit</option>
                        @foreach($units as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                </label>
                <label class="text-sm">File Detail XLSX
                    <input aria-label="File Detail XLSX" type="file" accept=".xlsx" wire:model="file" @disabled(!$unitId) wire:loading.attr="disabled" wire:target="unitId,inspect,importDetailWorkbook" class="block w-full rounded-lg border p-2 dark:bg-gray-900">
                </label>
            </div>
            <p wire:loading wire:target="file" class="text-sm text-gray-500">Mengunggah berkas...</p>
            <x-filament::button type="button" wire:click="inspect" wire:loading.attr="disabled" wire:target="file,inspect,importDetailWorkbook,unitId">Periksa pratinjau</x-filament::button>
            @if($errors->any())
                <div role="alert" class="rounded-lg border border-red-300 p-3 text-sm text-danger-600">
                    @foreach($errors->all() as $message)<p>{{ $message }}</p>@endforeach
                </div>
            @endif
        </div>
        @if($preview)
            <div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-4 space-y-4">
                <h2 class="font-semibold">Pratinjau · {{ $units[$previewUnit] ?? 'Unit tidak tersedia' }}</h2>
                <p class="text-sm">{{ $preview['root']['name'] }} · {{ $preview['rows'] }} baris sumber</p>
                <p class="font-semibold text-xl tabular-nums">Total Rp {{ \App\Support\RkaDecimal::display($preview['total']) }}</p>
                <p class="text-sm text-gray-500">Petakan setiap kelompok ke satu kategori berbeda. Hanya kategori aktif dan kosong yang belum dialihkan ke Workspace ditampilkan.</p>
                @unless($categories)<p class="text-sm font-medium">Tidak ada kategori kosong yang dapat diimpor pada unit ini.</p>@endunless
                <div class="space-y-2">
                    @foreach($preview['groups'] as $group)
                        <label class="grid sm:grid-cols-2 items-center gap-2 text-sm" wire:key="legacy-detail-group-{{ $group['id'] }}">
                            <span>{{ $group['name'] }}<span class="block text-gray-500">Rp {{ \App\Support\RkaDecimal::display($group['total']) }}</span></span>
                            <select aria-label="Kategori tujuan {{ $group['id'] }}" wire:model="mapping.{{ $group['id'] }}" class="w-full rounded-lg border p-2 dark:bg-gray-900">
                                <option value="">Pilih kategori tujuan</option>
                                @foreach($categories as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                            </select>
                        </label>
                    @endforeach
                </div>
                @if($preview['mixed'])
                    <div class="rounded-lg border border-amber-300 p-3 space-y-2">
                        <p class="font-medium text-sm">Baris induk dengan nominal sendiri</p>
                        <ul class="list-disc ps-5 max-h-40 overflow-y-auto text-sm">
                            @foreach($preview['mixed'] as $mixed)
                                <li>Baris {{ $mixed['row'] }} — {{ $mixed['name'] }} · Rp {{ \App\Support\RkaDecimal::display($mixed['amount']) }}</li>
                            @endforeach
                        </ul>
                        <label class="flex gap-2 items-start text-sm"><input type="checkbox" wire:model.live="acceptMixed"> Nominal tersebut merupakan anggaran tambahan tersendiri, bukan subtotal. Simpan sebagai rincian anak terpisah.</label>
                    </div>
                @endif
                @if($preview['rounding_count'])
                    <div class="rounded-lg border border-amber-300 p-3 space-y-2 text-sm">
                        <p>{{ $preview['rounding_count'] }} sel memiliki lebih dari dua desimal. Total pratinjau dihitung setelah pembulatan per sel (selisih total sekitar Rp {{ number_format((float)$preview['rounding_delta'],2,',','.') }}).</p>
                        <label class="flex gap-2 items-start"><input type="checkbox" wire:model.live="acceptRounding"> Saya menyetujui pembulatan nominal bulanan ke dua desimal.</label>
                    </div>
                @endif
                @if($preview['account_mode_auto'])
                    <p role="alert" class="text-sm font-medium text-danger-600">Nomor Akun Otomatis aktif. Nonaktifkan melalui Setting untuk mempertahankan kode akun sumber, lalu periksa kembali. Tidak ada setting yang diubah otomatis.</p>
                @endif
                @if($preview['missing_accounts'])
                    <div class="rounded-lg border p-3 space-y-2 text-sm">
                        <p class="font-medium">{{ count($preview['missing_accounts']) }} kode akun belum tersedia</p>
                        <p class="max-h-32 overflow-y-auto break-words">{{ implode(', ',$preview['missing_accounts']) }}</p>
                        <label class="flex gap-2 items-start"><input type="checkbox" wire:model.live="createAccounts"> Tambahkan hanya kode akun yang ditampilkan ini ke master Akun Lama.</label>
                    </div>
                @endif
                <p class="text-sm text-gray-500">Impor membuat anggaran awal pada kategori kosong, tidak mengubah data existing. Volume ditetapkan 1 dan harga satuan sebesar total tahunan jika kategori memakai volume × harga.</p>
                <x-filament::button type="button" wire:click="importDetailWorkbook" wire:confirm="Impor seluruh rincian ke RKA Lama unit ini? Pastikan kategori dan nominal sudah benar."
                    :disabled="!$categories || $preview['account_mode_auto'] || ($preview['mixed'] && !$acceptMixed) || ($preview['rounding_count'] && !$acceptRounding) || ($preview['missing_accounts'] && !$createAccounts)"
                    wire:loading.attr="disabled" wire:target="file,inspect,importDetailWorkbook,unitId">Impor ke RKA Lama</x-filament::button>
            </div>
        @endif
    </div>
</x-filament-panels::page>
