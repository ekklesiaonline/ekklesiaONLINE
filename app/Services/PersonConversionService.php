<?php

namespace App\Services;

use App\Models\PersonModel;
use App\Models\ProfileModel;

class PersonConversionService
{
    /**
     * Convert a visitor person to a member.
     *
     * @param int      $personId         Person to convert
     * @param int      $parishId         Parish scope
     * @param int|null $userId           Existing user to link (optional)
     * @param string|null $email         Email for new portal account (optional)
     * @param string|null $password      Password for new portal account (optional)
     * @param int|null $convertedByUserId Actor who performed the conversion (optional)
     * @return bool
     */
    public static function convertToMember(
        int $personId,
        int $parishId,
        ?int $userId = null,
        ?string $email = null,
        ?string $password = null,
        ?int $convertedByUserId = null
    ): bool {
        $db = db_connect();

        $db->transBegin();

        try {
            $person = model(PersonModel::class)->find($personId);
            if (! is_array($person)) {
                throw new \RuntimeException('Person not found.');
            }

            $affiliation = $db->table('parish_affiliation')
                ->where('person_id', $personId)
                ->where('parish_id', $parishId)
                ->where('deleted_at', null)
                ->get()
                ->getRowArray();

            if (! is_array($affiliation)) {
                throw new \RuntimeException('Parish affiliation not found.');
            }

            $affiliationId = (int) $affiliation['id'];

            $now = date('Y-m-d H:i:s');

            // The lifecycle change goes through the pathway choke point: it
            // derives the register columns, records person_status_history
            // and keeps pathway_stage in step. It runs before the remaining
            // writes so its internal transaction handling cannot mask a
            // failure elsewhere in this transaction.
            $transition = (new MembershipPathwayService())->transitionAffiliationInParish(
                $affiliationId,
                $parishId,
                'member',
                $convertedByUserId,
                'Converted to member'
            );

            if (! ($transition['ok'] ?? false)) {
                throw new \RuntimeException(
                    'Affiliation transition failed: ' . (string) ($transition['code'] ?? 'unknown')
                );
            }

            if ($userId !== null && $userId > 0) {
                self::linkToUser($userId, $personId, $parishId, $person, $now);
            } elseif ($email !== null && $email !== '' && $password !== null && $password !== '') {
                $userId = self::createPortalUser($email, $password, $person, $personId, $parishId, $now);
            }

            // Non-status columns only — membership_status itself was already
            // written by the pathway transition above.
            $db->table('parish_affiliation')
                ->where('id', $affiliationId)
                ->update([
                    'linked_user_id' => $userId ?? $affiliation['linked_user_id'] ?? null,
                    'updated_at'     => $now,
                ]);

            self::completeVisitorAdmissionBookkeeping(
                $affiliationId,
                $personId,
                $parishId,
                $convertedByUserId,
                $now,
                $db
            );

            $db->transCommit();

            return true;
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', 'PersonConversionService::convertToMember failed: ' . $e->getMessage());
            return false;
        }
    }

