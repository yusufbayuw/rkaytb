<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;

/** Bounded, value-only XLSX reader shared by the operational exchange actions. */
class XlsxExchange
{
    public function read(UploadedFile $file, array $headers, ?string $sheetName = null, int $maxRows = 5000): array
    {
        if (strtolower($file->getClientOriginalExtension()) !== 'xlsx' || $file->getSize() > 10 * 1024 * 1024) {
            $this->fail('Gunakan berkas XLSX maksimal 10 MB.');
        }
        $book = null;
        try {
            $reader = new Xlsx();
            if (!$reader->canRead($file->getRealPath())) $this->fail('Berkas bukan XLSX yang valid.');
            $sheets = $reader->listWorksheetInfo($file->getRealPath());
            $sheet = $sheetName === null ? ($sheets[0] ?? null) : collect($sheets)->firstWhere('worksheetName',$sheetName);
            if (!$sheet || $sheet['totalRows'] > $maxRows + 1 || $sheet['totalColumns'] > count($headers)) {
                $this->fail('Lembar/ukuran tidak sesuai template. Maksimal '.$maxRows.' baris.');
            }
            $reader->setReadDataOnly(false);
            $reader->setLoadSheetsOnly($sheet['worksheetName']);
            $book = $reader->load($file->getRealPath());
            $worksheet = $book->getSheet(0);
            $header = $worksheet->rangeToArray('A1:'.\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($headers)).'1',null,false,false)[0];
            $header = array_map(fn ($v) => trim((string)$v),$header);
            if ($header !== array_map(fn ($v) => trim((string)$v),$headers)) {
                $this->fail('Judul kolom tidak sesuai. Gunakan template dari aplikasi.');
            }
            $rows = [];
            for ($r=2;$r<=$sheet['totalRows'];$r++) {
                $values = [];
                foreach ($headers as $i=>$name) {
                    $cell = $worksheet->getCell([$i+1,$r]);
                    if (in_array($cell->getDataType(),['f','e'],true)) $this->fail('Baris '.$r.': rumus atau nilai error tidak dapat diimpor. Salin sebagai nilai.');
                    $value = $cell->getValue();
                    if ($value !== null && !is_scalar($value)) $this->fail('Baris '.$r.': isi sel tidak valid.');
                    $values[] = $value === null ? '' : trim((string)$value);
                }
                if (array_filter($values,fn ($value)=>$value!=='')) $rows[$r] = array_combine($headers,$values);
            }
            if (!$rows) $this->fail('Tidak ada data untuk diimpor.');
            return $rows;
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->fail('Berkas XLSX tidak dapat dibaca.');
        } finally {
            $book?->disconnectWorksheets();
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['file'=>$message]);
    }
}
