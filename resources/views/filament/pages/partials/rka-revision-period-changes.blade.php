@if(!empty($row['activity_only']))
    <div class="mt-2 space-y-1 text-xs">
        <p class="font-medium">Koreksi jadwal kegiatan saja</p>
        <p>Semula: {{ !empty($row['baseline_activity_invalid']) ? 'Tidak valid' : (empty($row['baseline_activity']) ? 'Belum ditetapkan' : implode(', ',$row['baseline_activity'])) }}</p>
        <p>Usulan: {{ empty($row['proposed_activity']) ? 'Belum ditetapkan' : implode(', ',$row['proposed_activity']) }}</p>
        <p>Nominal dan jadwal pembayaran tetap.</p>
    </div>
@elseif(isset($row['baseline_periods'], $row['proposed_periods']))
    <div class="mt-2 space-y-1 text-xs">
        <p class="font-medium">Perubahan rencana bulanan</p>
        @foreach($row['proposed_periods'] as $month => $amount)
            @if(bccomp($row['baseline_periods'][$month] ?? '0.00', $amount, 2) !== 0)
                <p>{{ $month }} · Rp {{ \App\Support\RkaDecimal::display($row['baseline_periods'][$month] ?? '0.00') }} → Rp {{ \App\Support\RkaDecimal::display($amount) }}</p>
            @endif
        @endforeach
    </div>
@endif
