<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{BudgetLine, Cycle, Organization, Unit};
use App\Support\RkaDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class BudgetChangePreview
{
    public function __construct(private TenantAccess $access) {}

    private function approved(Cycle $cycle, int $actor, int $unit): Builder
    {
        $this->access->requireRole($cycle->organization_id, $actor, ['owner', 'admin', 'finance']);
        if (Organization::whereKey($cycle->organization_id)->value('currency') !== 'IDR' ||
            !Unit::where('organization_id', $cycle->organization_id)->whereKey($unit)->exists()) {
            throw ValidationException::withMessages(['budgetSimulationUnit' => 'Pilih unit yang berlaku untuk organisasi dengan mata uang IDR.']);
        }

        return BudgetLine::where('organization_id', $cycle->organization_id)
            ->where('cycle_id', $cycle->id)->where('unit_id', $unit)->where('status', 'approved');
    }

    public function choices(Cycle $cycle, int $actor, int $unit, string $search, array $selected, bool $expensesOnly = false): Collection
    {
        $approved = $this->approved($cycle, $actor, $unit);
        if ($expensesOnly) {
            $profile = BudgetSummaryService::profileFor($cycle);
            $expenses = is_array($profile) ? ($profile['expense_categories'] ?? []) : [];
            $approved->whereIn('category', is_array($expenses) ? $expenses : []);
        }
        $search = trim(mb_substr($search, 0, 80));
        $query = clone $approved;
        if ($search !== '') {
            $query->where(function (Builder $filter) use ($search) {
                $filter->where('name', 'like', '%'.$search.'%')->orWhere('category', 'like', '%'.$search.'%');
                if (preg_match('/^#?([1-9][0-9]{0,17})$/D', $search, $match)) {
                    $filter->orWhere('id', (int) $match[1]);
                }
            });
        }

        return $query->orderByDesc('id')->limit(30)->get(['id', 'name', 'category'])
            ->merge($approved->whereKey($selected)->get(['id', 'name', 'category', 'amount', 'period_amounts', 'metadata']));
    }

    public function preview(Cycle $cycle, int $actor, int $unit, array $lines, ?int $destination = null, bool $activityOnly = false): array
    {
        if ($activityOnly && $destination !== null) $this->fail('Koreksi jadwal kegiatan tidak dapat digabung dengan transfer.');
        if ($destination !== null) return $this->transfer($cycle, $actor, $unit, $destination, $lines);
        $scope = $this->approved($cycle, $actor, $unit);
        $chosen = [];
        if (count($lines) > 2) {
            throw ValidationException::withMessages(['budgetSimulation' => 'Simulasi ini mendukung hingga dua baris anggaran.']);
        }
        foreach ($lines as $line) {
            $id = $line['id'] ?? '';
            $amount = $line['amount'] ?? '';
            if ($id === '' && $amount === '' && empty($line['periods']) && empty($line['month']) && empty($line['activity_mode']) && empty($line['activity_months'])) {
                continue;
            }
            if (!preg_match('/^[1-9][0-9]{0,17}$/D', (string) $id) || isset($chosen[(int) $id])) {
                throw ValidationException::withMessages(['budgetSimulation' => 'Pilih baris anggaran yang berbeda dan isi nominal usulannya.']);
            }
            $chosen[(int) $id] = $line;
        }
        if (!$chosen) {
            throw ValidationException::withMessages(['budgetSimulation' => 'Pilih sekurangnya satu baris anggaran dan isi nominal usulannya.']);
        }

        $approved = $scope->whereKey(array_keys($chosen))->get()->keyBy('id');
        if ($approved->count() !== count($chosen)) {
            throw ValidationException::withMessages(['budgetSimulation' => 'Semua baris harus sudah disetujui dan berasal dari unit dan siklus yang dipilih.']);
        }

        $rows = [];
        $totalBefore = $totalProposed = '0.00';
        foreach ($chosen as $id => $input) {
            $line = $approved[$id];
            $base = (string) $line->amount;
            $schedule = $this->baselineSchedule($cycle, $line);
            $fields = [];
            if ($activityOnly) {
                if (($input['amount'] ?? '') !== '' || !empty($input['periods']) || !empty($input['month'])) {
                    $this->fail('Koreksi kegiatan tidak menerima perubahan nominal atau jadwal pembayaran.');
                }
                $mode = $input['activity_mode'] ?? '';
                if (!is_string($mode) || !in_array($mode,['none','budget','explicit'],true)) {
                    $this->fail('Pilih perlakuan jadwal kegiatan.');
                }
                $raw = $line->metadata[BudgetActivityPlan::KEY] ?? null;
                $old = BudgetActivityPlan::read($cycle,$raw);
                $next = BudgetActivityPlan::normalize($cycle,$mode,$input['activity_months'] ?? [],$schedule);
                $proposed = $base;
                $fields = ['activity_only'=>true,'baseline_activity'=>$old,'proposed_activity'=>$next,
                    'baseline_activity_invalid'=>$raw !== null && $old === null,
                    'activity_base_hash'=>BudgetDraftService::fingerprint($line)];
                if ($schedule !== null) $fields += ['baseline_periods'=>$schedule,'proposed_periods'=>$schedule];
            } elseif (array_key_exists('activity_mode',$input) || array_key_exists('activity_months',$input)) {
                $this->fail('Gunakan mode koreksi jadwal kegiatan untuk mengubah waktu pelaksanaan.');
            } elseif ($schedule !== null) {
                $plan = BudgetPeriodPlan::revision($cycle, $input['periods'] ?? null);
                $proposed = $plan['amount'];
                if (($input['amount'] ?? '') !== '' &&
                    RkaDecimal::input($input['amount'], 'budgetSimulation') !== $proposed) {
                    $this->fail('Nominal usulan harus sama dengan jumlah rencana bulanan.');
                }
                $fields = ['baseline_periods' => $schedule, 'proposed_periods' => $plan['periods']];
            } else {
                if (!empty($input['periods']) || !empty($input['month'])) $this->fail('Baris ini tidak memiliki rencana bulanan.');
                $proposed = RkaDecimal::input($input['amount'] ?? '', 'budgetSimulation');
            }
            $rows[] = ['id' => $id, 'name' => $line->name, 'category' => $line->category,
                'baseline' => $base, 'proposed' => $proposed, 'difference' => bcsub($proposed, $base, 2)] + $fields;
            $totalBefore = bcadd($totalBefore, $base, 2);
            $totalProposed = bcadd($totalProposed, $proposed, 2);
        }

        return ['rows' => $rows, 'baseline' => $totalBefore, 'proposed' => $totalProposed,
            'difference' => bcsub($totalProposed, $totalBefore, 2)];
    }

    private function transfer(Cycle $cycle, int $actor, int $source, int $destination, array $lines): array
    {
        $sourceScope = $this->approved($cycle, $actor, $source);
        $destinationScope = $this->approved($cycle, $actor, $destination);
        if ($source === $destination || count($lines) !== 2 || !array_is_list($lines) ||
            !preg_match('/^[1-9][0-9]{0,17}$/D', (string) ($lines[0]['id'] ?? '')) ||
            !preg_match('/^[1-9][0-9]{0,17}$/D', (string) ($lines[1]['id'] ?? '')) ||
            ($lines[1]['amount'] ?? '') !== '') {
            throw ValidationException::withMessages(['budgetSimulation' => 'Pilih unit asal dan tujuan yang berbeda, dua baris anggaran, serta satu nominal transfer.']);
        }
        $from = $sourceScope->find((int) $lines[0]['id']);
        $to = $destinationScope->find((int) $lines[1]['id']);
        $profile = BudgetSummaryService::profileFor($cycle);
        $expenses = is_array($profile) ? ($profile['expense_categories'] ?? []) : [];
        if (!$from || !$to || !is_array($expenses) ||
            !in_array($from->category, $expenses, true) || !in_array($to->category, $expenses, true)) {
            throw ValidationException::withMessages(['budgetSimulation' => 'Transfer hanya untuk dua baris belanja disetujui dengan kategori biaya yang sudah dipetakan.']);
        }
        $amount = RkaDecimal::input($lines[0]['amount'] ?? '', 'budgetSimulation');
        if (bccomp($amount, '0', 2) <= 0 || bccomp($amount, $from->amount, 2) > 0) {
            throw ValidationException::withMessages(['budgetSimulation' => 'Nominal transfer harus positif dan tidak melebihi pagu asal.']);
        }
        $received = bcadd($to->amount, $amount, 2);
        RkaDecimal::input($received, 'budgetSimulation');
        $units = Unit::where('organization_id', $cycle->organization_id)->where('active', true)
            ->whereKey([$source, $destination])->pluck('name', 'id');
        if ($units->count() !== 2) {
            throw ValidationException::withMessages(['budgetSimulation' => 'Kedua unit harus aktif.']);
        }
        $rows = [];
        foreach ([[$from, bcsub($from->amount, $amount, 2)], [$to, $received]] as $index => [$line, $proposed]) {
            $schedule = $this->baselineSchedule($cycle, $line);
            $month = $lines[$index]['month'] ?? '';
            $fields = [];
            if (!empty($lines[$index]['periods'])) $this->fail('Untuk transfer, pilih bulan penyesuaian saja.');
            if (array_key_exists('activity_mode',$lines[$index]) || array_key_exists('activity_months',$lines[$index])) {
                $this->fail('Koreksi jadwal kegiatan tidak dapat digabung dengan transfer.');
            }
            if ($schedule !== null) {
                if (!is_string($month) || !array_key_exists($month, $schedule)) $this->fail('Pilih bulan penyesuaian transfer untuk baris yang memiliki rencana bulanan.');
                $adjusted = $schedule;
                $adjusted[$month] = bcadd($schedule[$month], bcsub($proposed, $line->amount, 2), 2);
                if (bccomp($adjusted[$month], '0', 2) < 0) $this->fail('Nominal transfer melebihi alokasi bulan asal.');
                $adjusted = BudgetPeriodPlan::normalize($cycle, $adjusted, $proposed);
                $fields = ['baseline_periods' => $schedule, 'proposed_periods' => $adjusted, 'period_month' => $month];
            } elseif ($month !== '') {
                $this->fail('Baris ini tidak memiliki rencana bulanan.');
            }
            $rows[] = ['id' => $line->id, 'name' => $line->name, 'category' => $line->category,
                'unit_id' => $line->unit_id, 'unit_name' => $units[$line->unit_id],
                'baseline' => (string) $line->amount, 'proposed' => $proposed,
                'difference' => bcsub($proposed, $line->amount, 2)] + $fields;
        }
        $total = bcadd($from->amount, $to->amount, 2);
        return ['rows' => $rows, 'baseline' => $total, 'proposed' => $total, 'difference' => '0.00'];
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['budgetSimulation' => $message]);
    }

    private function baselineSchedule(Cycle $cycle, BudgetLine $line): ?array
    {
        if (!BudgetPeriodPlan::hasSchedule($line->period_amounts)) return null;
        $plan = BudgetPeriodPlan::read($cycle, $line->period_amounts, $line->amount);
        if ($plan === null) $this->fail('Rencana bulanan historis belum valid. Koreksi sumber sebelum revisi.');
        return $plan;
    }

    public static function changed(array $row): bool
    {
        return bccomp($row['difference'], '0', 2) !== 0 ||
            ($row['baseline_periods'] ?? null) !== ($row['proposed_periods'] ?? null) ||
            (($row['activity_only'] ?? false) === true &&
                (($row['baseline_activity_invalid'] ?? false) || ($row['baseline_activity'] ?? null) !== ($row['proposed_activity'] ?? null)));
    }

}
