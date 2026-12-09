<section aria-label="Monitoring dan evaluasi anggaran" class="mt-3 space-y-3 rounded-lg border p-3 dark:border-gray-600">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h4 class="font-semibold">Monitoring dan evaluasi anggaran</h4>
        <x-filament::badge :color="in_array($monitoring['status'], ['closed','verified'], true) ? 'success' : 'gray'">
            {{ match($monitoring['status']) {
                'closed' => 'Snapshot closing',
                'verified' => 'Rekonsiliasi terverifikasi',
                'unavailable' => 'Belum tersedia',
                default => 'Pratinjau',
            } }}
        </x-filament::badge>
    </div>
    <p class="text-xs text-gray-600 dark:text-gray-300">{{ $monitoring['notice'] }}</p>
    @if(($monitoring['blocker_count'] ?? 0) > 0)
        <p class="text-xs font-medium text-amber-700 dark:text-amber-300">Data belum lengkap atau masih memiliki {{ $monitoring['blocker_count'] }} masalah rekonsiliasi. Gunakan sebagai indikasi sementara; periksa detail rekonsiliasi di bawah.</p>
    @endif
    @if($monitoring['rows'])
        @php $amount = static fn ($value) => $value === null ? '—' : \App\Support\RkaDecimal::display($value); @endphp
        <p class="text-xs text-gray-600 dark:text-gray-300">
            Mata uang: {{ $monitoring['currency'] }}. Sisa pagu = beban rencana satu siklus dikurangi realisasi beban yang tersedia. Angka manajerial per unit mencakup biaya internal; bukan total konsolidasi organisasi.
        </p>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left">
                        <th scope="col" class="p-2">Unit</th>
                        <th scope="col" class="p-2 text-right">Pendapatan rencana</th>
                        <th scope="col" class="p-2 text-right">Pendapatan aktual</th>
                        <th scope="col" class="p-2 text-right">Pagu beban</th>
                        <th scope="col" class="p-2 text-right">Beban aktual</th>
                        <th scope="col" class="p-2 text-right">Sisa pagu</th>
                        @if(!empty($monitoring['investment_separated']))<th scope="col" class="p-2 text-right">Pagu investasi</th>@endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($monitoring['rows'] as $entry)
                        <tr class="border-t dark:border-gray-700">
                            <th scope="row" class="p-2 text-left font-medium">{{ $entry['unit'] }}</th>
                            <td class="p-2 text-right tabular-nums">{{ $amount($entry['plan_income']) }}</td>
                            <td class="p-2 text-right tabular-nums">{{ $amount($entry['actual_income']) }}</td>
                            <td class="p-2 text-right tabular-nums">{{ $amount($entry['plan_expense']) }}</td>
                            <td class="p-2 text-right tabular-nums">{{ $amount($entry['actual_expense']) }}</td>
                            <td class="p-2 text-right tabular-nums {{ $entry['remaining'] !== null && bccomp($entry['remaining'], '0', 2) < 0 ? 'font-semibold text-red-700 dark:text-red-300' : '' }}">{{ $amount($entry['remaining']) }}</td>
                            @if(!empty($monitoring['investment_separated']))<td class="p-2 text-right tabular-nums">{{ $amount($entry['plan_investment'] ?? null) }}</td>@endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="text-xs text-gray-500">— = belum tersedia. Rencana adalah pagu seluruh siklus, bukan target bulan yang diprorata.</p>
        @foreach($monitoring['rows'] as $entry)
            @if($entry['months'])
                <details wire:ignore.self wire:key="monev-months-{{ $loop->index }}" class="rounded-lg border p-2 dark:border-gray-600">
                    <summary class="cursor-pointer py-1 text-sm font-medium">Rencana dan realisasi bulanan — {{ $entry['unit'] }}</summary>
                    @if($entry['missing_period_lines'] > 0 || $entry['sharing_unscheduled'])
                        <p class="mt-2 text-xs text-amber-700 dark:text-amber-300">
                            @if($entry['missing_period_lines'] > 0){{ $entry['missing_period_lines'] }} baris belum memiliki rencana bulanan yang valid. @endif
                            @if($entry['sharing_unscheduled'])Sharing Budget terpisah belum memiliki jadwal bulanan. @endif
                            Target terkait tidak ditampilkan jika belum lengkap.
                        </p>
                    @endif
                    <div class="overflow-x-auto">
                        <table class="w-full text-xs">
                            <thead>
                                <tr class="text-left">
                                    <th scope="col" class="p-2">Bulan</th>
                                    <th scope="col" class="p-2 text-right">Target pendapatan</th>
                                    <th scope="col" class="p-2 text-right">Pendapatan aktual</th>
                                    <th scope="col" class="p-2 text-right">Target beban</th>
                                    <th scope="col" class="p-2 text-right">Beban aktual</th>
                                    <th scope="col" class="p-2 text-right">Selisih beban</th>
                                    <th scope="col" class="p-2 text-right">Surplus/defisit aktual</th>
                                    <th scope="col" class="p-2">Rencana kegiatan</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($entry['months'] as $month)
                                    <tr class="border-t dark:border-gray-700">
                                        <th scope="row" class="p-2 text-left">{{ $month['month'] }}</th>
                                        <td class="p-2 text-right tabular-nums">{{ $amount($month['plan_income']) }}</td>
                                        <td class="p-2 text-right tabular-nums">{{ $amount($month['income']) }}</td>
                                        <td class="p-2 text-right tabular-nums">{{ $amount($month['plan_expense']) }}</td>
                                        <td class="p-2 text-right tabular-nums">{{ $amount($month['expense']) }}</td>
                                        <td class="p-2 text-right tabular-nums {{ $month['variance_expense'] !== null && bccomp($month['variance_expense'], '0', 2) < 0 ? 'font-semibold text-red-700 dark:text-red-300' : '' }}">{{ $amount($month['variance_expense']) }}</td>
                                        <td class="p-2 text-right tabular-nums">{{ $amount($month['balance']) }}</td>
                                        <td class="p-2 min-w-32">
                                            @if($month['activity_count'])
                                                <details>
                                                    <summary class="cursor-pointer">{{ $month['activity_count'] }} baris anggaran</summary>
                                                    @foreach($month['activities'] as $activity)
                                                        <p class="mt-1 break-words">{{ $activity['name'] }} · {{ $amount($activity['amount']) }}</p>
                                                    @endforeach
                                                    @if($month['activity_count'] > count($month['activities']))
                                                        <p class="mt-1 text-gray-500">+{{ $month['activity_count'] - count($month['activities']) }} lainnya (lihat data anggaran).</p>
                                                    @endif
                                                </details>
                                            @else —
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @endif
        @endforeach
        <p class="text-xs text-gray-500">Realisasi tanpa jurnal posted terpetakan dari batch terverifikasi ditandai —, bukan nol. Target hanya ditampilkan jika rencana terkait lengkap. Selisih beban = target bulanan dikurangi realisasi tersedia. Rencana kegiatan menunjukkan jadwal alokasi baris belanja, bukan status pelaksanaan fisik.</p>
    @endif
</section>
