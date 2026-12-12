<x-filament::section heading="Edit beberapa baris">
    <div class="space-y-3">
        <p class="text-sm">{{ count($batchIds) }} draf dipilih. Nomor baris di bawah mengikuti urutan tabel, bukan urutan klik. Perubahan baru disimpan setelah klik Simpan semua baris.</p>
        <p class="text-xs text-gray-500">Nominal langsung mengikuti jumlah bulan jika diisi; jika tidak, gunakan nominal tahunan. Volume × harga wajib sesuai dengan alokasi. Unit, kategori, kelompok, dan jadwal kegiatan tetap.</p>
        @if($months && $canWrite)
            <details class="rounded-lg border p-3 dark:border-gray-700" wire:ignore.self>
                <summary class="font-medium cursor-pointer">Tempel blok bulan dari Excel</summary>
                <div class="mt-2 space-y-2">
                    <p class="text-sm text-gray-500">Salin {{ count($batchIds) }} baris × {{ count($months) }} kolom bulan tanpa header atau pemisah ribuan. Sel kosong dalam blok menjadi nol. Periksa hasil sebelum menyimpan.</p>
                    <textarea wire:model="batchPaste" aria-label="Tempel blok bulan Excel" rows="4" maxlength="30000" class="block w-full rounded-lg border p-2 dark:bg-gray-900"></textarea>
                    <x-filament::button color="gray" type="button" wire:click="applyBatchPaste" wire:loading.attr="disabled" wire:target="applyBatchPaste,saveBatch">Terapkan blok</x-filament::button>
                </div>
            </details>
        @endif
        @if($errors->any())
            <div role="alert" class="rounded-lg border border-red-300 p-3 text-sm text-danger-600">
                @foreach($errors->all() as $message)<p>{{ $message }}</p>@endforeach
            </div>
        @endif
        <div class="overflow-auto max-w-full rounded-lg border dark:border-gray-700" style="max-height:60vh" tabindex="0" aria-label="Geser tabel edit beberapa baris">
            <table class="w-full text-sm whitespace-nowrap" aria-label="Tabel edit beberapa baris">
                <thead class="sticky top-0 z-20 bg-gray-100 dark:bg-gray-800">
                    <tr>
                        <th class="sticky left-0 z-30 bg-gray-100 dark:bg-gray-800 text-left p-2">No. / Uraian</th>
                        <th class="p-2">Kode akun</th><th class="p-2">Nominal tanpa bulan</th>
                        <th class="p-2">Perhitungan</th><th class="p-2">Volume</th><th class="p-2">Satuan</th><th class="p-2">Harga</th>
                        @foreach($months as $month=>$label)<th class="p-2">{{ $label }}</th>@endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach($batchIds as $index=>$id)
                        @php($snapshot=$batchSnapshots[$id])
                        <tr wire:key="batch-edit-{{ $id }}" class="border-b dark:border-gray-700">
                            <td class="sticky left-0 z-10 bg-white dark:bg-gray-900 p-2 whitespace-normal align-top" style="min-width:220px;max-width:250px">
                                <p class="text-xs text-gray-500">{{ $index+1 }} · {{ $unitNames[$snapshot['unit']]??'Tanpa unit' }} · {{ $snapshot['category'] }}</p>
                                <x-filament::input.wrapper><x-filament::input type="text" wire:model="batchRows.{{ $id }}.fields.lineName" aria-label="Uraian baris {{ $index+1 }}" maxlength="180" :disabled="!$canWrite"/></x-filament::input.wrapper>
                            </td>
                            @foreach(['lineAccountCode'=>['Kode akun',100],'lineAmount'=>['Nominal tahunan',32]] as $field=>$spec)
                                <td class="p-2 align-top">
                                    <div class="w-32"><x-filament::input.wrapper><x-filament::input type="text" wire:model="batchRows.{{ $id }}.fields.{{ $field }}" aria-label="{{ $spec[0] }} baris {{ $index+1 }}" maxlength="{{ $spec[1] }}" :disabled="!$canWrite"/></x-filament::input.wrapper></div>
                                </td>
                            @endforeach
                            <td class="p-2 align-top">
                                <x-filament::input.wrapper><x-filament::input.select wire:model="batchRows.{{ $id }}.fields.lineCalculationMode" aria-label="Perhitungan baris {{ $index+1 }}" :disabled="!$canWrite">
                                    <option value="manual">Nominal langsung</option><option value="quantity_price">Volume × harga</option>
                                </x-filament::input.select></x-filament::input.wrapper>
                            </td>
                            @foreach(['lineQuantity'=>['Volume',32],'lineMeasure'=>['Satuan',40],'lineUnitPrice'=>['Harga satuan',32]] as $field=>$spec)
                                <td class="p-2 align-top">
                                    <div class="w-24"><x-filament::input.wrapper><x-filament::input type="text" wire:model="batchRows.{{ $id }}.fields.{{ $field }}" aria-label="{{ $spec[0] }} baris {{ $index+1 }}" maxlength="{{ $spec[1] }}" :disabled="!$canWrite"/></x-filament::input.wrapper></div>
                                </td>
                            @endforeach
                            @foreach($months as $month=>$label)
                                <td class="p-2 align-top">
                                    <div class="w-28"><x-filament::input.wrapper><x-filament::input type="text" inputmode="decimal" wire:model="batchRows.{{ $id }}.months.{{ $month }}" aria-label="Baris {{ $index+1 }} {{ $label }}" maxlength="18" :disabled="!$canWrite"/></x-filament::input.wrapper></div>
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="flex flex-wrap gap-2">
            @if($canWrite)
                <x-filament::button type="button" wire:click="saveBatch" wire:loading.attr="disabled" wire:target="saveBatch,applyBatchPaste" icon="heroicon-o-check">Simpan semua baris</x-filament::button>
            @endif
            <x-filament::button color="gray" type="button" wire:click="cancelBatch" wire:confirm="Batalkan semua perubahan yang belum disimpan?">Batal edit beberapa baris</x-filament::button>
        </div>
    </div>
</x-filament::section>
