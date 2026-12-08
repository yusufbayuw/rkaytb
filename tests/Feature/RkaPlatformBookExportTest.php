<?php

namespace Tests\Feature;

use App\Models\RkaPlatform\{Organization, Cycle, BookTemplate, Book};
use App\Services\RkaPlatform\BookExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;
use DOMDocument;

class RkaPlatformBookExportTest extends TestCase
{
    use RefreshDatabase;

    private function publishedBook(): Book
    {
        $org = Organization::create(['name' => 'Generic company', 'slug' => 'export-generic']);
        $cycle = Cycle::create([
            'organization_id' => $org->id, 'name' => 'Cycle',
            'year' => 2035, 'starts_on' => '2035-01-01', 'ends_on' => '2035-12-31',
        ]);
        $template = BookTemplate::create([
            'organization_id' => $org->id, 'name' => 'Open format', 'sections' => [],
        ]);
        $report = [
            'cycle_id' => $cycle->id, 'currency' => 'USD',
            'period' => ['2035-01-01','2035-12-31'],
            'blocker_count' => 0, 'posted_line_count' => 6, 'source_batch_count' => 1,
            'consolidated' => [
                'gross_income' => '600.00', 'gross_expense' => '300.00',
                'eliminated_internal_income' => '100.00', 'eliminated_internal_expense' => '100.00',
                'income' => '500.00', 'expense' => '200.00', 'surplus' => '300.00',
            ],
            'unit_managerial' => [
                [
                    'unit' => 'Alpha', 'plan_income' => '500.00', 'plan_expense' => '200.00',
                    'plan_sharing' => '0.00', 'plan_surplus' => '300.00',
                    'actual_surplus' => '400.00', 'variance' => '100.00',
                ],
                [
                    'unit' => 'Beta', 'plan_income' => '0.00', 'plan_expense' => '0.00',
                    'plan_sharing' => '100.00', 'plan_surplus' => '-100.00',
                    'actual_surplus' => '-100.00', 'variance' => '0.00',
                ],
            ],
        ];
        $snapshot = [
            'title' => 'Verified Annual Plan', 'sha256' => str_repeat('a', 64),
            'currency' => 'USD', 'brand_color' => '#1e3a5f',
            'closing' => ['id'=>1,'version'=>1,'source_hash'=>str_repeat('b',64),
                'report_hash'=>str_repeat('c',64)],
            'financial_report' => $report,
            'units' => [['id'=>1,'name'=>'Alpha'],['id'=>2,'name'=>'Beta']],
            'budgets' => [['unit_id'=>1,'account_code'=>'ACC','category'=>'INCOME','name'=>'Income',
                'amount'=>'500.00']],
            'shared_pools' => [['code'=>'SH-1','name'=>'Shared','amount'=>'100.00','method'=>'equal',
                'allocations'=>['2'=>'100.00']]],
            'sections' => [
                ['code'=>'intro','title'=>'Introduction','block_type'=>'narrative',
                    'content'=>'Annual plan based on approved results.'],
                ['code'=>'financial','title'=>'Consolidated Statement','block_type'=>'consolidated',
                    'content'=>null],
                ['code'=>'unit','title'=>'Unit Results','block_type'=>'unit_kpi','content'=>null],
                ['code'=>'shared','title'=>'Shared Allocations','block_type'=>'shared_cost','content'=>null],
                ['code'=>'check','title'=>'Reconciliation','block_type'=>'reconciliation','content'=>null],
            ],
        ];
        return Book::create([
            'organization_id' => $org->id, 'cycle_id' => $cycle->id,
            'template_id' => $template->id, 'title' => $snapshot['title'],
            'status' => 'published', 'snapshot' => $snapshot,
        ]);
    }

