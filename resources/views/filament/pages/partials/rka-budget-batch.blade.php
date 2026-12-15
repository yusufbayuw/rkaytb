<x-filament::section :heading="$sheetMode?'Mode spreadsheet':'Edit beberapa baris'">
    <div data-sheet-units="{{ json_encode($unitNames, JSON_THROW_ON_ERROR) }}" x-data="@include('filament.pages.partials.rka-sheet-controller')"
         x-on:focusin="onFocus($event)" x-on:input="onEdit($event)" x-on:change="onEdit($event)" x-on:keydown="move($event)"
         x-on:paste="paste($event)" x-on:beforeunload.window="guardUnload($event)" x-on:livewire:navigate.document="guardNavigate($event)" x-on:keydown.escape="focusMode=false"
         x-bind:style="focusMode ? 'position:fixed;inset:0;z-index:60;overflow:auto;padding:16px' : ''"
         class="space-y-3 bg-white dark:bg-gray-900" wire:loading.attr="inert" wire:target="appendSheetRow,extendSheet,discardSheetRow,saveBatch,cancelBatch,applyBatchPaste">
        <div class="flex flex-wrap gap-2 items-center">
            @if($sheetMode && $canWrite)
                <x-filament::button type="button" color="gray" icon="heroicon-o-plus" wire:click="appendSheetRow" :disabled="count($batchIds)>=100 || $categoryFilter==='' || ($isFinance && $unitFilter==='all')">Tambah baris</x-filament::button>
            @endif
            <x-filament::button type="button" color="gray" icon="heroicon-o-arrow-uturn-left" x-on:click="undo()" x-bind:disabled="undoStack.length===0">Undo</x-filament::button>
            <x-filament::button type="button" color="gray" icon="heroicon-o-arrow-uturn-right" x-on:click="redo()" x-bind:disabled="redoStack.length===0">Redo</x-filament::button>
            @if($months)
                <x-filament::button type="button" color="gray" x-on:click="fillRight()">Salin bulan ke kanan</x-filament::button>
            @endif
            <x-filament::button type="button" color="gray" x-on:click="focusMode=!focusMode" x-bind:aria-pressed="focusMode.toString()"><span x-text="focusMode?'Keluar layar penuh':'Layar penuh'"></span></x-filament::button>
            <details class="rounded-lg border p-2 dark:border-gray-700" wire:ignore.self>
                <summary class="text-sm cursor-pointer">Kolom editor</summary>
                <div class="flex flex-wrap gap-3 mt-2">
                    @php
                        $optional=['account'=>'Kode akun','amount'=>'Nominal tahunan','mode'=>'Perhitungan','quantity'=>'Volume','measure'=>'Satuan','price'=>'Harga satuan'];
                        if($sheetMode) $optional+=['group'=>'Kelompok','subgroup'=>'Subkelompok'];
                        $optional+=$months;
                    @endphp
                    @foreach($optional as $key=>$label)
                        <label class="flex items-center gap-1 text-xs">
                            <x-filament::input.checkbox x-model="hidden" value="{{ $key }}"/> Sembunyikan {{ $label }}
                        </label>
                    @endforeach
                </div>
            </details>
        </div>
        <p class="text-sm text-gray-500" role="status" x-show="message" x-text="message"></p>
        <p class="text-sm"><span x-show="dirty()" class="font-medium text-amber-600 dark:text-amber-400" role="status">Perubahan belum disimpan · </span>{{ count($batchIds) }} {{ $sheetMode?'baris dalam mode spreadsheet':'draf dipilih' }}. Nomor baris mengikuti urutan tabel. @if($sheetMode) Maksimal 100 baris, hanya draf atau baris baru. Anggaran disetujui tetap tidak dapat diedit. @endif Perubahan baru disimpan setelah klik Simpan semua baris.</p>
        <p class="text-xs text-gray-500">Nominal langsung mengikuti jumlah bulan jika diisi; jika tidak, gunakan nominal tahunan. Volume × harga wajib sesuai dengan alokasi. Unit, kategori, dan jadwal kegiatan tetap. @if(!$sheetMode) Kelompok tetap. @endif</p>
        <p class="text-xs text-gray-500">Tab/Enter/panah untuk berpindah sel; tempel blok Excel dari sel awal (kolom terlihat, tanpa header). Format angka biasa atau Indonesia, misalnya 1.500.000,50. Pada volume/harga, titik tunggal dengan maksimal 4 desimal berarti desimal (gunakan 1500 atau 1.500,0 untuk seribu lima ratus). Ctrl+Z/Y untuk undo/redo sel sebelum simpan. Undo tidak menghapus baris baru; gunakan Buang baris baru.</p>
        @if($sheetMode)<p class="text-xs text-gray-500">Tambah baris aktif setelah memilih kategori dan satu unit. Gunakan tombol + Anak pada baris jika bekerja lintas unit/kategori. Paste yang melebihi baris tersedia akan menambah baris otomatis dalam kelompok baris terakhir. Isi Kelompok/Subkelompok untuk cabang baru.</p>@endif
        @if($months && $canWrite && !$sheetMode)
            <details class="rounded-lg border p-3 dark:border-gray-700" wire:ignore.self>
                <summary class="font-medium cursor-pointer">Tempel blok bulan dari Excel</summary>
                <div class="mt-2 space-y-2">
                    <p class="text-sm text-gray-500">Salin {{ count($batchIds) }} baris × {{ count($months) }} kolom bulan tanpa header. Sel kosong dalam blok menjadi nol. Periksa hasil sebelum menyimpan.</p>
                    <textarea wire:model="batchPaste" aria-label="Tempel blok bulan Excel" rows="4" maxlength="30000" class="block w-full rounded-lg border p-2 dark:bg-gray-900"></textarea>
                    <x-filament::button color="gray" type="button" wire:click="applyBatchPaste" x-on:click="clearHistory()" wire:loading.attr="disabled" wire:target="applyBatchPaste,saveBatch">Terapkan blok</x-filament::button>
                </div>
            </details>
        @endif
        @if($errors->any())
            <div role="alert" class="rounded-lg border border-red-300 p-3 text-sm text-danger-600">
                @foreach($errors->all() as $message)<p>{{ $message }}</p>@endforeach
            </div>
        @endif
        <div class="overflow-auto max-w-full rounded-lg border dark:border-gray-700" x-bind:style="focusMode ? 'max-height:75vh' : 'max-height:60vh'" tabindex="0" aria-label="Geser tabel edit beberapa baris">
            <table class="w-full text-sm whitespace-nowrap" aria-label="Tabel edit beberapa baris">
                <thead class="sticky top-0 z-20 bg-gray-100 dark:bg-gray-800">
                    <tr>
                        <th class="sticky left-0 z-30 bg-gray-100 dark:bg-gray-800 text-left p-2">No. / Uraian</th>
                        <th x-show="!hidden.includes('account')" class="p-2">Kode akun</th><th x-show="!hidden.includes('amount')" class="p-2">Nominal tanpa bulan</th>
                        @if($sheetMode)<th x-show="!hidden.includes('group')" class="p-2">Kelompok</th><th x-show="!hidden.includes('subgroup')" class="p-2">Subkelompok</th>@endif
                        <th x-show="!hidden.includes('mode')" class="p-2">Perhitungan</th><th x-show="!hidden.includes('quantity')" class="p-2">Volume</th><th x-show="!hidden.includes('measure')" class="p-2">Satuan</th><th x-show="!hidden.includes('price')" class="p-2">Harga</th>
                        @foreach($months as $month=>$label)<th x-show="!hidden.includes('{{ $month }}')" class="p-2">{{ $label }}</th>@endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach($batchIds as $index=>$id)
                        @php($snapshot=$batchSnapshots[$id])
                        <tr data-sheet-row wire:key="batch-edit-{{ $id }}" class="border-b dark:border-gray-700">
                            <td class="sticky left-0 z-10 bg-white dark:bg-gray-900 p-2 whitespace-normal align-top" style="min-width:220px;max-width:250px">
                                <p class="text-xs text-gray-500">{{ $index+1 }} · {{ $unitNames[$snapshot['unit']]??'Tanpa unit' }} · {{ $snapshot['category'] }}</p>
                                <x-filament::input.wrapper><x-filament::input type="text" data-sheet-cell="{{ $id }}.lineName" wire:model="batchRows.{{ $id }}.fields.lineName" aria-label="Uraian baris {{ $index+1 }}" maxlength="180" :disabled="!$canWrite"/></x-filament::input.wrapper>
                                <p class="text-sm font-semibold mt-1">Total: <span aria-label="Total baris {{ $index+1 }}" x-text="rowTotal($wire.batchRows['{{ $id }}'])"></span></p>
                                @if($months)
                                    <p class="text-xs font-medium mt-1">Jumlah bulan: <span aria-label="Jumlah bulan baris {{ $index+1 }}" x-text="monthTotal($wire.batchRows['{{ $id }}']?.months)"></span></p>
                                @endif
                                @if($sheetMode && $canWrite)
                                    <div class="flex gap-1 flex-wrap mt-1">
                                        <x-filament::button type="button" size="xs" color="gray" :disabled="count($batchIds)>=100" aria-label="Tambah anak baris {{ $index+1 }}" wire:click="appendSheetRow('{{ $id }}')">+ Anak</x-filament::button>
                                        @if($snapshot['hash']===null)
                                            <x-filament::badge color="gray">Baru</x-filament::badge>
                                            <x-filament::button type="button" size="xs" color="danger" aria-label="Buang baris baru {{ $index+1 }}" wire:click="discardSheetRow('{{ $id }}')" x-on:click="clearHistory()">Buang baris baru</x-filament::button>
                                        @endif
                                    </div>
                                @endif
                            </td>
                            @foreach(['lineAccountCode'=>['Kode akun',100,'account'],'lineAmount'=>['Nominal tahunan',32,'amount']] as $field=>$spec)
                                <td x-show="!hidden.includes('{{ $spec[2] }}')" class="p-2 align-top">
                                    <div class="w-32"><x-filament::input.wrapper><x-filament::input type="text" data-sheet-cell="{{ $id }}.{{ $field }}" data-sheet-scale="{{ $field==='lineAmount'?2:(in_array($field,['lineQuantity','lineUnitPrice'],true)?4:'') }}" wire:model="batchRows.{{ $id }}.fields.{{ $field }}" aria-label="{{ $spec[0] }} baris {{ $index+1 }}" maxlength="{{ $spec[1] }}" :disabled="!$canWrite"/></x-filament::input.wrapper></div>
                                </td>
                            @endforeach
                            @if($sheetMode)
                                @foreach(['lineGroup'=>['Kelompok','group'],'lineSubgroup'=>['Subkelompok','subgroup']] as $field=>$spec)
                                    <td x-show="!hidden.includes('{{ $spec[1] }}')" class="p-2 align-top">
                                        <div class="w-40"><x-filament::input.wrapper><x-filament::input type="text" data-sheet-cell="{{ $id }}.{{ $field }}" data-sheet-scale="{{ $field==='lineAmount'?2:(in_array($field,['lineQuantity','lineUnitPrice'],true)?4:'') }}" wire:model="batchRows.{{ $id }}.fields.{{ $field }}" aria-label="{{ $spec[0] }} baris {{ $index+1 }}" maxlength="120" :disabled="!$canWrite"/></x-filament::input.wrapper></div>
                                    </td>
                                @endforeach
                            @endif
                            <td x-show="!hidden.includes('mode')" class="p-2 align-top">
                                <x-filament::input.wrapper><x-filament::input.select data-sheet-cell="{{ $id }}.lineCalculationMode" wire:model="batchRows.{{ $id }}.fields.lineCalculationMode" aria-label="Perhitungan baris {{ $index+1 }}" :disabled="!$canWrite">
                                    <option value="manual">Nominal langsung</option><option value="quantity_price">Volume × harga</option>
                                </x-filament::input.select></x-filament::input.wrapper>
                            </td>
                            @foreach(['lineQuantity'=>['Volume',32,'quantity'],'lineMeasure'=>['Satuan',40,'measure'],'lineUnitPrice'=>['Harga satuan',32,'price']] as $field=>$spec)
                                <td x-show="!hidden.includes('{{ $spec[2] }}')" class="p-2 align-top">
                                    <div class="w-24"><x-filament::input.wrapper><x-filament::input type="text" data-sheet-cell="{{ $id }}.{{ $field }}" data-sheet-scale="{{ $field==='lineAmount'?2:(in_array($field,['lineQuantity','lineUnitPrice'],true)?4:'') }}" wire:model="batchRows.{{ $id }}.fields.{{ $field }}" aria-label="{{ $spec[0] }} baris {{ $index+1 }}" maxlength="{{ $spec[1] }}" :disabled="!$canWrite"/></x-filament::input.wrapper></div>
                                </td>
                            @endforeach
                            @foreach($months as $month=>$label)
                                <td x-show="!hidden.includes('{{ $month }}')" class="p-2 align-top">
                                    <div class="w-28"><x-filament::input.wrapper><x-filament::input type="text" inputmode="decimal" data-sheet-scale="2" data-sheet-month="{{ $month }}" data-sheet-cell="{{ $id }}.{{ $month }}" wire:model="batchRows.{{ $id }}.months.{{ $month }}" aria-label="Baris {{ $index+1 }} {{ $label }}" maxlength="32" :disabled="!$canWrite"/></x-filament::input.wrapper></div>
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <details class="rounded-lg border p-3 dark:border-gray-700" open wire:ignore.self>
            <summary class="font-medium cursor-pointer">Subtotal sementara (baris dalam editor)</summary>
            <p class="text-xs text-gray-500 mt-1">Tidak termasuk anggaran disetujui atau halaman lain. Subtotal seluruh filter akan diperbarui setelah simpan.</p>
            <div class="mt-2 divide-y dark:divide-gray-700">
                <template x-for="g in groupTotals()" :key="g.key">
                    <div class="flex justify-between gap-2 text-sm py-1" x-bind:style="'padding-inline-start:'+Math.min(g.depth*12,48)+'px'">
                        <span x-text="g.label"></span>
                        <span class="font-medium tabular-nums" x-text="g.total"></span>
                    </div>
                </template>
            </div>
        </details>
        <div class="flex flex-wrap gap-2">
            @if($canWrite)
                <x-filament::button type="button" wire:click="saveBatch" wire:loading.attr="disabled" wire:target="saveBatch,applyBatchPaste" icon="heroicon-o-check">Simpan semua baris</x-filament::button>
            @endif
            <x-filament::button color="gray" type="button" wire:click="cancelBatch" wire:confirm="Batalkan semua perubahan yang belum disimpan?">{{ $sheetMode?'Kembali ke tampilan lihat':'Batal edit beberapa baris' }}</x-filament::button>
        </div>
    </div>
</x-filament::section>
