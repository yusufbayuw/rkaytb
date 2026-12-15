<x-filament-panels::page>
    <div class="space-y-4">
        <div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-4 space-y-3">
            <div class="flex flex-wrap justify-between items-start gap-3">
                <div>
                    <h2 class="text-lg font-semibold">{{ $reviewMode?'Tinjau draf anggaran':'Penyusunan anggaran' }}</h2>
                    <p class="text-sm text-gray-500">Pilih tahun, unit dan kategori untuk langsung bekerja. Semua tampilan menggunakan anggaran yang sama.</p>
                </div>
                <x-filament::button tag="a" color="gray" href="{{ \App\Filament\Pages\RkaPlatformWorkspace::getUrl(['organization'=>$organizationId,'cycle'=>$cycleId]) }}">{{ $isFinance?'Tugas, persetujuan dan Buku RKA':'Tugas Saya dan Buku RKA' }}</x-filament::button>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                @if($organizations->count()>1)
                <label class="text-sm">Organisasi
                    <x-filament::input.wrapper><x-filament::input.select aria-label="Organisasi" wire:change="selectOrganization($event.target.value)" :disabled="$monthlyEditId!==null || $authorOpen || (bool)$batchSnapshots">
                        @foreach($organizations as $organization)<option value="{{ $organization->id }}" @selected($organizationId===$organization->id)>{{ $organization->brand_name ?: $organization->name }}</option>@endforeach
                    </x-filament::input.select></x-filament::input.wrapper>
                </label>
                @else
                    <div class="text-sm">Organisasi<p class="font-semibold mt-2">{{ $org?->brand_name ?: $org?->name }}</p></div>
                @endif
                <label class="text-sm">Siklus RKA
                    <x-filament::input.wrapper><x-filament::input.select aria-label="Siklus RKA" wire:change="selectCycle($event.target.value)" :disabled="$monthlyEditId!==null || $authorOpen || (bool)$batchSnapshots">
                        @forelse($cycles as $cycle)<option value="{{ $cycle->id }}" @selected($cycleId===$cycle->id)>{{ $cycle->name }} — {{ $cycle->year }}</option>@empty<option>Belum ada siklus</option>@endforelse
                    </x-filament::input.select></x-filament::input.wrapper>
                </label>
                @if($isFinance)
                    <label class="text-sm">Unit
                        <x-filament::input.wrapper><x-filament::input.select aria-label="Filter unit" wire:model.live="unitFilter" :disabled="$monthlyEditId!==null || $authorOpen || (bool)$batchSnapshots">
                            <option value="all">Semua unit</option><option value="unassigned">Tanpa unit</option>
                            @foreach($units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach
                        </x-filament::input.select></x-filament::input.wrapper>
                    </label>
                @else
                    <div class="text-sm">Unit<p class="font-semibold mt-2">{{ $units->first()?->name ?? 'Belum ditetapkan' }}</p></div>
                @endif
            </div>
        </div>
        @if(!$cycleCurrent)
            <div class="rounded-xl border p-5 text-sm">Buat organisasi dan siklus anggaran terlebih dahulu melalui Workspace RKA.</div>
        @else
            <div wire:loading.attr="inert" wire:target="selectOrganization,selectCycle,unitFilter,selectBudgetCategory,toggleBudgetColumn,changePage,setBudgetPageSize,budgetDraftSearch,statusFilter,beginSheet,beginBatch,duplicateSheetGroup">
                <div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-4 space-y-4">
                    @if($isFinance)
                        <div class="flex flex-wrap items-center gap-2">
                            <x-filament::button size="sm" type="button" :color="$reviewMode?'gray':'primary'" :outlined="$reviewMode" :disabled="$monthlyEditId!==null || $authorOpen || (bool)$batchSnapshots" wire:click="setReviewMode(false)">Susun anggaran</x-filament::button>
                            <x-filament::button size="sm" type="button" :color="$reviewMode?'primary':'gray'" :outlined="!$reviewMode" :disabled="$monthlyEditId!==null || $authorOpen || (bool)$batchSnapshots" wire:click="setReviewMode(true)">Tinjau draf</x-filament::button>
                            @if($reviewMode)<p class="text-xs text-gray-500">Hanya draf yang dapat Anda tinjau secara independen. Persetujuan tetap per versi rincian.</p>@endif
                        </div>
                    @endif
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        @unless($reviewMode || $batchSnapshots)<div class="flex flex-wrap gap-1" role="group" aria-label="Tampilan anggaran">
                            @foreach(['monthly'=>'Bulanan','detail'=>'Rincian','summary'=>'Ringkasan'] as $mode=>$label)
                                <x-filament::button type="button" :color="$budgetView===$mode?'primary':'gray'" :outlined="$budgetView!==$mode" :disabled="$monthlyEditId!==null || $authorOpen || (bool)$batchSnapshots"
                                    aria-pressed="{{ $budgetView===$mode?'true':'false' }}" wire:click="setBudgetView('{{ $mode }}')">{{ $label }}</x-filament::button>
                            @endforeach
                        </div>@endunless
                        <div class="flex flex-wrap gap-2">
                            @if(!$batchSnapshots && (!$isFinance || ctype_digit($unitFilter)))
                                <x-filament::button type="button" color="gray" icon="heroicon-o-arrow-down-tray" wire:click="downloadBudgetExport(false)" wire:loading.attr="disabled" wire:target="downloadBudgetExport">Ekspor Anggaran</x-filament::button>
                                @if(\App\Services\RkaPlatform\DetailBudgetFormat::calendarYear($cycleCurrent))
                                    <x-filament::button type="button" color="gray" wire:click="downloadBudgetExport(true)" wire:loading.attr="disabled" wire:target="downloadBudgetExport">Ekspor Detail</x-filament::button>
                                @endif
                            @endif
                            @if(!$batchSnapshots && !$reviewMode && $canWrite && ($isFinance || $units->where('active',true)->isNotEmpty()))
                                @if($budgetView==='monthly' && !$monthlyEditId && !$authorOpen)
                                    <x-filament::button type="button" icon="heroicon-o-pencil-square" wire:click="beginSheet">Edit anggaran</x-filament::button>
                                @endif
                                <x-filament::button type="button" :color="$budgetView==='monthly'?'gray':'primary'" icon="heroicon-o-plus" wire:click="openAuthor" :disabled="$monthlyEditId!==null || $authorOpen || (bool)$batchSnapshots">Tambah rincian</x-filament::button>
                                @if($budgetView==='monthly' && !$batchSnapshots && !$monthlyEditId && !$authorOpen && $lines->where('status','draft')->count())
                                    <x-filament::button type="button" color="gray" icon="heroicon-o-pencil-square" wire:click="beginBatch" x-data x-show="$wire.batchSelected.length>0">Edit beberapa baris</x-filament::button>
                                @endif
                                @if($budgetCategories)
                                    <x-filament::button type="button" color="gray" icon="heroicon-o-arrow-up-tray" wire:click="openImport" :disabled="$monthlyEditId!==null || $authorOpen || (bool)$batchSnapshots">Impor XLSX</x-filament::button>
                                    @if((!$isFinance || ctype_digit($unitFilter)) && \App\Services\RkaPlatform\DetailBudgetFormat::calendarYear($cycleCurrent))
                                        <x-filament::button type="button" color="gray" wire:click="copyPreviousYear" :disabled="$monthlyEditId!==null || $authorOpen || (bool)$batchSnapshots"
                                            wire:confirm="Salin anggaran tahun lalu yang disetujui ke unit ini sebagai draf baru? Hanya unit tujuan kosong; persetujuan tidak disalin.">Salin tahun lalu</x-filament::button>
                                    @endif
                                @endif
                            @endif
                        </div>
                    </div>
                    @if(!$canWrite)
                        <p class="text-sm text-gray-600 dark:text-gray-300">Siklus ditutup atau sedang menunggu keputusan closing. Anggaran hanya dapat dibaca.</p>
                    @endif
                    @if(!$budgetCategories)
                        <p class="text-sm text-gray-600 dark:text-gray-300">Tetapkan klasifikasi pendapatan dan belanja di Workspace RKA sebelum unit menyusun anggaran.</p>
                    @endif
                    <div class="overflow-x-auto max-w-full">
                        <x-filament::tabs label="Kategori anggaran">
                            <x-filament::tabs.item :active="$categoryFilter===''" :disabled="$monthlyEditId!==null || $authorOpen || (bool)$batchSnapshots" wire:click="selectBudgetCategory('')">Semua kategori</x-filament::tabs.item>
                            @foreach($categoryTabs as $category)
                                <x-filament::tabs.item :active="$categoryFilter===$category" :disabled="$monthlyEditId!==null || $authorOpen || (bool)$batchSnapshots" wire:click="selectBudgetCategory({{ \Illuminate\Support\Js::from($category) }})">{{ $category }}</x-filament::tabs.item>
                            @endforeach
                        </x-filament::tabs>
                    </div>
                    <div class="flex flex-wrap items-end gap-3">
                        <label class="text-sm flex-1 min-w-40">Cari uraian / akun
                            <x-filament::input.wrapper prefix-icon="heroicon-o-magnifying-glass">
                                <x-filament::input type="search" wire:model.live.debounce.350ms="budgetDraftSearch" :disabled="$monthlyEditId!==null || $authorOpen || (bool)$batchSnapshots" maxlength="180" placeholder="Cari..." />
                            </x-filament::input.wrapper>
                        </label>
                        @unless($reviewMode)<label class="text-sm">Status
                            <x-filament::input.wrapper>
                                <x-filament::input.select wire:model.live="statusFilter" :disabled="$monthlyEditId!==null || $authorOpen || (bool)$batchSnapshots">
                                    <option value="">Semua status</option><option value="draft">Draf</option><option value="approved">Disetujui</option>
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </label>@endunless
                        @if($budgetView==='monthly')
                            <div class="flex flex-wrap gap-1" role="group" aria-label="Kolom tabel anggaran">
                                @foreach(['basis'=>'Volume & harga','months'=>'Bulan'] as $key=>$label)
                                    <x-filament::button size="sm" type="button" :color="in_array($key,$budgetColumns,true)?'primary':'gray'" :outlined="true"
                                        :disabled="$monthlyEditId!==null || $authorOpen || (bool)$batchSnapshots" aria-pressed="{{ in_array($key,$budgetColumns,true)?'true':'false' }}" wire:click="toggleBudgetColumn('{{ $key }}')">{{ $label }}</x-filament::button>
                                @endforeach
                            </div>
                        @endif
                    </div>
                    <div class="flex flex-wrap justify-between items-center gap-2">
                        <p class="text-sm text-gray-500">{{ $totalRows }} rincian sesuai filter · {{ $org->currency }}</p>
                        @if($budgetView==='monthly' && !$batchSnapshots)
                            <label class="text-sm flex items-center gap-2">Baris per halaman
                                <x-filament::input.wrapper><x-filament::input.select aria-label="Baris per halaman" wire:change="setBudgetPageSize($event.target.value)" :disabled="$monthlyEditId!==null || $authorOpen">
                                    @foreach([25,50,100] as $size)<option value="{{ $size }}" @selected($budgetPageSize===$size)>{{ $size }}</option>@endforeach
                                </x-filament::input.select></x-filament::input.wrapper>
                            </label>
                        @endif
                    </div>
                    @if($authorOpen && $canWrite)
                        <div class="rounded-lg border p-4 space-y-3" id="rka-author" x-data x-on:rka-budget-draft-editing.window="$nextTick(() => document.getElementById('rka-author')?.scrollIntoView({block:'nearest'}))">
                            <div class="flex justify-end">
                                <x-filament::button type="button" color="gray" wire:click="closeAuthor" wire:confirm="Tutup formulir? Isian yang belum disimpan akan dibuang.">Tutup formulir</x-filament::button>
                            </div>
                            @if($budgetCategories || $isFinance)
                                @if($authorMode==='import')
                                    @include('filament.pages.partials.rka-budget-import',['openBudgetImport'=>true])
                                @else
                                    @include('filament.pages.partials.rka-budget-draft-form')
                                @endif
                            @endif
                        </div>
                    @endif
                    @if($monthlyEditId && $canWrite)
                        <div class="rounded-lg border p-4 space-y-2">
                            <h3 class="font-medium">{{ $inlineRow ? 'Edit baris langsung di tabel' : 'Tempel rencana bulanan dari Excel' }}</h3>
                            <p class="text-xs text-gray-500">@if($inlineRow) Ubah uraian, perhitungan dan bulan pada baris. Nominal langsung mengikuti jumlah bulan jika diisi; volume × harga harus sesuai alokasi. Klik Simpan baris setelah selesai. @endif
                                @if($months) Salin tepat {{ count($months) }} sel berurutan (tanpa pemisah ribuan), lalu terapkan ke sel. @endif Anggaran belum berubah sampai disimpan.</p>
                            @if($months)<textarea wire:model="pasteMonths" aria-label="Tempel sel bulan" rows="2" maxlength="2000" class="block w-full rounded-lg border p-2 dark:bg-gray-900"></textarea>@endif
                            <div class="flex flex-wrap gap-2 items-center">
                                @if($months)<x-filament::button type="button" color="gray" wire:click="applyMonthPaste">Terapkan ke sel</x-filament::button>@endif
                                @unless($inlineRow)<x-filament::button type="button" wire:click="saveMonthly" wire:loading.attr="disabled" wire:target="saveMonthly">Simpan bulan</x-filament::button>
                                <x-filament::button type="button" color="gray" wire:click="cancelMonthly">Batal edit bulan</x-filament::button>@endunless
                                <span class="text-sm font-medium">Total baru: {{ \App\Support\RkaDecimal::display(($inlineRow?$this->calculatedInlineAmount():$this->calculatedMonthlyAmount())) ?: '—' }}</span>
                            </div>
                            @if($errors->any())
                                <div role="alert" class="rounded-lg border border-red-300 p-3 text-sm text-danger-600">
                                    @foreach($errors->all() as $message)<p>{{ $message }}</p>@endforeach
                                </div>
                            @endif
                        </div>
                    @endif
                    @if($batchSnapshots)
                        @include('filament.pages.partials.rka-budget-batch')
                    @elseif($budgetView==='detail')
                        <div aria-label="Tabel rincian anggaran">{{ $this->table }}</div>
                    @elseif($budgetView==='summary')
                        <div class="overflow-auto">
                            <table class="w-full text-sm" aria-label="Ringkasan anggaran">
                                <thead class="bg-gray-50 dark:bg-gray-800"><tr><th class="p-3 text-left">Unit / kategori</th><th class="p-3 text-right">Rincian</th><th class="p-3 text-right">Draf</th><th class="p-3 text-right">Disetujui</th><th class="p-3 text-right">Rencana bulan belum lengkap</th></tr></thead>
                                <tbody>
                                    @forelse($summary as $row)
                                        <tr class="border-b dark:border-gray-700"><td class="p-3">{{ $unitNames[$row['unit']]??'Tanpa unit' }} · {{ $row['category'] }}</td><td class="p-3 text-right">{{ $row['count'] }}</td><td class="p-3 text-right tabular-nums">{{ \App\Support\RkaDecimal::display($row['draft']) }}</td><td class="p-3 text-right tabular-nums">{{ \App\Support\RkaDecimal::display($row['approved']) }}</td><td class="p-3 text-right">{{ $row['missing'] }}</td></tr>
                                    @empty<tr><td colspan="5" class="p-6 text-center text-gray-500">Belum ada anggaran sesuai filter.</td></tr>@endforelse
                                </tbody>
                            </table>
                        </div>
                        <p class="text-xs text-gray-500">Ringkasan seluruh hasil filter, bukan hanya halaman. Draf dan anggaran disetujui dipisahkan; pendapatan dan belanja tidak dijumlahkan sebagai saldo.</p>
                    @else
                        @include('filament.pages.partials.rka-budget-grid')
                    @endif
                    @if(!$monthlyEditId && !$batchSnapshots && $errors->any())
                        <div role="alert" class="rounded-lg border border-red-300 p-3 text-sm text-danger-600">
                            @foreach($errors->all() as $message)<p>{{ $message }}</p>@endforeach
                        </div>
                    @endif
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