    private function bytes(Book $book, string $format): string
    {
        $stream = app(BookExportService::class)->export($book, $format);
        ob_start();
        try {
            $stream->sendContent();
            return (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    public function test_pdf_renders_frozen_consolidated_kpi_and_narrative(): void
    {
        $pdf = $this->bytes($this->publishedBook(), 'pdf');
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertGreaterThan(500, strlen($pdf));
    }

    public function test_docx_contains_automatic_tables_and_a_valid_chart_image(): void
    {
        $docx = $this->bytes($this->publishedBook(), 'docx');
        $this->assertStringStartsWith('PK', $docx);
        $path = tempnam(sys_get_temp_dir(), 'rka-docx-');
        file_put_contents($path, $docx);
        try {
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($path) === true);
            $xml = $zip->getFromName('word/document.xml');
            $this->assertNotFalse($xml);
            $this->assertStringContainsString('Consolidated Statement', $xml);
            $this->assertStringContainsString('Surplus', $xml);
            $this->assertStringContainsString('Alpha', $xml);
            $document = new DOMDocument();
            $this->assertTrue($document->loadXML($xml));
            $xpath = new \DOMXPath($document);
            $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
            foreach ($xpath->query('//w:tbl') as $table) {
                $width = 0;
                foreach ($xpath->query('w:tblGrid/w:gridCol', $table) as $column) {
                    $width += (int) $column->getAttributeNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'w');
                }
                $this->assertGreaterThan(0, $width);
                $this->assertLessThanOrEqual(9638, $width);
                $this->assertSame(1, $xpath->query('w:tr/w:trPr/w:tblHeader', $table)->length);
            }
            $styles = new DOMDocument();
            $this->assertTrue($styles->loadXML($zip->getFromName('word/styles.xml')));
            if (extension_loaded('gd')) {
                $this->assertNotFalse($zip->getFromName('word/media/kpi-chart.png'));
            }
            $zip->close();
        } finally {
            @unlink($path);
        }
    }

    public function test_long_documents_export_from_one_unchanged_snapshot(): void
    {
        $book = $this->publishedBook();
        $snapshot = $book->snapshot;
        $snapshot['title'] = 'Buku RKA Pengujian Dokumen Panjang';
        $snapshot['reporting_schema_version'] = 3;
        $snapshot['brand_name'] = 'Organisasi Pengujian';
        $snapshot['cycle_name'] = 'Rencana Tahunan 2035';
        $snapshot['budgets'][0]['period_amounts'] = ['2035-01' => '300.00', '2035-02' => '200.00'];
        $template = $snapshot['financial_report']['unit_managerial'][0];
        $snapshot['financial_report']['unit_managerial'] = [];
        for ($i = 1; $i <= 48; $i++) {
            $snapshot['financial_report']['unit_managerial'][] = [...$template,
                'unit' => 'Unit Pengujian '.$i.' dengan uraian organisasi yang panjang'];
        }
        for ($i = 1; $i <= 8; $i++) {
            $snapshot['sections'][] = ['code' => 'long-'.$i, 'title' => 'Evaluasi dan Rencana Kegiatan '.$i,
                'block_type' => 'narrative', 'content' => str_repeat("Dokumen ini menggunakan data pengujian. Evaluasi kegiatan menjelaskan capaian, penggunaan anggaran, dan tindak lanjut yang ditinjau secara independen.\n", 16)];
        }
        $book->update(['snapshot' => $snapshot]);
        // Compare the persisted JSON baseline: MySQL normalizes object key order.
        $book->refresh();
        $snapshot = $book->snapshot;
        foreach (['pdf', 'docx', 'xlsx'] as $format) {
            $bytes = $this->bytes($book, $format);
            $this->assertGreaterThan(1000, strlen($bytes));
            if (getenv('RKA_EXPORT_QA') === '1') {
                $directory = base_path('.tools/export-qa');
                if (!is_dir($directory)) mkdir($directory, 0775, true);
                file_put_contents($directory.'/long-rka-book.'.$format, $bytes);
            }
            $this->assertSame($snapshot, $book->fresh()->snapshot);
        }
    }

    public function test_current_budget_block_exports_all_formats_with_unchanged_snapshot_and_new_sheet(): void
    {
        $book = $this->publishedBook();
        $snapshot = $book->snapshot;
        $snapshot['reporting_schema_version'] = 2;
        $snapshot['sections'][2]['block_type'] = 'unit_budget';
        $book->update(['snapshot' => $snapshot]);
        $snapshot = $book->refresh()->snapshot;
        foreach (['pdf', 'docx'] as $format) {
            $this->assertGreaterThan(500, strlen($this->bytes($book, $format)));
        }
        $xlsx = $this->bytes($book, 'xlsx');
        $path = tempnam(sys_get_temp_dir(), 'rka-budget-');
        file_put_contents($path, $xlsx);
        try {
            $reader = new \PhpOffice\PhpSpreadsheet\Reader\Xlsx();
            $spreadsheet = $reader->load($path);
            try {
                $sheet = $spreadsheet->getSheetByName('Anggaran dan Realisasi');
                $this->assertNotNull($sheet);
                $this->assertNull($spreadsheet->getSheetByName('KPI Budget'));
                $this->assertSame('Alpha', $sheet->getCell('A2')->getValue());
                $this->assertSame('300.00', number_format((float) $sheet->getCell('E2')->getValue(), 2, '.', ''));
            } finally {
                $spreadsheet->disconnectWorksheets();
            }
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($path) === true);
            $chart = $zip->getFromName('xl/charts/chart1.xml');
            $this->assertNotFalse($chart);
            $this->assertStringContainsString('Anggaran dan Realisasi', $chart);
            $zip->close();
        } finally {
            @unlink($path);
        }
        $this->assertSame($snapshot, $book->fresh()->snapshot);
    }

