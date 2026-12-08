<?php

declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * Diocesan Standing Committee roster management (Constitution Art. IV, Canon I.12).
 *
 * Seats are stored in leadership_position (scope_type='diocese', role_code in
 * ROLE_CODES) with member_class ('clerical'|'lay', informational only because
 * clerical/lay balance is diocesan law) and mandatory election_evidence_reference.
 * Historical seats are closed (active=0, ended_at set) and never deleted.
 */
final class StandingCommitteeService
{
    public const ROLE_MEMBER    = 'standing_committee_member';
    public const ROLE_PRESIDENT = 'standing_committee_president';
    public const ROLE_SECRETARY = 'standing_committee_secretary';

    public const ROLE_CODES = [
        self::ROLE_MEMBER,
        self::ROLE_PRESIDENT,
        self::ROLE_SECRETARY,
    ];

    public const OFFICER_ROLES = [
        self::ROLE_PRESIDENT,
        self::ROLE_SECRETARY,
    ];

    public const MEMBER_CLASSES = ['clerical', 'lay'];

    private const ROLE_TITLES = [
        self::ROLE_PRESIDENT => 'Standing Committee President',
        self::ROLE_SECRETARY => 'Standing Committee Secretary',
        self::ROLE_MEMBER    => 'Standing Committee Member',
    ];

