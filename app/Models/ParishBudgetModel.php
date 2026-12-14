<?php

namespace App\Models;

class ParishBudgetModel extends BaseTenantModel
{
    protected $table            = 'parish_budget';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $protectFields    = true;
    protected $allowedFields    = ['parish_id', 'chart_account_id', 'fiscal_year', 'budget_amount', 'created_by', 'updated_by'];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    /**
     * Resolves the diocese that scopes chart-of-account visibility for a parish.
     */
    private function dioceseIdForParish(int $parishId): int
    {
        $parish = $this->db->table('parish')->select('diocese_id')->where('id', $parishId)->get()->getRowArray();

        return is_array($parish) ? (int) ($parish['diocese_id'] ?? 0) : 0;
    }

    /**
     * Restricts a chart-account query to accounts visible to the parish:
     * system accounts, the parish's diocese accounts, and the parish's own.
     */
    private function applyAccountVisibilityScope($builder, int $parishId, string $prefix = ''): void
    {
        $column = static fn(string $name): string => $prefix !== '' ? $prefix . '.' . $name : $name;
        $dioceseId = $this->dioceseIdForParish($parishId);

        $builder->groupStart()
            ->where($column('scope_type'), 'system')
            ->orGroupStart()
                ->where($column('scope_type'), 'diocese')
                ->where($column('scope_id'), $dioceseId)
            ->groupEnd()
            ->orGroupStart()
                ->where($column('scope_type'), 'parish')
                ->where($column('scope_id'), $parishId)
            ->groupEnd()
        ->groupEnd();
    }

    /**
     * Chart-account IDs a parish may budget against: active, budgetable
     * income/expense accounts in the system, the parish's diocese, or the
     * parish itself.
     *
     * @return list<int>
     */
    private function visibleBudgetAccountIds(int $parishId): array
    {
        $builder = $this->db->table('chart_of_accounts')
            ->select('id')
            ->where('is_active', 1)
            ->where('allow_budget', 1)
            ->whereIn('account_type', ['income', 'expense']);
        $this->applyAccountVisibilityScope($builder, $parishId);

        return array_map(
            static fn(array $row): int => (int) $row['id'],
            $builder->get()->getResultArray()
        );
    }

    public function getBudgetLinesWithActuals(int $parishId, int $year): array
    {
        $startDate = sprintf('%d-01-01', $year);
        $endDate = sprintf('%d-12-31', $year);

        $expenseActualsSql = $this->db->table('expense')
            ->select('chart_account_id, SUM(amount) as total_actual')
            ->where('parish_id', $parishId)
            ->where('date >=', $startDate)
            ->where('date <=', $endDate)
            ->where('chart_account_id IS NOT NULL', null, false)
            ->groupBy('chart_account_id')
            ->getCompiledSelect();

        $incomeActuals = model(DonationModel::class)->getChartAccountTotalsForParish($parishId, $startDate, $endDate);

        $query = $this->db->table('chart_of_accounts coa')
            ->select([
                'coa.id as chart_account_id',
                'coa.code',
                'coa.name',
                'coa.account_type',
                'coa.category',
                'coa.sort_order',
                'COALESCE(cb.id, 0) as budget_line_id',
                'COALESCE(cb.budget_amount, 0) as budget_amount',
                'COALESCE(expense_actuals.total_actual, 0) as expense_actual',
            ])
            ->join('parish_budget cb', 'cb.chart_account_id = coa.id AND cb.parish_id = ' . $this->db->escape($parishId) . ' AND cb.fiscal_year = ' . $this->db->escape($year), 'left')
            ->join('(' . $expenseActualsSql . ') expense_actuals', 'expense_actuals.chart_account_id = coa.id', 'left')
            ->where('coa.is_active', 1)
            ->where('coa.allow_budget', 1)
            ->whereIn('coa.account_type', ['income', 'expense']);
        $rows = $query
            ->orderBy('coa.account_type', 'ASC')
            ->orderBy('coa.sort_order', 'ASC')
            ->orderBy('coa.code', 'ASC')
            ->get()
            ->getResultArray();

        $visibleAccountIds = $this->visibleBudgetAccountIds($parishId);
        $rows = array_values(array_filter(
            $rows,
            static fn(array $row): bool => in_array((int) ($row['chart_account_id'] ?? 0), $visibleAccountIds, true)
        ));

        foreach ($rows as &$row) {
            $budgetAmount = (float) ($row['budget_amount'] ?? 0);
            $incomeActual = (float) ($incomeActuals[(int) ($row['chart_account_id'] ?? 0)] ?? 0);
            $actualAmount = $row['account_type'] === 'income'
                ? $incomeActual
                : (float) ($row['expense_actual'] ?? 0);

            $row['income_actual'] = $incomeActual;
            $row['actual_amount'] = $actualAmount;
            $row['variance_amount'] = $row['account_type'] === 'income' ? $actualAmount - $budgetAmount : $budgetAmount - $actualAmount;
            $row['utilization_percentage'] = $budgetAmount > 0 ? round(($actualAmount / $budgetAmount) * 100, 1) : null;
        }
        unset($row);

        return $rows;
    }

