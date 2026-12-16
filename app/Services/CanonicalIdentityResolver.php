<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * Resolve canonical person links for portal users.
 */
class CanonicalIdentityResolver
{
    private ?BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db;
    }

    public function personExists(int $personId): bool
    {
        if ($personId <= 0) {
            return false;
        }

        try {
            $db = $this->connection();

            return $this->personExistsOnConnection($db, $personId);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Resolve the canonical person linked to a user.
     *
     * Valid user_person rows are preferred, followed by profile.person_id and
     * then parish affiliations. Conflicting valid links are ambiguous and fail
     * closed instead of silently choosing an identity.
     */
    public function personIdForUser(int $userId, ?array $profile = null): int
    {
        if ($userId <= 0) {
            return 0;
        }

        try {
            return $this->personIdForUserOnConnection($this->connection(), $userId, $profile);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Resolve the canonical person and repair missing or dangling profile
     * mirror/user bridge links. Valid conflicting links are never overwritten.
     * Returns the resolved person_id, or 0 when no unambiguous canonical
     * person can be found.
     */
    public function repairPortalPersonLinks(int $profileId, int $userId): int
    {
        return $this->repairPortalPersonLinksInternal($profileId, $userId, true);
    }

    /**
     * Repair links after locking the profile and initially resolved person.
     *
     * The first resolution happens before the transaction only to choose the
     * person row that must be locked. All identity and bridge state used for
     * writes is re-read after those locks are acquired. If a person merge
     * commits in between, the stale attempt is abandoned and retried once
     * against the merged state.
     */
    private function repairPortalPersonLinksInternal(int $profileId, int $userId, bool $allowRetry): int
    {
        if ($profileId <= 0 || $userId <= 0) {
            return 0;
        }

        $db = $this->connection();

        try {
            $profileRow = $this->profileRow($db, $profileId);

            if (! is_array($profileRow) || (int) ($profileRow['user_id'] ?? 0) !== $userId) {
                return 0;
            }

            $initialPersonId = $this->personIdForUserOnConnection(
                $db,
                $userId,
                ['person_id' => (int) ($profileRow['person_id'] ?? 0)]
            );

            if ($initialPersonId <= 0) {
                return 0;
            }

            $initialCurrentPersonId = (int) ($profileRow['person_id'] ?? 0);
            $initialNeedsRepair = $initialCurrentPersonId !== $initialPersonId
                && ! $this->personExistsOnConnection($db, $initialCurrentPersonId);

            if (! $initialNeedsRepair && $db->tableExists('user_person')) {
                $initialNeedsRepair = $db->table('user_person')
                    ->where('user_id', $userId)
                    ->where('person_id', $initialPersonId)
                    ->countAllResults() === 0;
            }

            if (! $initialNeedsRepair) {
                return $initialPersonId;
            }
        } catch (\Throwable $e) {
            return 0;
        }

        if (! $db->transStart()) {
            return 0;
        }

        try {
            $lockedProfileRow = $this->profileRowForUpdate($db, $profileId);

            if (! is_array($lockedProfileRow) || (int) ($lockedProfileRow['user_id'] ?? 0) !== $userId) {
                $db->transRollback();
                return 0;
            }

            $lockedPersonRow = $this->personRowForUpdate($db, $initialPersonId);
            if (! $this->isUsablePersonRow($lockedPersonRow)) {
                $db->transRollback();
                return $allowRetry
                    ? $this->repairPortalPersonLinksInternal($profileId, $userId, false)
                    : 0;
            }

            $currentPersonId = (int) ($lockedProfileRow['person_id'] ?? 0);
            $personId = $this->personIdForUserOnConnection($db, $userId, ['person_id' => $currentPersonId], true);

            if ($personId !== $initialPersonId) {
                $db->transRollback();
                return $allowRetry
                    ? $this->repairPortalPersonLinksInternal($profileId, $userId, false)
                    : 0;
            }

            $shouldUpdateProfile = $currentPersonId !== $personId && ! $this->personExistsOnConnection($db, $currentPersonId);
            $shouldCreateUserPerson = false;
            $hasPrimaryLink = false;

            if ($db->tableExists('user_person')) {
                $shouldCreateUserPerson = $db->table('user_person')
                    ->where('user_id', $userId)
                    ->where('person_id', $personId)
                    ->countAllResults() === 0;

                if ($shouldCreateUserPerson) {
                    $primaryRows = $db->table('user_person')
                        ->select('person_id')
                        ->where('user_id', $userId)
                        ->where('is_primary', 1)
                        ->get()
                        ->getResultArray();

                    foreach ($primaryRows as $primaryRow) {
                        if ($this->personExistsOnConnection($db, (int) ($primaryRow['person_id'] ?? 0))) {
                            $hasPrimaryLink = true;
                            break;
                        }
                    }
                }
            }

            if ($shouldUpdateProfile) {
                $updated = $db->table('profile')->where('id', $profileId)->update([
                    'person_id'  => $personId,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

                if ($updated === false) {
                    throw new \RuntimeException('Unable to update the profile person mirror.');
                }
            }

            if ($shouldCreateUserPerson) {
                $now = date('Y-m-d H:i:s');
                $inserted = $db->table('user_person')->insert([
                    'user_id'    => $userId,
                    'person_id'  => $personId,
                    'is_primary' => $hasPrimaryLink ? 0 : 1,
                    'linked_at'  => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                if ($inserted === false) {
                    throw new \RuntimeException('Unable to create the user/person bridge row.');
                }
            }

            if (! $db->transComplete()) {
                log_message('warning', 'CanonicalIdentityResolver: portal person link repair transaction incomplete.');
                return 0;
            }
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('warning', 'CanonicalIdentityResolver: portal person link repair failed.');
            return 0;
        }

        if (! $shouldUpdateProfile && ! $shouldCreateUserPerson) {
            return $personId;
        }

        try {
            (new AuditService())->log('person.portal_link_repair', [
                'user_id'     => $userId,
                'entity_type' => 'profile',
                'entity_id'   => $profileId,
                'old_values'  => ['person_id' => $currentPersonId > 0 ? $currentPersonId : null],
                'new_values'  => ['person_id' => $personId],
                'meta'        => [
                    'profile_mirror_updated' => $shouldUpdateProfile,
                    'user_person_created'    => $shouldCreateUserPerson,
                ],
            ]);
        } catch (\Throwable $e) {
            log_message('warning', 'CanonicalIdentityResolver: portal person link repair audit failed.');
        }

        return $personId;
    }

    /**
     * Return the unambiguous valid person from user_person, 0 when no valid
     * link exists, or -1 when the valid links are ambiguous.
     */
    private function bridgePersonIdForUser(BaseConnection $db, int $userId, bool $forUpdate = false): int
    {
        if (! $db->tableExists('user_person')) {
            return 0;
        }

        if ($forUpdate && $db->DBDriver === 'MySQLi') {
            $tableName = $db->protectIdentifiers($db->prefixTable('user_person'));
            $result = $db->query(
                'SELECT person_id, is_primary FROM ' . $tableName . ' WHERE user_id = ? ORDER BY id ASC FOR UPDATE',
                [$userId]
            );

            if ($result === false) {
                throw new \RuntimeException('Unable to lock user/person bridge rows for identity repair.');
            }

            $rows = $result->getResultArray();
        } else {
            $rows = $db->table('user_person')
                ->select('person_id, is_primary')
                ->where('user_id', $userId)
                ->orderBy('is_primary', 'DESC')
                ->orderBy('id', 'ASC')
                ->get()
                ->getResultArray();
        }

        $validRows = [];
        foreach ($rows as $row) {
            $personId = (int) ($row['person_id'] ?? 0);
            if ($this->personExistsOnConnection($db, $personId)) {
                $validRows[] = [
                    'person_id'  => $personId,
                    'is_primary' => (int) ($row['is_primary'] ?? 0),
                ];
            }
        }

        if ($validRows === []) {
            return 0;
        }

        $primaryIds = [];
        foreach ($validRows as $row) {
            if ($row['is_primary'] === 1) {
                $primaryIds[$row['person_id']] = true;
            }
        }

        if (count($primaryIds) > 1) {
            return -1;
        }

        if (count($primaryIds) === 1) {
            return (int) array_key_first($primaryIds);
        }

        $personIds = [];
        foreach ($validRows as $row) {
            $personIds[$row['person_id']] = true;
        }

        if (count($personIds) === 1) {
            return (int) array_key_first($personIds);
        }

        return -1;
    }

    private function personIdForUserOnConnection(BaseConnection $db, int $userId, ?array $profile = null, bool $forUpdate = false): int
    {
        $bridgePersonId = $this->bridgePersonIdForUser($db, $userId, $forUpdate);

        if ($bridgePersonId < 0) {
            return 0;
        }

        $profilePersonId = $this->profilePersonIdForUser($db, $userId, $profile);
        $affiliationPersonIds = $this->affiliationPersonIdsForUser($db, $userId, $forUpdate);

        if (count($affiliationPersonIds) > 1) {
            return 0;
        }

        if ($bridgePersonId > 0 && $profilePersonId > 0 && $bridgePersonId !== $profilePersonId) {
            return 0;
        }

        $affiliationPersonId = $affiliationPersonIds[0] ?? 0;
        $personId = $bridgePersonId > 0 ? $bridgePersonId : $profilePersonId;

        if ($personId <= 0) {
            return $affiliationPersonId;
        }

        if ($affiliationPersonId > 0 && $personId !== $affiliationPersonId) {
            return 0;
        }

        return $personId;
    }

    private function profilePersonIdForUser(BaseConnection $db, int $userId, ?array $profile): int
    {
        if ($profile === null && $db->tableExists('profile')) {
            $profile = $db->table('profile')
                ->select('person_id')
                ->where('user_id', $userId)
                ->where('deleted_at IS NULL', null, false)
                ->get()
                ->getRowArray() ?: null;
        }

        $personId = (int) ($profile['person_id'] ?? 0);

        return $this->personExistsOnConnection($db, $personId) ? $personId : 0;
    }

    /**
     * Return distinct valid person IDs referenced by the user's affiliations.
     *
     * @return list<int>
     */
    private function affiliationPersonIdsForUser(BaseConnection $db, int $userId, bool $forUpdate = false): array
    {
        if (! $db->tableExists('parish_affiliation')) {
            return [];
        }

        if ($forUpdate && $db->DBDriver === 'MySQLi') {
            $tableName = $db->protectIdentifiers($db->prefixTable('parish_affiliation'));
            $result = $db->query(
                'SELECT person_id FROM ' . $tableName . ' WHERE linked_user_id = ? AND deleted_at IS NULL AND person_id > 0 ORDER BY id ASC FOR UPDATE',
                [$userId]
            );

            if ($result === false) {
                throw new \RuntimeException('Unable to lock parish affiliation rows for identity repair.');
            }

            $rows = $result->getResultArray();
        } else {
            $rows = $db->table('parish_affiliation')
                ->select('person_id')
                ->where('linked_user_id', $userId)
                ->where('deleted_at IS NULL', null, false)
                ->where('person_id >', 0)
                ->orderBy('is_primary', 'DESC')
                ->orderBy('updated_at', 'DESC')
                ->get()
                ->getResultArray();
        }

        $personIds = [];
        foreach ($rows as $row) {
            $personId = (int) ($row['person_id'] ?? 0);
            if ($this->personExistsOnConnection($db, $personId)) {
                $personIds[$personId] = true;
            }
        }

        return array_map('intval', array_keys($personIds));
    }

    /**
     * @return array<string,mixed>|null
     */
    private function profileRow(BaseConnection $db, int $profileId): ?array
    {
        if (! $db->tableExists('profile')) {
            return null;
        }

        return $db->table('profile')
            ->select('id, user_id, person_id')
            ->where('id', $profileId)
            ->get()
            ->getRowArray() ?: null;
    }

    /**
     * Read and lock the profile row on MySQL. SQLite tests use the unlocked
     * equivalent because SQLite has no InnoDB-style row locks.
     *
     * @return array<string,mixed>|null
     */
    private function profileRowForUpdate(BaseConnection $db, int $profileId): ?array
    {
        if (! $db->tableExists('profile')) {
            return null;
        }

        if ($db->DBDriver !== 'MySQLi') {
            return $this->profileRow($db, $profileId);
        }

        $tableName = $db->protectIdentifiers($db->prefixTable('profile'));
        $result = $db->query(
            'SELECT id, user_id, person_id FROM ' . $tableName . ' WHERE id = ? FOR UPDATE',
            [$profileId]
        );

        if ($result === false) {
            throw new \RuntimeException('Unable to lock the profile row for identity repair.');
        }

        return $result->getRowArray() ?: null;
    }

    /**
     * Read and lock the person row on MySQL. A missing row means a concurrent
     * merge may already have removed it and the caller must re-resolve.
     *
     * @return array<string,mixed>|null
     */
    private function personRowForUpdate(BaseConnection $db, int $personId): ?array
    {
        if (! $db->tableExists('person')) {
            return null;
        }

        if ($db->DBDriver !== 'MySQLi') {
            return $db->table('person')
                ->select('id, deleted_at')
                ->where('id', $personId)
                ->get()
                ->getRowArray() ?: null;
        }

        $tableName = $db->protectIdentifiers($db->prefixTable('person'));
        $result = $db->query(
            'SELECT id, deleted_at FROM ' . $tableName . ' WHERE id = ? FOR UPDATE',
            [$personId]
        );

        if ($result === false) {
            throw new \RuntimeException('Unable to lock the canonical person row for identity repair.');
        }

        return $result->getRowArray() ?: null;
    }

    /**
     * @param array<string,mixed>|null $row
     */
    private function isUsablePersonRow(?array $row): bool
    {
        return is_array($row) && ($row['deleted_at'] ?? null) === null;
    }

    private function personExistsOnConnection(BaseConnection $db, int $personId): bool
    {
        if ($personId <= 0 || ! $db->tableExists('person')) {
            return false;
        }

        return $db->table('person')
            ->where('id', $personId)
            ->where('deleted_at IS NULL', null, false)
            ->countAllResults() > 0;
    }

    private function connection(): BaseConnection
    {
        return $this->db ?? db_connect();
    }
}
