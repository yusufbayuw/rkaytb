<tr x-show="visible(@js($ancestors))" wire:key="budget-subtotal-{{ $groupKey }}" class="{{ $level==='category'?'bg-gray-100 dark:bg-gray-800 font-semibold':'bg-gray-50 dark:bg-gray-800/80 font-medium' }}">
    <td class="sticky left-0 z-10 {{ $level==='category'?'bg-gray-100 dark:bg-gray-800':'bg-gray-50 dark:bg-gray-800' }} p-2 whitespace-normal" style="padding-inline-start:{{ min(56,8+8*$depth) }}px">
        <div class="flex flex-wrap items-center gap-1">
            <x-filament::button size="xs" color="gray" type="button" aria-label="Lipat atau buka {{ $heading }}"
                x-on:click="toggle('{{ $groupKey }}')" x-bind:aria-expanded="(!folded['{{ $groupKey }}']).toString()" :disabled="$monthlyEditId!==null || $authorOpen">
                <span x-text="folded['{{ $groupKey }}']?'▸':'▾'"></span>
            </x-filament::button>
            <span>{{ $heading }}</span>
        </div>
        @if($level==='category')
            <span class="text-xs font-normal text-gray-500">Subtotal sesuai filter</span>
        @elseif($canWrite && ($isFinance || in_array($reference->category,$budgetCategories,true)))
            <x-filament::button color="gray" size="xs" type="button" icon="heroicon-o-plus" :disabled="$monthlyEditId!==null || $authorOpen"
                aria-label="Tambah anak {{ $heading }}" wire:click="addChildAt({{ $reference->id }},{{ $depth }})">Tambah anak</x-filament::button>
            <x-filament::button color="gray" size="xs" type="button" :disabled="$monthlyEditId!==null || $authorOpen"
                aria-label="Duplikat kelompok {{ $heading }}" wire:click="duplicateSheetGroup({{ $reference->id }},{{ $depth }})"
                wire:confirm="Siapkan salinan seluruh kelompok ini, termasuk anak di halaman lain, sebagai draf baru?">Duplikat kelompok</x-filament::button>
        @endif
    </td>
    <td class="p-2 text-right tabular-nums">{{ \App\Support\RkaDecimal::display($subtotal['amount']) }}</td>
    <td></td>
    @if($showBasis)<td colspan="4"></td>@endif
    @if($showMonths)
        @foreach($months as $month=>$label)
            <td class="p-2 text-right tabular-nums">{{ $subtotal['months']===null?'—':\App\Support\RkaDecimal::display($subtotal['months'][$month]) }}</td>
        @endforeach
    @endif
</tr>