    public function saveBudgetLines(int $parishId, int $year, array $amounts, int $userId): bool
    {
        $validAccounts = $this->db->table('chart_of_accounts')
            ->select('id')
            ->where('is_active', 1)
            ->where('allow_budget', 1)
            ->whereIn('account_type', ['income', 'expense']);
        $this->applyAccountVisibilityScope($validAccounts, $parishId);
        $validAccounts = $validAccounts
            ->get()
            ->getResultArray();

        $validAccountIds = array_map(static fn(array $row): int => (int) $row['id'], $validAccounts);
        $existingRows = $this->forParish($parishId)->where('parish_id', $parishId)->where('fiscal_year', $year)->findAll();

        $existingByAccount = [];
        foreach ($existingRows as $row) {
            $existingByAccount[(int) $row['chart_account_id']] = $row;
        }

        $this->db->transStart();

        foreach ($validAccountIds as $accountId) {
            $amount = isset($amounts[$accountId]) ? (float) $amounts[$accountId] : 0.0;
            $existing = $existingByAccount[$accountId] ?? null;

            if ($amount <= 0) {
                if ($existing !== null) {
                    $this->forParish($parishId)->delete((int) $existing['id']);
                }
                continue;
            }

            $payload = [
                'parish_id' => $parishId,
                'chart_account_id' => $accountId,
                'fiscal_year' => $year,
                'budget_amount' => $amount,
                'updated_by' => $userId,
            ];

            if ($existing !== null) {
                $this->forParish($parishId)->update((int) $existing['id'], $payload);
            } else {
                $payload['created_by'] = $userId;
                $this->insert($payload);
            }
        }

        $this->db->transComplete();

        return $this->db->transStatus() !== false;
    }

    /**
     * Roll-forward / clone budget lines from a source year to a target year.
     *
     * @param int    $parishId
     * @param int    $sourceYear
     * @param int    $targetYear
     * @param string $sourceBasis 'budget' (prior year budget) or 'actual' (prior year actuals)
     * @param float  $adjustmentPercent Percentage to adjust (e.g. +3.0 for 3% increase)
     * @param bool   $overwrite If true, overwrites any existing lines in target year
     * @param int    $userId
     * @return array{success: bool, copied_count: int, message: string, error?: string}
     */
    public function cloneBudget(
        int $parishId,
        int $sourceYear,
        int $targetYear,
        string $sourceBasis = 'budget',
        float $adjustmentPercent = 0.0,
        bool $overwrite = false,
        int $userId = 0
    ): array {
        if ($sourceYear === $targetYear) {
            return [
                'success'      => false,
                'copied_count' => 0,
                'error'        => 'same_year',
                'message'      => lang('Finance.cannotCloneToSameYear'),
            ];
        }

        // Check if target year already has budget lines
        $existingTargetRows = $this->forParish($parishId)
            ->where('parish_id', $parishId)
            ->where('fiscal_year', $targetYear)
            ->findAll();

        if (!empty($existingTargetRows) && !$overwrite) {
            return [
                'success'      => false,
                'copied_count' => 0,
                'error'        => 'target_has_existing',
                'message'      => lang('Finance.targetYearAlreadyHasBudget'),
            ];
        }

        $sourceLines = $this->getBudgetLinesWithActuals($parishId, $sourceYear);
        if (empty($sourceLines)) {
            return [
                'success'      => false,
                'copied_count' => 0,
                'error'        => 'no_source_lines',
                'message'      => lang('Finance.noSourceBudgetLines'),
            ];
        }

        $multiplier = 1.0 + ($adjustmentPercent / 100.0);
        $amountsToSave = [];

        foreach ($sourceLines as $line) {
            $baseAmount = ($sourceBasis === 'actual' || $sourceBasis === 'actuals')
                ? (float) ($line['actual_amount'] ?? 0.0)
                : (float) ($line['budget_amount'] ?? 0.0);

            if ($baseAmount > 0.0) {
                $adjusted = round($baseAmount * $multiplier, 2);
                $amountsToSave[(int) $line['chart_account_id']] = max(0.0, $adjusted);
            }
        }

        if (empty($amountsToSave)) {
            return [
                'success'      => false,
                'copied_count' => 0,
                'error'        => 'no_positive_amounts',
                'message'      => lang('Finance.noSourceAmountsToClone'),
            ];
        }

        $saved = $this->saveBudgetLines($parishId, $targetYear, $amountsToSave, $userId);

        if (!$saved) {
            return [
                'success'      => false,
                'copied_count' => 0,
                'error'        => 'save_failed',
                'message'      => lang('Treasurer.budgetSaveFailed'),
            ];
        }

        return [
            'success'      => true,
            'copied_count' => count($amountsToSave),
            'message'      => lang('Finance.budgetClonedSuccess', [count($amountsToSave), $sourceYear, $targetYear, $adjustmentPercent]),
        ];
    }
}
