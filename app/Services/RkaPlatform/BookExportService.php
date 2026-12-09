<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\Book;
use App\Support\RkaDecimal;
use Dompdf\Dompdf;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Chart\{Chart, DataSeries, DataSeriesValues, Legend, PlotArea, Title};
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;
use RuntimeException;

class BookExportService
{
    private function blocks(): BookAutoContentService
    {
        return app(BookAutoContentService::class);
    }

    public function export(Book $book, string $format): StreamedResponse
    {
        if ($book->status !== 'published' || !is_array($book->snapshot)) {
            throw new RuntimeException('Hanya snapshot buku terbit yang dapat diekspor.');
        }
        if (!in_array($format, ['docx','pdf','xlsx'], true)) {
            throw new RuntimeException('Format belum didukung.');
        }
        return $this->renderSnapshot($book->snapshot, $format, $book->id);
    }

    public function exportDraft(Book $book, int $actor, string $format): StreamedResponse
    {
        return $this->renderSnapshot(app(PlanningBookDraft::class)->capture($book, $actor), $format, $book->id);
    }

    private function renderSnapshot(array $snapshot, string $format, int $id): StreamedResponse
    {
        if (!in_array($format, ['docx','pdf','xlsx'], true)) throw new RuntimeException('Format belum didukung.');
        $draft = !empty($snapshot['is_draft']);
        $name = ($draft ? 'DRAF-rka-' : 'rka-book-').$id.'-'.substr((string)$snapshot['sha256'], 0, 10).'.'.$format;
        if ($format === 'pdf') {
            if (!class_exists(Dompdf::class)) throw new RuntimeException('PDF renderer tidak tersedia.');
            $groups = app(BudgetAppendix::class)->printGroups($snapshot);
            $groups = array_merge($groups,app(ProgramTimeline::class)->printGroups($snapshot));
            $pdf = $this->renderPdf($this->html($snapshot, (bool)$groups), 'a4', 'portrait');
            if ($groups) {
                $bytes = $this->combineAppendix($pdf->output(), $groups, $snapshot);
            } else {
                if ($this->modern($snapshot)) {
                    $canvas = $pdf->getCanvas();
                    $font = $pdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
                    $canvas->page_text($draft ? 40 : $canvas->get_width() - 115, $canvas->get_height() - 35,
                        ($draft ? 'DRAF - BELUM DISAHKAN | ' : '').'Halaman {PAGE_NUM} / {PAGE_COUNT}', $font, 8, [0.32, 0.38, 0.46]);
                }
                $bytes = $pdf->output();
            }
            return response()->streamDownload(fn () => print($bytes), $name,
                ['Content-Type' => 'application/pdf', 'Cache-Control'=>'private, no-store']);
        }
        if ($format === 'xlsx') {
            return response()->streamDownload(fn () => $this->xlsx($snapshot), $name,
                ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control'=>'private, no-store']);
        }
        if (!class_exists(ZipArchive::class)) throw new RuntimeException('Ekstensi ZIP tidak tersedia.');
        $temp = tempnam(sys_get_temp_dir(), 'rka-doc-');
        try {
            $this->docx($temp, $snapshot);
        } catch (\Throwable $e) {
            @unlink($temp);
            throw $e;
        }
        return response()->streamDownload(function () use ($temp) {
            try { readfile($temp); } finally { @unlink($temp); }
        }, $name, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'Cache-Control'=>'private, no-store']);
    }

    private function renderPdf(string $html, string $size, string $orientation): Dompdf
    {
        $pdf = new Dompdf(['isRemoteEnabled'=>false, 'isPhpEnabled'=>false]);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper($size, $orientation);
        $pdf->render();
        return $pdf;
    }

