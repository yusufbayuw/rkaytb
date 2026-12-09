<?php

namespace App\Services\RkaPlatform;

class BookAutoContentService
{
    // Only whitelisted block types can bind to a verified frozen snapshot.
    public function table(string $type, array $snapshot): ?array
    {
        $report = $snapshot['financial_report'] ?? null;
        if (!is_array($report)) return null;
        $con = $report['consolidated'] ?? [];
        if (($snapshot['document_kind'] ?? '') === 'planning') {
            $split = array_key_exists('investment',$con);
            if ($type === 'consolidated') {
                return ['headers'=>['Komponen rencana','Nominal'], 'rows'=>[
                    ['Pendapatan anggaran', $con['income']],
                    ['Beban langsung', $con['direct_expense']],
                    ['Sharing Budget (informasi)', $con['sharing']],
                    ['Beban rencana (sesuai kebijakan sharing)', $con['expense']],
                    [$split ? 'Surplus/(Defisit) sebelum investasi' : 'Surplus/(Defisit) rencana', $con['surplus']],
                    ['Pendapatan kategori pengecualian', $con['excluded_income']],
                    ['Surplus tanpa kategori pengecualian', $con['surplus_without_excluded_income']],
                    ...($split ? [
                        ['Anggaran investasi',$con['investment']],
                        ['Total belanja dan investasi',$con['total_spending']],
                        ['Selisih setelah investasi (bukan saldo kas)',$con['balance_after_investment']],
                    ] : []),
                ]];
            }
            if (in_array($type, ['unit_budget','unit_kpi'], true)) {
                return ['headers'=>['Unit','Pendapatan Anggaran',$split ? 'Beban Tanpa Investasi' : 'Beban Anggaran','Sharing Rencana',
                    $split ? 'Surplus Sebelum Investasi' : 'Surplus Rencana','Surplus Tanpa Kategori Pengecualian'], 'rows'=>array_map(fn ($row) => [
                        $row['unit'],$row['plan_income'],$row['plan_expense'],$row['plan_sharing'],
                        $row['plan_surplus'],$row['plan_surplus_without_excluded_income'],
                    ], $report['unit_managerial'])];
            }
            if ($type === 'reconciliation') {
                return ['headers'=>['Validasi perencanaan','Hasil'], 'rows'=>[
                    ['Periode',implode(' s.d. ', $report['period'])],
                    [!empty($snapshot['is_draft']) ? 'Rincian tersimpan' : 'Rincian disetujui',$report['budget_count']],
                    ['Rincian tanpa rencana bulanan',$report['missing_schedule_count']],
                    ['Sharing sudah termasuk beban',$report['profile']['sharing_already_in_expense'] ? 'Ya' : 'Tidak'],
                    ...(($snapshot['reporting_schema_version'] ?? 0) >= 10 ? [
                        ['Proyeksi kas',($report['cash_projection']['status'] ?? '') === 'available'
                            ? 'Tersedia — skenario berdasarkan jadwal anggaran' : ($report['cash_projection']['message'] ?? 'Belum tersedia')],
                    ] : []),
                    ...(($snapshot['reporting_schema_version'] ?? 0)>=12 ? [
                        ['Timeline program kerja',$report['program_timeline']['notice'] ?? 'Belum tersedia'],
                    ] : []),
                    ...(($snapshot['reporting_schema_version'] ?? 0)>=13 ? [
                        ['Narasi terverifikasi',$snapshot['verified_narratives']['notice'] ?? 'Belum tersedia'],
                    ] : []),
                    ['Hash sumber anggaran',$snapshot['planning_source_hash']],
                    ['Cakupan',$report['note']],
                ]];
            }
        }
        if ($type === 'consolidated') {
            return ['headers' => ['Komponen','Nominal'], 'rows' => [
                ['Pendapatan bruto', $con['gross_income'] ?? '0.00'],
                ['Eliminasi pendapatan internal', $con['eliminated_internal_income'] ?? '0.00'],
                ['Pendapatan konsolidasi', $con['income'] ?? '0.00'],
                ['Beban bruto', $con['gross_expense'] ?? '0.00'],
                ['Eliminasi beban internal', $con['eliminated_internal_expense'] ?? '0.00'],
                ['Beban konsolidasi', $con['expense'] ?? '0.00'],
                ['Surplus/(Defisit) konsolidasi', $con['surplus'] ?? '0.00'],
                ['Pendapatan pengecualian (konfigurasi profil)', $con['excluded_external_income'] ?? '0.00'],
                ['Surplus tanpa kategori pendapatan pengecualian', $con['surplus_without_excluded_income'] ?? ($con['surplus'] ?? '0.00')],
            ]];
        }
        if (in_array($type, ['unit_budget', 'unit_kpi'], true)) {
            $rows = [];
            foreach (($report['unit_managerial'] ?? []) as $item) {
                $rows[] = [
                    $item['unit'] ?? '',
                    $item['plan_income'] ?? '0.00', $item['plan_expense'] ?? '0.00',
                    $item['plan_sharing'] ?? '0.00', $item['plan_surplus'] ?? '0.00',
                    $item['actual_surplus'] ?? '0.00', $item['variance'] ?? '0.00',
                    $item['plan_surplus_without_excluded_income'] ?? '0.00',
                    $item['actual_surplus_without_excluded_income'] ?? '0.00',
                ];
            }
            return ['headers' => ['Unit','Pendapatan Anggaran','Beban Anggaran',
                'Sharing Rencana','Surplus Rencana','Surplus Aktual','Deviasi',
                'Rencana Tanpa Kategori Pengecualian','Aktual Tanpa Kategori Pengecualian'], 'rows' => $rows];
        }
        if ($type === 'shared_cost') {
            $rows = [];
            $names = [];
            foreach (($snapshot['units'] ?? []) as $unit) $names[(string)$unit['id']] = $unit['name'];
            foreach (($snapshot['shared_pools'] ?? []) as $pool) {
                foreach (($pool['allocations'] ?? []) as $unitId => $amount) {
                    $rows[] = [$pool['code'] ?? '', $pool['name'] ?? '',
                        $pool['method'] ?? '', $names[(string)$unitId] ?? (string)$unitId,
                        (string)$amount, ...(!empty($snapshot['is_draft']) ? [$pool['approval_status'] ?? 'Belum disetujui'] : [])];
                }
            }
            return ['headers' => ['Pool','Nama','Metode','Penerima','Alokasi', ...(!empty($snapshot['is_draft']) ? ['Persetujuan pusat'] : [])], 'rows' => $rows];
        }
        if ($type === 'reconciliation') {
            $closing = $snapshot['closing'] ?? [];
            return ['headers' => ['Pemeriksaan','Hasil'], 'rows' => [
                ['Periode', implode(' s.d. ', $report['period'] ?? [])],
                ['Baris jurnal posted', $report['posted_line_count'] ?? 0],
                ['Jumlah sumber jurnal', $report['source_batch_count'] ?? 0],
                ['Jumlah blocker setelah verifikasi', $report['blocker_count'] ?? 0],
                ['Jumlah pengecualian administratif disetujui', $report['approved_exception_count'] ?? 0],
                ['Nilai anggaran dikecualikan (mata uang organisasi)',
                    app(SharedCostAllocator::class)->fromMinor((int)($report['excluded_budget_minor'] ?? 0))],
                ['Versi closing', $closing['version'] ?? ''],
                ['Hash sumber', $closing['source_hash'] ?? ''],
                ['Hash laporan', $closing['report_hash'] ?? ''],
            ]];
        }
        return null;
    }

