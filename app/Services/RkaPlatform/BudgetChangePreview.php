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

    public function choices(Cycle $cycle, int $actor, int $unit, string $search, array $selected): Collection
    {
        $approved = $this->approved($cycle, $actor, $unit);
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
            ->merge($approved->whereKey($selected)->get(['id', 'name', 'category', 'amount']));
    }

    public function preview(Cycle $cycle, int $actor, int $unit, array $lines): array
    {
        $scope = $this->approved($cycle, $actor, $unit);
        $chosen = [];
        if (count($lines) > 2) {
            throw ValidationException::withMessages(['budgetSimulation' => 'Simulasi ini mendukung hingga dua baris anggaran.']);
        }
        foreach ($lines as $line) {
            $id = $line['id'] ?? '';
            $amount = $line['amount'] ?? '';
            if ($id === '' && $amount === '') {
                continue;
            }
            if (!preg_match('/^[1-9][0-9]{0,17}$/D', (string) $id) || isset($chosen[(int) $id])) {
                throw ValidationException::withMessages(['budgetSimulation' => 'Pilih baris anggaran yang berbeda dan isi nominal usulannya.']);
            }
            $chosen[(int) $id] = RkaDecimal::input($amount, 'budgetSimulation');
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
        foreach ($chosen as $id => $proposed) {
            $line = $approved[$id];
            $base = (string) $line->amount;
            $rows[] = ['id' => $id, 'name' => $line->name, 'category' => $line->category,
                'baseline' => $base, 'proposed' => $proposed, 'difference' => bcsub($proposed, $base, 2)];
            $totalBefore = bcadd($totalBefore, $base, 2);
            $totalProposed = bcadd($totalProposed, $proposed, 2);
        }

        return ['rows' => $rows, 'baseline' => $totalBefore, 'proposed' => $totalProposed,
            'difference' => bcsub($totalProposed, $totalBefore, 2)];
    }
}
