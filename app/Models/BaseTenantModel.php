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
        $selectedParishId = (is_numeric($selected) && (int) $selected > 0 && $this->isActiveParish((int) $selected))
            ? (int) $selected
            : 0;

        if (! auth()->loggedIn()) {
            return $selectedParishId;
        }

        $user = auth()->user();
        $userId = (int) auth()->id();
        $isElevated = $user !== null
            && ($user->inGroup('systemadmin') || $user->inGroup('provinceadmin') || $user->inGroup('dioceseadmin'));

        if ($isElevated && $selectedParishId > 0) {
            return $selectedParishId;
        }

        if ($userId > 0) {
            $assignedParishId = 0;
            if ($user !== null && $user->inGroup('parishadmin') && ! $isElevated) {
                $assignedParishId = (new \App\Services\ParishAdminAssignmentService($this->db))
                    ->assignedParishIdForUser($userId);
            }

            $isClergy = $user !== null && $user->inGroup('clergy');
            if ($isClergy) {
                try {
                    $clergyAuth = new \App\Services\ClergyAuthorizationService();
                    $authorizedIds = $clergyAuth->authorizedParishIds($userId);
                    $sessionOperational = (int) (session()->get('operational_parish_id') ?? 0);
                    if ($sessionOperational > 0
                        && in_array($sessionOperational, $authorizedIds, true)
                        && $this->isActiveParish($sessionOperational)) {
                        return $sessionOperational;
                    }

                    if ($assignedParishId > 0) {
                        return $this->isActiveParish($assignedParishId) ? $assignedParishId : 0;
                    }

                    $appointedParishId = $clergyAuth->resolveAppointedParishId($userId);
                    if ($appointedParishId !== null && $appointedParishId > 0 && $this->isActiveParish($appointedParishId)) {
                        return $appointedParishId;
                    }

                    foreach ($authorizedIds as $grantedParishId) {
                        if ($grantedParishId > 0 && $this->isActiveParish($grantedParishId)) {
                            return $grantedParishId;
                        }
                    }
                } catch (\Throwable $e) {
                    // Fall through.
                }
            }

            if ($assignedParishId > 0) {
                return $this->isActiveParish($assignedParishId) ? $assignedParishId : 0;
            }

            if (! $this->isCanonicalClergyOnlyAccount($user, $userId)) {
                $homeParishId = $this->resolveHomeParishIdForUser($userId);
                if ($homeParishId > 0) {
                    return $homeParishId;
                }
            }

            if ($isElevated) {
                $defaultParishId = session()->get('default_parish_id');
                if (is_numeric($defaultParishId) && (int) $defaultParishId > 0
                    && $this->isActiveParish((int) $defaultParishId)) {
                    return (int) $defaultParishId;
                }
            }
        }

        return 0;
    }

    private function isCanonicalClergyOnlyAccount($user, int $userId): bool
    {
        if ($user === null || $userId <= 0 || ! $user->inGroup('clergy')) {
            return false;
        }

        if ($user->inGroup(
            'parishadmin',
            'finance',
            'vestry_secretary',
            'warden',
            'vestry_member',
            'volunteer_coordinator',
            'followup_coordinator',
            'worship_coordinator'
        )) {
            return false;
        }

        try {
            $db = db_connect();
            if ($db->tableExists('profile')) {
                $profile = $db->table('profile')
                    ->select('parish_id')
                    ->where('user_id', $userId)
                    ->where('deleted_at', null)
                    ->get()
                    ->getRowArray();

                return (int) ($profile['parish_id'] ?? 0) <= 0;
            }
        } catch (\Throwable $e) {
            return false;
        }

        return true;
    }

    private function resolveHomeParishIdForUser(int $userId): int
    {
        $db = db_connect();
        $today = date('Y-m-d');
        $hasEndDate          = false;
        $hasIsMember         = false;
        $hasMembershipStatus = false;

        try {
            if ($db->tableExists('parish_affiliation')) {
                $hasEndDate          = $db->fieldExists('end_date', 'parish_affiliation');
                $hasIsMember         = $db->fieldExists('is_member', 'parish_affiliation');
                $hasMembershipStatus = $db->fieldExists('membership_status', 'parish_affiliation');
            }
        } catch (\Throwable $e) {
            $hasEndDate          = false;
            $hasIsMember         = false;
            $hasMembershipStatus = false;
        }

        try {
            $builder = $db->table('parish_affiliation')
                ->select('parish_id')
                ->where('linked_user_id', $userId)
                ->where('deleted_at IS NULL', null, false);

            if ($hasEndDate) {
                $builder->groupStart()
                    ->where('end_date IS NULL', null, false)
                    ->orWhere('end_date >', $today)
                    ->groupEnd();
            }

            if ($hasIsMember) {
                $builder->groupStart()
                    ->where('is_primary', 1)
                    ->orWhere('is_member', 1)
                    ->groupEnd();
            } elseif ($hasMembershipStatus) {
                $builder->groupStart()
                    ->where('is_primary', 1)
                    ->orWhereIn('membership_status', ['member', 'inactive'])
                    ->groupEnd();
            } else {
                $builder->where('is_primary', 1);
            }

            $affiliation = $builder
                ->orderBy('is_primary', 'DESC')
                ->orderBy('updated_at', 'DESC')
                ->get()
                ->getRowArray();

            $affiliationParishId = (int) ($affiliation['parish_id'] ?? 0);
            if ($affiliationParishId > 0 && $this->isActiveParish($affiliationParishId)) {
                return $affiliationParishId;
            }
        } catch (\Throwable $e) {
            // Fall through to profile lookup for minimal test schemas.
        }

        try {
            $profile = $db->table('profile')
                ->select('parish_id')
                ->where('user_id', $userId)
                ->get()
                ->getRowArray();

            $profileParishId = (int) ($profile['parish_id'] ?? 0);
            if ($profileParishId > 0 && $hasEndDate) {
                $endedRow = $db->table('parish_affiliation')
                    ->select('id')
                    ->where('linked_user_id', $userId)
                    ->where('parish_id', $profileParishId)
                    ->where('deleted_at IS NULL', null, false)
                    ->where('end_date IS NOT NULL', null, false)
                    ->where('end_date <=', $today)
                    ->get()
                    ->getRowArray();

                if ($endedRow !== null) {
                    $profileParishId = 0;
                }
            }

            if ($profileParishId > 0 && $this->isActiveParish($profileParishId)) {
                return $profileParishId;
            }
        } catch (\Throwable $e) {
            // Fall through to 0.
        }

        return 0;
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
