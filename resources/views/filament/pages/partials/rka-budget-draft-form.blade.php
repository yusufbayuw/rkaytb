<form wire:submit.prevent="addBudget" class="space-y-2">
    <h3 class="font-medium">{{ $editBudgetDraftId ? 'Koreksi draf anggaran' : 'Baris Anggaran' }}</h3>
    @if($editBudgetDraftId)
        <p class="text-sm text-gray-600 dark:text-gray-300">Unit dan kategori tetap. Jika rincian diubah, pemeriksa lain harus menyetujui hasil koreksi.</p>
    @endif
    @if($editBudgetDraftId)<p class="text-sm">Kategori: {{ $lineCategory }}</p>@endif
    @if(!$editBudgetDraftId && $lineGroup!=='')
        <p class="text-sm font-medium">Kelompok tujuan: {{ $lineGroup }}{{ $lineSubgroup!==''?' / '.$lineSubgroup:'' }}</p>
    @endif
    {{ $this->budgetDraftForm }}
    @if($lineCalculationMode === 'quantity_price')
        <p class="text-sm font-medium">Nominal otomatis: {{ \App\Support\RkaDecimal::display($this->calculatedLineAmount()) ?: '—' }}</p>
    @endif
    <details wire:ignore.self class="rounded-lg border p-3 dark:border-gray-600">
        <summary class="cursor-pointer text-sm font-medium">Rincian akun dan kelompok (opsional)</summary>
        <div class="mt-2">{{ $this->budgetAccountForm }}</div>
        <p class="text-xs text-gray-500">Subtotal kelompok dihitung otomatis; jangan masukkan kembali sebagai baris anggaran.</p>
    </details>
    @if($cycleCurrent?->status === 'draft' && ($planMonths = \App\Services\RkaPlatform\BudgetPeriodPlan::months($cycleCurrent)))
        <details wire:ignore.self class="rounded-lg border p-3 dark:border-gray-600">
            <summary class="cursor-pointer text-sm font-medium">Rencana bulanan (opsional)</summary>
            <p class="mt-2 text-xs text-gray-500">Isi hanya bulan yang direncanakan. Jumlahnya harus sama dengan nominal anggaran; bulan kosong pada rencana yang lengkap dianggap tidak dialokasikan.</p>
            <div class="mt-2">{{ $this->budgetPeriodForm }}</div>
        </details>
        <details wire:ignore.self class="rounded-lg border p-3 dark:border-gray-600">
            <summary class="cursor-pointer text-sm font-medium">Jadwal pelaksanaan kegiatan (opsional)</summary>
            <p class="mt-2 text-xs text-gray-500">Waktu pelaksanaan berbeda dari waktu pembayaran. Tidak wajib untuk rincian yang bukan kegiatan.</p>
            <div class="mt-2">{{ $this->budgetActivityForm }}</div>
            @if($lineActivityMode === 'budget')
                <p class="mt-2 text-xs text-gray-500">Bulan dengan alokasi positif disalin saat simpan. Perubahan pembayaran berikutnya tidak otomatis memindahkan kegiatan.</p>
            @endif
        </details>
    @endif
    @foreach(['lineName','lineCategory','lineAmount','lineQuantity','lineUnitPrice','lineCalculationMode','lineAccountCode','lineGroup','lineSubgroup','lineMeasure','lineUnitId','linePeriods','lineActivityMode','lineActivityMonths','total','cycle','budgetDraft'] as $field)
        @error($field) <p class="text-sm text-danger-600" role="alert">{{ $message }}</p> @enderror
    @endforeach
    <div class="flex flex-wrap items-center gap-2">
        <x-filament::button type="submit">{{ $editBudgetDraftId ? 'Simpan koreksi' : 'Simpan draf anggaran' }}</x-filament::button>
        @if($editBudgetDraftId)
            <x-filament::button type="button" color="gray" wire:click="cancelBudgetDraftEdit">Batal</x-filament::button>
        @endif
    </div>
</form>
