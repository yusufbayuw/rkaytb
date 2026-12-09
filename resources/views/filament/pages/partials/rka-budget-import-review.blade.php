<section id="rka-import-review" tabindex="-1" aria-label="Review anggaran impor" class="mt-4 space-y-3 rounded-lg border p-3 dark:border-gray-600">
    <h4 class="font-semibold">Review anggaran impor — {{ $importReview['unit'] }}</h4>
    <p class="text-sm">{{ $importReview['lines']->count() }} rincian menunggu persetujuan Anda. Draf buatan Anda sendiri dan draf manual tidak termasuk.</p>
    @if($importReview['more'])
        <p class="text-sm text-gray-600 dark:text-gray-300">Menampilkan 500 rincian pertama; sisanya tetap menunggu review berikutnya.</p>
    @endif
    @foreach($importReview['totals'] as $category => $amount)
        <div class="flex justify-between gap-2 text-sm"><span>{{ $category }}@if(\App\Services\RkaPlatform\BudgetSummaryService::isInvestment(\App\Services\RkaPlatform\BudgetSummaryService::profileFor($cycleCurrent),$category)) (Investasi)@endif</span><span>{{ \App\Support\RkaDecimal::display($amount) }}</span></div>
    @endforeach
    @error('importReview') <p class="text-sm text-danger-600" role="alert">{{ $message }}</p> @enderror
    @error('budget') <p class="text-sm text-danger-600" role="alert">{{ $message }}</p> @enderror
    @if(!hash_equals($reviewImportFingerprint, $importReview['fingerprint']))
        <p class="text-sm text-amber-700 dark:text-amber-300">Data berubah sejak dibuka. Periksa ulang sebelum menyetujui.</p>
        <x-filament::button type="button" color="gray" wire:click="focusBudgetImportReview({{ $reviewImportUnitId }})">Periksa ulang</x-filament::button>
    @endif
    @if(!$importReview['lines']->isEmpty())
        <div class="max-h-96 overflow-auto rounded-lg border dark:border-gray-600" tabindex="0" aria-label="Seluruh rincian untuk ditinjau">
            <table class="w-full text-sm">
                <thead class="sticky top-0 bg-gray-100 dark:bg-gray-900">
                    <tr><th class="p-2 text-left">Uraian dan akun</th><th class="p-2 text-left">Kategori dan penyusun</th><th class="p-2 text-right">Nominal</th><th class="p-2 text-left">Rincian</th></tr>
                </thead>
                <tbody>
                    @foreach($importReview['lines'] as $line)
                        @php
                            $detail = \App\Services\RkaPlatform\BudgetDetail::effective($line->metadata, $line->amount);
                            $schedule = \App\Services\RkaPlatform\BudgetPeriodPlan::read($cycleCurrent, $line->period_amounts, $line->amount);
                        @endphp
                        <tr wire:key="review-import-{{ $line->id }}" class="border-t dark:border-gray-600 align-top">
                            <td class="p-2 break-words">{{ $line->name }}<p class="text-xs">{{ $line->account_code }} · #{{ $line->id }}</p>
                                @if($importReview['available'])
                                    <a href="#budget-draft-name" wire:click.prevent="beginBudgetDraftEdit({{ $line->id }})" class="text-xs text-primary-600 underline">Koreksi draf</a>
                                @endif
                            </td>
                            <td class="p-2">{{ $line->category }}<p class="text-xs">{{ $users->firstWhere('id', $line->created_by)?->name ?? '#'.$line->created_by }}</p></td>
                            <td class="p-2 text-right whitespace-nowrap">{{ \App\Support\RkaDecimal::display($line->amount) }}</td>
                            <td class="p-2">
                                {{ implode(' / ', array_filter([$detail['group'], $detail['subgroup']])) }}
                                @if($detail['quantity'] !== '')
                                    <p>{{ $detail['quantity'] }} {{ $detail['measure'] }} × {{ $detail['unit_price'] }}</p>
                                @endif
                                @if(array_key_exists(\App\Services\RkaPlatform\BudgetActivityPlan::KEY,$line->metadata ?? []))
                                    @php $activity = \App\Services\RkaPlatform\BudgetActivityPlan::read($cycleCurrent,$line->metadata[\App\Services\RkaPlatform\BudgetActivityPlan::KEY]); @endphp
                                    <p class="text-xs">Pelaksanaan: {{ $activity ? implode(', ',$activity) : 'Jadwal tidak valid' }}</p>
                                @endif
                                @if($schedule !== null)
                                    <details><summary class="cursor-pointer">Rencana bulanan</summary>
                                        @foreach($schedule as $month => $amount)
                                            @if(bccomp($amount, '0', 2) !== 0)<p>{{ $month }}: {{ \App\Support\RkaDecimal::display($amount) }}</p>@endif
                                        @endforeach
                                    </details>
                                @else
                                    <p class="text-xs">{{ $line->period_amounts ? 'Rencana tidak valid' : 'Belum ada rencana bulanan' }}</p>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if($importReview['available'] && hash_equals($reviewImportFingerprint, $importReview['fingerprint']))
            <x-filament::button type="button" wire:click="approveBudgetImport" wire:loading.attr="disabled" wire:target="approveBudgetImport" wire:confirm="Setujui seluruh {{ $importReview['lines']->count() }} rincian yang ditampilkan?">Setujui {{ $importReview['lines']->count() }} rincian</x-filament::button>
        @elseif(!$importReview['available'])
            <p class="text-sm">Persetujuan tidak tersedia karena siklus sedang closing atau sudah ditutup.</p>
        @endif
    @else
        <p class="text-sm text-gray-500">Tidak ada rincian impor yang dapat disetujui.</p>
    @endif
</section>
