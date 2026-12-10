<tr class="{{ $level==='category'?'bg-gray-100 dark:bg-gray-800 font-semibold':'bg-gray-50 dark:bg-gray-800/80 font-medium' }}">
    <td class="sticky left-0 z-10 {{ $level==='category'?'bg-gray-100 dark:bg-gray-800':'bg-gray-50 dark:bg-gray-800' }} p-2 whitespace-normal {{ $level==='group'?'ps-4':($level==='subgroup'?'ps-6':'') }}">
        <div class="flex flex-wrap items-center gap-1">
            <x-filament::icon icon="heroicon-o-folder" class="w-4 h-4 shrink-0 text-gray-500"/>
            <span>{{ $heading }}</span>
        </div>
        @if($level==='category')
            <span class="text-xs font-normal text-gray-500">Subtotal sesuai filter</span>
        @elseif($canWrite && ($isFinance || in_array($reference->category,$budgetCategories,true)))
            <x-filament::button color="gray" size="xs" type="button" icon="heroicon-o-plus" :disabled="$monthlyEditId!==null || $authorOpen"
                aria-label="Tambah anak {{ $heading }}" wire:click="addChild({{ $reference->id }},{{ $level==='subgroup'?'true':'false' }})">Tambah anak</x-filament::button>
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