    private static function linkToUser(int $userId, int $personId, int $parishId, array $person, string $now): void
    {
        $db = db_connect();

        if ($db->tableExists('user_person')) {
            $existing = $db->table('user_person')
                ->where('user_id', $userId)
                ->where('person_id', $personId)
                ->countAllResults();
            if ($existing === 0) {
                $db->table('user_person')->insert([
                    'user_id'    => $userId,
                    'person_id'  => $personId,
                    'is_primary' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        $profileModel = model(ProfileModel::class);
        $existingProfile = $profileModel
            ->where('user_id', $userId)
            ->first();

        if (is_array($existingProfile)) {
            $profileId = (int) $existingProfile['id'];
            $updateData = [
                'person_id'     => $personId,
                'portal_access' => 'enabled',
                'updated_at'    => $now,
            ];
            if (empty($existingProfile['parish_id']) && $parishId > 0) {
                $updateData['parish_id'] = $parishId;
            }
            $profileModel->update($profileId, $updateData);

            if ($profileId > 0) {
                (new PersonProfileSyncService())->syncFromProfile($profileId);
            }
        } else {
            $profileId = $profileModel->insert([
                'user_id'           => $userId,
                'person_id'         => $personId,
                'parish_id'         => $parishId,
                'first_name'        => (string) ($person['first_name'] ?? ''),
                'last_name'         => (string) ($person['last_name'] ?? ''),
                'email'             => (string) ($person['email'] ?? '') ?: null,
                'phone'             => (string) ($person['phone'] ?? '') ?: null,
                'portal_access'     => 'enabled',
                'is_confirmed'      => 1,
                'created_at'        => $now,
                'updated_at'        => $now,
            ], true);

            if (is_int($profileId) && $profileId > 0) {
                (new PersonProfileSyncService())->syncFromProfile($profileId);
            }
        }
    }

    private static function createPortalUser(string $email, string $password, array $person, int $personId, int $parishId, string $now): int
    {
        $db = db_connect();

        $username = self::generateUsername($email, $person);
        $db->table('users')->insert([
            'username'   => $username,
            'active'     => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $userId = (int) $db->insertID();
        if ($userId <= 0) {
            throw new \RuntimeException('Failed to create user.');
        }

        $db->table('auth_identities')->insert([
            'user_id'     => $userId,
            'type'        => 'email_password',
            'secret'      => $email,
            'secret2'     => service('passwords')->hash($password),
            // The operator-chosen password must be rotated on first login.
            'force_reset' => 1,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);

        $db->table('auth_groups_users')->insert([
            'user_id'    => $userId,
            'group'      => 'member',
            'created_at' => $now,
        ]);

        self::linkToUser($userId, $personId, $parishId, $person, $now);

        // Tell the member where to sign in. Best-effort: a mail failure must
        // not roll back the conversion since the operator-set password is
        // already usable (and must be rotated anyway via force_reset).
        try {
            (new MemberAccessService($db))->sendPortalInviteEmail($email, $parishId);
        } catch (\Throwable $e) {
            log_message('warning', 'Portal invite email failed for converted member: ' . $e->getMessage());
        }

        return $userId;
    }

    private static function generateUsername(string $email, array $person): string
    {
        $base = trim((string) ($person['first_name'] ?? '') . ($person['last_name'] ?? ''));
        if ($base === '') {
            $base = explode('@', $email)[0] ?? 'user';
        }
        $base = preg_replace('/[^a-zA-Z0-9]/', '', $base);
        $base = strtolower(substr($base, 0, 20)) ?: 'user';
        return $base . '_' . bin2hex(random_bytes(3));
    }

    /**
     * Complete the no-account visitor-admission bookkeeping (skip pending
     * follow-ups, cancel pending call tasks, and stamp conversion markers)
     * whenever a visitor or regular attender is admitted as a member.
     */
    public static function completeVisitorAdmissionBookkeeping(
        int $affiliationId,
        int $personId,
        int $parishId,
        ?int $convertedByUserId = null,
        ?string $now = null,
        ?\CodeIgniter\Database\BaseConnection $db = null
    ): void {
        $db ??= db_connect();
        $now ??= date('Y-m-d H:i:s');
        $actorId = ($convertedByUserId !== null && $convertedByUserId > 0) ? $convertedByUserId : null;

        if ($personId > 0 && $parishId > 0) {
            self::markPendingFollowupsSkipped($personId, $parishId, $now, $db);
        }

        if ($affiliationId > 0) {
            self::markVisitorConverted($affiliationId, null, $actorId, $now, $parishId, $db);
        }
    }

    /**
     * Clear active conversion markers when an admitted affiliation returns to
     * visitor or regular_attender status, without touching status columns.
     */
    public static function clearVisitorConversionMarkers(
        int $affiliationId,
        int $parishId = 0,
        ?string $now = null,
        ?\CodeIgniter\Database\BaseConnection $db = null
    ): bool {
        if ($affiliationId <= 0) {
            return false;
        }

        $db ??= db_connect();
        $now ??= date('Y-m-d H:i:s');

        $update = [];
        if ($db->fieldExists('converted_to_member_at', 'parish_affiliation')) {
            $update['converted_to_member_at'] = null;
        }
        if ($db->fieldExists('converted_by_user_id', 'parish_affiliation')) {
            $update['converted_by_user_id'] = null;
        }
        if ($update === []) {
            return true;
        }
        if ($db->fieldExists('updated_at', 'parish_affiliation')) {
            $update['updated_at'] = $now;
        }

        $builder = $db->table('parish_affiliation')
            ->where('id', $affiliationId)
            ->whereIn('membership_status', ['visitor', 'regular_attender']);
        if ($parishId > 0) {
            $builder->where('parish_id', $parishId);
        }

        return $builder->update($update) !== false;
    }

    private static function markPendingFollowupsSkipped(
        int $personId,
        int $parishId,
        string $now,
        ?\CodeIgniter\Database\BaseConnection $db = null
    ): void {
        $db ??= db_connect();

        if ($db->tableExists('followup_log')) {
            $db->table('followup_log')
                ->where('person_id', $personId)
                ->where('parish_id', $parishId)
                ->where('status', 'pending')
                ->groupStart()
                    ->where('notes IS NULL', null, false)
                    ->orWhere("TRIM(notes) = ''", null, false)
                ->groupEnd()
                ->update([
                    'status'     => 'skipped',
                    'notes'      => 'Converted to member',
                    'updated_at' => $now,
                ]);

            $db->table('followup_log')
                ->where('person_id', $personId)
                ->where('parish_id', $parishId)
                ->where('status', 'pending')
                ->update([
                    'status'     => 'skipped',
                    'updated_at' => $now,
                ]);
        }

        // Human tasks remain actionable even after their dispatch log is
        // marked sent, so resolve by person and parish rather than log status.
        if ($db->tableExists('call_task')) {
            (new CallTaskSyncService($db))->cancelPendingForPerson($personId, $parishId);
        }
    }

    private static function markVisitorConverted(
        int $affiliationId,
        ?int $userId,
        ?int $convertedByUserId,
        string $now,
        int $parishId = 0,
        ?\CodeIgniter\Database\BaseConnection $db = null
    ): void {
        $db ??= db_connect();

        $update = [];
        if ($db->fieldExists('followed_up', 'parish_affiliation')) {
            $update['followed_up'] = 1;
        }
        if ($db->fieldExists('converted_to_member_at', 'parish_affiliation')) {
            $update['converted_to_member_at'] = $now;
        }
        if ($db->fieldExists('converted_by_user_id', 'parish_affiliation')) {
            $update['converted_by_user_id'] = $convertedByUserId;
        }
        if ($update === []) {
            return;
        }

        $builder = $db->table('parish_affiliation')->where('id', $affiliationId);
        if ($parishId > 0) {
            $builder->where('parish_id', $parishId);
        }
        $builder->update($update);
    }
}
