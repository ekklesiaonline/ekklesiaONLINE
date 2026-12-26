<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * Resolves and maintains the parish-admin operational assignment.
 *
 * This scope is deliberately separate from profile.parish_id, which mirrors
 * canonical/home affiliation and may change with membership lifecycle events.
 */
class ParishAdminAssignmentService
{
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? db_connect();
    }

    /**
     * Positive explicitly assigned parish ID, or 0 when no explicit
     * assignment exists. Legacy rows without this value use the historical
     * affiliation fallback until provisioned through an admin path.
     */
    public function assignedParishIdForUser(int $userId): int
    {
        if ($userId <= 0 || ! $this->storageAvailable()) {
            return 0;
        }

        try {
            $builder = $this->db->table('profile')
                ->select('administrative_parish_id')
                ->where('user_id', $userId);
            if ($this->db->fieldExists('deleted_at', 'profile')) {
                $builder->where('deleted_at', null);
            }
            $row = $builder->get()->getRowArray();
        } catch (\Throwable $e) {
            return 0;
        }

        return (int) ($row['administrative_parish_id'] ?? 0);
    }

    /**
     * Historical home-parish fallback used when no explicit administrative
     * assignment exists. Mirrors BaseController's live-affiliation then
     * profile-parish resolution for an arbitrary user.
     */
    public function legacyHomeParishIdForUser(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        $liveParishId = $this->liveHomeParishIdForUser($userId);
        if ($liveParishId > 0) {
            return $liveParishId;
        }

        try {
            $builder = $this->db->table('profile')
                ->select('parish_id')
                ->where('user_id', $userId);
            if ($this->db->fieldExists('deleted_at', 'profile')) {
                $builder->where('deleted_at', null);
            }
            $profile = $builder->get()->getRowArray();
        } catch (\Throwable $e) {
            return 0;
        }

        $profileParishId = (int) ($profile['parish_id'] ?? 0);
        if ($profileParishId <= 0 || ! $this->db->tableExists('parish_affiliation')) {
            return $profileParishId;
        }

        try {
            $today = date('Y-m-d');
            $hasEndDate = $this->db->fieldExists('end_date', 'parish_affiliation');
            $inactiveRowBuilder = $this->db->table('parish_affiliation')
                ->select('id')
                ->where('linked_user_id', $userId)
                ->where('parish_id', $profileParishId);

            $inactiveRowBuilder->groupStart()
                ->where('deleted_at IS NOT NULL', null, false);
            if ($hasEndDate) {
                $inactiveRowBuilder->orWhere('end_date <=', $today);
            }
            $inactiveRowBuilder->groupEnd();

            if ($inactiveRowBuilder->get()->getRowArray() !== null) {
                return 0;
            }
        } catch (\Throwable $e) {
            return $profileParishId;
        }

        return $profileParishId;
    }

    public function assign(int $userId, int $parishId): bool
    {
        if ($userId <= 0 || $parishId <= 0) {
            return false;
        }
        if (! $this->storageAvailable()) {
            return true;
        }

        $updated = $this->db->table('profile')
            ->where('user_id', $userId)
            ->update(['administrative_parish_id' => $parishId]);

        return $updated !== false && $this->assignedParishIdForUser($userId) === $parishId;
    }

    public function clear(int $userId, ?int $parishId = null): bool
    {
        if ($userId <= 0 || ! $this->storageAvailable()) {
            return true;
        }

        $builder = $this->db->table('profile')->where('user_id', $userId);
        if ($parishId !== null) {
            $builder->where('administrative_parish_id', $parishId);
        }

        return $builder->update(['administrative_parish_id' => null]) !== false;
    }

    private function liveHomeParishIdForUser(int $userId): int
    {
        try {
            if (! $this->db->tableExists('parish_affiliation')) {
                return 0;
            }
            $hasEndDate = $this->db->fieldExists('end_date', 'parish_affiliation');
            $hasIsMember = $this->db->fieldExists('is_member', 'parish_affiliation');
            $hasMembershipStatus = $this->db->fieldExists('membership_status', 'parish_affiliation');
        } catch (\Throwable $e) {
            return 0;
        }

        try {
            $builder = $this->db->table('parish_affiliation')
                ->select('parish_id')
                ->where('linked_user_id', $userId)
                ->where('deleted_at IS NULL', null, false);

            if ($hasEndDate) {
                $builder->groupStart()
                    ->where('end_date IS NULL', null, false)
                    ->orWhere('end_date >', date('Y-m-d'))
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

            return (int) ($affiliation['parish_id'] ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function storageAvailable(): bool
    {
        return $this->db->tableExists('profile')
            && $this->db->fieldExists('administrative_parish_id', 'profile');
    }
}
