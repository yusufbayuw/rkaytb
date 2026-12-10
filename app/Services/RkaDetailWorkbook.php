<?php

namespace App\Services;

use App\Support\RkaDecimal;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/** The ADM exchange format: one root, category branches, local row references and 12 months. */
class RkaDetailWorkbook
{
    public static function headers(): array
    {
        return ['root','child','','URAIAN',...range(1,12)];
    }

    public function read(UploadedFile $file, bool $allowRounding = false): array
    {
        $rows = app(XlsxExchange::class)->read($file,self::headers(),'Detail',5000,[''],$allowRounding?range(1,12):[]);
        $nodes = $children = [];
        $total = '0.00';
        $roundedCells=0; $roundingDelta='0';
        foreach ($rows as $number=>$row) {
            $id = $row['root']; $parent = $row['child']===''?'0':$row['child'];
            if (!preg_match('/^[1-9][0-9]{0,8}$/D',$id) || !preg_match('/^(0|[1-9][0-9]{0,8})$/D',$parent)
                || isset($nodes[$id])) $this->fail('Baris '.$number.': root/child tidak valid atau ID berulang.');
            if ($row['URAIAN']==='' || mb_strlen($row['URAIAN'])>255 || mb_strlen($row[''])>255) {
                $this->fail('Baris '.$number.': uraian wajib diisi; uraian dan akun maksimal 255 karakter.');
            }
            $months = [];
            $amount = '0.00';
            for ($m=1;$m<=12;$m++) {
                $raw=$row[$m]===''?'0':$row[$m];
                try {
                    if ($allowRounding && preg_match('/^\d{1,15}\.\d{3,20}$/D',$raw)) {
                        $months[$m]=RkaDecimal::round($raw);
                        if (bccomp($raw,$months[$m],20)!==0) {
                            $roundedCells++;
                            $roundingDelta=bcadd($roundingDelta,bcsub($months[$m],$raw,20),20);
                        }
                    } else $months[$m]=RkaDecimal::input($raw,'amount');
                } catch (ValidationException $e) { $this->fail('Baris '.$number.', bulan '.$m.': nominal tidak valid.'); }
                $amount = bcadd($amount,$months[$m],2);
            }
            RkaDecimal::round($amount);
            $total = bcadd($total,$amount,2);
            $nodes[$id] = ['id'=>(int)$id,'parent'=>(int)$parent,'name'=>$row['URAIAN'],'account'=>$row[''],
                'months'=>$months,'amount'=>$amount,'row'=>$number];
            $children[$parent][] = (int)$id;
        }
        RkaDecimal::round($total);
        $roots = $children[0] ?? [];
        if (count($roots)!==1) $this->fail('Lembar Detail wajib memiliki tepat satu root utama dengan child = 0.');
        $root = $roots[0];
        if ($nodes[$root]['amount']!=='0.00' || $nodes[$root]['account']!=='' || empty($children[$root])) {
            $this->fail('Root utama harus berupa judul unit tanpa akun/nominal, dengan minimal satu kategori.');
        }
        $ordered = $groups = $mixed = [];
        $walk = function (int $id,int $group,int $depth) use (&$walk,&$ordered,&$groups,&$mixed,$nodes,$children): void {
            if ($depth>90 || isset($ordered[$id])) $this->fail('Hierarki mengandung siklus atau terlalu dalam.');
            $node = $nodes[$id];
            $node['group'] = $group;
            $node['is_parent'] = isset($children[$id]);
            $ordered[$id] = $node;
            $groups[$group]['total'] = bcadd($groups[$group]['total'],$node['amount'],2);
            if ($node['is_parent'] && $node['amount']!=='0.00') {
                if (mb_strlen($node['name'].' (Anggaran langsung)')>255) $this->fail('Baris '.$node['row'].': uraian anggaran langsung terlalu panjang.');
                $mixed[] = ['row'=>$node['row'],'name'=>$node['name'],'amount'=>$node['amount']];
            }
            foreach ($children[$id] ?? [] as $child) $walk($child,$group,$depth+1);
        };
        foreach ($children[$root] as $group) {
            $groups[$group] = ['id'=>$group,'name'=>$nodes[$group]['name'],'total'=>'0.00'];
            $walk($group,$group,1);
        }
        if (count($ordered)!==count($nodes)-1) $this->fail('Ada baris tanpa induk yang valid atau hierarki terputus/siklik.');
        return ['root'=>$nodes[$root],'nodes'=>$ordered,'groups'=>array_values($groups),'mixed'=>$mixed,
            'rows'=>count($nodes),'total'=>$total,'rounding_count'=>$roundedCells,'rounding_delta'=>$roundingDelta,'fingerprint'=>hash_file('sha256',$file->getRealPath())];
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['file'=>$message]);
    }
}