    /** Presentation-only executive summary; use the same frozen financial facts as the detailed tables. */
    public function executiveSummary(array $snapshot): ?array
    {
        if (($snapshot['document_kind'] ?? '') !== 'planning' || ($snapshot['reporting_schema_version'] ?? 0)<14) return null;
        $report = $snapshot['financial_report'];
        $con = $report['consolidated'];
        $split = array_key_exists('investment',$con);
        $cash = $report['cash_projection'];
        $hasBudget = $report['budget_count']>0;
        $amount = fn ($key) => $hasBudget ? $con[$key] : '';
        $rows = [
            ['Pendapatan anggaran',$amount('income')],
            ['Beban rencana (sharing sesuai kebijakan)',$amount('expense')],
            [$split ? 'Surplus/(Defisit) sebelum investasi' : 'Surplus/(Defisit) rencana',$amount('surplus')],
            ['Surplus tanpa kategori pendapatan pengecualian',$amount('surplus_without_excluded_income')],
            ...($split ? [
                ['Anggaran investasi',$amount('investment')],
                ['Selisih setelah investasi (bukan saldo kas)',$amount('balance_after_investment')],
            ] : []),
            ...(($cash['status'] ?? '')==='available' ? [['Proyeksi saldo akhir kas',$cash['closing_balance']]] : []),
        ];
        return [
            'title'=>'Ringkasan eksekutif keuangan','headers'=>['Indikator rencana','Nominal ('.$snapshot['currency'].')'],
            'rows'=>$rows,'money_columns'=>[1],'subtotal_rows'=>$split ? [2,5] : [2],'widths'=>[68,32],
            'notice'=>!empty($snapshot['is_draft'])
                ? 'DRAF - BELUM DISAHKAN. Ringkasan dari anggaran tersimpan, termasuk draf; bukan realisasi.'
                : 'Ringkasan dari anggaran perencanaan yang diterbitkan, bukan realisasi atau laporan konsolidasi akuntansi.',
            'coverage'=>[
                ($hasBudget ? $report['budget_count'].' rincian anggaran; '.$report['missing_schedule_count'].' tanpa alokasi bulanan.'
                    : 'Belum ada rincian anggaran; nominal tidak ditampilkan.'),
                $split ? 'Investasi disajikan terpisah dari biaya.' : 'Investasi belum dipisahkan dalam profil anggaran.',
                'Proyeksi kas: '.(($cash['status'] ?? '')==='available'
                    ? $cash['deficit_months'].' bulan dengan saldo akhir negatif; skenario kas berbasis anggaran.'
                    : ($cash['message'] ?? 'Belum tersedia.')),
                'Timeline: '.$report['program_timeline']['counts']['scheduled'].' rincian dengan jadwal kegiatan.',
                'Narasi: '.$snapshot['verified_narratives']['counts']['included'].' dari '.$snapshot['verified_narratives']['counts']['instances'].
                    ' pertanyaan terverifikasi; '.$snapshot['verified_narratives']['counts']['unavailable'].' belum tersedia/berkonflik; '.
                    $snapshot['verified_narratives']['counts']['invalid'].' sumber tidak valid.',
                'Ringkasan ini tidak menggantikan narasi kebijakan, keputusan organ, atau laporan realisasi.',
            ],
            'scope'=>$report['note'],
        ];
    }

