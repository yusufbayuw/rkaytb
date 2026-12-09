<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{Book, BookSection, BookTemplate, Cycle, Organization};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Reuse a single draft builder for the standard and custom template paths. */
class BookDraftFactory
{
    private const STANDARD_NAME = 'Buku RKA Standar';
    private const STANDARD_SECTIONS = [
        ['code'=>'intro','title'=>'Pendahuluan dan arah kebijakan','block_type'=>'narrative','required'=>true],
        ['code'=>'consolidated','title'=>'Rekap Anggaran Organisasi','block_type'=>'consolidated','required'=>true],
        ['code'=>'unit','title'=>'Ringkasan Anggaran per Unit','block_type'=>'unit_budget','required'=>true],
        ['code'=>'sharing','title'=>'Sharing Budget','block_type'=>'shared_cost','required'=>true],
        ['code'=>'validation','title'=>'Validasi Anggaran Perencanaan','block_type'=>'reconciliation','required'=>true],
    ];

    public function __construct(private TenantAccess $access, private AuditTrail $audit) {}

    private function lockCycle(Cycle $cycle,int $actor,string $kind): Cycle
    {
        $this->access->requireRole($cycle->organization_id,$actor,['owner','admin','editor']);
        $locked = Cycle::where('organization_id',$cycle->organization_id)->whereKey($cycle->id)->lockForUpdate()->firstOrFail();
        $this->access->requireRole($locked->organization_id,$actor,['owner','admin','editor']);
        if (!in_array($kind,['planning','closing'],true) || ($kind === 'planning' && $locked->status !== 'draft')) {
            throw ValidationException::withMessages(['book'=>'Pilih siklus terbuka untuk RKA perencanaan.']);
        }
        return $locked;
    }

    public function fromTemplate(Cycle $cycle,int $actor,int $templateId,string $title,string $kind): Book
    {
        if (trim($title)==='' || mb_strlen($title)>160) {
            throw ValidationException::withMessages(['bookTitle'=>'Isi judul buku (maksimal 160 karakter).']);
        }
        return DB::transaction(function () use ($cycle,$actor,$templateId,$title,$kind) {
            $cycle = $this->lockCycle($cycle,$actor,$kind);
            $template = BookTemplate::where('organization_id',$cycle->organization_id)
                ->where('active',true)->findOrFail($templateId);
            return $this->create($cycle,$actor,$template,trim($title),$kind);
        },3);
    }

    public function standard(Cycle $cycle,int $actor): Book
    {
        return DB::transaction(function () use ($cycle,$actor) {
            $cycle = $this->lockCycle($cycle,$actor,'planning');
            // Serialize creation across cycles of the same tenant; do not rename or overwrite custom templates.
            Organization::whereKey($cycle->organization_id)->lockForUpdate()->firstOrFail();
            $matching = BookTemplate::where('organization_id',$cycle->organization_id)
                ->where('active',true)->where('name',self::STANDARD_NAME)->orderBy('id')->lockForUpdate()->get()
                ->filter(fn ($template) => $this->matches($template->sections));
            $existing = Book::where('organization_id',$cycle->organization_id)->where('cycle_id',$cycle->id)
                ->where('kind','planning')->where('status','draft')->whereIn('template_id',$matching->pluck('id'))
                ->latest('id')->lockForUpdate()->first();
            if ($existing) return $existing;
            $template = $matching->first();
            if (!$template) {
                $template = BookTemplate::create([
                    'organization_id'=>$cycle->organization_id,'name'=>self::STANDARD_NAME,'sections'=>self::STANDARD_SECTIONS,
                ]);
                $this->audit->record($cycle->organization_id,$actor,'template.created','book_template',$template->id);
            }
            return $this->create($cycle,$actor,$template,'Buku RKA '.$cycle->year,'planning');
        },3);
    }

    private function matches(mixed $sections): bool
    {
        // MySQL may reorder object keys. Keep types and list/section order strict.
        if (!is_array($sections)) return false;
        $digest = fn ($value) => BookPublishingService::snapshotHash([
            'document_kind'=>'planning','reporting_schema_version'=>12,'sections'=>$value,
        ]);
        return hash_equals($digest(self::STANDARD_SECTIONS),$digest($sections));
    }

    private function create(Cycle $cycle,int $actor,BookTemplate $template,string $title,string $kind): Book
    {
        $book = Book::create([
            'organization_id' => $cycle->organization_id, 'cycle_id' => $cycle->id,
            'template_id' => $template->id, 'title' => $title, 'kind' => $kind,
        ]);
        $sections = $template->sections;
        if ($book->kind === 'planning') {
            // Use the same template, but never label planning figures as actuals or closing.
            $titles = ['consolidated'=>'Rekap Anggaran Organisasi', 'unit_budget'=>'Ringkasan Anggaran per Unit',
                'unit_kpi'=>'Ringkasan Anggaran per Unit', 'shared_cost'=>'Sharing Budget', 'reconciliation'=>'Validasi Anggaran Perencanaan'];
            foreach ($sections as &$section) {
                $type = $section['block_type'] ?? 'narrative';
                if (isset($titles[$type])) $section['title'] = $titles[$type];
                if ($type === 'unit_kpi') $section['block_type'] = 'unit_budget';
            }
            unset($section);
            $usedCodes = array_column($sections, 'code');
            foreach (['consolidated','unit_budget','shared_cost'] as $type) {
                if (in_array($type, array_column($sections, 'block_type'), true)) continue;
                $code = 'plan_'.$type;
                while (in_array($code, $usedCodes, true)) $code .= '_';
                $usedCodes[] = $code;
                $sections[] = ['code'=>$code, 'title'=>$titles[$type], 'block_type'=>$type, 'required'=>true];
            }
        }
        foreach ($sections as $i => $section) {
            BookSection::create([
                'book_id' => $book->id, 'code' => $section['code'],
                'title' => $section['title'], 'position' => $i,
                'block_type' => ($section['block_type'] ?? 'narrative') === 'unit_kpi'
                    ? 'unit_budget' : ($section['block_type'] ?? 'narrative'),
                'status' => ($section['block_type'] ?? 'narrative') === 'narrative' ? 'draft' : 'review',
                'required' => (bool)($section['required'] ?? false),
            ]);
        }
        $this->audit->record($cycle->organization_id, $actor, 'book.created', 'book', $book->id);
        return $book;
    }
}
