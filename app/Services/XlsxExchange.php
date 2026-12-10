<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;

/** Bounded, value-only XLSX reader shared by the operational exchange actions. */
class XlsxExchange
{
    public function read(UploadedFile $file, array $headers, ?string $sheetName = null, int $maxRows = 5000, array $textColumns = [], array $roundableColumns = []): array
    {
        if (strtolower($file->getClientOriginalExtension()) !== 'xlsx' || $file->getSize() > 10 * 1024 * 1024) {
            $this->fail('Gunakan berkas XLSX maksimal 10 MB.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($file->getRealPath()) !== true) $this->fail('Berkas XLSX tidak valid.');
        try {
            $expanded = 0;
            if ($zip->numFiles > 1000) $this->fail('Isi berkas Excel terlalu besar.');
            for ($i=0;$i<$zip->numFiles;$i++) {
                $expanded += (int)($zip->statIndex($i)['size'] ?? 0);
                if ($expanded > 50 * 1024 * 1024) $this->fail('Isi berkas Excel terlalu besar.');
            }
        } finally { $zip->close(); }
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
                    if (in_array($name,$textColumns,true) && $value !== null && $value !== '' && !is_string($value)) {
                        $this->fail('Baris '.$r.': kode/identitas harus berupa teks agar nol di depan tidak hilang.');
                    }
                    if (is_int($value) || is_float($value)) {
                        $encoded = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
                        // Opt-in for legacy monthly values only; keep the original decimal representation
                        // for explicit cent rounding, never relax account/identity or other import formats.
                        $roundable = in_array($name,$roundableColumns,true)
                            && preg_match('/^\d{1,13}\.\d{1,20}$/D',$encoded);
                        if (str_contains(strtolower($encoded),'e') || (strlen(ltrim(str_replace(['.','-'],'',$encoded),'0'))>15 && !$roundable)) {
                            $this->fail('Baris '.$r.': angka presisi tinggi harus ditulis sebagai teks desimal.');
                        }
                        if ($roundable) $value=$encoded;
                    }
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