    /** Print the wide financial report in readable groups; the workbook keeps all columns. */
    public function printTables(string $type, array $snapshot): array
    {
        $table = $this->table($type, $snapshot);
        if (!$table) return [];
        if (($snapshot['reporting_schema_version'] ?? 1) < 3) return [$table];
        if (in_array($type, ['unit_budget', 'unit_kpi'], true)) {
            $tables = [];
            $groups = ($snapshot['document_kind'] ?? '') === 'planning' ? [
                ['Anggaran dan Sharing Budget', [0, 1, 2, 3]],
                ['Surplus rencana', [0, 4, 5]],
            ] : [
                ['Anggaran dan Sharing Budget', [0, 1, 2, 3]],
                ['Surplus dan deviasi', [0, 4, 5, 6]],
                ['Surplus tanpa kategori pendapatan pengecualian', [0, 7, 8]],
            ];
            // The expanded surplus table already includes both variants and the excluded amount.
            if (($snapshot['document_kind'] ?? '') === 'planning' && isset($snapshot['financial_report']['catalog']['surplus_units'])) {
                $groups = [$groups[0]];
            }
            foreach ($groups as [$title, $columns]) {
                $tables[] = [
                    'title' => $title,
                    'headers' => array_map(fn ($i) => $table['headers'][$i], $columns),
                    'rows' => array_map(fn ($row) => array_map(fn ($i) => $row[$i], $columns), $table['rows']),
                    'money_columns' => range(1, count($columns) - 1),
                ];
            }
            return [...$tables, ...$this->catalogTables($type, $snapshot)];
        }
        $table['money_columns'] = match ($type) { 'consolidated' => [1], 'shared_cost' => [4], default => [] };
        $catalog = $this->catalogTables($type,$snapshot);
        if ($type === 'shared_cost' && ($snapshot['document_kind'] ?? '') === 'planning' &&
            ($snapshot['reporting_schema_version'] ?? 0) >= 8 && !$table['rows'] && $catalog) {
            // No empty detail table: the zero-allocation summary is sufficient.
            return $catalog;
        }
        return [$table, ...$catalog];
    }

