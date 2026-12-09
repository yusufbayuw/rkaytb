<details open wire:ignore.self class="mt-3 space-y-2 rounded-lg border p-3 dark:border-gray-600">
    <summary class="cursor-pointer font-medium">Pratinjau RKA perencanaan</summary>
    @php
        $report = $planningBookPreview['financial_report'];
        $total = $report['consolidated'];
    @endphp
    <p class="text-sm">{{ $report['budget_count'] }} rincian disetujui · {{ $report['missing_schedule_count'] }} rincian tanpa jadwal bulanan.</p>
    <p class="text-xs text-gray-600 dark:text-gray-300">{{ $report['note'] }}</p>
    <dl class="grid gap-2 sm:grid-cols-3 text-sm">
        @foreach(['Pendapatan'=>'income',(isset($total['investment']) ? 'Beban tanpa investasi' : 'Beban rencana')=>'expense',
            (isset($total['investment']) ? 'Surplus sebelum investasi' : 'Surplus rencana')=>'surplus'] as $label => $key)
            <div><dt>{{ $label }}</dt><dd class="font-semibold">{{ \App\Support\RkaDecimal::display($total[$key]) }}</dd></div>
        @endforeach
    </dl>
    @if(isset($total['investment']))
        <dl class="grid gap-2 sm:grid-cols-3 text-sm">
            @foreach(['Investasi'=>'investment','Total belanja dan investasi'=>'total_spending','Selisih setelah investasi'=>'balance_after_investment'] as $label => $key)
                <div><dt>{{ $label }}</dt><dd class="font-semibold">{{ \App\Support\RkaDecimal::display($total[$key]) }}</dd></div>
            @endforeach
        </dl>
    @endif
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead><tr><th class="p-1 text-left">Unit</th><th class="p-1 text-right">Pendapatan</th><th class="p-1 text-right">Belanja</th><th class="p-1 text-right">Sharing</th><th class="p-1 text-right">Surplus</th></tr></thead>
            <tbody>
                @foreach($report['unit_managerial'] as $row)
                    <tr class="border-t dark:border-gray-600">
                        <td class="p-1">{{ $row['unit'] }}</td>
                        @foreach(['plan_income','plan_expense','plan_sharing','plan_surplus'] as $key)
                            <td class="p-1 text-right whitespace-nowrap">{{ \App\Support\RkaDecimal::display($row[$key]) }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if(isset($report['program_timeline']))
        @php $program = $report['program_timeline']; @endphp
        <details wire:ignore.self class="rounded-lg border p-3 dark:border-gray-600">
            <summary class="cursor-pointer text-sm font-medium">Timeline program kerja · {{ $program['counts']['scheduled'] }} rincian terjadwal</summary>
            <p class="mt-2 text-xs text-gray-500">{{ $program['notice'] }}</p>
            @if($program['rows'])
                <div class="mt-2 min-w-0 max-w-full max-h-96 overflow-auto" tabindex="0" aria-label="Seluruh jadwal kegiatan">
                    <table class="w-full text-sm">
                        <thead><tr><th class="p-1 text-left">Unit / kegiatan</th><th class="p-1 text-left">Bulan pelaksanaan</th></tr></thead>
                        <tbody>
                            @foreach($program['rows'] as $activity)
                                <tr class="border-t dark:border-gray-600">
                                    <td class="p-1">{{ $activity['unit'] }}<p class="text-xs">{{ $activity['name'] }}</p></td>
                                    <td class="p-1">{{ $activity['months'] ? implode(', ',$activity['months']) : $activity['status'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </details>
    @endif
    @if(isset($report['cash_projection']))
        @php $cash = $report['cash_projection']; @endphp
        @if($cash['status'] === 'available')
            <p class="text-sm font-medium">Proyeksi saldo akhir kas: {{ \App\Support\RkaDecimal::display($cash['closing_balance']) }} · {{ $cash['deficit_months'] }} bulan saldo negatif (skenario anggaran).</p>
        @else
            <p class="text-xs text-gray-500">Proyeksi kas: {{ $cash['message'] }}</p>
        @endif
    @endif
    <p class="text-xs text-gray-500">Sharing {{ $report['profile']['sharing_already_in_expense'] ? 'sudah termasuk belanja' : 'ditambahkan pada beban rencana' }}. Realisasi tidak disajikan di dokumen perencanaan.</p>
</details>
