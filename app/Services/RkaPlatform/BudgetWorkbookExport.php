<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{BudgetLine,Cycle,Unit};
use App\Services\RkaDetailWorkbook;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\{Coordinate,DataType};
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BudgetWorkbookExport
{
    public function __construct(private TenantAccess $access) {}

    public function unit(Cycle $cycle,int $actor,?int $requested): Unit
    {
        $this->access->requireRole($cycle->organization_id,$actor,['owner','admin','finance','unit_manager']);
        $member=$this->access->membership($cycle->organization_id,$actor);
        if (!array_intersect($member->roles??[],['owner','admin','finance'])) {
            abort_unless($member->unit_id && ($requested===null || $requested===(int)$member->unit_id),403);
            return Unit::where('organization_id',$cycle->organization_id)->where('active',true)->findOrFail($member->unit_id);
        }
        if (!$requested) $this->fail('Pilih satu unit terlebih dahulu untuk ekspor XLSX.');
        return Unit::where('organization_id',$cycle->organization_id)->findOrFail($requested);
    }

    public function download(Cycle $cycle,int $actor,?int $unitId,bool $detail=false): StreamedResponse
    {
        $unit=$this->unit($cycle,$actor,$unitId);
        $lines=BudgetLine::where('organization_id',$cycle->organization_id)->where('cycle_id',$cycle->id)
            ->where('unit_id',$unit->id)->orderBy('category')->orderBy('id')->limit(5001)->get();
        if ($lines->isEmpty()) $this->fail('Belum ada anggaran pada unit ini.');
        if ($lines->count()>5000) $this->fail('Ekspor maksimal 5.000 rincian per unit.');
        $months=array_keys(BudgetPeriodPlan::months($cycle));
        if (!$months) $this->fail('Periode siklus tidak didukung oleh format Excel.');
        if ($detail && !DetailBudgetFormat::calendarYear($cycle)) $this->fail('Format Detail membutuhkan siklus Januari–Desember.');
        $standard=[];
        $tree=[[1,0,'','ANGGARAN UNIT '.$unit->name.' '.$cycle->year,...array_fill(0,12,'')]];
        $nodes=[]; $next=2;
        $node=function (int $parent,string $label) use (&$tree,&$nodes,&$next): int {
            $key=json_encode([$parent,$label],JSON_THROW_ON_ERROR);
            if (!isset($nodes[$key])) {
                $nodes[$key]=$next++;
                $tree[]=[$nodes[$key],$parent,'',$label,...array_fill(0,12,'')];
            }
            return $nodes[$key];
        };
        foreach ($lines as $line) {
            $d=BudgetDetail::effective($line->metadata,$line->amount);
            $periods=BudgetPeriodPlan::read($cycle,$line->period_amounts,$line->amount);
            if (BudgetPeriodPlan::hasSchedule($line->period_amounts) && $periods===null) $this->fail('Rencana bulanan #'.$line->id.' tidak valid. Koreksi sebelum ekspor.');
            $rawActivity=$line->metadata[BudgetActivityPlan::KEY]??null;
            $activity=BudgetActivityPlan::read($cycle,$rawActivity);
            if ($rawActivity!==null && $activity===null) $this->fail('Jadwal kegiatan #'.$line->id.' tidak valid.');
            $standard[]=[$line->category,$line->name,$line->account_code??'',$d['group'],$d['subgroup'],
                $d['quantity']===''?'':$d['measure'],$d['quantity'],$d['unit_price'],$line->amount,
                ...array_map(fn($month)=>$periods[$month]??'',$months),implode(',',$activity??[])];
            if ($detail) {
                if ($periods===null) $this->fail('Rincian #'.$line->id.' belum memiliki rencana 12 bulan lengkap. Gunakan Ekspor Anggaran.');
                $parent=$node(1,$line->category);
                if ($d['group']!=='') $parent=$node($parent,$d['group']);
                if ($d['subgroup']!=='') $parent=$node($parent,$d['subgroup']);
                $tree[]=[$next++,$parent,$line->account_code??'',$line->name,...array_values($periods)];
            }
        }
        if ($detail && count($tree)>5000) $this->fail('Hierarki Detail melebihi 5.000 baris. Gunakan Ekspor Anggaran.');
        $headers=BudgetSpreadsheetImporter::headers($cycle);
        $filename=($detail?'detail':'anggaran').'-'.$cycle->year.'-unit-'.$unit->id.'.xlsx';
        return response()->streamDownload(function () use ($unit,$cycle,$standard,$headers,$tree,$detail,$lines) {
            $book=new Spreadsheet();
            try {
                $sheet=$book->getActiveSheet();
                if ($detail) {
                    $this->sheet($sheet,'Detail',RkaDetailWorkbook::headers(),$tree,4,range(4,15));
                    $sheet=$book->createSheet();
                }
                $this->sheet($sheet,'Anggaran',$headers,$standard,2,range(6,count($headers)-2));
                $help=$book->createSheet()->setTitle('Panduan');
                $guide=[
                    ['Organisasi', (string)$cycle->organization_id],
                    ['Unit', $unit->name],
                    ['Tahun', (string)$cycle->year],
                    ['Jumlah rincian', (string)$lines->count()],
                    ['Draf', (string)$lines->where('status','draft')->count()],
                    ['Disetujui', (string)$lines->where('status','approved')->count()],
                    ['Gunakan Anggaran untuk mempertahankan volume, harga satuan, dan jadwal kegiatan.'],
                    ['Detail hanya memuat hierarki dan alokasi bulanan, bukan dasar perhitungan atau jadwal kegiatan.'],
                    ['Impor selalu menghasilkan draf, tidak menyalin persetujuan dan tidak menimpa anggaran existing.'],
                    ['Maksimal 500 rincian per impor. Jika lebih, bagi file Anggaran.'],
                    ['Ekspor meliputi semua rincian unit ini, bukan filter tabel atau saldo resmi.'],
                ];
                foreach ($guide as $i=>$row) foreach ($row as $j=>$value) $help->setCellValueExplicit([$j+1,$i+1],(string)$value,DataType::TYPE_STRING);
                $help->getColumnDimension('A')->setWidth(112);
                $help->getColumnDimension('B')->setWidth(42);
                $book->setActiveSheetIndex(0);
                (new Xlsx($book))->save('php://output');
            } finally { $book->disconnectWorksheets(); }
        },$filename,['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    private function sheet($sheet,string $name,array $headers,array $rows,int $wideColumn,array $numeric): void
    {
        $sheet->setTitle($name);
        foreach ([$headers,...$rows] as $r=>$row) {
            foreach ($row as $c=>$value) {
                $value=(string)$value;
                // Preserve exact values beyond Excel's 15-digit numeric precision as text.
                $number=$r>0 && in_array($c,$numeric,true) && preg_match('/^\d+(?:\.\d+)?$/D',$value)
                    && strlen(ltrim(str_replace('.','',$value),'0'))<=15;
                $sheet->setCellValueExplicit([$c+1,$r+1],$value,$number?DataType::TYPE_NUMERIC:DataType::TYPE_STRING);
            }
        }
        $last=Coordinate::stringFromColumnIndex(count($headers));
        $sheet->getStyle('A1:'.$last.'1')->getFont()->setBold(true);
        $sheet->freezePane(Coordinate::stringFromColumnIndex($wideColumn+1).'2');
        foreach (range(1,count($headers)) as $column) $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($column))->setWidth($column===$wideColumn?48:20);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['budgetExport'=>$message]);
    }
}