    public function catalogTables(string $type, array $snapshot): array
    {
        if (($snapshot['document_kind'] ?? '') !== 'planning') {
            if (!in_array($type,['unit_budget','unit_kpi'],true)) return [];
            $units = $snapshot['financial_report']['unit_managerial'] ?? [];
            if (!$units || !array_key_exists('plan_investment',$units[0])) return [];
            $rows = array_map(fn ($unit) => [$unit['unit'],$unit['plan_investment'],
                $unit['plan_total_spending'],$unit['plan_balance_after_investment']],$units);
            return [[
                'title'=>'Pagu investasi dan total belanja (realisasi investasi belum tersedia)',
                'sheet'=>'Pagu Investasi','headers'=>['Unit','Pagu investasi','Total belanja dan investasi','Selisih setelah investasi'],
                'rows'=>$rows,'money_columns'=>[1,2,3],'decimal_columns'=>[],'subtotal_rows'=>[],
            ]];
        }
        if (($snapshot['reporting_schema_version'] ?? 1) < 6) return [];
        $catalog = $snapshot['financial_report']['catalog'] ?? [];
        $keys = match ($type) {
            'consolidated'=>['income_categories','expense_categories','investment_categories'],
            'unit_budget','unit_kpi'=>['income_units','expense_units','surplus_units','ratios','investment_units','investment_balance'],
            'shared_cost'=>['sharing_units'],
            default=>[],
        };
        $tables = array_values(array_filter(array_map(fn ($key) => $catalog[$key] ?? null, $keys)));
        if ($type === 'consolidated' && ($snapshot['reporting_schema_version'] ?? 0) >= 8) {
            $history = $snapshot['financial_report']['historical'] ?? [];
            foreach (['history_revision','history_year','history_actual','history_attainment','history_sources'] as $key) {
                if (isset($history[$key])) $tables[] = $history[$key];
            }
        }
        if ($type === 'consolidated' && ($snapshot['reporting_schema_version'] ?? 0) >= 10) {
            foreach ($snapshot['financial_report']['cash_projection']['tables'] ?? [] as $table) $tables[] = $table;
        }
        if (in_array($type,['unit_budget','unit_kpi'],true) && ($snapshot['reporting_schema_version'] ?? 0) >= 9) {
            $history = $snapshot['financial_report']['historical'] ?? [];
            foreach (['history_revision_units','history_revision_categories','history_year_units','history_year_categories','history_actual_units'] as $key) {
                if (isset($history[$key])) $tables[] = $history[$key];
            }
        }
        return $tables;
    }