    private BaseConnection $db;
    private ?string $lastErrorCode = null;
    private ?string $lastErrorMessage = null;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? db_connect();
    }

    public function lastErrorCode(): ?string
    {
        return $this->lastErrorCode;
    }

    public function lastErrorMessage(): ?string
    {
        return $this->lastErrorMessage;
    }

    /**
     * All active, unrevoked, in-date Standing Committee seats for a diocese.
     *
     * Used for the Canon III.5.2.a whole-committee size (`floor(n/2) + 1`), so
     * every seated member counts toward `n` regardless of temporary portal lock;
     * attestation eligibility separately checks active portal access.
     *
     * @return list<array<string, mixed>>
     */
    public function activeMembers(int $dioceseId, ?string $asOf = null): array
    {
        if ($dioceseId <= 0 || ! $this->db->tableExists('leadership_position')) {
            return [];
        }

        $date = $asOf !== null && $this->isValidDate($asOf) ? $asOf : date('Y-m-d');

        $rows = $this->baseRosterQuery($dioceseId)
            ->where('lp.active', 1)
            ->where('lp.revoked_at IS NULL', null, false)
            ->groupStart()
                ->where('lp.started_at IS NULL', null, false)
                ->orWhere('lp.started_at <=', $date)
            ->groupEnd()
            ->groupStart()
                ->where('lp.ended_at IS NULL', null, false)
                ->orWhere('lp.ended_at >=', $date)
            ->groupEnd()
            ->orderBy("CASE lp.role_code WHEN 'standing_committee_president' THEN 1 WHEN 'standing_committee_secretary' THEN 2 ELSE 3 END", '', false)
            ->orderBy('p.last_name', 'ASC')
            ->orderBy('lp.id', 'ASC')
            ->get()
            ->getResultArray();

        return $this->hydratePortalFlags($rows);
    }

    /**
     * Full committee roster (active first, then historical).
     *
     * @return list<array<string, mixed>>
     */
    public function listRoster(int $dioceseId, bool $includeHistorical = true): array
    {
        if ($dioceseId <= 0 || ! $this->db->tableExists('leadership_position')) {
            return [];
        }

        $builder = $this->baseRosterQuery($dioceseId);
        if (! $includeHistorical) {
            $today = date('Y-m-d');
            $builder->where('lp.active', 1)
                ->where('lp.revoked_at IS NULL', null, false)
                ->groupStart()
                    ->where('lp.started_at IS NULL', null, false)
                    ->orWhere('lp.started_at <=', $today)
                ->groupEnd()
                ->groupStart()
                    ->where('lp.ended_at IS NULL', null, false)
                    ->orWhere('lp.ended_at >=', $today)
                ->groupEnd();
        }

        $rows = $builder
            ->orderBy('lp.active', 'DESC')
            ->orderBy("CASE lp.role_code WHEN 'standing_committee_president' THEN 1 WHEN 'standing_committee_secretary' THEN 2 ELSE 3 END", '', false)
            ->orderBy('lp.ended_at', 'DESC')
            ->orderBy('lp.id', 'DESC')
            ->get()
            ->getResultArray();

        return $this->hydratePortalFlags($rows);
    }

    /**
     * Active, in-date Standing Committee seat for a user with active portal access.
     *
     * @return array<string, mixed>|null
     */
    public function activeSeatForUser(int $userId, int $dioceseId, ?string $asOf = null): ?array
    {
        if ($userId <= 0 || $dioceseId <= 0 || ! $this->activeAccount($userId)) {
            return null;
        }

        $date = $asOf !== null && $this->isValidDate($asOf) ? $asOf : date('Y-m-d');

        $row = $this->db->table('leadership_position')
            ->where('user_id', $userId)
            ->where('scope_type', 'diocese')
            ->where('diocese_id', $dioceseId)
            ->whereIn('role_code', self::ROLE_CODES)
            ->where('active', 1)
            ->where('revoked_at IS NULL', null, false)
            ->groupStart()
                ->where('started_at IS NULL', null, false)
                ->orWhere('started_at <=', $date)
            ->groupEnd()
            ->groupStart()
                ->where('ended_at IS NULL', null, false)
                ->orWhere('ended_at >=', $date)
            ->groupEnd()
            ->orderBy('id', 'ASC')
            ->get()
            ->getRowArray();

        if (! is_array($row)) {
            return null;
        }

        $personId = $this->personForUser($userId);
        if ($personId <= 0 || ((int) ($row['person_id'] ?? 0) > 0 && (int) $row['person_id'] !== $personId)) {
            return null;
        }

        return $row;
    }

    /**
     * Add an elected Standing Committee member seat to a diocese.
     */
    public function addMember(
        int $dioceseId,
        int $userId,
        string $roleCode,
        string $memberClass,
        string $startedAt,
        ?string $endedAt,
        string $electionEvidence,
        int $actorUserId
    ): ?int {
        $this->clearError();

        if ($dioceseId <= 0 || $this->db->table('diocese')->where('id', $dioceseId)->countAllResults() === 0) {
            return $this->fail('INVALID_DIOCESE', 'Target diocese does not exist.');
        }
        if (! in_array($roleCode, self::ROLE_CODES, true)) {
            return $this->fail('INVALID_ROLE_CODE', 'Standing Committee role must be member, president, or secretary.');
        }
        if (! in_array($memberClass, self::MEMBER_CLASSES, true)) {
            return $this->fail('INVALID_MEMBER_CLASS', 'Standing Committee member class must be clerical or lay.');
        }
        $evidence = trim($electionEvidence);
        if ($evidence === '' || strlen($evidence) > 255) {
            return $this->fail('ELECTION_EVIDENCE_REQUIRED', 'Convention election evidence reference is required (max 255 characters).');
        }
        if (! $this->isValidDate($startedAt)) {
            return $this->fail('INVALID_TERM_DATES', 'A valid term start date (YYYY-MM-DD) is required.');
        }
        $endedAtClean = $endedAt !== null && trim($endedAt) !== '' ? trim($endedAt) : null;
        if ($endedAtClean !== null) {
            if (! $this->isValidDate($endedAtClean) || $endedAtClean < $startedAt) {
                return $this->fail('INVALID_TERM_DATES', 'Term end date must be on or after the term start date.');
            }
        }
        if ($userId <= 0 || ! $this->activeAccount($userId)) {
            return $this->fail('PORTAL_ACCOUNT_REQUIRED', 'Standing Committee members must have an active portal account.');
        }
        $personId = $this->personForUser($userId);
        if ($personId <= 0) {
            return $this->fail('PERSON_IDENTITY_MISSING', 'Selected user does not have a valid canonical person record.');
        }

        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');

        $this->db->transBegin();
        try {
            if ($this->db->DBDriver === 'MySQLi') {
                $this->db->query('SELECT id FROM diocese WHERE id = ? FOR UPDATE', [$dioceseId]);
            }

            // One active seat per person per diocese (prevent double-counting in majority math).
            $duplicateSeat = $this->db->table('leadership_position')
                ->where('scope_type', 'diocese')
                ->where('diocese_id', $dioceseId)
                ->whereIn('role_code', self::ROLE_CODES)
                ->where('active', 1)
                ->where('revoked_at IS NULL', null, false)
                ->groupStart()
                    ->where('person_id', $personId)
                    ->orWhere('user_id', $userId)
                ->groupEnd()
                ->groupStart()
                    ->where('ended_at IS NULL', null, false)
                    ->orWhere('ended_at >=', $today)
                ->groupEnd()
                ->countAllResults();

            if ($duplicateSeat > 0) {
                $this->db->transRollback();
                return $this->fail('DUPLICATE_ACTIVE_SEAT', 'This person already holds an active Standing Committee seat in this diocese.');
            }

            // Canon I.12.1: at most one active President and one active Secretary per diocese.
            if (in_array($roleCode, self::OFFICER_ROLES, true)) {
                $officerConflict = $this->db->table('leadership_position')
                    ->where('scope_type', 'diocese')
                    ->where('diocese_id', $dioceseId)
                    ->where('role_code', $roleCode)
                    ->where('active', 1)
                    ->where('revoked_at IS NULL', null, false)
                    ->groupStart()
                        ->where('ended_at IS NULL', null, false)
                        ->orWhere('ended_at >=', $today)
                    ->groupEnd()
                    ->countAllResults();

                if ($officerConflict > 0) {
                    $this->db->transRollback();
                    return $this->fail('OFFICER_ROLE_OCCUPIED', 'An active officer already holds that Standing Committee role in this diocese.');
                }
            }

            $this->db->table('leadership_position')->insert([
                'user_id'                     => $userId,
                'person_id'                   => $personId,
                'scope_type'                  => 'diocese',
                'parish_id'                   => null,
                'deanery_id'                  => null,
                'diocese_id'                  => $dioceseId,
                'province_id'                 => null,
                'title'                       => self::ROLE_TITLES[$roleCode],
                'role_code'                   => $roleCode,
                'role_category'               => null,
                'clergy_order'                => null,
                'pastoral_in_charge'          => 0,
                'active'                      => 1,
                'started_at'                  => $startedAt,
                'ended_at'                    => $endedAtClean,
                'appointed_by_user_id'        => $actorUserId > 0 ? $actorUserId : null,
                'member_class'                => $memberClass,
                'election_evidence_reference' => $evidence,
                'created_at'                  => $now,
                'updated_at'                  => $now,
            ]);

            $insertId = (int) $this->db->insertID();
            if ($this->db->transStatus() === false || $insertId <= 0) {
                $this->db->transRollback();
                return $this->fail('PERSISTENCE_FAILED', 'Unable to save Standing Committee member.');
            }

            $this->db->transCommit();
            return $insertId;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            log_message('error', 'StandingCommitteeService::addMember failed: ' . $e->getMessage());
            return $this->fail('PERSISTENCE_FAILED', 'Unable to save Standing Committee member.');
        }
    }

    /**
     * End an active Standing Committee seat (preserves row for historical attestation provenance).
     */
    public function endMembership(
        int $positionId,
        int $dioceseId,
        string $endedOn,
        string $reasonNote,
        int $actorUserId
    ): bool {
        $this->clearError();

        if ($positionId <= 0 || $dioceseId <= 0) {
            return $this->failBool('NOT_FOUND', 'Standing Committee seat not found.');
        }
        if (! $this->isValidDate($endedOn)) {
            return $this->failBool('INVALID_TERM_DATES', 'A valid end date (YYYY-MM-DD) is required.');
        }

        $seat = $this->db->table('leadership_position')
            ->where('id', $positionId)
            ->where('scope_type', 'diocese')
            ->where('diocese_id', $dioceseId)
            ->whereIn('role_code', self::ROLE_CODES)
            ->get()
            ->getRowArray();

        if (! is_array($seat) || (int) ($seat['active'] ?? 0) !== 1 || $seat['revoked_at'] !== null) {
            return $this->failBool('NOT_ACTIVE', 'Standing Committee seat is not active.');
        }

        if (! empty($seat['started_at']) && $endedOn < substr((string) $seat['started_at'], 0, 10)) {
            return $this->failBool('INVALID_TERM_DATES', 'End date cannot precede the term start date.');
        }

        $now = date('Y-m-d H:i:s');
        $notes = trim((string) ($seat['notes'] ?? ''));
        $reason = trim($reasonNote);
        if ($reason !== '') {
            $suffix = sprintf('[Ended %s by user #%d] %s', $endedOn, $actorUserId, $reason);
            $notes = $notes === '' ? $suffix : $notes . "\n" . $suffix;
        }

        $this->db->table('leadership_position')
            ->where('id', $positionId)
            ->where('active', 1)
            ->update([
                'active'     => 0,
                'ended_at'   => $endedOn,
                'revoked_at' => $now,
                'notes'      => $notes !== '' ? $notes : null,
                'updated_at' => $now,
            ]);

        return $this->db->affectedRows() > 0;
    }

    /**
     * End any active Standing Committee seats held by a cleric in a diocese upon
     * canonical transfer out of that diocese. Must be called inside the transfer
     * completion transaction.
     */
    public function endActiveSeatsForPersonInDiocese(int $personId, int $dioceseId, string $endedOn, string $note = ''): int
    {
        if ($personId <= 0 || $dioceseId <= 0 || ! $this->db->tableExists('leadership_position')) {
            return 0;
        }

        $seats = $this->db->table('leadership_position')
            ->where('scope_type', 'diocese')
            ->where('diocese_id', $dioceseId)
            ->where('person_id', $personId)
            ->whereIn('role_code', self::ROLE_CODES)
            ->where('active', 1)
            ->where('revoked_at IS NULL', null, false)
            ->get()
            ->getResultArray();

        $now = date('Y-m-d H:i:s');
        $ended = 0;

        foreach ($seats as $seat) {
            $effectiveEnd = $endedOn;
            if (! empty($seat['started_at']) && $effectiveEnd < substr((string) $seat['started_at'], 0, 10)) {
                $effectiveEnd = substr((string) $seat['started_at'], 0, 10);
            }
            $notes = trim((string) ($seat['notes'] ?? ''));
            $cleanNote = trim($note);
            if ($cleanNote !== '') {
                $notes = $notes === '' ? $cleanNote : $notes . "\n" . $cleanNote;
            }

            $this->db->table('leadership_position')
                ->where('id', (int) $seat['id'])
                ->where('active', 1)
                ->update([
                    'active'     => 0,
                    'ended_at'   => $effectiveEnd,
                    'revoked_at' => $now,
                    'notes'      => $notes !== '' ? $notes : null,
                    'updated_at' => $now,
                ]);
            if ($this->db->affectedRows() > 0) {
                $ended++;
            }
        }

        return $ended;
    }

    public function activeAccount(int $userId): bool
    {
        if ($userId <= 0 || $this->db->table('users')->where('id', $userId)->where('active', 1)->countAllResults() === 0) {
            return false;
        }
        if ($this->db->table('auth_identities')->where('user_id', $userId)
            ->where('type', 'email_password')->countAllResults() === 0) {
            return false;
        }
        $profile = $this->db->table('profile')->select('portal_access')
            ->where('user_id', $userId)->get()->getRowArray();

        return ($profile['portal_access'] ?? '') === 'enabled';
    }

    public function personForUser(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        $rows = $this->db->table('user_person')->select('person_id, is_primary')
            ->where('user_id', $userId)->get()->getResultArray();
        $primary = array_values(array_filter($rows, static fn (array $row): bool => (int) $row['is_primary'] === 1));
        if (count($primary) > 1 || (count($primary) === 0 && count($rows) > 1)) {
            return 0;
        }
        $personId = (int) ($primary[0]['person_id'] ?? $rows[0]['person_id'] ?? 0);
        $profile = $this->db->table('profile')->select('person_id')->where('user_id', $userId)->get()->getRowArray();
        $profilePersonId = (int) ($profile['person_id'] ?? 0);
        if ($personId <= 0) {
            return $profilePersonId;
        }
        if ($profilePersonId > 0 && $profilePersonId !== $personId) {
            return 0;
        }

        return $personId;
    }

    private function baseRosterQuery(int $dioceseId): \CodeIgniter\Database\BaseBuilder
    {
        return $this->db->table('leadership_position lp')
            ->select('lp.*, COALESCE(p.nickname, p.first_name) AS first_name, p.last_name, p.portal_access, u.active AS user_active, ai.secret AS email')
            ->join('profile p', 'p.user_id = lp.user_id', 'left')
            ->join('users u', 'u.id = lp.user_id', 'left')
            ->join('auth_identities ai', "ai.user_id = u.id AND ai.type = 'email_password'", 'left')
            ->where('lp.scope_type', 'diocese')
            ->where('lp.diocese_id', $dioceseId)
            ->whereIn('lp.role_code', self::ROLE_CODES);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function hydratePortalFlags(array $rows): array
    {
        foreach ($rows as &$row) {
            $row['has_portal_access'] = (int) ($row['user_active'] ?? 0) === 1
                && (string) ($row['portal_access'] ?? '') === 'enabled'
                && trim((string) ($row['email'] ?? '')) !== '';
        }
        unset($row);

        return $rows;
    }

    private function isValidDate(string $value): bool
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $value));

        return checkdate($m, $d, $y);
    }

    private function clearError(): void
    {
        $this->lastErrorCode = null;
        $this->lastErrorMessage = null;
    }

    private function fail(string $code, string $message): null
    {
        $this->lastErrorCode = $code;
        $this->lastErrorMessage = $message;

        return null;
    }

    private function failBool(string $code, string $message): bool
    {
        $this->lastErrorCode = $code;
        $this->lastErrorMessage = $message;

        return false;
    }
}
