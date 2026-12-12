<nav aria-label="Pintasan pekerjaan RKA" class="rounded-xl border bg-white dark:bg-gray-900 dark:border-gray-700 p-3">
    <p class="text-sm font-medium mb-2">Pilih pekerjaan</p>
    <div class="flex flex-wrap gap-2">
        @if($canUseBudgetTable ?? false)
            <x-filament::button tag="a" size="sm" href="{{ \App\Filament\Pages\RkaBudget::getUrl(['organization'=>$organizationId,'cycle'=>$cycleId]) }}" icon="heroicon-o-table-cells">Anggaran</x-filament::button>
            @if($cycleId && $isFinance)
                <x-filament::button tag="a" size="sm" color="gray" href="{{ \App\Filament\Pages\RkaBudget::getUrl(['organization'=>$organizationId,'cycle'=>$cycleId,'review'=>1]) }}" icon="heroicon-o-clipboard-document-check">Tinjau draf anggaran</x-filament::button>
            @endif
        @endif
        @php
            $links=[];
            if($cycleId) $links['rka-my-tasks']='Tugas saya';
            if($isManager) $links['rka-master']='Master RKA';
            if($cycleId && $isFinance) {
                $links['rka-finance-workflow']='Kategori & ringkasan';
                $links['rka-sharing-setup']='Sharing Budget';
                $links['rka-monev-panel']='Monev';
                $links['rka-journal']='Jurnal';
                $links['rka-reconciliation']='Rekonsiliasi';
            } elseif($cycleId && $requiresUnitConsent && $unitConsentPools->count()) $links['rka-unit-sharing']='Sharing Budget';
            if($cycleId && ($isManager || $instances->count())) $links['rka-narrative']='Narasi';
            if($cycleId && ($isManager || $canEditBook)) $links['rka-book-template']='Buku RKA';
            elseif($cycleId && $books->count()) $links['rka-book-workflow']='Buku RKA';
            if($cycleId && $canControlClose) $links['rka-closing']='Closing';
            if($canPreviewLegacy && $isFinance) $links['rka-legacy']='Arsip & migrasi';
        @endphp
        @foreach($links as $anchor=>$label)
            <a href="#{{ $anchor }}" x-data
                x-on:click.prevent="
                    const target=document.getElementById($el.hash.slice(1));
                    if(target) {
                        if(target.matches('details')) target.open=true;
                        let parent=target.parentElement;
                        while(parent) { if(parent.matches('details')) parent.open=true; parent=parent.parentElement; }
                        $nextTick(()=>{ target.scrollIntoView({block:'start'}); target.focus({preventScroll:true}); });
                    }
                " class="inline-flex items-center rounded-lg border dark:border-gray-600 px-3 py-2 text-sm text-primary-600 dark:text-primary-400">{{ $label }}</a>
        @endforeach
        @if(\App\Filament\Resources\RkaResource::canViewAny() && app(\App\Services\RkaPlatform\LegacyTransition::class)->archived() && !($canPreviewLegacy && $isFinance))
            <x-filament::button tag="a" size="sm" color="gray" href="{{ \App\Filament\Resources\RkaResource::getUrl('index') }}">Arsip RKA</x-filament::button>
        @endif
    </div>
</nav>
