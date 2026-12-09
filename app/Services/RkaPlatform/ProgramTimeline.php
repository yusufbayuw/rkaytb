<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\Cycle;

/** The same frozen, non-financial schedule drives the preview and all exports. */
class ProgramTimeline
{
    public function build(Cycle $cycle,array $snapshot): array
    {
        $months = array_keys(BudgetPeriodPlan::months($cycle));
        $units = array_column($snapshot['units'] ?? [],null,'id');
        $rows = [];
        $counts = ['scheduled'=>0,'missing'=>0,'invalid'=>0];
        foreach ($snapshot['budgets'] ?? [] as $line) {
            $raw = $line[BudgetActivityPlan::KEY] ?? null;
            if ($raw === null) { $counts['missing']++; continue; }
            $plan = BudgetActivityPlan::read($cycle,$raw);
            $counts[$plan === null ? 'invalid' : 'scheduled']++;
            $unit = $units[$line['unit_id'] ?? ''] ?? null;
            $rows[] = [
                'unit_id'=>$line['unit_id'] ?? null,
                'unit'=>$unit ? $unit['code'].' · '.$unit['name'] : 'Tanpa unit',
                'category'=>$line['category'],
                'name'=>$line['name'],
                'account'=>$line['account_code'] ?? '',
                'months'=>$plan ?? [],
                'status'=>$plan === null ? 'Tidak valid' : 'Direncanakan',
                'approval'=>!empty($snapshot['is_draft']) ? ($line['approval_status'] ?? 'Belum disetujui') : null,
            ];
        }
        return [
            'months'=>$months,'rows'=>$rows,'counts'=>$counts,
            'notice'=>'Timeline hanya memuat rincian dengan jadwal kegiatan yang ditetapkan secara eksplisit. X = rencana pelaksanaan, bukan status realisasi. Sel kosong pada jadwal valid = tidak dijadwalkan. '.
                $counts['scheduled'].' rincian terjadwal; '.$counts['missing'].' rincian anggaran tanpa penetapan kegiatan; '.$counts['invalid'].' jadwal tidak valid. '.
                'Bulan alokasi uang tidak dianggap waktu kegiatan kecuali disalin dan dikonfirmasi oleh penyusun. Rincian tanpa kegiatan (misalnya gaji) tidak wajib memiliki jadwal kegiatan.',
        ];
    }

    private function data(array $snapshot): ?array
    {
        if (($snapshot['document_kind'] ?? '') !== 'planning' || ($snapshot['reporting_schema_version'] ?? 0)<12) return null;
        return $snapshot['financial_report']['program_timeline'] ?? null;
    }

    public function table(array $snapshot): ?array
    {
        $timeline = $this->data($snapshot);
        if (!$timeline || !$timeline['rows'] || !$timeline['months']) return null;
        return [
            'headers'=>['Unit','Kategori','Akun','Kegiatan','Status',...$timeline['months']],
            'rows'=>array_map(fn ($row)=>[
                $row['unit'],$row['category'],$row['account'],$row['name'],
                $row['status'].($row['approval'] ? ' · '.$row['approval'] : ''),
                ...array_map(fn ($month)=>in_array($month,$row['months'],true) ? 'X' : '',$timeline['months']),
            ],$timeline['rows']),
            'money_columns'=>[],'notice'=>$timeline['notice'],
        ];
    }

    public function printGroups(array $snapshot): array
    {
        $timeline = $this->data($snapshot);
        if (!$timeline || !$timeline['rows']) return [];
        $groups = [];
        foreach ($timeline['rows'] as $row) $groups[$row['unit_id'] ?? 'none'][] = $row;
        $result = [];
        foreach ($groups as $rows) {
            $tables = [];
            foreach (array_chunk($timeline['months'],12) as $months) {
                $tables[] = [
                    'title'=>'Timeline kegiatan · '.$months[0].' s.d. '.end($months),
                    'headers'=>['Kategori','Akun','Kegiatan','Status',...$months],
                    'rows'=>array_map(fn ($row)=>[
                        $row['category'],$row['account'],$row['name'],
                        $row['status'].($row['approval'] ? ' · '.$row['approval'] : ''),
                        ...array_map(fn ($month)=>in_array($month,$row['months'],true) ? 'X' : '',$months),
                    ],$rows),
                    'money_columns'=>[],'subtotal_rows'=>[],
                    'widths'=>[9,8,25,12,...array_fill(0,count($months),46/count($months))],
                ];
            }
            if ($tables) $result[] = ['title'=>$rows[0]['unit'],'tables'=>$tables,
                'heading'=>'Lampiran · Timeline program kerja','notice'=>$timeline['notice']];
        }
        return $result;
    }
}