    /** Only frozen, approved budget schedules; never read live budgets or infer a monthly target. */
    public function timeline(array $snapshot): ?array
    {
        if (($snapshot['reporting_schema_version'] ?? 1) < 3) return null;
        $period = $snapshot['financial_report']['period'] ?? [];
        if (count($period) !== 2) return null;
        $cycle = new \App\Models\RkaPlatform\Cycle(['starts_on' => $period[0], 'ends_on' => $period[1]]);
        $names = [];
        foreach ($snapshot['units'] ?? [] as $unit) $names[(string) $unit['id']] = $unit['name'];
        $rows = [];
        $planned = $missing = $invalid = 0;
        foreach ($snapshot['budgets'] ?? [] as $budget) {
            $unit = $names[(string) ($budget['unit_id'] ?? '')] ?? 'Tanpa unit';
            $name = implode(' · ', array_filter([$budget['account_code'] ?? '', $budget['name'] ?? ''], fn ($value) => $value !== ''));
            $raw = $budget['period_amounts'] ?? null;
            $plan = BudgetPeriodPlan::read($cycle, $raw, (string) ($budget['amount'] ?? '0.00'));
            if ($plan === null) {
                $hasSchedule = BudgetPeriodPlan::hasSchedule($raw);
                $hasSchedule ? $invalid++ : $missing++;
                $rows[] = [$unit, $name, $hasSchedule ? 'Rincian tidak valid' : 'Belum tersedia', ''];
                continue;
            }
            $planned++;
            $hasAllocation = false;
            foreach ($plan as $month => $value) {
                if (bccomp($value, '0', 2) === 0) continue;
                $rows[] = [$unit, $name, $month, $value];
                $hasAllocation = true;
            }
            if (!$hasAllocation) $rows[] = [$unit, $name, 'Tanpa alokasi', '0.00'];
        }
        return [
            'headers' => ['Unit', 'Uraian anggaran', 'Bulan / status', 'Alokasi'],
            'rows' => $rows, 'money_columns' => [3],
            'planned' => $planned,
            'notice' => "Rencana bulanan valid: {$planned} baris; belum tersedia: {$missing}; rincian tidak valid: {$invalid}. ".
                (!empty($snapshot['is_draft']) ? 'Alokasi eksplisit dari anggaran tersimpan (termasuk draf).' : 'Hanya alokasi eksplisit dari anggaran disetujui.').' Bukan bukti kegiatan terlaksana; Sharing Budget terpisah tidak diprorata.',
        ];
    }

    // A true rendered bitmap chart shared by PDF and DOCX, based solely on frozen report data.
    public function chartPng(array $snapshot): ?string
    {
        if (!extension_loaded('gd')) return null;
        $rows = array_slice($snapshot['financial_report']['unit_managerial'] ?? [], 0, 12);
        if (!$rows) return null;
        $width = 1040;
        $height = 95 + count($rows) * 50;
        $image = imagecreatetruecolor($width, $height);
        $white = imagecolorallocate($image, 255, 255, 255);
        $navy = imagecolorallocate($image, 29, 57, 88);
        $teal = imagecolorallocate($image, 19, 128, 130);
        $grey = imagecolorallocate($image, 110, 122, 137);
        $line = imagecolorallocate($image, 219, 225, 231);
        imagefill($image, 0, 0, $white);
        $planning = ($snapshot['document_kind'] ?? '') === 'planning';
        imagestring($image, 5, 18, 18, $planning ? 'Surplus Rencana (per unit)' : 'Surplus Rencana vs Aktual (per unit)', $navy);
        imagestring($image, 3, 20, 48, 'Rencana', $navy);
        imagefilledrectangle($image, 77, 50, 102, 58, $navy);
        if (!$planning) {
            imagestring($image, 3, 130, 48, 'Aktual', $teal);
            imagefilledrectangle($image, 178, 50, 203, 58, $teal);
        }

        $max = 1.0;
        foreach ($rows as $row) {
            $max = max($max, abs((float)($row['plan_surplus'] ?? 0)),
                abs((float)($row['actual_surplus'] ?? 0)));
        }
        $center = 615;
        imageline($image, $center, 78, $center, $height - 12, $grey);
        foreach ($rows as $i => $row) {
            $y = 92 + $i * 50;
            $label = mb_strimwidth((string)($row['unit'] ?? ''), 0, 32, '...', 'UTF-8');
            imagestring($image, 3, 18, $y + 9, $label, $navy);
            imageline($image, 18, $y + 43, $width - 15, $y + 43, $line);
            foreach (($planning ? ['plan_surplus'=>[$navy,$y+15]] : ['plan_surplus' => [$navy, $y + 6], 'actual_surplus' => [$teal, $y + 24]]) as $key => [$color,$top]) {
                $value = (float)($row[$key] ?? 0);
                $length = (int)round(min(1.0, abs($value) / $max) * 395);
                if ($length === 0) continue;
                if ($value >= 0) imagefilledrectangle($image, $center, $top, $center + $length, $top + 12, $color);
                else imagefilledrectangle($image, $center - $length, $top, $center, $top + 12, $color);
            }
        }
        ob_start();
        imagepng($image);
        $content = ob_get_clean();
        imagedestroy($image);
        return is_string($content) ? $content : null;
    }
}
