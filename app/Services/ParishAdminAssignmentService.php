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

    private function storageAvailable(): bool
    {
        return $this->db->tableExists('profile')
            && $this->db->fieldExists('administrative_parish_id', 'profile');
    }
}
