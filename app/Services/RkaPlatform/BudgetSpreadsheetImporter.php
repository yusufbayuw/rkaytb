<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{BudgetLine, Cycle};
use App\Support\RkaDecimal;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Additive, unit-scoped import. Preview and commit use the same leaf calculation. */
class BudgetSpreadsheetImporter
{
    private const HEADERS = ['Kategori', 'Uraian', 'Akun', 'Kelompok', 'Subkelompok', 'Satuan', 'Volume', 'Harga satuan', 'Nominal'];
    private const ACTIVITY_HEADER = 'Jadwal kegiatan';
    private const MAX_ROWS = 500;

    public function __construct(private BudgetDraftService $drafts, private AuditTrail $audit) {}

    public static function headers(Cycle $cycle): array
    {
        return [...self::HEADERS,...array_keys(BudgetPeriodPlan::months($cycle)),self::ACTIVITY_HEADER];
    }


    public function template(Cycle $cycle, int $actor, ?int $unitId): StreamedResponse
    {
        $scope = $this->drafts->scope($cycle, $actor, $unitId, true);
        $months = array_keys(BudgetPeriodPlan::months($cycle));
        return response()->streamDownload(function () use ($scope, $months) {
            $book = new Spreadsheet();
            try {
                $sheet = $book->getActiveSheet();
                $sheet->setTitle('Anggaran');
                $headers = [...self::HEADERS, ...$months, self::ACTIVITY_HEADER];
                $sheet->fromArray([$headers], null, 'A1');
                $last = Coordinate::stringFromColumnIndex(count($headers));
                $sheet->getStyle('A1:'.$last.'1')->getFont()->setBold(true);
                $sheet->getStyle('A:C')->getNumberFormat()->setFormatCode('@');
                $sheet->getStyle($last.':'.$last)->getNumberFormat()->setFormatCode('@');
                $sheet->getColumnDimension($last)->setWidth(32);
                $sheet->freezePane('D2');
                $sheet->getColumnDimension('B')->setWidth(42);
                foreach (['A','C','D','E','F','G','H','I'] as $column) $sheet->getColumnDimension($column)->setWidth(22);
                $help = $book->createSheet();
                $help->setTitle('Panduan');
                $instructions = [
                    ['Unit tujuan', $scope['unit']],
                    ['Isi hanya lembar Anggaran. Maksimal '.self::MAX_ROWS.' rincian, tanpa baris subtotal.'],
                    ['Isi Nominal ATAU Volume dan Harga satuan. Jika Nominal diisi bersama volume/harga, harus sama dengan hasil perhitungan.'],
                    ['Gunakan angka nonnegatif, tanpa rumus. Salin sebagai nilai; kode akun wajib teks agar nol di depan tidak hilang.'],
                    ['Bulan opsional. Jika diisi, jumlahnya harus sama dengan nominal; bulan lain dianggap nol.'],
                    ['Jadwal kegiatan opsional: ANGGARAN untuk menyalin bulan alokasi positif, atau YYYY-MM,YYYY-MM untuk bulan pelaksanaan. Kosong berarti belum ditetapkan.'],
                    ['Kategori yang diperbolehkan:'],
                    ...array_map(fn ($category) => [$category], $scope['categories']),
                ];
                foreach ($instructions as $i => $row) {
                    foreach ($row as $j => $value) $help->setCellValueExplicit([$j + 1, $i + 1], (string) $value, DataType::TYPE_STRING);
                }
                $help->getColumnDimension('A')->setWidth(115);
                $help->getColumnDimension('B')->setWidth(40);
                $book->setActiveSheetIndex(0);
                (new XlsxWriter($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, 'template-anggaran-'.$cycle->id.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public function preview(Cycle $cycle, int $actor, ?int $unitId, UploadedFile $file, ?array $detailMapping = null, bool $acceptMixed = false): array
    {
        $cycle = Cycle::where('organization_id', $cycle->organization_id)->whereKey($cycle->id)->firstOrFail();
        $scope = $this->drafts->scope($cycle, $actor, $unitId, true);
        $rows = $detailMapping === null ? $this->read($cycle, $scope, $file) : app(DetailBudgetFormat::class)->rows($cycle,$scope,$file,$detailMapping,$acceptMixed);
        $this->assertDistinct($cycle, $scope['unit_id'], $rows);
        return $this->summary($cycle, $actor, $scope, $rows);
    }

    public function commit(Cycle $cycle, int $actor, ?int $unitId, UploadedFile $file, string $expected, ?array $detailMapping = null, bool $acceptMixed = false): int
    {
        return DB::transaction(function () use ($cycle, $actor, $unitId, $file, $expected, $detailMapping, $acceptMixed) {
            $cycle = Cycle::where('organization_id', $cycle->organization_id)->whereKey($cycle->id)
                ->lockForUpdate()->firstOrFail();
            $scope = $this->drafts->scope($cycle, $actor, $unitId, true);
            $rows = $detailMapping === null ? $this->read($cycle, $scope, $file) : app(DetailBudgetFormat::class)->rows($cycle,$scope,$file,$detailMapping,$acceptMixed);
            $summary = $this->summary($cycle, $actor, $scope, $rows);
            if ($expected === '' || !hash_equals($summary['fingerprint'], $expected)) {
                $this->fail('Isi berkas atau unit berubah. Periksa pratinjau kembali.');
            }
            $this->assertDistinct($cycle, $scope['unit_id'], $rows);
            foreach ($rows as $row) {
                $row['metadata'] = ($row['metadata'] ?? []) + ['budget_import_key' => $this->rowKey($row)];
                $line = BudgetLine::create($row + [
                    'organization_id' => $cycle->organization_id, 'cycle_id' => $cycle->id, 'created_by' => $actor,
                ]);
                $this->audit->record($cycle->organization_id, $actor, 'budget.created', 'budget_line', $line->id,
                    ['import_fingerprint' => $summary['fingerprint']]);
            }
            $this->audit->record($cycle->organization_id, $actor, 'budget.imported', 'cycle', $cycle->id, [
                'unit_id' => $scope['unit_id'], 'row_count' => count($rows), 'fingerprint' => $summary['fingerprint'],
            ]);
            return count($rows);
        });
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['budgetFile' => $message]);
    }

    private function read(Cycle $cycle, array $scope, UploadedFile $file): array
    {
        if (strtolower($file->getClientOriginalExtension()) !== 'xlsx' || $file->getSize() > 5 * 1024 * 1024) {
            $this->fail('Gunakan berkas XLSX maksimal 5 MB.');
        }
        $months = array_keys(BudgetPeriodPlan::months($cycle));
        $headers = [...self::HEADERS, ...$months];
        $zip = new \ZipArchive();
        if ($zip->open($file->getRealPath()) !== true) $this->fail('Berkas XLSX tidak valid.');
        try {
            $expanded = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $expanded += (int) ($zip->statIndex($i)['size'] ?? 0);
                if ($expanded > 50 * 1024 * 1024 || $zip->numFiles > 1000) $this->fail('Isi berkas Excel terlalu besar.');
            }
        } finally {
            $zip->close();
        }
        $reader = new XlsxReader();
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly('Anggaran');
        $book = null;
        try {
            $info = collect($reader->listWorksheetInfo($file->getRealPath()))->firstWhere('worksheetName', 'Anggaran');
            if (!$info || $info['totalRows'] > self::MAX_ROWS + 1 || $info['totalColumns'] > count($headers)+1) {
                $this->fail('Gunakan lembar Anggaran dari template siklus ini (maksimal '.self::MAX_ROWS.' baris).');
            }
            $book = $reader->load($file->getRealPath());
            $sheet = $book->getSheetByName('Anggaran');
            $actual = [];
            foreach ($headers as $i => $header) {
                $actual[] = trim((string) $sheet->getCell([$i + 1, 1])->getValue());
            }
            if ($actual !== $headers) $this->fail('Header tidak sesuai template siklus ini. Unduh kembali template.');
            $optional = trim((string)$sheet->getCell([count($headers)+1,1])->getValue());
            if ($optional !== '' && $optional !== self::ACTIVITY_HEADER) $this->fail('Kolom tambahan harus bernama Jadwal kegiatan.');
            if ($optional === self::ACTIVITY_HEADER) $headers[] = self::ACTIVITY_HEADER;
            elseif ($info['totalColumns'] > count($headers)) $this->fail('Kolom tambahan tanpa header tidak didukung.');
            $rows = [];
            $rowErrors = [];
            for ($row = 2; $row <= $sheet->getHighestDataRow(); $row++) {
                try {
                    $values = [];
                    foreach ($headers as $i => $header) {
                        $cell = $sheet->getCell([$i + 1, $row]);
                        if ($cell->getDataType() === DataType::TYPE_FORMULA || $cell->getDataType() === DataType::TYPE_ERROR) {
                            $this->fail('Gunakan nilai, bukan rumus/error Excel.');
                        }
                        $value = $cell->getValue();
                        if ($value !== null && !is_scalar($value)) $this->fail('Nilai sel tidak didukung.');
                        if ($i === 2 && $value !== null && !is_string($value)) $this->fail('Kode akun harus berupa teks.');
                        if (is_float($value) || is_int($value)) {
                            // XLSX numeric cells cannot reliably preserve more than 15 significant digits.
                            $value = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
                            if (strlen(ltrim(str_replace(['.', '-'], '', $value), '0')) > 15) {
                                $this->fail('Angka presisi tinggi harus ditulis sebagai teks desimal.');
                            }
                        }
                        $values[] = trim((string) ($value ?? ''));
                    }
                    if (!array_filter($values, fn ($value) => $value !== '')) continue;
                    [$category, $name, $account, $group, $subgroup, $measure, $quantity, $price, $manual] = $values;
                    $mode = $quantity !== '' || $price !== '' ? 'quantity_price' : 'manual';
                    $attrs = $this->drafts->normalize($cycle, $scope, [
                        'lineName' => $name, 'lineCategory' => $category, 'lineAccountCode' => $account,
                        'lineGroup' => $group, 'lineSubgroup' => $subgroup, 'lineMeasure' => $measure,
                        'lineCalculationMode' => $mode, 'lineAmount' => $manual, 'lineQuantity' => $quantity,
                        'lineUnitPrice' => $price, 'linePeriods' => array_combine($months, array_slice($values, count(self::HEADERS),count($months))),
                        ...BudgetActivityPlan::fromCell($values[count(self::HEADERS)+count($months)] ?? ''),
                    ]);
                    if ($mode === 'quantity_price' && $manual !== '' && bccomp(RkaDecimal::input($manual, 'lineAmount'), $attrs['amount'], 2) !== 0) {
                        $this->fail('Nominal tidak sama dengan volume × harga satuan.');
                    }
                    $rows[] = $attrs;
                } catch (ValidationException $e) {
                    $rowErrors[] = 'Baris '.$row.': '.collect($e->errors())->flatten()->first();
                }
            }
            if ($rowErrors) {
                throw ValidationException::withMessages(['budgetFile' => $rowErrors]);
            }
            if (!$rows) $this->fail('Belum ada rincian anggaran pada lembar Anggaran.');
            return $rows;
        } catch (ValidationException $e) {
            throw $e;
        } catch (\PhpOffice\PhpSpreadsheet\Exception $e) {
            $this->fail('Berkas Excel tidak dapat dibaca. Gunakan template XLSX.');
        } finally {
            $book?->disconnectWorksheets();
        }
    }

    private function rowKey(array $row): string
    {
        // Canonical key includes only the effective financial/input detail, not status or import metadata.
        return hash('sha256', json_encode([
            $row['unit_id'] === null ? null : (int) $row['unit_id'],
            $row['category'], $row['name'], $row['account_code'], (string) $row['amount'],
            $row['period_amounts'], BudgetDetail::effective($row['metadata'], (string) $row['amount']),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function assertDistinct(Cycle $cycle, int $unitId, array $rows): void
    {
        $keys = array_map($this->rowKey(...), $rows);
        if (count($keys) !== count(array_unique($keys))) $this->fail('Ada rincian identik di dalam file. Bedakan uraian/kelompok atau hapus duplikat.');
        $lookup = array_fill_keys($keys, true);
        foreach (BudgetLine::where('organization_id', $cycle->organization_id)->where('cycle_id', $cycle->id)
            ->where('unit_id', $unitId)->cursor() as $line) {
            $existing = $line->only(['unit_id','category','name','account_code','amount','period_amounts','metadata']);
            // Canonicalize valid historic month keys before comparing.
            $existing['period_amounts'] = BudgetPeriodPlan::read($cycle, $existing['period_amounts'], $line->amount);
            if (isset($lookup[$this->rowKey($existing)]) || isset($lookup[$line->metadata['budget_import_key'] ?? ''])) $this->fail('Rincian sudah tersedia: '.$line->name.'. Impor tidak menimpa anggaran existing.');
        }
    }

    private function summary(Cycle $cycle, int $actor, array $scope, array $rows): array
    {
        $totals = [];
        foreach ($rows as $row) {
            $category = $row['category'];
            $totals[$category] = bcadd($totals[$category] ?? '0.00', $row['amount'], 2);
        }
        return [
            'unit' => $scope['unit'], 'count' => count($rows), 'totals' => $totals,
            'sample' => array_map(fn ($row) => [
                'name' => $row['name'], 'category' => $row['category'], 'amount' => $row['amount'],
                'scheduled' => $row['period_amounts'] !== null,
                'activity_months' => $row['metadata'][BudgetActivityPlan::KEY] ?? null,
            ], array_slice($rows, 0, 10)),
            'fingerprint' => hash('sha256', json_encode([$cycle->organization_id, $cycle->id, $actor, $scope['unit_id'], $rows], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
        ];
    }
}