    /** Dompdf has one paper size per render; import original pages without rasterizing. */
    private function combineAppendix(string $body, array $groups, array $snapshot): string
    {
        $pdf = new \setasign\Fpdi\Fpdi('P', 'pt');
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetTitle('RKA');
        $pdf->AliasNbPages();
        $append = function (string $bytes) use ($pdf, $snapshot) {
            $count = $pdf->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($bytes));
            for ($page = 1; $page <= $count; $page++) {
                $id = $pdf->importPage($page);
                $size = $pdf->getTemplateSize($id);
                $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                $pdf->useTemplate($id, 0, 0);
                $pdf->SetFont('Helvetica', '', 8);
                $pdf->SetTextColor(80, 95, 113);
                $pdf->SetXY(40, $size['height'] - 31);
                $pdf->Cell($size['width']-80, 12, (!empty($snapshot['is_draft']) ? 'DRAF - BELUM DISAHKAN | ' : '').
                    'Halaman '.$pdf->PageNo().' / {nb}', 0, 0, 'R');
            }
        };
        $append($body);
        // Limit each Dompdf layout tree. Large categories retain one continuous
        // sequence of row references, while the user receives one PDF.
        foreach ($groups as $group) {
            $batches = [$group['tables']];
            if (count($group['tables'][0]['rows']) > 100) {
                $batches = [];
                foreach ($group['tables'] as $table) {
                    foreach (array_chunk($table['rows'], 100, true) as $chunk) {
                        $batches[] = [array_replace($table, ['rows'=>$chunk])];
                    }
                }
            }
            foreach ($batches as $tables) {
                $color = $this->brandColor($snapshot);
                $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>'.
                    '@page{margin:14mm 14mm 19mm}body{font-family:DejaVu Sans;font-size:10pt;color:#182433}'.
                    'h1{font-size:17pt;color:'.$color.';margin:0 0 5mm}h2{font-size:12pt;color:'.$color.';margin:4mm 0 2mm;page-break-after:avoid}'.
                    'p{margin:0 0 3mm}table{border-collapse:collapse;table-layout:fixed;width:100%;font-size:8.5pt;margin:2mm 0 6mm}'.
                    'th,td{padding:4px 5px;border:1px solid #ccd4df;text-align:left;vertical-align:middle;overflow-wrap:break-word}'.
                    'th{background:#e6edf4}thead{display:table-header-group}tr{page-break-inside:avoid}'.
                    '.money{text-align:right;font-size:8pt}.subtotal td{font-weight:bold;background:#f2f5f8}.small{font-size:9pt;color:#475569}'.
                    '</style></head><body><h1>'.$this->esc($group['heading'] ?? 'Lampiran · Rincian anggaran').'</h1><p>'.$this->esc($group['title']).'</p>'.
                    '<p class="small">'.$this->esc($group['notice'] ?? ('Mata uang: '.($snapshot['currency'] ?? '').' · '.
                    'Nomor baris sama pada rincian dan matriks bulanan. Subtotal tidak dijumlahkan lagi. Sel kosong berarti data belum tersedia/valid.')).'</p>';
                foreach ($tables as $index => $table) {
                    $small = count($table['rows']) <= 10;
                    $html .= '<div'.($small ? ' style="page-break-inside:avoid"' :
                        ($index && count($table['rows']) > 20 ? ' style="page-break-before:always"' : '')).'><h2>'.
                        $this->esc($table['title']).'</h2>'.
                        $this->htmlTable($table + ['context'=>$group['title'].' · '.$table['title']]).'</div>';
                }
                $part = $this->renderPdf($html.'</body></html>', 'a3', 'landscape');
                $append($part->output());
                unset($part);
                gc_collect_cycles();
            }
        }
        return $pdf->Output('S');
    }

    private function esc(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function modern(array $snapshot): bool
    {
        return ($snapshot['reporting_schema_version'] ?? 1) >= 3;
    }

    private function brandColor(array $snapshot): string
    {
        $color = (string) ($snapshot['brand_color'] ?? '');
        return preg_match('/^#[0-9a-fA-F]{6}$/D', $color) ? $color : '#24344a';
    }

    private function identity(array $snapshot): array
    {
        return array_filter([
            $snapshot['brand_name'] ?? $snapshot['organization_name'] ?? '',
            $snapshot['cycle_name'] ?? '',
            implode(' s.d. ', $snapshot['financial_report']['period'] ?? []),
        ], fn ($value) => $value !== '');
    }

    private function sectionTitle(array $snapshot, array $section, int $index): string
    {
        return ($this->modern($snapshot) ? ($index + 1).'. ' : '').$section['title'].
            (!empty($snapshot['is_draft']) && ($section['block_type'] ?? 'narrative') === 'narrative'
                ? ' · '.match ($section['review_status'] ?? 'draft') {
                    'approved'=>'Review sebelumnya', 'review'=>'Menunggu review', default=>'Draf narasi'
                } : '');
    }

    private function printValue(array $table, int $column, mixed $value): string
    {
        $scale = $table['decimal_columns'][$column] ?? (in_array($column, $table['money_columns'] ?? [], true) ? 2 : null);
        return $scale !== null ? RkaDecimal::display($value, $scale) : (string) $value;
    }

    private function htmlTable(array $table): string
    {
        $count = count($table['headers']);
        $wide = $count > 4;
        $widths = $table['widths'] ?? ($wide ? [28, ...array_fill(0, $count-1, 72/($count-1))] : []);
        $html = '<table'.($wide ? ' class="wide"' : '').'>';
        if ($widths) {
            $html .= '<colgroup>';
            foreach ($widths as $width) $html .= '<col style="width:'.$width.'%">';
            $html .= '</colgroup>';
        }
        $html .= '<thead><tr>';
        foreach ($table['headers'] as $i => $heading) {
            $width = isset($widths[$i]) ? ' style="width:'.$widths[$i].'%"' : '';
            $html .= '<th'.$width.'>'.$this->esc($heading).'</th>';
        }
        $html .= '</tr>';
        if (isset($table['context'])) $html .= '<tr><th colspan="'.$count.'">'.$this->esc($table['context']).'</th></tr>';
        $html .= '</thead><tbody>';
        foreach ($table['rows'] as $index => $row) {
            $html .= '<tr'.(in_array($index, $table['subtotal_rows'] ?? [], true) ? ' class="subtotal"' : '').'>';
            foreach ($row as $i => $value) {
                $width = isset($widths[$i]) ? ' style="width:'.$widths[$i].'%"' : '';
                $money = in_array($i, $table['money_columns'] ?? [], true) || isset($table['decimal_columns'][$i]) ? ' class="money"' : '';
                $html .= '<td'.$money.$width.'>'.$this->esc($this->printValue($table, $i, $value)).'</td>';
            }
            $html .= '</tr>';
        }
        return $html.'</tbody></table>';
    }

    private function publicationLines(array $snapshot): array
    {
        if (!$this->blocks()->executiveSummary($snapshot)) return [];
        if (!empty($snapshot['is_draft'])) return ['Status: DRAF - BELUM DISAHKAN','Belum ada penerbitan resmi di aplikasi.'];
        $record = $snapshot['publication_record'] ?? null;
        if (!is_array($record)) return ['Catatan penerbitan tidak tersedia dalam snapshot.'];
        return [
            'Penerbitan di aplikasi: '.$record['issued_at'].' · ID buku '.$record['book_id'],
            'Hash dokumen: '.$snapshot['sha256'],
            'Catatan penerbitan aplikasi bukan tanda tangan atau nomor keputusan organ.',
        ];
    }

    private function html(array $snapshot, bool $appendix = false): string
    {
        $color = $this->brandColor($snapshot);
        $modern = $this->modern($snapshot);
        $timeline = $appendix ? null : $this->blocks()->timeline($snapshot);
        $summary = $this->blocks()->executiveSummary($snapshot);
        $verifiedNarratives = VerifiedBookNarratives::report($snapshot);
        $showNarratives = $verifiedNarratives && (!$summary || $verifiedNarratives['rows']);
        $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>'.
            '@page{margin:22mm 18mm}body{font-family:DejaVu Sans;font-size:9.5pt;line-height:1.5}'.
            'h1,h2{color:'.$color.'}h1{text-align:center;margin:8mm 0}'.
            'h2{margin-top:11mm;page-break-after:avoid}p{white-space:pre-wrap}'.
            'table{border-collapse:collapse;width:100%;margin:7mm 0;font-size:8pt}'.
            'table.wide{table-layout:fixed}table.wide th{font-size:7pt;line-height:1.35}table.wide th,table.wide td{padding:5px 3px}'.
            'th{background-color:#e6edf4}th,td{border:1px solid #cbd5e1;padding:5px 6px;text-align:left;overflow-wrap:break-word}'.
            'tr{page-break-inside:avoid}.small{color:#64748b;font-size:8pt}.chart{width:100%;height:auto}'.
            'h3{font-size:10pt;color:'.$color.';page-break-after:avoid;margin:5mm 0 2mm}'.
            'td.money{text-align:right}.subtotal td{font-weight:bold;background:#f2f5f8}.cover{text-align:center;padding-top:12mm;padding-bottom:5mm}'.
            '.cover h1{font-size:24pt;line-height:1.25;margin:5mm 0}.cover p{margin:2mm 0}.identity{font-size:11pt;color:#334155}'.
            '.front-page{page-break-before:always}.formal-cover{padding-top:45mm}.contents{padding-top:3mm}.contents h2{margin:4mm 0}.contents p{margin:1mm 0;line-height:1.25}.new-body{page-break-before:always}'.
            '</style></head><body>';
        if ($modern) {
            $html .= '<div class="cover'.($summary ? ' formal-cover' : '').'">';
            $identity = $this->identity($snapshot);
            if ($identity) $html .= '<p class="identity">'.$this->esc(array_shift($identity)).'</p>';
            $html .= '<h1>'.$this->esc($snapshot['title']).'</h1>';
            foreach ($identity as $line) $html .= '<p class="identity">'.$this->esc($line).'</p>';
        } else {
            $html .= '<h1>'.$this->esc($snapshot['title']).'</h1>';
        }
        if (!empty($snapshot['is_draft'])) {
            $html .= '<p style="text-align:center;font-weight:bold;color:#9a3412">DRAF - BELUM DISAHKAN</p>'.
                ($summary ? '' : '<p class="small">'.$this->esc($snapshot['draft_notice']).'</p>');
        }
        $html .= '<p class="small" style="text-align:center">Mata uang: '.$this->esc($snapshot['currency'] ?? '').'</p>';
        if (($snapshot['document_kind'] ?? '') === 'planning') {
            $html .= '<p class="identity" style="text-align:center">RKA Perencanaan · Versi '.$this->esc($snapshot['planning_version'] ?? 'Draf').'</p>'.
                ($summary ? '' : '<p class="small">'.$this->esc($snapshot['financial_report']['note']).'</p>').
                '<p class="small">Hash sumber '.$this->esc(substr($snapshot['planning_source_hash'], 0, 16)).'</p>';
        }
        if (isset($snapshot['closing'])) {
            $html .= '<p class="small" style="text-align:center">Closing v'.$this->esc($snapshot['closing']['version'] ?? '').
                ' · Hash laporan '.$this->esc(substr($snapshot['closing']['report_hash'] ?? '', 0, 16)).'</p>';
        }
        if ($modern) {
            if ($summary) {
                foreach ($this->publicationLines($snapshot) as $line) $html .= '<p class="small" style="overflow-wrap:break-word">'.$this->esc($line).'</p>';
            }
            $html .= '</div><div class="contents'.($summary ? ' front-page' : '').'"><h2>Daftar bagian</h2>';
            if ($summary) $html .= '<p>Ringkasan eksekutif keuangan</p>';
            foreach (array_values($snapshot['sections']) as $i => $section) {
                $html .= '<p>'.$this->esc($this->sectionTitle($snapshot, $section, $i)).'</p>';
            }
            if ($showNarratives) $html .= '<p>Narasi unit terverifikasi</p>';
            if ($timeline) $html .= '<p>Lampiran · Rencana bulanan</p>';
            if (app(ProgramTimeline::class)->table($snapshot)) $html .= '<p>Lampiran · Timeline program kerja</p>';
            if ($appendix) $html .= '<p>Lampiran · Rincian anggaran dan matriks bulanan (landscape)</p>';
            $html .= '</div><div class="new-body">';
        }
        if ($summary) {
            $html .= '<section><h2>'.$this->esc($summary['title']).'</h2><p>'.$this->esc($summary['notice']).'</p>'.
                $this->htmlTable($summary);
            foreach ($summary['coverage'] as $line) $html .= '<p class="small">'.$this->esc($line).'</p>';
            $html .= '<p class="small">'.$this->esc($summary['scope']).'</p>';
            $html .= '</section>';
        }
        $hasChart = false;
        foreach (array_values($snapshot['sections']) as $index => $section) {
            $heading = '<h2>'.$this->esc($this->sectionTitle($snapshot, $section, $index)).'</h2>';
            $html .= '<section>';
            $type = $section['block_type'] ?? 'narrative';
            if ($type === 'narrative') {
                $html .= $heading.'<p>'.$this->esc(!empty($snapshot['is_draft']) && !trim((string)($section['content'] ?? '')) ? 'Narasi belum tersedia.' : ($section['content'] ?? '')).'</p>';
            } else {
                $tables = $this->blocks()->printTables($type, $snapshot);
                $compact = ($snapshot['document_kind'] ?? '') === 'planning' &&
                    ($snapshot['reporting_schema_version'] ?? 0) >= 8 && $type !== 'reconciliation';
                $keepFirst = $compact && $tables && count($tables[0]['rows']) <= 10;
                if (!$keepFirst) $html .= $heading;
                foreach ($tables as $group => $table) {
                    $keep = ($group === 0 && $keepFirst) ||
                        (isset($table['sheet']) && count($table['rows']) <= ($compact ? 10 : 8));
                    if ($keep) $html .= '<div style="page-break-inside:avoid">';
                    if ($group === 0 && $keepFirst) $html .= $heading;
                    if (isset($table['title'])) {
                        // Long report groups start on a fresh page rather than leaving an orphan header.
                        $pageBreak = $group > 0 && count($table['rows']) > 20 ? ' style="page-break-before:always"' : '';
                        $html .= '<h3'.$pageBreak.'>'.$this->esc($table['title']).'</h3>';
                    }
                    $html .= $this->htmlTable($table);
                    if ($keep) $html .= '</div>';
                }
                if (in_array($type, ['unit_budget', 'unit_kpi'], true) && !$hasChart) {
                    $chart = $this->blocks()->chartPng($snapshot);
                    if ($chart) {
                        $html .= '<p><img class="chart" src="data:image/png;base64,'.base64_encode($chart).'" alt="Grafik perbandingan surplus" /></p>';
                        if ($modern && count($snapshot['financial_report']['unit_managerial'] ?? []) > 12) {
                            $html .= '<p class="small">Grafik menampilkan 12 unit pertama; seluruh unit tersedia pada tabel.</p>';
                        }
                        $hasChart = true;
                    }
                }
            }
            $html .= '</section>';
        }
        if ($showNarratives) {
            $narratives = $verifiedNarratives;
            $html .= '<section><h2>Narasi unit terverifikasi</h2><p class="small">'.$this->esc($narratives['notice']).'</p>';
            $unitId = false;
            foreach ($narratives['rows'] as $row) {
                if ($unitId !== $row['unit_id']) {
                    $unitId = $row['unit_id'];
                    $html .= '<h3>'.$this->esc($row['unit']).'</h3>';
                }
                $html .= '<h4 style="page-break-after:avoid">'.$this->esc($row['question_code']).'</h4>'.
                    '<p class="small">'.$this->esc(VerifiedBookNarratives::source($row)).'</p>'.
                    '<p style="white-space:pre-wrap;overflow-wrap:break-word">'.$this->esc($row['prompt']).'</p>'.
                    '<p style="white-space:pre-wrap;overflow-wrap:break-word">'.$this->esc($row['content']).'</p>';
            }
            $html .= '</section>';
        }
        if ($timeline) {
            $html .= '<section><h2>Lampiran · Rencana bulanan</h2><p>'.$this->esc($timeline['notice']).'</p>';
            if ($timeline['planned']) $html .= $this->htmlTable($timeline);
            $html .= '</section>';
        }
        if ($modern) $html .= '</div>';
        return $html.'</body></html>';
    }

    private function xlsx(array $snapshot): void
    {
        $book = new Spreadsheet();
        try {
            $sheet = $book->getActiveSheet();
            $sheet->setTitle('RKA');
            $this->fill($sheet, [
                'headers' => ['Unit ID','Akun','Kategori','Uraian','Anggaran', ...(!empty($snapshot['is_draft']) ? ['Persetujuan'] : [])],
                'rows' => array_map(fn ($b) => [
                    $b['unit_id'] ?? '', $b['account_code'] ?? '', $b['category'] ?? '',
                    $b['name'] ?? '', $b['amount'] ?? '0.00',
                    ...(!empty($snapshot['is_draft']) ? [$b['approval_status'] ?? 'Belum disetujui'] : []),
                ], $snapshot['budgets'] ?? []),
            ], [4]);
            $share = $book->createSheet(); $share->setTitle('Sharing Budget');
            $names = [];
            foreach ($snapshot['units'] ?? [] as $unit) $names[(string)$unit['id']] = $unit['name'];
            $shareRows = [];
            foreach (($snapshot['shared_pools'] ?? []) as $pool) {
                foreach (($pool['allocations'] ?? []) as $unitId => $value) {
                    $shareRows[] = [$pool['code'], $pool['name'], $pool['method'],
                        $names[(string)$unitId] ?? (string)$unitId, $value,
                        ...(!empty($snapshot['is_draft']) ? [$pool['approval_status'] ?? 'Belum disetujui'] : [])];
                }
            }
            $this->fill($share, ['headers' => ['Kode','Pool','Metode','Unit','Alokasi', ...(!empty($snapshot['is_draft']) ? ['Persetujuan pusat'] : [])], 'rows' => $shareRows], [4]);

            $planning = ($snapshot['document_kind'] ?? '') === 'planning';
            $financial = $snapshot['financial_report'] ?? null;
            if ($financial) {
                $con = $book->createSheet(); $con->setTitle('Konsolidasi');
                $this->fill($con, $this->blocks()->table('consolidated', $snapshot), [1]);
                $unitBudget = $book->createSheet();
                // Keep the original worksheet name for frozen, pre-refactor publications.
                $unitBudget->setTitle($planning ? 'Anggaran per Unit' : (($snapshot['reporting_schema_version'] ?? 1) >= 2
                    ? 'Anggaran dan Realisasi' : 'KPI Budget'));
                $this->fill($unitBudget, $this->blocks()->table('unit_budget', $snapshot), $planning ? [1,2,3,4,5] : [1,2,3,4,5,6]);
                $recon = $book->createSheet(); $recon->setTitle($planning ? 'Validasi Anggaran' : 'Rekonsiliasi');
                $this->fill($recon, $this->blocks()->table('reconciliation', $snapshot), []);
                $this->addBudgetChart($unitBudget, count($financial['unit_managerial'] ?? []), $planning);
                foreach (['consolidated','unit_budget','shared_cost'] as $type) {
                    foreach ($this->blocks()->catalogTables($type,$snapshot) as $table) {
                        $catalogSheet = $book->createSheet();
                        $catalogSheet->setTitle($table['sheet']);
                        $this->fill($catalogSheet,$table,$table['money_columns'],$table['decimal_columns']);
                        $end = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($table['headers']));
                        foreach ($table['subtotal_rows'] as $rowIndex) {
                            $rowNumber = $rowIndex + 2;
                            $catalogSheet->getStyle('A'.$rowNumber.':'.$end.$rowNumber)->getFont()->setBold(true);
                        }
                        $catalogSheet->getStyle('A1:'.$end.'1')->getAlignment()->setWrapText(true);
                        $catalogSheet->getRowDimension(1)->setRowHeight(42);
                        $catalogSheet->getColumnDimension('A')->setWidth(40);
                        if (in_array($table['sheet'],['Proyeksi Kas','Komponen Kas'],true)) {
                            $catalogSheet->getColumnDimension('A')->setWidth(20);
                        }
                        if ($table['sheet'] === 'Arus Tambahan') {
                            $catalogSheet->getColumnDimension('A')->setWidth(16);
                            $catalogSheet->getColumnDimension('B')->setWidth(36);
                            $catalogSheet->getColumnDimension('C')->setWidth(60);
                            $catalogSheet->getStyle('B2:C'.(count($table['rows'])+1))->getAlignment()->setWrapText(true);
                            foreach ($table['rows'] as $index=>$row) {
                                $catalogSheet->getRowDimension($index+2)->setRowHeight(max(30,15*((int)ceil(mb_strlen($row[2])/52)+1)));
                            }
                        }
                        if ($table['sheet'] === 'Dasar Proyeksi Kas') {
                            $catalogSheet->getColumnDimension('B')->setWidth(88);
                            $catalogSheet->getStyle('A2:B'.(count($table['rows'])+1))->getAlignment()->setWrapText(true);
                            foreach ($table['rows'] as $index=>$row) {
                                $catalogSheet->getRowDimension($index+2)->setRowHeight(
                                    min(390,max(30,15*((int)ceil(mb_strlen((string)$row[1])/78)+1))));
                            }
                        }
                        if ($table['sheet'] === 'Sumber Historis') {
                            $catalogSheet->getColumnDimension('A')->setWidth(12);
                            $catalogSheet->getColumnDimension('B')->setWidth(25);
                            $catalogSheet->getColumnDimension('C')->setWidth(39);
                            $catalogSheet->getColumnDimension('D')->setWidth(58);
                            $catalogSheet->getStyle('B2:D'.(count($table['rows'])+1))->getAlignment()->setWrapText(true);
                            foreach (range(2,count($table['rows'])+1) as $row) $catalogSheet->getRowDimension($row)->setRowHeight(42);
                        }
                        $catalogSheet->getComment('A1')->getText()->createTextRun($table['title'].'. '.($financial['note'] ?? $financial['reconciliation_view_note'] ?? ''));
                    }
                }
                if ($planning) {
                    $identity = $book->createSheet(0);
                    $identity->setTitle('Identitas RKA');
                    $this->fill($identity, ['headers'=>['Informasi','Nilai'], 'rows'=>[
                        ['Jenis',!empty($snapshot['is_draft']) ? 'DRAF - BELUM DISAHKAN' : 'RKA Perencanaan'],['Versi',$snapshot['planning_version']],
                        ['Organisasi',$snapshot['organization_name']],['Siklus',$snapshot['cycle_name']],
                        ['Judul',$snapshot['title']],['Mata uang',$snapshot['currency']],
                        ['Cakupan',$financial['note']],['Hash sumber',$snapshot['planning_source_hash']],
                    ]], []);
                    $identity->getColumnDimension('B')->setWidth(85);
                    $identity->getStyle('B2:B9')->getAlignment()->setWrapText(true);
                    $identity->getRowDimension(8)->setRowHeight(max(60, min(360, 15 * (int)ceil(mb_strlen($financial['note'])/72) + 15)));
                    if ($summary = $this->blocks()->executiveSummary($snapshot)) {
                        $record = $this->publicationLines($snapshot);
                        foreach ($record as $i=>$line) {
                            $identity->setCellValueExplicit('A'.($i+10),'Penerbitan',DataType::TYPE_STRING);
                            $identity->setCellValueExplicit('B'.($i+10),$line,DataType::TYPE_STRING);
                            $identity->getRowDimension($i+10)->setRowHeight(max(30,15*((int)ceil(mb_strlen($line)/75)+1)));
                        }
                        $identity->getStyle('B10:B'.(9+count($record)))->getAlignment()->setWrapText(true);
                        $overview = $book->createSheet(1); $overview->setTitle('Ringkasan Eksekutif');
                        $this->fill($overview,$summary,[1]);
                        $overview->getColumnDimension('A')->setWidth(67);
                        $overview->getColumnDimension('B')->setWidth(34);
                        foreach ($summary['subtotal_rows'] as $index) $overview->getStyle('A'.($index+2).':B'.($index+2))->getFont()->setBold(true);
                        $start = count($summary['rows'])+4;
                        foreach ([$summary['notice'],...$summary['coverage'],$summary['scope']] as $i=>$line) {
                            $row = $start+$i;
                            $overview->mergeCells('A'.$row.':B'.$row);
                            $overview->setCellValueExplicit('A'.$row,$line,DataType::TYPE_STRING);
                            $overview->getStyle('A'.$row)->getAlignment()->setWrapText(true);
                            $overview->getRowDimension($row)->setRowHeight(max(30,15*((int)ceil(mb_strlen($line)/90)+1)));
                        }
                        $overview->getPageSetup()->setFitToWidth(1)->setFitToHeight(1);
                    }
                    $book->setActiveSheetIndex(0);
                }
            }
            if ($timeline = $this->blocks()->timeline($snapshot)) {
                $schedule = $book->createSheet();
                $schedule->setTitle('Rencana Bulanan');
                $this->fill($schedule, $timeline, [3]);
                $schedule->getColumnDimension('B')->setWidth(48);
                $schedule->getColumnDimension('C')->setWidth(25);
                $schedule->getStyle('B2:B'.max(2, count($timeline['rows']) + 1))->getAlignment()->setWrapText(true);
                $schedule->setCellValueExplicit('F1', $timeline['notice'], DataType::TYPE_STRING);
                $schedule->getColumnDimension('F')->setWidth(65);
                $schedule->getStyle('F1')->getAlignment()->setWrapText(true);
                $schedule->getRowDimension(1)->setRowHeight(75);
            }
            if ($program = app(ProgramTimeline::class)->table($snapshot)) {
                $schedule = $book->createSheet();
                $schedule->setTitle('Timeline Kegiatan');
                $this->fill($schedule,$program,[]);
                $last = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($program['headers']));
                $schedule->getColumnDimension('A')->setWidth(30);
                $schedule->getColumnDimension('B')->setWidth(18);
                $schedule->getColumnDimension('C')->setWidth(15);
                $schedule->getColumnDimension('D')->setWidth(48);
                $schedule->getColumnDimension('E')->setWidth(25);
                foreach (range(6,count($program['headers'])) as $column) {
                    $schedule->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($column))->setWidth(12);
                }
                $end = count($program['rows'])+1;
                $schedule->getStyle('D2:E'.$end)->getAlignment()->setWrapText(true);
                $schedule->getStyle('F2:'.$last.$end)->getAlignment()->setHorizontal('center');
                $schedule->getComment('E1')->getText()->createTextRun($program['notice']);
                $schedule->freezePane('F2');
                $schedule->getPageSetup()->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE)
                    ->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A3)
                    ->setFitToWidth(1)->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd(1,1);
            }
            if ($detail = app(BudgetAppendix::class)->table($snapshot)) {
                $appendix = $book->createSheet();
                $appendix->setTitle('Rincian Anggaran');
                $this->fill($appendix, $detail, $detail['money_columns'], [8 => 4, 9 => 4]);
                $appendix->getColumnDimension('G')->setWidth(48);
                $appendix->getColumnDimension('L')->setWidth(24);
                $appendix->getColumnDimension('M')->setWidth(34);
                $appendix->freezePane('D2');
                $appendix->getPageSetup()->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE)
                    ->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A3)
                    ->setFitToWidth(1)->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd(1, 1);
                // Totals already include their children. Filter Jenis baris = Rincian before summing.
                $appendix->getComment('E1')->getText()->createTextRun('Subtotal hanya untuk penyajian. Untuk penjumlahan seluruh rincian, filter Jenis baris = Rincian.');
                foreach ($detail['rows'] as $index => $row) {
                    if ($row[4] !== 'Rincian') {
                        $end = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($detail['headers']));
                        $appendix->getStyle('A'.($index + 2).':'.$end.($index + 2))->getFont()->setBold(true);
                    }
                }
            }
            if ($verified = VerifiedBookNarratives::report($snapshot)) {
                $unitNarrative = $book->createSheet(); $unitNarrative->setTitle('Narasi Terverifikasi');
                $rows = VerifiedBookNarratives::spreadsheetRows($verified);
                $this->fill($unitNarrative,['headers'=>['Unit','Sumber','Bagian','Potongan','Isi'],'rows'=>$rows],[]);
                foreach (['A'=>30,'B'=>48,'C'=>18,'D'=>12,'E'=>88] as $column=>$width) {
                    $unitNarrative->getColumnDimension($column)->setWidth($width);
                }
                if ($rows) {
                    $unitNarrative->getStyle('A2:E'.(count($rows)+1))->getAlignment()->setWrapText(true)->setVertical('top');
                    foreach ($rows as $index=>$row) {
                        $lines = array_sum(array_map(fn ($line)=>max(1,(int)ceil(mb_strlen($line)/80)),preg_split('/\\R/u',$row[4])));
                        $unitNarrative->getRowDimension($index+2)->setRowHeight(min(390,max(60,15*($lines+1))));
                    }
                }
                $unitNarrative->getComment('A1')->getText()->createTextRun($verified['notice'].' Isi yang panjang dipecah menjadi potongan berurutan.');
            }
            $narrative = $book->createSheet(); $narrative->setTitle('Narasi');
            $narrative->fromArray(['Bagian','Jenis','Isi', ...(!empty($snapshot['is_draft']) ? ['Status review terakhir'] : [])], null, 'A1');
            foreach ($snapshot['sections'] ?? [] as $i => $section) {
                $line = $i + 2;
                foreach (['A' => $section['title'], 'B' => $section['block_type'] ?? 'narrative',
                    'C' => $section['content'] ?? '', ...(!empty($snapshot['is_draft']) ? ['D'=>$section['review_status'] ?? 'draft'] : [])] as $column => $value) {
                    $narrative->setCellValueExplicit($column.$line, (string)$value, DataType::TYPE_STRING);
                }
            }
            $narrative->getColumnDimension('A')->setWidth(40);
            $narrative->getColumnDimension('C')->setWidth(75);
            if (!empty($snapshot['is_draft'])) {
                foreach ($book->getAllSheets() as $sheet) {
                    $sheet->getHeaderFooter()->setOddHeader('&LDRAF - BELUM DISAHKAN');
                    $sheet->getComment('A1')->getText()->createTextRun('DRAF - BELUM DISAHKAN. '.$snapshot['draft_notice']);
                    $sheet->getTabColor()->setRGB('B45309');
                }
            }
            $writer = new Xlsx($book);
            $writer->setIncludeCharts(true);
            $writer->save('php://output');
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function fill(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, array $table, array $moneyColumns, array $decimalColumns = []): void
    {
        $columns = count($table['headers']);
        $sheet->fromArray([$table['headers']], null, 'A1');
        $sheet->getStyle('A1:'.\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columns).'1')
            ->getFont()->setBold(true);
        foreach ($table['rows'] as $i => $row) {
            $rowNumber = $i + 2;
            foreach ($row as $j => $value) {
                $cell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($j + 1).$rowNumber;
                $scale = $decimalColumns[$j] ?? (in_array($j, $moneyColumns, true) ? 2 : null);
                if ($scale !== null && preg_match('/^-?\d+(?:\.\d{1,'.$scale.'})?$/', (string)$value)
                    && strlen(ltrim(str_replace(['-', '.'], '', (string)$value), '0')) <= 15) {
                    $sheet->setCellValue($cell, (float)$value);
                    $numberFormat = '#,##0.'.str_repeat('0', $scale);
                    $sheet->getStyle($cell)->getNumberFormat()->setFormatCode($numberFormat.';[Red]('.$numberFormat.');-');
                } else {
                    $sheet->setCellValueExplicit($cell, (string)$value, DataType::TYPE_STRING);
                }
            }
        }
        foreach (range(1, min($columns, 8)) as $column) {
            $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($column))->setWidth($column === 1 ? 33 : 24);
        }
        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:'.\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columns).max(2,count($table['rows']) + 1));
    }

    private function addBudgetChart(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, int $count, bool $planning = false): void
    {
        if ($count < 1 || !class_exists(Chart::class)) return;
        $end = $count + 1;
        $sheetName = $sheet->getTitle();
        $labels = [
            new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_STRING, "'{$sheetName}'!\$E\$1", null, 1),
            new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_STRING, "'{$sheetName}'!\$F\$1", null, 1),
        ];
        $categories = [new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_STRING,
            "'{$sheetName}'!\$A\$2:\$A\$$end", null, $count)];
        $values = [
            new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_NUMBER,
                "'{$sheetName}'!\$E\$2:\$E\$$end", null, $count),
            new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_NUMBER,
                "'{$sheetName}'!\$F\$2:\$F\$$end", null, $count),
        ];
        if ($planning) {
            $labels = array_slice($labels, 0, 1);
            $values = array_slice($values, 0, 1);
        }
        $series = new DataSeries(DataSeries::TYPE_BARCHART, DataSeries::GROUPING_CLUSTERED,
            $planning ? [0] : [0,1], $labels, $categories, $values);
        $series->setPlotDirection(DataSeries::DIRECTION_COL);
        $chart = new Chart('budget-surplus', new Title($planning ? 'Surplus Rencana' : 'Surplus Rencana dan Aktual'),
            new Legend(Legend::POSITION_BOTTOM), new PlotArea(null, [$series]), true);
        $chart->setTopLeftPosition('I3');
        $chart->setBottomRightPosition('S22');
        $sheet->addChart($chart);
    }

    private function wordParagraph(mixed $value, string $style = '', string $runStyle = ''): string
    {
        return '<w:p><w:pPr>'.$style.'</w:pPr><w:r>'.$runStyle.'<w:t xml:space="preserve">'.
            htmlspecialchars((string)$value, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</w:t></w:r></w:p>';
    }

    private function wordTable(array $table, bool $landscape = false): string
    {
        $rows = array_merge([$table['headers']], $table['rows']);
        $count = max(1, count($table['headers']));
        // Column percentages do not determine the page orientation.
        $totalWidth = $landscape ? 22228 : 9638;
        $widths = isset($table['widths'])
            ? array_map(fn ($width) => (int)floor($totalWidth * $width / 100), $table['widths'])
            : array_fill(0, $count, intdiv($totalWidth, $count));
        if (!isset($table['widths']) && $count > 4) {
            $widths[0] = 2400;
            for ($i = 1; $i < $count; $i++) $widths[$i] = intdiv($totalWidth - 2400, $count - 1);
        }
        $widths[$count - 1] += $totalWidth - array_sum($widths);
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="'.$totalWidth.'" w:type="dxa"/><w:tblLayout w:type="fixed"/>'.
            '<w:tblBorders>';
        foreach (['top', 'left', 'bottom', 'right', 'insideH', 'insideV'] as $border) {
            $xml .= '<w:'.$border.' w:val="single" w:sz="4" w:color="D9D9D9"/>';
        }
        $xml .= '</w:tblBorders><w:tblCellMar><w:top w:w="60" w:type="dxa"/><w:bottom w:w="60" w:type="dxa"/>'.
            '<w:left w:w="60" w:type="dxa"/><w:right w:w="60" w:type="dxa"/></w:tblCellMar></w:tblPr><w:tblGrid>';
        foreach ($widths as $width) $xml .= '<w:gridCol w:w="'.$width.'"/>';
        $xml .= '</w:tblGrid>';
        if (isset($table['context'])) {
            $xml .= '<w:tr><w:trPr><w:cantSplit/><w:tblHeader/></w:trPr><w:tc><w:tcPr><w:tcW w:w="'.$totalWidth.'" w:type="dxa"/><w:gridSpan w:val="'.$count.'"/><w:shd w:fill="E6EDF4"/></w:tcPr>'.
                $this->wordParagraph($table['context'], '<w:pStyle w:val="TableText"/><w:keepNext/>', '<w:rPr><w:b/></w:rPr>').'</w:tc></w:tr>';
        }
        foreach ($rows as $i => $row) {
            $subtotal = $i > 0 && in_array($i - 1, $table['subtotal_rows'] ?? [], true);
            $xml .= '<w:tr><w:trPr><w:cantSplit/>'.($i === 0 ? '<w:tblHeader/>' : '').'</w:trPr>';
            foreach ($row as $column => $value) {
                $xml .= '<w:tc><w:tcPr><w:tcW w:w="'.$widths[$column].'" w:type="dxa"/><w:vAlign w:val="center"/>'.
                    ($i === 0 ? '<w:shd w:fill="E6EDF4"/>' : ($subtotal ? '<w:shd w:fill="F2F5F8"/>' : '')).'</w:tcPr>'.
                    $this->wordParagraph($i === 0 ? $value : $this->printValue($table, $column, $value),
                        '<w:pStyle w:val="TableText"/>'.($i === 0 && count($table['rows']) > 0 ? '<w:keepNext/>' : '').
                        ($i > 0 && (in_array($column, $table['money_columns'] ?? [], true) || isset($table['decimal_columns'][$column])) ? '<w:jc w:val="right"/>' : ''),
                        $i === 0 || $subtotal ? '<w:rPr><w:b/></w:rPr>' : '').'</w:tc>';
            }
            $xml .= '</w:tr>';
        }
        return $xml.'</w:tbl>';
    }

    private function wordChartDrawing(): string
    {
        return '<w:p><w:r><w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0">'.
            '<wp:extent cx="5486400" cy="2743200"/><wp:docPr id="1" name="Grafik Surplus"/>'.
            '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'.
            '<pic:pic><pic:nvPicPr><pic:cNvPr id="1" name="kpi-chart.png"/><pic:cNvPicPr/></pic:nvPicPr>'.
            '<pic:blipFill><a:blip r:embed="rIdKpi"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'.
            '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="5486400" cy="2743200"/></a:xfrm>'.
            '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic>'.
            '</a:graphicData></a:graphic></wp:inline></w:drawing></w:r></w:p>';
    }

    private function docx(string $target, array $snapshot): void
    {
        $modern = $this->modern($snapshot);
        $appendix = app(BudgetAppendix::class)->printGroups($snapshot);
        $appendix = array_merge($appendix,app(ProgramTimeline::class)->printGroups($snapshot));
        $timeline = $appendix ? null : $this->blocks()->timeline($snapshot);
        $summary = $this->blocks()->executiveSummary($snapshot);
        $verifiedNarratives = VerifiedBookNarratives::report($snapshot);
        $showNarratives = $verifiedNarratives && (!$summary || $verifiedNarratives['rows']);
        $xml = '';
        if ($modern) {
            $identity = $this->identity($snapshot);
            if ($identity) $xml .= $this->wordParagraph(array_shift($identity), '<w:spacing w:before="'.($summary ? '2400' : '720').'" w:after="240"/><w:jc w:val="center"/>');
        }
        $xml .= $this->wordParagraph($snapshot['title'], '<w:pStyle w:val="Title"/>');
        if ($modern) {
            foreach ($identity as $line) $xml .= $this->wordParagraph($line, '<w:jc w:val="center"/>');
        }
        $metadataStyle = $modern ? '<w:jc w:val="center"/>' : '';
        if (!empty($snapshot['is_draft'])) {
            $xml .= $this->wordParagraph('DRAF - BELUM DISAHKAN', $metadataStyle, '<w:rPr><w:b/><w:color w:val="9A3412"/></w:rPr>');
            if (!$summary) $xml .= $this->wordParagraph($snapshot['draft_notice'], $metadataStyle);
        }
        $xml .= $this->wordParagraph('Mata uang: '.($snapshot['currency'] ?? ''), $metadataStyle);
        if (($snapshot['document_kind'] ?? '') === 'planning') {
            $xml .= $this->wordParagraph('RKA Perencanaan · Versi '.($snapshot['planning_version'] ?? 'Draf'), $metadataStyle);
            if (!$summary) $xml .= $this->wordParagraph($snapshot['financial_report']['note'], $metadataStyle);
            $xml .= $this->wordParagraph('Hash sumber '.substr($snapshot['planning_source_hash'], 0, 16), $metadataStyle);
        }
        if (isset($snapshot['closing'])) {
            $xml .= $this->wordParagraph('Closing v'.($snapshot['closing']['version'] ?? '').' · '.
                substr($snapshot['closing']['report_hash'] ?? '', 0, 18), $metadataStyle);
        }
        if ($modern) {
            if ($summary) {
                foreach ($this->publicationLines($snapshot) as $line) $xml .= $this->wordParagraph($line,$metadataStyle);
                $xml .= '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
            }
            $xml .= $this->wordParagraph('Daftar bagian', '<w:pStyle w:val="Heading1"/>');
            if ($summary) $xml .= $this->wordParagraph($summary['title']);
            foreach (array_values($snapshot['sections']) as $i => $section) {
                $xml .= $this->wordParagraph($this->sectionTitle($snapshot, $section, $i));
            }
            if ($showNarratives) $xml .= $this->wordParagraph('Narasi unit terverifikasi');
            if ($timeline) $xml .= $this->wordParagraph('Lampiran · Rencana bulanan');
            if (app(ProgramTimeline::class)->table($snapshot)) $xml .= $this->wordParagraph('Lampiran · Timeline program kerja');
            if ($appendix) $xml .= $this->wordParagraph('Lampiran · Rincian anggaran dan matriks bulanan (landscape)');
            $xml .= '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
        }
        if ($summary) {
            $xml .= $this->wordParagraph($summary['title'],'<w:pStyle w:val="Heading1"/>').
                $this->wordParagraph($summary['notice']).$this->wordTable($summary);
            foreach ($summary['coverage'] as $line) $xml .= $this->wordParagraph($line);
            $xml .= $this->wordParagraph($summary['scope']);
        }
        $chart = null;
        foreach (array_values($snapshot['sections']) as $index => $section) {
            $xml .= $this->wordParagraph($this->sectionTitle($snapshot, $section, $index), '<w:pStyle w:val="Heading1"/>');
            $type = $section['block_type'] ?? 'narrative';
            if ($type === 'narrative') {
                foreach (preg_split('/\R/u', !empty($snapshot['is_draft']) && !trim((string)($section['content'] ?? '')) ? 'Narasi belum tersedia.' : ($section['content'] ?? '')) as $line) $xml .= $this->wordParagraph($line);
            } else {
                foreach ($this->blocks()->printTables($type, $snapshot) as $table) {
                    if (isset($table['title'])) $xml .= $this->wordParagraph($table['title'], '<w:pStyle w:val="Heading2"/>');
                    $xml .= $this->wordTable($table);
                }
                if (in_array($type, ['unit_budget', 'unit_kpi'], true) && !$chart) {
                    $chart = $this->blocks()->chartPng($snapshot);
                    if ($chart) {
                        $xml .= $this->wordChartDrawing();
                        if ($modern && count($snapshot['financial_report']['unit_managerial'] ?? []) > 12) {
                            $xml .= $this->wordParagraph('Grafik menampilkan 12 unit pertama; seluruh unit tersedia pada tabel.');
                        }
                    }
                }
            }
        }
        if ($showNarratives) {
            $verified = $verifiedNarratives;
            $xml .= $this->wordParagraph('Narasi unit terverifikasi','<w:pStyle w:val="Heading1"/>');
            $xml .= $this->wordParagraph($verified['notice']);
            $unitId = false;
            foreach ($verified['rows'] as $row) {
                if ($unitId !== $row['unit_id']) {
                    $unitId = $row['unit_id'];
                    $xml .= $this->wordParagraph($row['unit'],'<w:pStyle w:val="Heading2"/>');
                }
                $xml .= $this->wordParagraph(VerifiedBookNarratives::source($row),'<w:keepNext/>');
                foreach (['prompt','content'] as $key) {
                    foreach (preg_split('/\\R/u',$row[$key]) as $line) $xml .= $this->wordParagraph($line);
                }
            }
        }
        if ($timeline) {
            $xml .= $this->wordParagraph('Lampiran · Rencana bulanan', '<w:pStyle w:val="Heading1"/>');
            $xml .= $this->wordParagraph($timeline['notice']);
            if ($timeline['planned']) $xml .= $this->wordTable($timeline);
        }
        $portrait = '<w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" w:header="567" w:footer="567" w:gutter="0"/>';
        $landscape = '<w:pgSz w:w="23812" w:h="16838" w:orient="landscape"/><w:pgMar w:top="794" w:right="792" w:bottom="1077" w:left="792" w:header="396" w:footer="567" w:gutter="0"/>';
        $footer = $modern ? '<w:footerReference w:type="default" r:id="rIdFooter"/>' : '';
        if ($appendix) {
            $xml .= '<w:p><w:pPr><w:sectPr>'.$footer.'<w:type w:val="nextPage"/>'.$portrait.'</w:sectPr></w:pPr></w:p>';
            foreach ($appendix as $index => $group) {
                $xml .= $this->wordParagraph(($group['heading'] ?? 'Lampiran · Rincian anggaran').' — '.$group['title'],
                    '<w:pStyle w:val="Heading1"/>'.($index ? '<w:pageBreakBefore/>' : ''));
                $xml .= $this->wordParagraph($group['notice'] ?? ('Mata uang: '.($snapshot['currency'] ?? '').'. Nomor baris sama pada rincian dan matriks bulanan. Subtotal tidak dijumlahkan lagi. Sel kosong berarti data belum tersedia/valid.'));
                foreach ($group['tables'] as $i => $table) {
                    $xml .= $this->wordParagraph($group['title'].' · '.$table['title'], '<w:pStyle w:val="Heading2"/>'.($i && count($table['rows']) > 20 ? '<w:pageBreakBefore/>' : ''));
                    $xml .= $this->wordTable($table + ['context'=>$group['title'].' · '.$table['title']], true);
                }
            }
        }
        $headingColor = $modern ? substr($this->brandColor($snapshot), 1) : '000000';
        $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.
            '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'.
            ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'.
            ' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'.
            ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'.
            ' xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'.
            '<w:body>'.$xml.'<w:sectPr>'.$footer.($appendix ? $landscape : $portrait).
            '</w:sectPr></w:body></w:document>';
        $zip = new ZipArchive();
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Tidak dapat membuat DOCX.');
        }
        try {
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>'.
                '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'.
                '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'.
                '<Default Extension="xml" ContentType="application/xml"/>'.
                '<Default Extension="png" ContentType="image/png"/>'.
                '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'.
                '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'.
                ($modern ? '<Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/>' : '').
                '</Types>');
            $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>'.
                '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.
                '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'.
                '</Relationships>');
            $zip->addFromString('word/document.xml', $document);
            $zip->addFromString('word/styles.xml', '<?xml version="1.0" encoding="UTF-8"?>'.
                '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'.
                '<w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Arial" w:hAnsi="Arial"/><w:sz w:val="22"/><w:color w:val="000000"/></w:rPr></w:rPrDefault></w:docDefaults>'.
                '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:pPr><w:spacing w:after="120" w:line="276" w:lineRule="auto"/></w:pPr></w:style>'.
                '<w:style w:type="paragraph" w:styleId="Title"><w:name w:val="Title"/><w:basedOn w:val="Normal"/><w:pPr><w:keepNext/><w:spacing w:after="240"/><w:jc w:val="center"/></w:pPr><w:rPr><w:b/><w:sz w:val="40"/><w:color w:val="'.$headingColor.'"/></w:rPr></w:style>'.
                '<w:style w:type="paragraph" w:styleId="Heading1"><w:name w:val="heading 1"/><w:basedOn w:val="Normal"/><w:pPr><w:keepNext/><w:spacing w:before="240" w:after="120"/><w:outlineLvl w:val="0"/></w:pPr><w:rPr><w:b/><w:sz w:val="28"/><w:color w:val="'.$headingColor.'"/></w:rPr></w:style>'.
                '<w:style w:type="paragraph" w:styleId="Heading2"><w:name w:val="heading 2"/><w:basedOn w:val="Normal"/><w:pPr><w:keepNext/><w:spacing w:before="180" w:after="80"/><w:outlineLvl w:val="1"/></w:pPr><w:rPr><w:b/><w:sz w:val="22"/><w:color w:val="'.$headingColor.'"/></w:rPr></w:style>'.
                '<w:style w:type="paragraph" w:styleId="TableText"><w:name w:val="Table Text"/><w:basedOn w:val="Normal"/><w:pPr><w:spacing w:after="0" w:line="240" w:lineRule="auto"/></w:pPr><w:rPr><w:sz w:val="16"/></w:rPr></w:style></w:styles>');
            $relationships = '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.
                '<Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
            if ($modern) {
                $zip->addFromString('word/footer1.xml', '<?xml version="1.0" encoding="UTF-8"?>'.
                    '<w:ftr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:p><w:pPr><w:jc w:val="right"/></w:pPr>'.
                    '<w:r><w:t xml:space="preserve">'.(!empty($snapshot['is_draft']) ? 'DRAF - BELUM DISAHKAN | ' : '').'Halaman </w:t></w:r>'.
                    '<w:fldSimple w:instr=" PAGE "><w:r><w:t>1</w:t></w:r></w:fldSimple></w:p></w:ftr>');
                $relationships .= '<Relationship Id="rIdFooter" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer" Target="footer1.xml"/>';
            }
            if ($chart) {
                $zip->addFromString('word/media/kpi-chart.png', $chart);
                $relationships .= '<Relationship Id="rIdKpi" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/kpi-chart.png"/>';
            }
            $zip->addFromString('word/_rels/document.xml.rels', $relationships.'</Relationships>');
        } finally {
            $zip->close();
        }
    }
}
