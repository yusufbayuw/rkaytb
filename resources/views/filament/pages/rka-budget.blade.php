<x-filament-panels::page>
    <div class="space-y-4">
        <div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-4 space-y-3">
            <div class="flex flex-wrap justify-between items-start gap-3">
                <div>
                    <h2 class="text-lg font-semibold">Penyusunan anggaran</h2>
                    <p class="text-sm text-gray-500">Pilih organisasi, tahun dan unit. Semua tampilan menggunakan anggaran Workspace yang sama.</p>
                </div>
                <x-filament::button tag="a" color="gray" href="{{ \App\Filament\Pages\RkaPlatformWorkspace::getUrl(['organization'=>$organizationId,'cycle'=>$cycleId]) }}">Tugas, persetujuan dan Buku RKA</x-filament::button>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <label class="text-sm">Organisasi
                    <select aria-label="Organisasi" wire:change="selectOrganization($event.target.value)" @disabled($monthlyEditId || $authorOpen) class="block w-full rounded-lg border p-2 dark:bg-gray-900">
                        @foreach($organizations as $organization)<option value="{{ $organization->id }}" @selected($organizationId===$organization->id)>{{ $organization->brand_name ?: $organization->name }}</option>@endforeach
                    </select>
                </label>
                <label class="text-sm">Siklus RKA
                    <select aria-label="Siklus RKA" wire:change="selectCycle($event.target.value)" @disabled($monthlyEditId || $authorOpen) class="block w-full rounded-lg border p-2 dark:bg-gray-900">
                        @forelse($cycles as $cycle)<option value="{{ $cycle->id }}" @selected($cycleId===$cycle->id)>{{ $cycle->name }} — {{ $cycle->year }}</option>@empty<option>Belum ada siklus</option>@endforelse
                    </select>
                </label>
                @if($isFinance)
                    <label class="text-sm">Unit
                        <select aria-label="Filter unit" wire:model.live="unitFilter" @disabled($monthlyEditId || $authorOpen) class="block w-full rounded-lg border p-2 dark:bg-gray-900">
                            <option value="all">Semua unit</option><option value="unassigned">Tanpa unit</option>
                            @foreach($units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach
                        </select>
                    </label>
                @else
                    <div class="text-sm">Unit<p class="font-semibold mt-2">{{ $units->first()?->name ?? 'Belum ditetapkan' }}</p></div>
                @endif
            </div>
        </div>
        @if(!$cycleCurrent)
            <div class="rounded-xl border p-5 text-sm">Buat organisasi dan siklus anggaran terlebih dahulu melalui Workspace RKA.</div>
        @else
            <div wire:loading.attr="inert" wire:target="selectOrganization,selectCycle,unitFilter">
                <div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-4 space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex flex-wrap gap-1" role="group" aria-label="Tampilan anggaran">
                            @foreach(['monthly'=>'Bulanan','detail'=>'Rincian','summary'=>'Ringkasan'] as $mode=>$label)
                                <x-filament::button type="button" :color="$budgetView===$mode?'primary':'gray'" :outlined="$budgetView!==$mode" :disabled="(bool)$monthlyEditId"
                                    aria-pressed="{{ $budgetView===$mode?'true':'false' }}" wire:click="setBudgetView('{{ $mode }}')">{{ $label }}</x-filament::button>
                            @endforeach
                        </div>
                        <div class="flex flex-wrap gap-2">
                            @if(!$isFinance || ctype_digit($unitFilter))
                                <x-filament::button type="button" color="gray" icon="heroicon-o-arrow-down-tray" wire:click="downloadBudgetExport(false)" wire:loading.attr="disabled" wire:target="downloadBudgetExport">Ekspor Anggaran</x-filament::button>
                                @if(\App\Services\RkaPlatform\DetailBudgetFormat::calendarYear($cycleCurrent))
                                    <x-filament::button type="button" color="gray" wire:click="downloadBudgetExport(true)" wire:loading.attr="disabled" wire:target="downloadBudgetExport">Ekspor Detail</x-filament::button>
                                @endif
                            @endif
                            @if($canWrite && ($isFinance || $units->where('active',true)->isNotEmpty()))
                                <x-filament::button type="button" icon="heroicon-o-plus" wire:click="openAuthor" :disabled="$monthlyEditId!==null || $authorOpen">Tambah rincian</x-filament::button>
                                @if($budgetCategories)
                                    <x-filament::button type="button" color="gray" icon="heroicon-o-arrow-up-tray" wire:click="openImport" :disabled="$monthlyEditId!==null || $authorOpen">Impor XLSX</x-filament::button>
                                    @if((!$isFinance || ctype_digit($unitFilter)) && \App\Services\RkaPlatform\DetailBudgetFormat::calendarYear($cycleCurrent))
                                        <x-filament::button type="button" color="gray" wire:click="copyPreviousYear" :disabled="$monthlyEditId!==null || $authorOpen"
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
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                        <label class="text-sm">Cari uraian / akun
                            <input wire:model.live.debounce.350ms="budgetDraftSearch" @disabled($monthlyEditId) maxlength="180" placeholder="Cari..." class="block w-full rounded-lg border p-2 dark:bg-gray-900" />
                        </label>
                        <label class="text-sm">Kategori
                            <select wire:model.live="categoryFilter" @disabled($monthlyEditId) class="block w-full rounded-lg border p-2 dark:bg-gray-900">
                                <option value="">Semua kategori</option>
                                @foreach($budgetCategories as $category)<option value="{{ $category }}">{{ $category }}</option>@endforeach
                            </select>
                        </label>
                        <label class="text-sm">Status
                            <select wire:model.live="statusFilter" @disabled($monthlyEditId) class="block w-full rounded-lg border p-2 dark:bg-gray-900">
                                <option value="">Semua status</option><option value="draft">Draf</option><option value="approved">Disetujui</option>
                            </select>
                        </label>
                    </div>
                    <p class="text-sm text-gray-500">{{ $totalRows }} rincian sesuai filter · {{ $org->currency }}</p>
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
                            <h3 class="font-medium">Tempel rencana bulanan dari Excel</h3>
                            <p class="text-xs text-gray-500">Salin tepat {{ count($months) }} sel berurutan (tanpa pemisah ribuan). Tempel ke kotak ini, lalu terapkan ke sel. Anggaran belum berubah sampai Simpan bulan.</p>
                            <textarea wire:model="pasteMonths" aria-label="Tempel sel bulan" rows="2" maxlength="2000" class="block w-full rounded-lg border p-2 dark:bg-gray-900"></textarea>
                            <div class="flex flex-wrap gap-2 items-center">
                                <x-filament::button type="button" color="gray" wire:click="applyMonthPaste">Terapkan ke sel</x-filament::button>
                                <x-filament::button type="button" wire:click="saveMonthly" wire:loading.attr="disabled" wire:target="saveMonthly">Simpan bulan</x-filament::button>
                                <x-filament::button type="button" color="gray" wire:click="cancelMonthly">Batal edit bulan</x-filament::button>
                                <span class="text-sm font-medium">Total baru: {{ \App\Support\RkaDecimal::display($this->calculatedMonthlyAmount()) ?: '—' }}</span>
                            </div>
                            @foreach(['monthlyAmounts','budgetSimulation','budgetDraft','linePeriods','total','cycle'] as $field)
                                @error($field)<p class="text-sm text-danger-600" role="alert">{{ $message }}</p>@enderror
                            @endforeach
                        </div>
                    @endif
                    @if($budgetView==='detail')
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
                        <div class="overflow-auto max-w-full rounded-lg border dark:border-gray-700" style="max-height: 65vh" tabindex="0" aria-label="Tabel anggaran dapat digeser">
                            <table class="w-full text-sm whitespace-nowrap" aria-label="{{ $budgetView==='monthly'?'Tabel anggaran bulanan':'Tabel rincian anggaran' }}">
                                <thead class="sticky top-0 z-20 bg-gray-100 dark:bg-gray-800">
                                    <tr>
                                        <th class="sticky left-0 z-30 bg-gray-100 dark:bg-gray-800 text-left p-3" style="min-width: 220px">Uraian / akun</th>
                                        <th class="p-3 text-left">Status</th>
                                        @if($budgetView==='monthly')
                                            @foreach($months as $month=>$label)<th class="p-3 text-right" style="min-width:110px">{{ $label }}</th>@endforeach
                                        @else
                                            <th class="p-3 text-left">Satuan</th><th class="p-3 text-right">Volume</th><th class="p-3 text-right">Harga satuan</th><th class="p-3 text-left">Perhitungan</th>
                                        @endif
                                        <th class="p-3 text-right">Nominal tahunan</th><th class="p-3 text-left">Tindakan</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @php
                                        $detailColumns = $budgetView==='monthly' ? count($months) : 4;
                                        $groups=$lines->groupBy(fn($line)=>json_encode([$line->unit_id,$line->category]));
                                    @endphp
                                    @forelse($groups as $categoryLines)
                                        @php
                                            $first=$categoryLines->first();
                                            $subtotal=\App\Services\RkaPlatform\BudgetTableTotals::visible($cycleCurrent,$categoryLines);
                                        @endphp
                                        <tr class="bg-gray-100 dark:bg-gray-800 font-semibold">
                                            <td class="sticky left-0 z-10 bg-gray-100 dark:bg-gray-800 p-2 whitespace-normal">{{ $unitNames[$first->unit_id]??'Tanpa unit' }} · {{ $first->category }}</td>
                                            <td class="p-2 text-xs text-gray-500">Subtotal halaman</td>
                                            @if($budgetView==='monthly')
                                                @foreach($months as $month=>$label)<td class="p-2 text-right tabular-nums">{{ $subtotal['months']===null?'—':\App\Support\RkaDecimal::display($subtotal['months'][$month]) }}</td>@endforeach
                                            @else<td colspan="4"></td>@endif
                                            <td class="p-2 text-right tabular-nums">{{ \App\Support\RkaDecimal::display($subtotal['amount']) }}</td><td></td>
                                        </tr>
                                        @foreach($categoryLines->groupBy(fn($line)=>\App\Services\RkaPlatform\BudgetDetail::effective($line->metadata,$line->amount)['group']) as $group=>$groupLines)
                                            @if($group!=='')
                                                <tr class="bg-gray-50 dark:bg-gray-800/80">
                                                    <td class="sticky left-0 z-10 bg-gray-50 dark:bg-gray-800 p-2 ps-4 font-medium whitespace-normal">{{ $group }}</td>
                                                    @php $groupTotal=\App\Services\RkaPlatform\BudgetTableTotals::visible($cycleCurrent,$groupLines); @endphp
                                                    <td></td>
                                                    @if($budgetView==='monthly')
                                                        @foreach($months as $month=>$label)<td class="p-2 text-right tabular-nums">{{ $groupTotal['months']===null?'—':\App\Support\RkaDecimal::display($groupTotal['months'][$month]) }}</td>@endforeach
                                                    @else<td colspan="4"></td>@endif
                                                    <td class="p-2 text-right tabular-nums">{{ \App\Support\RkaDecimal::display($groupTotal['amount']) }}</td><td></td>
                                                </tr>
                                            @endif
                                            @foreach($groupLines->groupBy(fn($line)=>\App\Services\RkaPlatform\BudgetDetail::effective($line->metadata,$line->amount)['subgroup']) as $subgroup=>$subgroupLines)
                                                @if($subgroup!=='')
                                                    <tr class="bg-gray-50 dark:bg-gray-800">
                                                        <td class="sticky left-0 z-10 bg-gray-50 dark:bg-gray-800 ps-6 p-2 text-xs font-medium whitespace-normal">{{ $subgroup }}</td>
                                                    @php $groupTotal=\App\Services\RkaPlatform\BudgetTableTotals::visible($cycleCurrent,$subgroupLines); @endphp
                                                    <td></td>
                                                    @if($budgetView==='monthly')
                                                        @foreach($months as $month=>$label)<td class="p-2 text-right tabular-nums">{{ $groupTotal['months']===null?'—':\App\Support\RkaDecimal::display($groupTotal['months'][$month]) }}</td>@endforeach
                                                    @else<td colspan="4"></td>@endif
                                                    <td class="p-2 text-right tabular-nums">{{ \App\Support\RkaDecimal::display($groupTotal['amount']) }}</td><td></td>
                                                    </tr>
                                                @endif
                                                @foreach($subgroupLines as $line)
                                                    @php
                                                        $detail=\App\Services\RkaPlatform\BudgetDetail::effective($line->metadata,$line->amount);
                                                        $periods=\App\Services\RkaPlatform\BudgetPeriodPlan::read($cycleCurrent,$line->period_amounts,$line->amount);
                                                        $editing=$monthlyEditId===$line->id && $budgetView==='monthly';
                                                    @endphp
                                                    <tr wire:key="budget-grid-line-{{ $line->id }}" class="border-b dark:border-gray-700">
                                                        <td class="sticky left-0 z-10 bg-white dark:bg-gray-900 p-2 ps-7 whitespace-normal" style="max-width:250px">
                                                            <span class="font-medium">{{ $line->name }}</span>
                                                            @if($line->account_code)<p class="text-xs text-gray-500">{{ $line->account_code }}</p>@endif
                                                            @if(!$periods)<p class="text-xs text-gray-500">Rencana bulan belum lengkap</p>@endif
                                                        </td>
                                                        <td class="p-2"><x-filament::badge :color="$line->status==='approved'?'success':'gray'">{{ $line->status==='approved'?'Disetujui':'Draf' }}</x-filament::badge></td>
                                                        @if($budgetView==='monthly')
                                                            @foreach($months as $month=>$label)
                                                                <td class="p-2 text-right tabular-nums">
                                                                    @if($editing)
                                                                        <input wire:model.live.blur="monthlyAmounts.{{ $month }}" aria-label="{{ $line->name }} {{ $label }}" inputmode="decimal" maxlength="18" class="w-28 rounded border p-1 text-right dark:bg-gray-900" />
                                                                    @else
                                                                        {{ $periods!==null?\App\Support\RkaDecimal::display($periods[$month]??'0.00'):'—' }}
                                                                    @endif
                                                                </td>
                                                            @endforeach
                                                        @else
                                                            <td class="p-2">{{ $detail['measure'] ?: '—' }}</td><td class="p-2 text-right">{{ $detail['quantity'] ?: '—' }}</td><td class="p-2 text-right">{{ $detail['unit_price'] ?: '—' }}</td><td class="p-2">{{ $detail['calculation'] }}</td>
                                                        @endif
                                                        <td class="p-2 text-right tabular-nums font-medium">{{ \App\Support\RkaDecimal::display($line->amount) }}</td>
                                                        <td class="p-2">
                                                            @if($canWrite)
                                                                <div class="flex flex-wrap gap-2">
                                                                    @if($editing)
                                                                        <span class="text-xs text-gray-500">Sedang diedit</span>
                                                                    @else
                                                                        @if($line->status==='draft')
                                                                            @if($budgetView==='monthly' && $months)
                                                                                <x-filament::button size="sm" color="gray" type="button" wire:click="beginMonthly({{ $line->id }})" :disabled="$monthlyEditId!==null || $authorOpen">Edit bulan</x-filament::button>
                                                                            @endif
                                                                            <x-filament::button size="sm" color="gray" type="button" wire:click="editLine({{ $line->id }})" :disabled="$monthlyEditId!==null || $authorOpen">Koreksi rincian</x-filament::button>
                                                                            @if($isFinance && !$line->isMaker((int)auth()->id()))
                                                                                <x-filament::button size="sm" type="button"  :disabled="$monthlyEditId!==null || $authorOpen" wire:confirm="Setujui versi anggaran ini?" wire:click="approveLine({{ $line->id }}, '{{ \App\Services\RkaPlatform\FinancialApprovalService::reviewFingerprint($line,$cycleCurrent) }}')">Setujui</x-filament::button>
                                                                            @endif
                                                                        @endif
                                                                        <x-filament::button size="sm" color="gray" type="button" wire:click="duplicateLine({{ $line->id }})" :disabled="$monthlyEditId!==null || $authorOpen">Duplikat</x-filament::button>
                                                                    @endif
                                                                </div>
                                                            @endif
                                                        </td>
                                                    </tr>
                                                @endforeach
                                            @endforeach
                                        @endforeach
                                    @empty
                                        <tr><td colspan="{{ $detailColumns+4 }}" class="p-6 text-center text-gray-500">Belum ada anggaran sesuai filter.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <p class="text-xs text-gray-500">Subtotal hanya untuk halaman ini. Pilih Ringkasan untuk total seluruh hasil filter. Tanda — berarti alokasi belum lengkap, bukan nol.</p>
                            <div class="flex items-center gap-2">
                                <x-filament::button size="sm" color="gray" type="button" :disabled="$budgetPage<=1 || $monthlyEditId!==null" wire:click="changePage(-1)">Sebelumnya</x-filament::button>
                                <span class="text-sm">{{ min($budgetPage,$lastPage) }} / {{ $lastPage }}</span>
                                <x-filament::button size="sm" color="gray" type="button" :disabled="$budgetPage>=$lastPage || $monthlyEditId!==null" wire:click="changePage(1)">Berikutnya</x-filament::button>
                            </div>
                        </div>
                    @endif
                    @if($errors->any())
                        <div role="alert" class="rounded-lg border border-red-300 p-3 text-sm text-danger-600">
                            @foreach($errors->all() as $message)<p>{{ $message }}</p>@endforeach
                        </div>
                    @endif
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
