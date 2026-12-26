<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use Config\AuthGroups;

/**
 * Determines whether a parish currently lacks a local operational operator.
 *
 * This is a security-sensitive bootstrap predicate: when storage required to
 * prove vacancy is unavailable, the parish is treated as staffed rather than
 * opening an elevated diocesan write path by accident.
 */
class ParishOperatorVacancyService
{
    private BaseConnection $db;
    private ClergyAuthorizationService $authorization;

    public function __construct(?BaseConnection $db = null, ?ClergyAuthorizationService $authorization = null)
    {
        $this->db = $db ?? db_connect();
        $this->authorization = $authorization ?? new ClergyAuthorizationService($this->db);
    }

    /**
     * True only when the parish has neither an active approved pastoral
     * incumbent nor an active parish administrator account.
     */
    public function isUnstaffed(int $parishId): bool
    {
        if ($parishId <= 0) {
            return false;
        }

        try {
            return ! $this->hasActivePastoralIncumbent($parishId)
                && ! $this->hasActiveParishOperatorAccount($parishId);
        } catch (\Throwable $e) {
            log_message('error', 'ParishOperatorVacancyService: unable to prove vacancy for parish {parish}: {message}', [
                'parish' => $parishId,
                'message' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Whether the parish has a current approved rector/priest-in-charge/
     * interim/vicar or pastoral-in-charge cathedral dean.
     */
    public function hasActivePastoralIncumbent(int $parishId): bool
    {
        if (! $this->db->tableExists('leadership_position')) {
            throw new \RuntimeException('leadership_position storage is unavailable');
        }

        return ! $this->authorization->isVacantParish($parishId);
    }

    /**
     * Whether an active parishadmin account is assigned to the parish through
     * its explicit administrative assignment (falling back to the legacy
     * profile parish mirror), the primary-admin slot, or a legacy on-register
     * affiliation. Affiliation is not an authority source, but remains
     * conservative legacy staffing evidence so bootstrap access fails closed.
     */
    public function hasActiveParishOperatorAccount(int $parishId): bool
    {
        foreach (['auth_groups_users', 'users', 'profile', 'parish_affiliation'] as $table) {
            if (! $this->db->tableExists($table)) {
                throw new \RuntimeException($table . ' storage is unavailable');
            }
        }

        $hasPrimaryTable = $this->db->tableExists('parish_admin_primary');

        $profileJoin = 'p.user_id = u.id';
        if ($this->db->fieldExists('deleted_at', 'profile')) {
            $profileJoin .= ' AND p.deleted_at IS NULL';
        }

        $builder = $this->db->table('auth_groups_users agu')
            ->select('u.id')
            ->distinct()
            ->join('users u', 'u.id = agu.user_id', 'inner')
            ->join('profile p', $profileJoin, 'left')
            ->where('agu.group', AuthGroups::PARISH_ADMIN)
            ->where('u.active', 1);

        if ($hasPrimaryTable) {
            $builder->join(
                'parish_admin_primary pap',
                'pap.user_id = u.id AND pap.parish_id = ' . (int) $parishId,
                'left'
            );
        }

        $affiliationJoin = 'pa.linked_user_id = u.id AND pa.parish_id = ' . (int) $parishId;
        if ($this->db->fieldExists('deleted_at', 'parish_affiliation')) {
            $affiliationJoin .= ' AND pa.deleted_at IS NULL';
        }
        if ($this->db->fieldExists('is_member', 'parish_affiliation')) {
            $affiliationJoin .= ' AND pa.is_member = 1';
        }
        if ($this->db->fieldExists('end_date', 'parish_affiliation')) {
            $affiliationJoin .= ' AND (pa.end_date IS NULL OR pa.end_date >= ' . $this->db->escape(date('Y-m-d')) . ')';
        }
        $builder->join('parish_affiliation pa', $affiliationJoin, 'left');

        if ($this->db->fieldExists('deleted_at', 'users')) {
            $builder->where('u.deleted_at', null);
        }

        $assignedParishSql = 'p.parish_id';
        if ($this->db->fieldExists('administrative_parish_id', 'profile')) {
            $assignedParishSql = 'COALESCE(p.administrative_parish_id, p.parish_id)';
        }

        $builder->groupStart()
            ->where($assignedParishSql . ' = ' . (int) $parishId, null, false)
            ->orWhere('pa.id IS NOT NULL', null, false);
        if ($hasPrimaryTable) {
            $builder->orWhere('pap.parish_id', $parishId);
        }
        $builder->groupEnd();

        return $builder->countAllResults() > 0;
    }
}
