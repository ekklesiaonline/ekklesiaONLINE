<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * Resolve canonical person links for portal users.
 */
class CanonicalIdentityResolver
{
    public function personExists(int $personId): bool
    {
        if ($personId <= 0) {
            return false;
        }

        try {
            $db = db_connect();

            return $db->tableExists('person')
                && $db->table('person')
                    ->where('id', $personId)
                    ->where('deleted_at IS NULL', null, false)
                    ->countAllResults() > 0;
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
            $db = db_connect();
            $bridgePersonId = $this->bridgePersonIdForUser($db, $userId);

            if ($bridgePersonId < 0) {
                return 0;
            }

            $profilePersonId = $this->profilePersonIdForUser($db, $userId, $profile);
            $affiliationPersonIds = $this->affiliationPersonIdsForUser($db, $userId);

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
        if ($profileId <= 0 || $userId <= 0) {
            return 0;
        }

        $db = db_connect();
        $profileRow = $db->table('profile')
            ->select('user_id, person_id')
            ->where('id', $profileId)
            ->get()
            ->getRowArray();

        if (! is_array($profileRow) || (int) ($profileRow['user_id'] ?? 0) !== $userId) {
            return 0;
        }

        $currentPersonId = (int) ($profileRow['person_id'] ?? 0);
        $personId = $this->personIdForUser($userId, ['person_id' => $currentPersonId]);

        if ($personId <= 0) {
            return 0;
        }

        $shouldUpdateProfile = $currentPersonId !== $personId && ! $this->personExists($currentPersonId);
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
                    if ($this->personExists((int) ($primaryRow['person_id'] ?? 0))) {
                        $hasPrimaryLink = true;
                        break;
                    }
                }
            }
        }

        if (! $shouldUpdateProfile && ! $shouldCreateUserPerson) {
            return $personId;
        }

        $db->transStart();

        if ($shouldUpdateProfile) {
            $db->table('profile')->where('id', $profileId)->update([
                'person_id'  => $personId,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }

        if ($shouldCreateUserPerson) {
            $now = date('Y-m-d H:i:s');
            $db->table('user_person')->insert([
                'user_id'    => $userId,
                'person_id'  => $personId,
                'is_primary' => $hasPrimaryLink ? 0 : 1,
                'linked_at'  => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if (! $db->transComplete()) {
            log_message('warning', 'CanonicalIdentityResolver: portal person link repair transaction incomplete.');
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
    private function bridgePersonIdForUser(BaseConnection $db, int $userId): int
    {
        if (! $db->tableExists('user_person')) {
            return 0;
        }

        $rows = $db->table('user_person')
            ->select('person_id, is_primary')
            ->where('user_id', $userId)
            ->orderBy('is_primary', 'DESC')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        $validRows = [];
        foreach ($rows as $row) {
            $personId = (int) ($row['person_id'] ?? 0);
            if ($this->personExists($personId)) {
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

        return $this->personExists($personId) ? $personId : 0;
    }

    /**
     * Return distinct valid person IDs referenced by the user's affiliations.
     *
     * @return list<int>
     */
    private function affiliationPersonIdsForUser(BaseConnection $db, int $userId): array
    {
        if (! $db->tableExists('parish_affiliation')) {
            return [];
        }

        $rows = $db->table('parish_affiliation')
            ->select('person_id')
            ->where('linked_user_id', $userId)
            ->where('deleted_at IS NULL', null, false)
            ->where('person_id >', 0)
            ->orderBy('is_primary', 'DESC')
            ->orderBy('updated_at', 'DESC')
            ->get()
            ->getResultArray();

        $personIds = [];
        foreach ($rows as $row) {
            $personId = (int) ($row['person_id'] ?? 0);
            if ($this->personExists($personId)) {
                $personIds[$personId] = true;
            }
        }

        return array_map('intval', array_keys($personIds));
    }
}
