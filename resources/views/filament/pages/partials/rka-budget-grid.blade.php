@php
    $showBasis=in_array('basis',$budgetColumns,true) || $inlineRow;
    $showMonths=in_array('months',$budgetColumns,true) || $monthlyEditId!==null;
    $groups=$lines->groupBy(fn($line)=>json_encode([$line->unit_id,$line->category]));
@endphp
<div class="overflow-auto max-w-full rounded-lg border dark:border-gray-700" style="max-height:65vh" tabindex="0" aria-label="Tabel anggaran dapat digeser">
    <table class="w-full text-sm whitespace-nowrap" aria-label="Tabel anggaran bulanan">
        <thead class="sticky top-0 z-20 bg-gray-100 dark:bg-gray-800">
            <tr>
                <th class="sticky left-0 z-30 bg-gray-100 dark:bg-gray-800 text-left p-3" style="min-width:220px">Uraian / akun</th>
                <th class="p-3 text-right">Total tahunan</th>
                <th class="p-3 text-left">Status</th>
                @if($showBasis)
                    <th class="p-3 text-left">Perhitungan</th><th class="p-3 text-right">Volume</th><th class="p-3 text-left">Satuan</th><th class="p-3 text-right">Harga satuan</th>
                @endif
                @if($showMonths)
                    @foreach($months as $month=>$label)<th class="p-3 text-right" style="min-width:110px">{{ $label }}</th>@endforeach
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse($groups as $categoryLines)
                @php
                    $first=$categoryLines->first();
                    $keys=\App\Services\RkaPlatform\BudgetTableTotals::keys($first);
                @endphp
                @include('filament.pages.partials.rka-budget-subtotal-row',['level'=>'category','heading'=>($unitNames[$first->unit_id]??'Tanpa unit').' · '.$first->category,'reference'=>$first,'subtotal'=>$groupTotals[$keys['category']]])
                @foreach($categoryLines->groupBy(fn($line)=>\App\Services\RkaPlatform\BudgetDetail::effective($line->metadata,$line->amount)['group']) as $group=>$groupLines)
                    @if((string)$group!=='')
                        @php $reference=$groupLines->first(); $keys=\App\Services\RkaPlatform\BudgetTableTotals::keys($reference); @endphp
                        @include('filament.pages.partials.rka-budget-subtotal-row',['level'=>'group','heading'=>$group,'reference'=>$reference,'subtotal'=>$groupTotals[$keys['group']]])
                    @endif
                    @foreach($groupLines->groupBy(fn($line)=>\App\Services\RkaPlatform\BudgetDetail::effective($line->metadata,$line->amount)['subgroup']) as $subgroup=>$subgroupLines)
                        @if((string)$subgroup!=='')
                            @php $reference=$subgroupLines->first(); $keys=\App\Services\RkaPlatform\BudgetTableTotals::keys($reference); @endphp
                            @include('filament.pages.partials.rka-budget-subtotal-row',['level'=>'subgroup','heading'=>$subgroup,'reference'=>$reference,'subtotal'=>$groupTotals[$keys['subgroup']]])
                        @endif
                        @foreach($subgroupLines as $line)
                            @php
                                $detail=\App\Services\RkaPlatform\BudgetDetail::effective($line->metadata,$line->amount);
                                $periods=\App\Services\RkaPlatform\BudgetPeriodPlan::read($cycleCurrent,$line->period_amounts,$line->amount);
                                $editing=$monthlyEditId===$line->id;
                                $editingRow=$editing && $inlineRow;
                                $quantityMode=($inlineFields['lineCalculationMode']??'')==='quantity_price';
                                $hasPlan=$editingRow && collect($monthlyAmounts)->contains(fn($v)=>$v!==null && $v!=='');
                            @endphp
                            <tr wire:key="budget-grid-line-{{ $line->id }}" class="border-b dark:border-gray-700 {{ $editing?'bg-primary-50/50 dark:bg-gray-800':'' }}">
                                <td class="sticky left-0 z-10 bg-white dark:bg-gray-900 p-2 ps-7 whitespace-normal align-top" style="min-width:220px;max-width:250px">
                                    @if($editingRow)
                                        <div class="space-y-2">
                                            <label class="block text-xs">Uraian
                                                <x-filament::input.wrapper><x-filament::input type="text" wire:model="inlineFields.lineName" aria-label="Uraian baris" maxlength="180"/></x-filament::input.wrapper>
                                            </label>
                                            <label class="block text-xs">Kode akun
                                                <x-filament::input.wrapper><x-filament::input type="text" wire:model="inlineFields.lineAccountCode" aria-label="Kode akun baris" maxlength="100"/></x-filament::input.wrapper>
                                            </label>
                                            <details class="text-xs space-y-2" wire:ignore.self>
                                                <summary class="cursor-pointer">Pindah kelompok</summary>
                                                <label class="block">Kelompok
                                                    <x-filament::input.wrapper><x-filament::input type="text" wire:model="inlineFields.lineGroup" aria-label="Kelompok baris" maxlength="120"/></x-filament::input.wrapper>
                                                </label>
                                                <label class="block">Subkelompok
                                                    <x-filament::input.wrapper><x-filament::input type="text" wire:model="inlineFields.lineSubgroup" aria-label="Subkelompok baris" maxlength="120"/></x-filament::input.wrapper>
                                                </label>
                                            </details>
                                            <div class="flex flex-wrap gap-1">
                                                <x-filament::button type="button" size="xs" wire:click="saveInline" wire:loading.attr="disabled" wire:target="saveInline">Simpan baris</x-filament::button>
                                                <x-filament::button type="button" size="xs" color="gray" wire:click="cancelMonthly">Batal</x-filament::button>
                                            </div>
                                        </div>
                                    @else
                                        <span class="font-medium">{{ $line->name }}</span>
                                        @if($line->account_code)<p class="text-xs text-gray-500">{{ $line->account_code }}</p>@endif
                                        @if(!$periods)<p class="text-xs text-gray-500">Rencana bulan belum lengkap</p>@endif
                                        @if($canWrite)
                                            <div class="mt-2 flex flex-wrap gap-1">
                                                @if($editing)
                                                    <span class="text-xs text-gray-500">Sedang diedit</span>
                                                @else
                                                    @if($line->status==='draft')
                                                        <x-filament::button type="button" size="xs" color="gray" icon="heroicon-o-pencil-square" wire:click="beginInline({{ $line->id }})" :disabled="$monthlyEditId!==null || $authorOpen">Edit baris</x-filament::button>
                                                        @if($months)
                                                            <x-filament::button type="button" size="xs" color="gray" wire:click="beginMonthly({{ $line->id }})" :disabled="$monthlyEditId!==null || $authorOpen">Edit bulan</x-filament::button>
                                                        @endif
                                                    @endif
                                                    <x-filament::dropdown placement="bottom-start">
                                                        <x-slot name="trigger">
                                                            <x-filament::button type="button" size="xs" color="gray" icon="heroicon-o-ellipsis-horizontal" :disabled="$monthlyEditId!==null || $authorOpen" aria-label="Tindakan lain {{ $line->name }}">Lainnya</x-filament::button>
                                                        </x-slot>
                                                        <x-filament::dropdown.list>
                                                            @if($line->status==='draft')
                                                                <x-filament::dropdown.list.item icon="heroicon-o-pencil-square" wire:click="editLine({{ $line->id }})">Koreksi rincian</x-filament::dropdown.list.item>
                                                                @if($isFinance && !$line->isMaker((int)auth()->id()))
                                                                    <x-filament::dropdown.list.item icon="heroicon-o-check-circle" color="success" wire:confirm="Setujui versi anggaran ini?" wire:click="approveLine({{ $line->id }}, '{{ \App\Services\RkaPlatform\FinancialApprovalService::reviewFingerprint($line,$cycleCurrent) }}')">Setujui</x-filament::dropdown.list.item>
                                                                @endif
                                                            @endif
                                                            <x-filament::dropdown.list.item icon="heroicon-o-document-duplicate" wire:click="duplicateLine({{ $line->id }})">Duplikat</x-filament::dropdown.list.item>
                                                        </x-filament::dropdown.list>
                                                    </x-filament::dropdown>
                                                @endif
                                            </div>
                                        @endif
                                    @endif
                                </td>
                                <td class="p-2 text-right tabular-nums font-medium align-top">
                                    @if($editingRow)
                                        @if(!$quantityMode && !$hasPlan)
                                            <div class="w-36">
                                                <x-filament::input.wrapper><x-filament::input type="text" inputmode="decimal" wire:model.live.blur="inlineFields.lineAmount" aria-label="Nominal tahunan baris" maxlength="32"/></x-filament::input.wrapper>
                                            </div>
                                        @else
                                            {{ \App\Support\RkaDecimal::display($this->calculatedInlineAmount()) ?: '—' }}
                                            <p class="text-xs font-normal text-gray-500">{{ $quantityMode?'Volume × harga':'Jumlah bulan' }}</p>
                                        @endif
                                    @else
                                        {{ \App\Support\RkaDecimal::display($line->amount) }}
                                    @endif
                                </td>
                                <td class="p-2 align-top"><x-filament::badge :color="$line->status==='approved'?'success':'gray'">{{ $line->status==='approved'?'Disetujui':'Draf' }}</x-filament::badge></td>
                                @if($showBasis)
                                    <td class="p-2 align-top">
                                        @if($editingRow)
                                            <x-filament::input.wrapper>
                                                <x-filament::input.select wire:model.live="inlineFields.lineCalculationMode" aria-label="Cara menghitung baris">
                                                    <option value="manual">Nominal langsung</option><option value="quantity_price">Volume × harga</option>
                                                </x-filament::input.select>
                                            </x-filament::input.wrapper>
                                        @else {{ $detail['calculation'] }} @endif
                                    </td>
                                    @foreach(['lineQuantity'=>['Volume baris',$detail['quantity']],'lineMeasure'=>['Satuan baris',$detail['measure']],'lineUnitPrice'=>['Harga satuan baris',$detail['unit_price']]] as $key=>$field)
                                        <td class="p-2 align-top {{ $key==='lineMeasure'?'':'text-right tabular-nums' }}">
                                            @if($editingRow && $quantityMode)
                                                <div class="{{ $key==='lineUnitPrice'?'w-32':'w-24' }}">
                                                    <x-filament::input.wrapper><x-filament::input type="text" :inputmode="$key==='lineMeasure'?'text':'decimal'" wire:model.live.blur="inlineFields.{{ $key }}" :aria-label="$field[0]" maxlength="{{ $key==='lineMeasure'?40:32 }}"/></x-filament::input.wrapper>
                                                </div>
                                            @elseif($editingRow) —
                                            @else {{ $field[1] ?: '—' }} @endif
                                        </td>
                                    @endforeach
                                @endif
                                @if($showMonths)
                                    @foreach($months as $month=>$label)
                                        <td class="p-2 text-right tabular-nums align-top">
                                            @if($editing)
                                                <div class="w-28">
                                                    <x-filament::input.wrapper><x-filament::input type="text" wire:model.live.blur="monthlyAmounts.{{ $month }}" aria-label="{{ $line->name }} {{ $label }}" inputmode="decimal" maxlength="18"/></x-filament::input.wrapper>
                                                </div>
                                            @else
                                                {{ $periods!==null?\App\Support\RkaDecimal::display($periods[$month]??'0.00'):'—' }}
                                            @endif
                                        </td>
                                    @endforeach
                                @endif
                            </tr>
                        @endforeach
                    @endforeach
                @endforeach
            @empty
                <tr><td colspan="{{ 3+($showBasis?4:0)+($showMonths?count($months):0) }}" class="p-6 text-center text-gray-500">Belum ada anggaran sesuai filter.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
<div class="flex flex-wrap items-center justify-between gap-2">
    <p class="text-xs text-gray-500">Subtotal tiap kelompok mencakup seluruh hasil filter, termasuk halaman lain. Tanda — pada bulan berarti rencana belum lengkap, bukan nol.</p>
    <div class="flex items-center gap-2">
        <x-filament::button size="sm" color="gray" type="button" :disabled="$budgetPage<=1 || $monthlyEditId!==null || $authorOpen" wire:click="changePage(-1)">Sebelumnya</x-filament::button>
        <span class="text-sm">{{ min($budgetPage,$lastPage) }} / {{ $lastPage }}</span>
        <x-filament::button size="sm" color="gray" type="button" :disabled="$budgetPage>=$lastPage || $monthlyEditId!==null || $authorOpen" wire:click="changePage(1)">Berikutnya</x-filament::button>
    </div>
</div>
