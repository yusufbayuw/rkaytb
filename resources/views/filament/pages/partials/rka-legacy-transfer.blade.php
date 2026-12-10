<details id="rka-legacy-mapping" wire:ignore.self x-data x-on:rka-legacy-mapping-focused.window="$el.open=true; $nextTick(()=> $el.scrollIntoView({block:'start'}))" class="mt-4 rounded-lg border p-3 dark:border-gray-600">
    <summary class="cursor-pointer py-2 font-medium">Pindahkan anggaran aktif ke Workspace (superadmin)</summary>
    <div class="space-y-3">
        <p class="text-sm">Sumber: anggaran aktif RKA existing, bukan arsip. Tujuan: {{ $org->name }} · {{ $cycleCurrent->name }} ({{ $cycleCurrent->year }}). Tahun sumber tidak tersimpan; pastikan periode dan unit benar sebelum melanjutkan.</p>
        <p class="text-xs text-gray-600 dark:text-gray-300">Hanya rincian dipindahkan sebagai draf. Setelah berhasil, unit/kategori sumber dikunci menjadi baca saja, termasuk bagi superadmin. Subtotal dihitung ulang; data sumber tidak dihapus. Nama master akun lama menjadi referensi akun tujuan, bukan mapping jurnal otomatis.</p>
        @if($legacyMapping['sourceUnit'] && $legacyMapping['sourceCategory'])
            <p class="text-sm font-medium">Cakupan dipilih: {{ $legacyUnits->firstWhere('id',(int)$legacyMapping['sourceUnit'])?->nama }} / {{ $legacyCategories->firstWhere('id',(int)$legacyMapping['sourceCategory'])?->name }}</p>
        @endif
        @if(!$budgetCategories)
            <p class="text-sm">Tetapkan kategori pendapatan dan biaya pada ringkasan anggaran terlebih dahulu.</p>
        @else
        <div class="grid gap-3 sm:grid-cols-2">
            <label class="block text-sm">Unit lama
                <select aria-label="Unit lama untuk pemetaan" wire:model="legacyMapping.sourceUnit" class="w-full rounded-lg border p-2 dark:bg-gray-900">
                    <option value="">Pilih unit</option>
                    @foreach($legacyUnits as $unit)<option value="{{ $unit->id }}">{{ $unit->nama }}</option>@endforeach
                </select>
            </label>
            <label class="block text-sm">Kategori lama
                <select aria-label="Kategori lama untuk pemetaan" wire:model="legacyMapping.sourceCategory" class="w-full rounded-lg border p-2 dark:bg-gray-900">
                    <option value="">Pilih kategori</option>
                    @foreach($legacyCategories as $category)<option value="{{ $category->id }}">{{ $category->name }} · {{ $category->direction === 'income' ? 'Pendapatan' : 'Biaya' }}</option>@endforeach
                </select>
            </label>
            <label class="block text-sm">Unit tujuan
                <select aria-label="Unit tujuan pemetaan" wire:model="legacyMapping.targetUnit" class="w-full rounded-lg border p-2 dark:bg-gray-900">
                    <option value="">Pilih unit</option>
                    @foreach($units->where('active', true) as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach
                </select>
            </label>
            <label class="block text-sm">Kategori tujuan
                <select aria-label="Kategori tujuan pemetaan" wire:model="legacyMapping.targetCategory" class="w-full rounded-lg border p-2 dark:bg-gray-900">
                    <option value="">Pilih kategori</option>
                    @foreach($budgetCategories as $category)<option value="{{ $category }}">{{ $category }}</option>@endforeach
                </select>
            </label>
        </div>
        <p class="text-xs text-gray-500">Pilih keempat isian, lalu periksa pemetaan. Saran tujuan tersedia ketika membuka cakupan lewat Petakan atau adopsi unit lama.</p>
        <x-filament::button type="button" wire:click="previewLegacyMapping" wire:loading.attr="disabled" wire:target="legacyMapping,previewLegacyMapping,transferLegacyBudget">Periksa pemetaan</x-filament::button>
        @foreach(['legacyMapping','legacyMapping.sourceUnit','legacyMapping.sourceCategory','legacyMapping.targetUnit','legacyMapping.targetCategory','budgetFile','cycle','budgetImportUnitId','budgetProfileJson'] as $field)
            @error($field)<p role="alert" class="text-sm text-danger-600">{{ $message }}</p>@enderror
        @endforeach
        @if($legacyMappingPreview)
            <p wire:dirty.block wire:target="legacyMapping" class="text-sm text-gray-500" style="display:none">Pemetaan berubah. Periksa pratinjau kembali.</p>
            <div wire:dirty.remove.block wire:target="legacyMapping" class="space-y-2 rounded-lg border p-3 dark:border-gray-600">
                <p class="font-medium">{{ $legacyMappingPreview['source_unit'] }} / {{ $legacyMappingPreview['source_category'] }} → {{ $legacyMappingPreview['target_unit'] }} / {{ $legacyMappingPreview['target_category'] }}</p>
                <p class="text-sm">{{ $legacyMappingPreview['cycle'] }} · {{ $legacyMappingPreview['count'] }} rincian · {{ $legacyMappingPreview['parents'] }} subtotal sumber (tidak diimpor sebagai nominal tambahan)</p>
                <p class="font-medium">Total rincian: {{ \App\Support\RkaDecimal::display($legacyMappingPreview['total']) }}</p>
                <p class="text-sm">{{ $legacyMappingPreview['unscheduled'] }} rincian positif belum memiliki alokasi bulanan; jadwal tidak dibuat otomatis.</p>
                @if($legacyMappingPreview['accounts'])
                    <details><summary class="cursor-pointer text-sm">Referensi akun lama → nama akun tujuan</summary>
                        <div class="max-h-48 overflow-auto text-sm">
                            @foreach($legacyMappingPreview['accounts'] as $id => $account)<p>#{{ $id }} → {{ $account }}</p>@endforeach
                        </div>
                    </details>
                @endif
                <p class="text-xs text-gray-500">Contoh 10 rincian pertama. Seluruh sumber telah diperiksa; seluruh draf dapat ditinjau keuangan sebelum persetujuan.</p>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm"><thead><tr><th class="text-left">Uraian</th><th class="text-left">Akun</th><th class="text-right">Nominal</th></tr></thead>
                        <tbody>@foreach($legacyMappingPreview['sample'] as $row)
                            <tr class="border-t dark:border-gray-600"><td class="p-1">{{ $row['name'] }}</td><td class="p-1">{{ $row['account'] }}</td><td class="p-1 text-right">{{ \App\Support\RkaDecimal::display($row['amount']) }}</td></tr>
                        @endforeach</tbody>
                    </table>
                </div>
                <label class="flex items-start gap-2 text-sm"><input type="checkbox" wire:model.live="legacyMappingConfirmed" class="mt-1" />Saya telah memastikan tahun, unit dan kategori tujuan benar. Saya memahami unit/kategori sumber akan dikunci menjadi baca saja; penyusunan selanjutnya dilakukan di Workspace.</label>
                <x-filament::button type="button" wire:click="transferLegacyBudget" wire:confirm="Salin rincian sebagai draf Workspace dan kunci penulisan di sumber lama?" wire:loading.attr="disabled" wire:target="legacyMapping,legacyMappingConfirmed,transferLegacyBudget" :disabled="!$legacyMappingConfirmed">Pindahkan sebagai draf</x-filament::button>
            </div>
        @endif
        @endif
    </div>
</details>
