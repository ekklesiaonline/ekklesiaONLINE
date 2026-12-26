<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * Read-side queries for the tightly scoped diocesan vacant-parish membership
 * bootstrap workflow. Queries always address the exact parish id supplied by
 * the authorized route target; they never infer tenant scope from session state.
 */
class DiocesanMembershipBootstrapService
{
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? db_connect();
    }

    public function findActiveParish(int $parishId): ?array
    {
        if ($parishId <= 0) {
            return null;
        }

        $builder = $this->db->table('parish')
            ->select('id, name, diocese_id')
            ->where('id', $parishId);

        if ($this->db->fieldExists('deleted_at', 'parish')) {
            $builder->where('deleted_at', null);
        }

        $row = $builder->get()->getRowArray();

        return is_array($row) ? $row : null;
    }

    /**
     * Return affiliation rows for operator display, including person-first
     * rows that have no portal account. Contact data is intentionally omitted.
     *
     * @return array<int, array<string, mixed>>
     */
    public function affiliationsForParish(int $parishId): array
    {
        $builder = $this->db->table('parish_affiliation pa')
            ->select('pa.id, pa.person_id, pa.linked_user_id, pa.membership_status, pa.start_date, pa.end_date, pe.first_name, pe.last_name, pr.id AS profile_id, u.username')
            ->join('person pe', 'pe.id = pa.person_id', 'left')
            ->join('users u', 'u.id = pa.linked_user_id', 'left')
            ->join('profile pr', 'pr.user_id = pa.linked_user_id', 'left')
            ->where('pa.parish_id', $parishId)
            ->orderBy('pe.last_name', 'ASC')
            ->orderBy('pe.first_name', 'ASC')
            ->orderBy('pa.id', 'ASC');

        foreach (['pa' => 'parish_affiliation', 'pe' => 'person', 'pr' => 'profile'] as $alias => $table) {
            if ($this->db->tableExists($table) && $this->db->fieldExists('deleted_at', $table)) {
                $builder->where($alias . '.deleted_at', null);
            }
        }

        return $builder->get()->getResultArray();
    }

    public function findAffiliationInParish(int $affiliationId, int $parishId): ?array
    {
        if ($affiliationId <= 0 || $parishId <= 0) {
            return null;
        }

        $builder = $this->db->table('parish_affiliation pa')
            ->select('pa.*, pe.first_name, pe.last_name')
            ->join('person pe', 'pe.id = pa.person_id', 'left')
            ->where('pa.id', $affiliationId)
            ->where('pa.parish_id', $parishId);

        if ($this->db->fieldExists('deleted_at', 'parish_affiliation')) {
            $builder->where('pa.deleted_at', null);
        }

        $row = $builder->get()->getRowArray();

        return is_array($row) ? $row : null;
    }

    /**
     * Return aggregate counts of pending registration requests for a parish
     * without exposing any applicant PII.
     *
     * @return array{pending_review: int, pending_profile: int}
     */
    public function pendingRegistrationCountsForParish(int $parishId): array
    {
        if ($parishId <= 0) {
            return ['pending_review' => 0, 'pending_profile' => 0];
        }

        if (! $this->db->tableExists('user_registration_requests')
            && ! $this->db->tableExists('user_registration_request')) {
            return ['pending_review' => 0, 'pending_profile' => 0];
        }

        try {
            $model = model('UserRegistrationRequestModel');

            return [
                'pending_review'  => $model->countPendingByParish($parishId),
                'pending_profile' => $model->countIncompleteByParish($parishId),
            ];
        } catch (\Throwable $e) {
            return ['pending_review' => 0, 'pending_profile' => 0];
        }
    }
}
