<details @if($openBudgetImport ?? false) open @endif wire:ignore.self class="mt-3 rounded-lg border p-3 dark:border-gray-600">
    <summary class="min-h-11 cursor-pointer py-2 font-medium">Impor anggaran dari Excel</summary>
    <div class="space-y-3">
        <p class="text-sm text-gray-600 dark:text-gray-300">Gunakan satu file untuk satu unit. Hanya rincian anggaran, tanpa subtotal. Sistem menghitung nominal, memeriksa bulan, dan menambahkan draf tanpa menimpa anggaran existing.</p>
        @if($isFinance)
            <label class="block text-sm">Unit tujuan impor
                <select aria-label="Unit tujuan impor" wire:model.live="budgetImportUnitId" class="w-full rounded-lg border p-2 dark:bg-gray-900">
                    <option value="">Pilih unit</option>
                    @foreach($units->where('active', true) as $unit)
                        <option value="{{ $unit->id }}">{{ $unit->name }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <label class="block text-sm">Format Excel
            <select aria-label="Format Excel" wire:model.live="budgetImportFormat" class="w-full rounded-lg border p-2 dark:bg-gray-900">
                <option value="standard">Template Anggaran (lengkap)</option>
                <option value="detail">Detail (format Excel lama, Januari–Desember)</option>
            </select>
        </label>
        <div class="flex flex-wrap gap-2">
            <x-filament::button type="button" color="gray" wire:click="downloadBudgetTemplate" wire:loading.attr="disabled" wire:target="downloadBudgetTemplate">Unduh template</x-filament::button>
        </div>
        <label class="block text-sm">File anggaran (XLSX, maksimal 5 MB)
            <input aria-label="File anggaran (XLSX, maksimal 5 MB)" type="file" accept=".xlsx" wire:model="budgetFile" class="block w-full rounded-lg border p-2 dark:bg-gray-900" />
        </label>
        <p wire:loading wire:target="budgetFile" class="text-sm text-gray-500">Mengunggah berkas...</p>
        @if($budgetImportFormat==='detail')
            <p class="text-sm text-gray-500">Detail menggunakan root, child, kode akun, URAIAN dan bulan 1–12. Hanya kategori tujuan kosong; tahun mengikuti siklus yang dipilih.</p>
            <x-filament::button type="button" color="gray" wire:click="inspectDetailImport" wire:loading.attr="disabled" wire:target="budgetFile,inspectDetailImport">Baca kelompok Detail</x-filament::button>
            @if($detailInspection)
                <div class="rounded-lg border p-3 space-y-2">
                    <p class="font-medium">{{ $detailInspection['root'] }} · {{ $detailInspection['count'] }} rincian</p>
                    @foreach($detailInspection['groups'] as $group)
                        <label class="block text-sm" wire:key="detail-group-{{ $group['id'] }}">{{ $group['name'] }} ({{ \App\Support\RkaDecimal::display($group['total']) }})
                            <select wire:model.live="detailMapping.{{ $group['id'] }}" class="w-full rounded-lg border p-2 dark:bg-gray-900">
                                <option value="">Pilih kategori tujuan</option>
                                @foreach($budgetCategories as $category)<option value="{{ $category }}">{{ $category }}</option>@endforeach
                            </select>
                        </label>
                    @endforeach
                    @if($detailInspection['mixed'])
                        <p class="text-sm font-medium">Baris induk bernominal langsung:</p>
                        <ul class="list-disc ps-5 text-sm max-h-48 overflow-y-auto">
                            @foreach($detailInspection['mixed'] as $mixed)<li>Baris {{ $mixed['row'] }} · {{ $mixed['name'] }} · {{ \App\Support\RkaDecimal::display($mixed['amount']) }}</li>@endforeach
                        </ul>
                        <label class="flex gap-2 items-start text-sm"><input type="checkbox" wire:model.live="acceptDetailMixed" /> Nominal tersebut merupakan anggaran tambahan tersendiri, bukan subtotal. Simpan sebagai rincian terpisah.</label>
                    @endif
                </div>
            @endif
        @endif
        @if($budgetImportFormat==='standard' || $detailInspection)
        <x-filament::button type="button" wire:click="previewBudgetImport" wire:loading.attr="disabled" wire:target="budgetFile,budgetImportUnitId,previewBudgetImport,commitBudgetImport">Periksa pratinjau</x-filament::button>
        @endif
        @if(count($errors->get('budgetFile')) > 1)
            <div class="rounded-lg border border-red-400 p-3 text-sm text-danger-600" role="alert">
                <p class="font-semibold">{{ count($errors->get('budgetFile')) }} baris perlu diperbaiki. Tidak ada rincian yang diimpor.</p>
                <ul aria-label="Daftar baris bermasalah" class="mt-2 max-h-64 space-y-1 overflow-y-auto list-disc ps-5">
                    @foreach($errors->get('budgetFile') as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                </ul>
                <p class="mt-2 text-xs text-gray-600 dark:text-gray-300">Koreksi baris pada file Excel, unggah kembali, lalu periksa pratinjau.</p>
            </div>
        @else
            @error('budgetFile') <p class="text-sm text-danger-600" role="alert">{{ $message }}</p> @enderror
        @endif
        @foreach(['budgetImportUnitId','cycle'] as $field)
            @error($field) <p class="text-sm text-danger-600" role="alert">{{ $message }}</p> @enderror
        @endforeach
        @if($budgetImportPreview)
            <div class="space-y-2 rounded-lg border p-3 dark:border-gray-600" wire:key="budget-import-preview-{{ $budgetImportPreview['fingerprint'] }}">
                <p class="font-medium">{{ $budgetImportPreview['count'] }} rincian untuk {{ $budgetImportPreview['unit'] }}</p>
                <p class="text-xs text-gray-500">Total per kategori (bukan total pendapatan + belanja sebagai saldo):</p>
                @foreach($budgetImportPreview['totals'] as $category => $amount)
                    <div class="flex justify-between gap-2 text-sm"><span>{{ $category }}</span><span>{{ \App\Support\RkaDecimal::display($amount) }}</span></div>
                @endforeach
                <p class="text-xs text-gray-500">Maksimal 10 contoh; seluruh baris telah divalidasi.</p>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead><tr><th class="text-left">Uraian</th><th class="text-left">Kategori</th><th class="text-right">Nominal</th><th class="text-left">Bulanan / kegiatan</th></tr></thead>
                        <tbody>
                            @foreach($budgetImportPreview['sample'] as $row)
                                <tr class="border-t dark:border-gray-600">
                                    <td class="p-1">{{ $row['name'] }}</td><td class="p-1">{{ $row['category'] }}</td>
                                    <td class="p-1 text-right whitespace-nowrap">{{ \App\Support\RkaDecimal::display($row['amount']) }}</td>
                                    <td class="p-1">{{ $row['scheduled'] ? 'Lengkap' : 'Belum diisi' }}@if(!empty($row['activity_months']))<p class="text-xs">Pelaksanaan: {{ implode(', ',$row['activity_months']) }}</p>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <x-filament::button type="button" wire:click="commitBudgetImport" wire:confirm="Tambahkan seluruh rincian ini sebagai draf?" wire:loading.attr="disabled" wire:target="budgetFile,budgetImportUnitId,previewBudgetImport,commitBudgetImport">Impor sebagai draf</x-filament::button>
            </div>
        @endif
    </div>
</details>
