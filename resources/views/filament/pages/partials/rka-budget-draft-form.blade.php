<form wire:submit.prevent="addBudget" class="space-y-2">
    <h3 class="font-medium">{{ $editBudgetDraftId ? 'Koreksi draf anggaran' : 'Baris Anggaran' }}</h3>
    @if($editBudgetDraftId)
        <p class="text-sm text-gray-600 dark:text-gray-300">Unit dan kategori tetap. Jika rincian diubah, pemeriksa lain harus menyetujui hasil koreksi.</p>
    @endif
    <input id="budget-draft-name" wire:model="lineName" placeholder="Nama anggaran" class="w-full border rounded-lg p-2 dark:bg-gray-900" />
    @if($editBudgetDraftId)
        <p class="text-sm">Kategori: {{ $lineCategory }}</p>
    @elseif($isFinance)
        <input wire:model="lineCategory" placeholder="Kategori anggaran" class="w-full border rounded-lg p-2 dark:bg-gray-900" />
    @else
        <label class="block text-sm">Kategori anggaran
            <select wire:model="lineCategory" class="w-full rounded-lg border p-2 dark:bg-gray-900">
                <option value="">Pilih kategori</option>
                @foreach($budgetCategories as $category)<option value="{{ $category }}">{{ $category }}</option>@endforeach
            </select>
        </label>
    @endif
    <label class="block text-sm">Cara menghitung
        <select wire:model.live="lineCalculationMode" class="w-full rounded-lg border p-2 dark:bg-gray-900">
            <option value="manual">Nominal langsung</option>
            <option value="quantity_price">Volume × harga satuan</option>
        </select>
    </label>
    @if($lineCalculationMode === 'quantity_price')
        <div class="grid gap-2 sm:grid-cols-3">
            <label class="text-sm">Satuan<input wire:model="lineMeasure" class="w-full rounded-lg border p-2 dark:bg-gray-900" placeholder="Paket" /></label>
            <label class="text-sm">Volume<input wire:model.live.blur="lineQuantity" inputmode="decimal" class="w-full rounded-lg border p-2 dark:bg-gray-900" /></label>
            <label class="text-sm">Harga satuan<input wire:model.live.blur="lineUnitPrice" inputmode="decimal" class="w-full rounded-lg border p-2 dark:bg-gray-900" /></label>
        </div>
        <p class="text-sm font-medium">Nominal otomatis: {{ \App\Support\RkaDecimal::display($this->calculatedLineAmount()) ?: '—' }}</p>
    @else
        <input wire:model="lineAmount" type="number" min="0" step="0.01" placeholder="Nominal" class="w-full border rounded-lg p-2 dark:bg-gray-900" />
    @endif
    <details wire:ignore.self class="rounded-lg border p-3 dark:border-gray-600">
        <summary class="cursor-pointer text-sm font-medium">Rincian akun dan kelompok (opsional)</summary>
        <div class="mt-2 grid gap-2 sm:grid-cols-3">
            <label class="text-sm">Kode akun<input wire:model="lineAccountCode" class="w-full rounded-lg border p-2 dark:bg-gray-900" /></label>
            <label class="text-sm">Kelompok<input wire:model="lineGroup" class="w-full rounded-lg border p-2 dark:bg-gray-900" /></label>
            <label class="text-sm">Subkelompok<input wire:model="lineSubgroup" class="w-full rounded-lg border p-2 dark:bg-gray-900" /></label>
        </div>
        <p class="text-xs text-gray-500">Subtotal kelompok dihitung otomatis; jangan masukkan kembali sebagai baris anggaran.</p>
    </details>
    @if($isFinance && !$editBudgetDraftId)
    <select aria-label="Unit anggaran" wire:model="lineUnitId" class="w-full border rounded-lg p-2 dark:bg-gray-900">
        <option value="">Tanpa unit</option>
        @foreach($units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach
    </select>
    @endif
    @if($cycleCurrent?->status === 'draft' && ($planMonths = \App\Services\RkaPlatform\BudgetPeriodPlan::months($cycleCurrent)))
        <details wire:ignore.self class="rounded-lg border p-3 dark:border-gray-600">
            <summary class="cursor-pointer text-sm font-medium">Rencana bulanan (opsional)</summary>
            <p class="mt-2 text-xs text-gray-500">Isi hanya bulan yang direncanakan. Jumlahnya harus sama dengan nominal anggaran; bulan kosong pada rencana yang lengkap dianggap tidak dialokasikan.</p>
            <div class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-4">
                @foreach($planMonths as $month => $label)
                    <div>
                        <label for="line-period-{{ $month }}" class="block text-xs">{{ $label }}</label>
                        <input id="line-period-{{ $month }}" wire:model="linePeriods.{{ $month }}" type="text" inputmode="decimal" maxlength="18" placeholder="0"
                            class="w-full min-w-0 rounded-lg border p-2 dark:bg-gray-900" />
                    </div>
                @endforeach
            </div>
        </details>
        <details wire:ignore.self class="rounded-lg border p-3 dark:border-gray-600">
            <summary class="cursor-pointer text-sm font-medium">Jadwal pelaksanaan kegiatan (opsional)</summary>
            <p class="mt-2 text-xs text-gray-500">Waktu pelaksanaan berbeda dari waktu pembayaran. Tidak wajib untuk rincian yang bukan kegiatan.</p>
            <label class="block mt-2 text-sm">Jadwal kegiatan
                <select aria-label="Jadwal kegiatan" wire:model.live="lineActivityMode" class="w-full rounded-lg border p-2 dark:bg-gray-900">
                    <option value="none">Tidak ditetapkan</option>
                    <option value="budget">Salin bulan alokasi anggaran saat simpan</option>
                    <option value="explicit">Pilih bulan pelaksanaan</option>
                </select>
            </label>
            @if($lineActivityMode === 'explicit')
                <div class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-4">
                    @foreach($planMonths as $month => $label)
                        <label class="flex items-center gap-2 text-xs">
                            <input type="checkbox" wire:model="lineActivityMonths" value="{{ $month }}" aria-label="Kegiatan {{ $month }}" /> {{ $label }}
                        </label>
                    @endforeach
                </div>
            @elseif($lineActivityMode === 'budget')
                <p class="mt-2 text-xs text-gray-500">Bulan dengan alokasi positif disalin saat simpan. Perubahan pembayaran berikutnya tidak otomatis memindahkan kegiatan.</p>
            @endif
        </details>
    @endif
    @foreach(['lineName','lineCategory','lineAmount','lineQuantity','lineUnitPrice','lineCalculationMode','lineAccountCode','lineGroup','lineSubgroup','lineMeasure','lineUnitId','linePeriods','lineActivityMode','lineActivityMonths','total','cycle','budgetDraft'] as $field)
        @error($field) <p class="text-sm text-danger-600" role="alert">{{ $message }}</p> @enderror
    @endforeach
    <div class="flex flex-wrap items-center gap-2">
        <button class="px-4 py-2 bg-primary-600 text-white rounded-lg">{{ $editBudgetDraftId ? 'Simpan koreksi' : 'Simpan draf anggaran' }}</button>
        @if($editBudgetDraftId)
            <x-filament::button type="button" color="gray" wire:click="cancelBudgetDraftEdit">Batal</x-filament::button>
        @endif
    </div>
</form>
