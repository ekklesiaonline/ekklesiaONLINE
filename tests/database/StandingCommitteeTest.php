<?php

declare(strict_types=1);

namespace Tests;

use App\Services\ClergyAuthorizationService;
use App\Services\ClergyReviewService;
use App\Services\EcclesiasticalAuthorityService;
use App\Services\StandingCommitteeService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

final class StandingCommitteeTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    private int $seq = 1;
    /** @var array<string, list<int>> */
    private array $created = [];

    protected function tearDown(): void
    {
        $dioceseIds = array_values(array_unique($this->created['diocese'] ?? []));
        $userIds = array_values(array_unique($this->created['users'] ?? []));
        $personIds = array_values(array_unique($this->created['person'] ?? []));

        if ($dioceseIds !== []) {
            $this->db->table('clergy_transfer_attestation')->whereIn('transfer_id',
                array_column($this->db->table('clergy_transfer')->select('id')->whereIn('from_diocese_id', $dioceseIds)->orWhereIn('to_diocese_id', $dioceseIds)->get()->getResultArray(), 'id') ?: [0]
            )->delete();
            $this->db->table('clergy_transfer')->whereIn('from_diocese_id', $dioceseIds)->orWhereIn('to_diocese_id', $dioceseIds)->delete();
            $this->db->table('leadership_position')->whereIn('diocese_id', $dioceseIds)->delete();
        }
        if ($userIds !== []) {
            foreach (['clergy_access_grant', 'permission_role_sync_managed', 'auth_permissions_users',
                'auth_groups_users', 'user_person', 'profile', 'auth_identities', 'leadership_position'] as $t) {
                $this->db->table($t)->whereIn('user_id', $userIds)->delete();
            }
        }
        if ($personIds !== []) {
            foreach (['clergy_ordination', 'clergy_canonical_status', 'leadership_position'] as $t) {
                $this->db->table($t)->whereIn('person_id', $personIds)->delete();
            }
        }
        foreach (['users', 'person', 'diocese', 'province'] as $t) {
            if (! empty($this->created[$t])) {
                $this->db->table($t)->whereIn('id', array_values(array_unique($this->created[$t])))->delete();
            }
        }
        $this->created = [];
        parent::tearDown();
    }

    public function testRosterCrudOfficerUniquenessAndHistoricalPreservation(): void
    {
        $dioceseId = $this->seedDiocese('Diocese A');
        $adminId = $this->seedUser($dioceseId, 'sc.admin')['user_id'];
        $u1 = $this->seedUser($dioceseId, 'sc.pres')['user_id'];
        $u2 = $this->seedUser($dioceseId, 'sc.sec')['user_id'];
        $u3 = $this->seedUser($dioceseId, 'sc.mem')['user_id'];

        $service = new StandingCommitteeService($this->db);

        // Missing election evidence rejected.
        self::assertNull($service->addMember($dioceseId, $u1, StandingCommitteeService::ROLE_PRESIDENT, 'clerical', '2026-01-01', null, '   ', $adminId));
        self::assertSame('ELECTION_EVIDENCE_REQUIRED', $service->lastErrorCode());

        // End date before start date rejected.
        self::assertNull($service->addMember($dioceseId, $u1, StandingCommitteeService::ROLE_PRESIDENT, 'clerical', '2026-06-01', '2026-01-01', 'Conv 2026 p.10', $adminId));
        self::assertSame('INVALID_TERM_DATES', $service->lastErrorCode());

        // Valid president + secretary + lay member.
        $presId = $service->addMember($dioceseId, $u1, StandingCommitteeService::ROLE_PRESIDENT, 'clerical', '2026-01-01', null, 'Conv 2026 p.10', $adminId);
        $secId  = $service->addMember($dioceseId, $u2, StandingCommitteeService::ROLE_SECRETARY, 'lay', '2026-01-01', null, 'Conv 2026 p.11', $adminId);
        $memId  = $service->addMember($dioceseId, $u3, StandingCommitteeService::ROLE_MEMBER, 'lay', '2026-01-01', null, 'Conv 2026 p.12', $adminId);

        self::assertGreaterThan(0, (int) $presId);
        self::assertGreaterThan(0, (int) $secId);
        self::assertGreaterThan(0, (int) $memId);

        // Duplicate active seat for same person blocked.
        self::assertNull($service->addMember($dioceseId, $u3, StandingCommitteeService::ROLE_MEMBER, 'lay', '2026-02-01', null, 'Conv 2026 p.13', $adminId));
        self::assertSame('DUPLICATE_ACTIVE_SEAT', $service->lastErrorCode());

        // Second active President blocked (Canon I.12.1).
        $u4 = $this->seedUser($dioceseId, 'sc.pres2')['user_id'];
        self::assertNull($service->addMember($dioceseId, $u4, StandingCommitteeService::ROLE_PRESIDENT, 'clerical', '2026-02-01', null, 'Conv 2026 p.14', $adminId));
        self::assertSame('OFFICER_ROLE_OCCUPIED', $service->lastErrorCode());

        // Ending a seat preserves the historical row and frees the officer role.
        self::assertTrue($service->endMembership((int) $presId, $dioceseId, date('Y-m-d'), 'Term concluded', $adminId));
        $endedRow = $this->db->table('leadership_position')->where('id', $presId)->get()->getRowArray();
        self::assertSame(0, (int) $endedRow['active']);
        self::assertNotNull($endedRow['revoked_at']);
        self::assertCount(2, $service->activeMembers($dioceseId));
        self::assertCount(3, $service->listRoster($dioceseId, true));

        // New President can now be seated.
        $newPresId = $service->addMember($dioceseId, $u4, StandingCommitteeService::ROLE_PRESIDENT, 'clerical', date('Y-m-d'), null, 'Conv 2026 p.20', $adminId);
        self::assertGreaterThan(0, (int) $newPresId);
    }

    public function testAuthorityResolutionAndThresholdMath(): void
    {
        $dioceseId = $this->seedDiocese('Diocese Auth');
        $adminId = $this->seedUser($dioceseId, 'auth.admin')['user_id'];

        $authz = new ClergyAuthorizationService($this->db, static fn (): bool => true);
        $committee = new StandingCommitteeService($this->db);
        $ea = new EcclesiasticalAuthorityService($this->db, $authz, $committee);

        // 0 members, no bishop => none.
        self::assertSame(EcclesiasticalAuthorityService::TYPE_NONE, $ea->authorityFor($dioceseId)['type']);
        self::assertSame(0, $ea->attestationThreshold($dioceseId, 0));
        self::assertSame(1, $ea->attestationThreshold($dioceseId, 1));
        self::assertSame(2, $ea->attestationThreshold($dioceseId, 2));
        self::assertSame(2, $ea->attestationThreshold($dioceseId, 3));
        self::assertSame(3, $ea->attestationThreshold($dioceseId, 4));
        self::assertSame(3, $ea->attestationThreshold($dioceseId, 5));

        // Add 3 active Standing Committee members => standing_committee with threshold 2.
        $members = [];
        for ($i = 1; $i <= 3; $i++) {
            $u = $this->seedUser($dioceseId, 'sc.m' . $i);
            $members[] = $u;
            $committee->addMember($dioceseId, $u['user_id'], StandingCommitteeService::ROLE_MEMBER, 'lay', '2026-01-01', null, 'Conv 2026', $adminId);
        }

        $info = $ea->authorityFor($dioceseId);
        self::assertSame(EcclesiasticalAuthorityService::TYPE_STANDING_COMMITTEE, $info['type']);
        self::assertSame(3, $info['active_committee_count']);
        self::assertSame(2, $info['threshold']);
        self::assertFalse($info['blocked_by_other_bishop']);

        // Seating an active Coadjutor Bishop (without an Ordinary) blocks Standing Committee per Art. IV.
        $coadj = $this->seedUser($dioceseId, 'coadj.bishop');
        $this->seedBishopOffice($dioceseId, $coadj['user_id'], $coadj['person_id'], 'coadjutor_bishop', $adminId);

        $infoWithCoadj = $ea->authorityFor($dioceseId);
        self::assertSame(EcclesiasticalAuthorityService::TYPE_NONE, $infoWithCoadj['type']);
        self::assertTrue($infoWithCoadj['blocked_by_other_bishop']);
        self::assertSame('coadjutor_bishop', $infoWithCoadj['blocking_bishop_role']);
        self::assertNull($ea->canActAsCommitteeMember($members[0]['user_id'], $dioceseId));

        // Installing a Diocesan Bishop => 'ordinary'.
        $ord = $this->seedUser($dioceseId, 'ord.bishop');
        $this->seedBishopOffice($dioceseId, $ord['user_id'], $ord['person_id'], 'diocesan_bishop', $adminId);

        $infoOrd = $ea->authorityFor($dioceseId);
        self::assertSame(EcclesiasticalAuthorityService::TYPE_ORDINARY, $infoOrd['type']);
        self::assertSame($ord['user_id'], $infoOrd['ordinary_user_id']);
        self::assertTrue($ea->canActDirectly($ord['user_id'], $dioceseId));
        self::assertFalse($ea->canActDirectly($ord['user_id'], $dioceseId, $ord['person_id']));
    }

    private function seedDiocese(string $name): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('province')->insert(['name' => 'Prov ' . $this->seq++, 'province_number' => '1', 'created_at' => $now, 'updated_at' => $now]);
        $provId = (int) $this->db->insertID();
        $this->created['province'][] = $provId;
        $this->db->table('diocese')->insert(['province_id' => $provId, 'name' => $name, 'created_at' => $now, 'updated_at' => $now]);
        $dioceseId = (int) $this->db->insertID();
        $this->created['diocese'][] = $dioceseId;

        return $dioceseId;
    }

    /** @return array{user_id: int, person_id: int} */
    private function seedUser(int $dioceseId, string $slug, bool $activePortal = true): array
    {
        $n = $this->seq++;
        $now = date('Y-m-d H:i:s');
        $this->db->table('users')->insert(['username' => $slug . '.' . $n, 'active' => $activePortal ? 1 : 0, 'created_at' => $now, 'updated_at' => $now]);
        $userId = (int) $this->db->insertID();
        $this->created['users'][] = $userId;
        $this->db->table('person')->insert(['first_name' => 'First' . $n, 'last_name' => 'Last' . $n, 'created_at' => $now, 'updated_at' => $now]);
        $personId = (int) $this->db->insertID();
        $this->created['person'][] = $personId;
        $this->db->table('user_person')->insert(['user_id' => $userId, 'person_id' => $personId, 'is_primary' => 1, 'created_at' => $now]);
        $this->db->table('profile')->insert([
            'user_id' => $userId, 'person_id' => $personId, 'diocese_id' => $dioceseId,
            'first_name' => 'First' . $n, 'last_name' => 'Last' . $n,
            'portal_access' => $activePortal ? 'enabled' : 'none',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('auth_identities')->insert([
            'user_id' => $userId, 'type' => 'email_password',
            'secret' => $slug . '.' . $n . '@example.org', 'secret2' => 'hash',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return ['user_id' => $userId, 'person_id' => $personId];
    }

    private function seedBishopOffice(int $dioceseId, int $userId, int $personId, string $roleCode, int $approverId): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $personId, 'order_code' => 'bishop',
            'verification_status' => 'verified', 'verified_by_user_id' => $approverId, 'verified_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('clergy_canonical_status')->insert([
            'person_id' => $personId, 'diocese_id' => $dioceseId,
            'status_code' => 'licensed', 'effective_from' => date('Y-m-d', strtotime('-1 year')),
            'verified_by_user_id' => $approverId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('leadership_position')->insert([
            'user_id' => $userId, 'person_id' => $personId,
            'scope_type' => 'diocese', 'diocese_id' => $dioceseId,
            'title' => $roleCode, 'role_code' => $roleCode,
            'role_category' => 'clergy', 'clergy_order' => 'bishop',
            'active' => 1, 'started_at' => date('Y-m-d', strtotime('-1 year')),
            'approved_by_user_id' => $approverId, 'approved_at' => $now,
            'approval_evidence_reference' => 'reg-1', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $posId = (int) $this->db->insertID();
        if ($roleCode === 'diocesan_bishop') {
            foreach (ClergyReviewService::OFFICE_PERMISSIONS['diocesan_bishop'] as $perm) {
                $this->db->table('clergy_access_grant')->insert([
                    'user_id' => $userId, 'permission' => $perm,
                    'scope_type' => 'diocese', 'scope_id' => $dioceseId,
                    'source_position_id' => $posId, 'grant_type' => 'office',
                    'granted_by_user_id' => $approverId, 'starts_at' => $now, 'created_at' => $now,
                ]);
            }
        }

        return $posId;
    }
}
