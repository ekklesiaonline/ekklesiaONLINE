<?php

namespace App\Models;

use CodeIgniter\Model;

class BaseTenantModel extends Model
{
    protected $useSoftDeletes = true;
    protected $useTimestamps  = true;
    protected $dateFormat     = 'datetime';
    protected $createdField   = 'created_at';
    protected $updatedField   = 'updated_at';
    protected $deletedField   = 'deleted_at';

    protected bool $tenantScoped = true;
    protected string $scopeColumn = 'parish_id';
    protected bool $bypassNextScope = false;
    protected ?int $explicitParishId = null;

    private static ?bool $parishHasDeletedAt = null;

    protected function initialize()
    {
        parent::initialize();

        // Some test fixtures build tables without a deleted_at column.
        // Rather than fail with "no such column", disable soft-delete filtering
        // when the column is missing. Production migrations keep the column,
        // so this is a defensive, test-friendly fallback.
        if ($this->useSoftDeletes) {
            try {
                if ($this->db->tableExists($this->table)
                    && ! $this->db->fieldExists($this->deletedField, $this->table)
                ) {
                    $this->useSoftDeletes = false;
                }
            } catch (\Throwable $e) {
                // Table may not exist yet; leave soft deletes enabled.
            }
        }
    }

    /**
     * Explicitly bypass tenant scoping for a single call chain (e.g., CLI/cron
     * or verified elevated-admin cross-parish queries). Resets automatically.
     */
    public function withoutTenantScope(): static
    {
        $this->bypassNextScope = true;
        $this->explicitParishId = null;

        return $this;
    }

    /**
     * Explicitly scope a single call chain to a specific parish ID without
     * mutating session state. Resets automatically.
     */
    public function forParish(int $parishId): static
    {
        $this->explicitParishId = $parishId;
        $this->bypassNextScope = false;

        return $this;
    }

    protected function resetScopeOverride(): void
    {
        $this->bypassNextScope = false;
        $this->explicitParishId = null;
    }

    protected function applyScope(): void
    {
        $this->applyScopeToBuilder($this->builder());
    }

    protected function currentParishId(): int
    {
        $selected = session()->get('selected_parish_id');

        if (is_numeric($selected) && (int) $selected > 0 && $this->isActiveParish((int) $selected)) {
            return (int) $selected;
        }

        if (! auth()->loggedIn()) {
            return 0;
        }

        $userId = (int) auth()->id();
        if ($userId <= 0) {
            return 0;
        }

        try {
            $profile = db_connect()->table('profile')
                ->where('user_id', $userId)
                ->get()
                ->getRowArray();
        } catch (\Throwable $e) {
            $profile = null;
        }

        $parishId = ! empty($profile['parish_id']) ? (int) $profile['parish_id'] : 0;

        if ($parishId <= 0) {
            $defaultParishId = session()->get('default_parish_id');
            if (is_numeric($defaultParishId) && (int) $defaultParishId > 0
                && $this->isActiveParish((int) $defaultParishId)) {
                $parishId = (int) $defaultParishId;
            }
        }

        if ($parishId <= 0 && auth()->user()?->inGroup('clergy')) {
            try {
                $appointedParishId = (new \App\Services\ClergyAuthorizationService())->resolveAppointedParishId($userId);
                if ($appointedParishId !== null && $appointedParishId > 0) {
                    $parishId = $appointedParishId;
                }
            } catch (\Throwable $e) {
                // Fall through to 0.
            }
        }

        return $this->isActiveParish($parishId) ? $parishId : 0;
    }

    private function isActiveParish(int $parishId): bool
    {
        if ($parishId <= 0) {
            return false;
        }

        try {
            $db = db_connect();

            if (self::$parishHasDeletedAt === null) {
                self::$parishHasDeletedAt = $db->fieldExists('deleted_at', 'parish');
            }

            $query = $db->table('parish')->where('id', $parishId);

            if (self::$parishHasDeletedAt) {
                $query->where('deleted_at', null);
            }

            return $query->countAllResults() > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected function doFind(bool $singleton, $id = null)
    {
        if ($this->tenantScoped) {
            $this->applyScopeToBuilder($this->builder());
        }

        return parent::doFind($singleton, $id);
    }

    protected function doFindAll(?int $limit = null, int $offset = 0)
    {
        if ($this->tenantScoped) {
            $this->applyScopeToBuilder($this->builder());
        }

        return parent::doFindAll($limit, $offset);
    }

    protected function doFirst()
    {
        if ($this->tenantScoped) {
            $this->applyScopeToBuilder($this->builder());
        }

        return parent::doFirst();
    }

    protected function doUpdate($id = null, $row = null): bool
    {
        $builder = $this->builder();
        $hasTarget = (is_array($id) && $id !== [])
            || ($id !== null && $id !== '')
            || $builder->getCompiledQBWhere() !== [];

        if ($this->tenantScoped) {
            if ($hasTarget) {
                $this->applyScopeToBuilder($builder);
            } else {
                $this->resetScopeOverride();
            }
        }

        return parent::doUpdate($id, $row);
    }

    protected function doDelete($id = null, bool $purge = false)
    {
        $builder = $this->builder();
        $hasTarget = (is_array($id) && $id !== [])
            || ($id !== null && $id !== '')
            || $builder->getCompiledQBWhere() !== [];

        if ($this->tenantScoped) {
            if ($hasTarget) {
                $this->applyScopeToBuilder($builder);
            } else {
                $this->resetScopeOverride();
            }
        }

        return parent::doDelete($id, $purge);
    }

    public function countAllResults(bool $reset = true, bool $test = false)
    {
        if ($this->tenantScoped) {
            $this->applyScopeToBuilder($this->builder(), $reset);
        }

        return parent::countAllResults($reset, $test);
    }

    /**
     * Apply the tenant scope to a specific builder instance.
     * Used by doFind() and other model execution hooks.
     */
    protected function applyScopeToBuilder(\CodeIgniter\Database\BaseBuilder $builder, bool $consumeOverride = true): void
    {
        if ($this->bypassNextScope === true) {
            if ($consumeOverride) {
                $this->resetScopeOverride();
            }

            return;
        }

        if ($this->explicitParishId !== null) {
            $parishId = $this->explicitParishId;
            if ($consumeOverride) {
                $this->resetScopeOverride();
            }
        } else {
            $parishId = $this->currentParishId();
        }

        $scopeColumn = $this->table . '.' . $this->scopeColumn;

        $builder->where($scopeColumn, $parishId > 0 ? $parishId : -1);
    }
}
