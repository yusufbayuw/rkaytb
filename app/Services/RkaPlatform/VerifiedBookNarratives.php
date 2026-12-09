<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{Answer, Cycle, NarrativeConflict, Question, QuestionInstance};
use Illuminate\Support\Collection;

/** Assemble only verified contributions for the selected tenant and cycle. */
class VerifiedBookNarratives
{
    public function capture(Cycle $cycle, Collection $units, Collection $syntheses, bool $lock): array
    {
        $get = fn ($query) => ($lock ? $query->lockForUpdate() : $query)->get();
        $instances = $get(QuestionInstance::where('organization_id',$cycle->organization_id)
            ->where('cycle_id',$cycle->id)->orderBy('id'));
        $questions = $get(Question::where('organization_id',$cycle->organization_id)
            ->whereIn('id',$instances->pluck('question_id'))->orderBy('id'))->keyBy('id');
        $units = $units->keyBy('id');
        $conflicts = $get(NarrativeConflict::where('organization_id',$cycle->organization_id)
            ->whereIn('instance_id',$instances->pluck('id'))->where('status','open')->orderBy('id'))
            ->groupBy('instance_id');
        // Only the newest verified version per instance; never fallback to an older
        // version if the newest is invalid, or infer approval from a pending version.
        $latest = $syntheses->sortByDesc('version')->unique('instance_id')->keyBy('instance_id');
        $answerIds = $latest->flatMap(fn ($s) => is_array($s->source_answer_ids)
            ? array_filter($s->source_answer_ids,fn ($id) => is_int($id) && $id>0) : [])->unique()->values();
        // No raw answer text, attachments or personal contributor data in the book.
        $answers = $get(Answer::where('organization_id',$cycle->organization_id)
            ->whereIn('id',$answerIds)->whereIn('instance_id',$instances->pluck('id'))
            ->orderBy('id')->select(['id','instance_id']))->keyBy('id');
        $rows = [];
        $counts = ['instances'=>$instances->count(),'included'=>0,'unavailable'=>0,'invalid'=>0];
        foreach ($instances as $instance) {
            $s = $latest->get($instance->id);
            if ($instance->status !== 'verified' || $conflicts->has($instance->id) || !$s) {
                $counts['unavailable']++;
                continue;
            }
            $unit = $instance->unit_id === null ? null : $units->get($instance->unit_id);
            $question = $questions->get($instance->question_id);
            $ids = $s->source_answer_ids;
            if (($instance->unit_id !== null && !$unit) || !$question ||
                !$s->author_id || !$s->verified_by || (int)$s->author_id === (int)$s->verified_by ||
                !$s->verified_at || !trim((string)$s->content) ||
                !is_array($ids) || !array_is_list($ids) || !$ids ||
                count(array_unique($ids,SORT_REGULAR)) !== count($ids) ||
                collect($ids)->contains(fn ($id) => !is_int($id) || $id<1 ||
                    (int)($answers->get($id)?->instance_id ?? 0) !== (int)$instance->id)) {
                $counts['invalid']++;
                continue;
            }
            // Bind verification identities and source references to the review hash,
            // without exposing contributor identities or raw answer contents.
            sort($ids,SORT_NUMERIC);
            $fingerprint = hash('sha256',json_encode([
                (int)$s->author_id,(int)$s->verified_by,$ids,
            ],JSON_THROW_ON_ERROR));
            $rows[] = [
                'source_fingerprint'=>$fingerprint,
                'unit_id'=>$instance->unit_id,'unit'=>$unit ? $unit->code.' · '.$unit->name.' (#'.$unit->id.')' : 'Tanpa unit',
                'question_code'=>$question->code,'question_version'=>(int)$question->version,
                'prompt'=>$instance->prompt_snapshot,'instance_id'=>$instance->id,
                'synthesis_id'=>$s->id,'version'=>(int)$s->version,'verified_at'=>$s->verified_at->toIso8601String(),
                'content'=>$s->content,
            ];
            $counts['included']++;
        }
        usort($rows,fn ($a,$b)=>[$a['unit_id'] ?? 0,$a['question_code'],$a['instance_id']] <=>
            [$b['unit_id'] ?? 0,$b['question_code'],$b['instance_id']]);
        return [
            'counts'=>$counts,'rows'=>$rows,
            'notice'=>'Narasi berasal dari sintesis terverifikasi terbaru per pertanyaan pada siklus ini; isi disalin apa adanya, bukan ringkasan AI. '.
                $counts['included'].' dari '.$counts['instances'].' pertanyaan ditampilkan; '.$counts['unavailable'].
                ' belum tersedia/terverifikasi atau berkonflik; '.$counts['invalid'].' sumber tidak valid. '.
                'Tidak menyatakan seluruh unit telah mengirim narasi; kebijakan pengantar tetap disusun editor.',
        ];
    }

    public static function report(array $snapshot): ?array
    {
        if (($snapshot['document_kind'] ?? '') !== 'planning' || ($snapshot['reporting_schema_version'] ?? 0)<13) return null;
        return $snapshot['verified_narratives'] ?? null;
    }

    public static function source(array $row): string
    {
        return $row['question_code'].' · pertanyaan #'.$row['instance_id'].' v'.$row['question_version'].' · sintesis #'.$row['synthesis_id'].
            ' v'.$row['version'].' · verifikasi '.$row['verified_at'];
    }

    /** Keep long prose complete and below Excel's cell-size limit. */
    public static function spreadsheetRows(array $report): array
    {
        $rows = [];
        foreach ($report['rows'] as $row) {
            foreach (['Pertanyaan'=>$row['prompt'],'Narasi'=>$row['content']] as $label=>$body) {
                foreach (mb_str_split((string)$body,1200) ?: [''] as $index=>$part) {
                    $rows[] = [$row['unit'],self::source($row),$label,(string)($index+1),$part];
                }
            }
        }
        return $rows;
    }
}