    public function test_xlsx_contains_financial_sheets_and_chart(): void
    {
        $xlsx = $this->bytes($this->publishedBook(), 'xlsx');
        $this->assertStringStartsWith('PK', $xlsx);
        $path = tempnam(sys_get_temp_dir(), 'rka-xlsx-');
        file_put_contents($path, $xlsx);
        try {
            $reader = new \PhpOffice\PhpSpreadsheet\Reader\Xlsx();
            $spreadsheet = $reader->load($path);
            try {
                $this->assertSame('300.00', number_format(
                    (float)$spreadsheet->getSheetByName('Konsolidasi')->getCell('B8')->getValue(), 2, '.', ''));
                $this->assertSame('Alpha', $spreadsheet->getSheetByName('KPI Budget')->getCell('A2')->getValue());
                $this->assertNotNull($spreadsheet->getSheetByName('Rekonsiliasi'));
            } finally {
                $spreadsheet->disconnectWorksheets();
            }
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($path) === true);
            $this->assertNotFalse($zip->getFromName('xl/charts/chart1.xml'));
            $zip->close();
        } finally {
            @unlink($path);
        }
    }

    public function test_new_publication_layout_exports_explicit_monthly_plans_and_preserves_historic_formats(): void
    {
        $book = $this->publishedBook();
        $snapshot = $book->snapshot;
        $snapshot['reporting_schema_version'] = 3;
        $snapshot['brand_name'] = 'Yayasan Contoh';
        $snapshot['cycle_name'] = 'Rencana 2035';
        $snapshot['sections'][2]['block_type'] = 'unit_budget';
        $snapshot['budgets'] = [
            ['unit_id' => 1, 'account_code' => 'A01', 'name' => 'Program literasi', 'amount' => '500.00',
                'period_amounts' => ['1' => '200.00', '2035-05' => '300.00']],
            ['unit_id' => 2, 'account_code' => 'A02', 'name' => 'Belanja tanpa rencana', 'amount' => '75.00'],
            ['unit_id' => 2, 'account_code' => 'A03', 'name' => 'Belanja jadwal keliru', 'amount' => '100.00',
                'period_amounts' => ['2035-03' => '90.00']],
            ['unit_id' => 1, 'account_code' => 'A04', 'name' => '=Formula bukan rumus', 'amount' => '999999999999999.99',
                'period_amounts' => ['2035-12' => '999999999999999.99']],
        ];
        $book->update(['snapshot' => $snapshot]);
        $snapshot = $book->refresh()->snapshot;
        $book->organization()->update(['name' => 'Nama organisasi hidup berubah']);
        $tables = app(\App\Services\RkaPlatform\BookAutoContentService::class);
        $timeline = $tables->timeline($snapshot);
        $this->assertSame(2, $timeline['planned']);
        $this->assertSame(['Alpha', 'A01 · Program literasi', '2035-01', '200.00'], $timeline['rows'][0]);
        $this->assertSame(['Alpha', 'A01 · Program literasi', '2035-05', '300.00'], $timeline['rows'][1]);
        $this->assertSame('Belum tersedia', $timeline['rows'][2][2]);
        $this->assertSame('Rincian tidak valid', $timeline['rows'][3][2]);
        $this->assertStringContainsString('belum tersedia: 1; rincian tidak valid: 1', $timeline['notice']);
        $original = $tables->table('unit_budget', $snapshot);
        $print = $tables->printTables('unit_budget', $snapshot);
        $this->assertSame([4, 4, 3], array_map(fn ($table) => count($table['headers']), $print));
        $this->assertSame($original['rows'][0], array_merge($print[0]['rows'][0],
            array_slice($print[1]['rows'][0], 1), array_slice($print[2]['rows'][0], 1)));

        foreach (['pdf', 'docx', 'xlsx'] as $format) {
            $bytes = $this->bytes($book, $format);
            $this->assertGreaterThan(1000, strlen($bytes));
            if (getenv('RKA_EXPORT_QA') === '1') {
                $directory = base_path('.tools/export-qa');
                if (!is_dir($directory)) mkdir($directory, 0775, true);
                file_put_contents($directory.'/modern-rka-book.'.$format, $bytes);
            }
            $this->assertSame($snapshot, $book->fresh()->snapshot);
            if ($format === 'pdf') {
                $this->assertStringStartsWith('%PDF-', $bytes);
                continue;
            }
            $path = tempnam(sys_get_temp_dir(), 'rka-modern-');
            file_put_contents($path, $bytes);
            try {
                if ($format === 'docx') {
                    $zip = new ZipArchive();
                    $this->assertTrue($zip->open($path) === true);
                    $xml = $zip->getFromName('word/document.xml');
                    foreach (['Yayasan Contoh', 'Rencana 2035', 'Daftar bagian', '1. Introduction',
                        'Lampiran · Rencana bulanan', '2035-05', '300,00', 'Rincian tidak valid',
                        '999.999.999.999.999,99'] as $text) {
                        $this->assertStringContainsString($text, $xml);
                    }
                    $this->assertStringNotContainsString('Nama organisasi hidup berubah', $xml);
                    foreach (['word/document.xml', 'word/footer1.xml', 'word/styles.xml',
                        'word/_rels/document.xml.rels', '[Content_Types].xml'] as $entry) {
                        $document = new DOMDocument();
                        $this->assertTrue($document->loadXML($zip->getFromName($entry)));
                    }
                    $this->assertStringContainsString('w:instr=" PAGE "', $zip->getFromName('word/footer1.xml'));
                    $this->assertStringContainsString('rIdFooter', $zip->getFromName('word/_rels/document.xml.rels'));
                    $zip->close();
                } else {
                    $spreadsheet = (new \PhpOffice\PhpSpreadsheet\Reader\Xlsx())->load($path);
                    try {
                        $sheet = $spreadsheet->getSheetByName('Rencana Bulanan');
                        $this->assertNotNull($sheet);
                        $this->assertSame('2035-01', $sheet->getCell('C2')->getValue());
                        $this->assertSame(200, (int) $sheet->getCell('D2')->getValue());
                        $this->assertSame('Belum tersedia', $sheet->getCell('C4')->getValue());
                        $this->assertSame('Rincian tidak valid', $sheet->getCell('C5')->getValue());
                        $this->assertSame('999999999999999.99', $sheet->getCell('D6')->getValue());
                        $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $sheet->getCell('D6')->getDataType());
                        $this->assertSame('A04 · =Formula bukan rumus', $sheet->getCell('B6')->getValue());
                        $this->assertNotNull($spreadsheet->getSheetByName('Anggaran dan Realisasi'));
                    } finally {
                        $spreadsheet->disconnectWorksheets();
                    }
                }
            } finally {
                @unlink($path);
            }
        }
        $snapshot['reporting_schema_version'] = 2;
        $this->assertNull($tables->timeline($snapshot));
        $this->assertSame([$original], $tables->printTables('unit_budget', $snapshot));
    }


    public function test_detailed_appendix_preserves_every_leaf_and_month_in_mixed_orientation_book(): void
    {
        $book = $this->publishedBook();
        $s = $book->snapshot;
        $s['reporting_schema_version'] = 4;
        $s['units'] = [['id'=>1,'code'=>'A','name'=>'Unit identik'],['id'=>2,'code'=>'B','name'=>'Unit identik']];
        $s['budgets'] = [];
        for ($i=1; $i<=44; $i++) {
            $s['budgets'][] = ['unit_id'=>$i<=40 ? 1 : 2,'account_code'=>'0042','category'=>'OPERASIONAL',
                'name'=>sprintf('Kegiatan lengkap %03d',$i),'amount'=>'8.75',
                'period_amounts'=>$i===3 ? null : ($i===4 ? ['2035-01'=>'1.00'] : ['2035-01'=>'5.00','2035-12'=>'3.75']),
                'detail'=>['group'=>'Program pendidikan','subgroup'=>'Kegiatan unit','measure'=>'paket',
                    'quantity'=>'7.0000','unit_price'=>'1.2500','calculation'=>'Volume × harga']];
        }
        $s['budgets'][] = ['unit_id'=>2,'account_code'=>'BIG','category'=>'OPERASIONAL',
            'name'=>'Nominal presisi tinggi','amount'=>'999999999999999.99',
            'period_amounts'=>['2035-12'=>'999999999999999.99']];
        $book->update(['snapshot'=>$s]);
        $s = $book->fresh()->snapshot;
        $appendix = app(\App\Services\RkaPlatform\BudgetAppendix::class);
        $matrix = $appendix->table($s);
        $groups = $appendix->printGroups($s);
        $this->assertCount(2,$groups);
        $this->assertStringContainsString('A · Unit identik',$groups[0]['title']);
        $this->assertStringContainsString('B · Unit identik',$groups[1]['title']);
        $this->assertCount(4,$groups[0]['tables']);
        foreach ($groups as $group) {
            $details = $group['tables'][0];
            foreach ($details['rows'] as $index=>$row) {
                $source = $matrix['rows'][$row[0]-1];
                $this->assertSame($source[10],$row[7]);
                $this->assertSame($source[6],$row[3]);
                foreach (array_slice($group['tables'],1) as $band=>$table) {
                    $this->assertSame(array_slice($source,13+$band*4,4),array_slice($table['rows'][$index],3));
                }
            }
        }
        foreach (['pdf','docx','xlsx'] as $format) {
            $bytes = $this->bytes($book,$format);
            if (getenv('RKA_EXPORT_QA') === '1') {
                $directory=base_path('.tools/export-qa');
                if (!is_dir($directory)) mkdir($directory,0775,true);
                file_put_contents($directory.'/full-appendix.'.$format,$bytes);
            }
            $this->assertSame($s,$book->fresh()->snapshot);
            if ($format === 'pdf') {
                $pdf = new \setasign\Fpdi\Fpdi('P','pt');
                $count=$pdf->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($bytes));
                $sizes=[];
                for ($i=1;$i<=$count;$i++) $sizes[]=$pdf->getTemplateSize($pdf->importPage($i));
                $this->assertSame('P',$sizes[0]['orientation']);
                $this->assertSame('L',$sizes[$count-1]['orientation']);
                $this->assertGreaterThan(1100,$sizes[$count-1]['width']);
                continue;
            }
            $path=tempnam(sys_get_temp_dir(),'appendix-');
            file_put_contents($path,$bytes);
            try {
                if ($format==='docx') {
                    $zip=new ZipArchive();
                    $this->assertTrue($zip->open($path)===true);
                    $xml=$zip->getFromName('word/document.xml');
                    $document=new DOMDocument();
                    $this->assertTrue($document->loadXML($xml));
                    $xp=new \DOMXPath($document);
                    $xp->registerNamespace('w','http://schemas.openxmlformats.org/wordprocessingml/2006/main');
                    $this->assertSame(2,$xp->query('//w:sectPr')->length);
                    $this->assertSame(1,$xp->query('//w:pgSz[@w:orient="landscape"]')->length);
                    foreach (['Kegiatan lengkap 001','Kegiatan lengkap 044','Nominal presisi tinggi','999.999.999.999.999,99','Subtotal kategori','2035-12','Tidak valid','Belum tersedia'] as $needle) $this->assertStringContainsString($needle,$xml);
                    foreach ($xp->query('//w:tbl[w:tblPr/w:tblW[@w:w="22228"]]') as $table) {
                        $sum=0;
                        foreach ($xp->query('w:tblGrid/w:gridCol',$table) as $col) $sum+=(int)$col->getAttribute('w:w');
                        $this->assertSame(22228,$sum);
                        $this->assertGreaterThanOrEqual(1,$xp->query('w:tr/w:trPr/w:tblHeader',$table)->length);
                    }
                    $zip->close();
                } else {
                    $xlsx=(new \PhpOffice\PhpSpreadsheet\Reader\Xlsx())->load($path);
                    $sheet=$xlsx->getSheetByName('Rincian Anggaran');
                    $this->assertSame('0042',$sheet->getCell('F2')->getValue());
                    $this->assertSame('Kegiatan lengkap 001',$sheet->getCell('G2')->getValue());
                    $this->assertSame(5.0,(float)$sheet->getCell('N2')->getValue());
                    $this->assertSame(3.75,(float)$sheet->getCell('Y2')->getValue());
                    $this->assertSame('',(string)$sheet->getCell('N4')->getValue());
                    $xlsx->disconnectWorksheets();
                }
            } finally { unlink($path); }
        }
    }

}
