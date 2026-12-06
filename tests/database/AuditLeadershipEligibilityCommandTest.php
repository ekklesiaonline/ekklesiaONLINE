<?php

namespace Tests\Database;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\StreamFilterTrait;
use Config\Services;
use Tests\Support\Database\CanonicalTestSchema;

/**
 * Regression test for AuditLeadershipEligibility (`php spark leadership:audit-eligibility`):
 * ensures clergy governance columns (`deanery_id`, `role_code`, `clergy_order`)
 * are selected so verified clergy positions do not false-positive on `verified_order`.
 *
 * @internal
 */
final class AuditLeadershipEligibilityCommandTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use StreamFilterTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetStreamFilterBuffer();
        Services::reset(true);
        CanonicalTestSchema::ensure($this->db);

        foreach ([
            'clergy_access_grant',
            'clergy_appointment_request',
            'clergy_transition_candidate',
            'leadership_position',
            'clergy_canonical_status',
            'clergy_ordination',
            'deanery_parish_membership',
            'deanery',
            'parish_affiliation',
            'auth_permissions_users',
            'auth_groups_users',
            'profile',
            'user_person',
            'person',
            'auth_identities',
            'users',
            'parish',
            'diocese',
            'province',
        ] as $table) {
            CanonicalTestSchema::reset($this->db, $table);
        }
    }

    protected function tearDown(): void
    {
        Services::reset(true);
        parent::tearDown();
    }

    public function testVerifiedDiocesanBishopAndRegionalDeanPassAudit(): void
    {
        [$dioceseId, $deaneryId] = $this->seedHierarchy();

        [$bishopUserId, $bishopPersonId] = $this->seedPortalPerson('bishop.audit@example.test', 'Bishop', 'Ordinary');
        $this->seedVerifiedOrdination($bishopPersonId, 'bishop', '2016-02-13');
        $this->seedCanonicalStanding($bishopPersonId, $dioceseId, 'licensed');
        $this->db->table('leadership_position')->insert([
            'user_id'       => $bishopUserId,
            'person_id'     => $bishopPersonId,
            'scope_type'    => 'diocese',
            'diocese_id'    => $dioceseId,
            'title'         => 'Diocesan Bishop',
            'role_code'     => 'diocesan_bishop',
            'role_category' => 'clergy',
            'clergy_order'  => 'bishop',
            'active'        => 1,
        ]);

        [$deanUserId, $deanPersonId] = $this->seedPortalPerson('dean.audit@example.test', 'Regional', 'Dean');
        $this->seedVerifiedOrdination($deanPersonId, 'priest', '2018-06-09');
        $this->seedCanonicalStanding($deanPersonId, $dioceseId, 'licensed');
        $this->db->table('leadership_position')->insert([
            'user_id'       => $deanUserId,
            'person_id'     => $deanPersonId,
            'scope_type'    => 'deanery',
            'deanery_id'    => $deaneryId,
            'diocese_id'    => $dioceseId,
            'title'         => 'Regional Dean',
            'role_code'     => 'regional_dean',
            'role_category' => 'clergy',
            'clergy_order'  => 'priest',
            'active'        => 1,
        ]);

        command('leadership:audit-eligibility');
        $output = $this->getStreamFilterBuffer();

        $this->assertStringContainsString('Positions scanned: 2', $output);
        $this->assertStringContainsString('All scanned positions pass the eligibility checks.', $output);
        $this->assertStringNotContainsString('verified_order', $output);
    }

    public function testClergyPositionWithoutVerifiedOrdinationFailsAudit(): void
    {
        [$dioceseId] = $this->seedHierarchy();
        [$userId, $personId] = $this->seedPortalPerson('unordained.bishop@example.test', 'Unverified', 'Bishop');
        $this->seedCanonicalStanding($personId, $dioceseId, 'licensed');
        $this->db->table('leadership_position')->insert([
            'user_id'       => $userId,
            'person_id'     => $personId,
            'scope_type'    => 'diocese',
            'diocese_id'    => $dioceseId,
            'title'         => 'Diocesan Bishop',
            'role_code'     => 'diocesan_bishop',
            'role_category' => 'clergy',
            'clergy_order'  => 'bishop',
            'active'        => 1,
        ]);

        command('leadership:audit-eligibility');
        $output = $this->getStreamFilterBuffer();

        $this->assertStringContainsString('Positions scanned: 1', $output);
        $this->assertStringContainsString('Positions failing eligibility: 1', $output);
        $this->assertStringContainsString('verified_order', $output);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function seedHierarchy(): array
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('province')->insert([
            'province_number' => 'IX',
            'name'            => 'Province IX',
            'sort_order'      => 9,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
        $provinceId = (int) $this->db->insertID();

        $this->db->table('diocese')->insert([
            'province_id' => $provinceId,
            'name'        => 'Diocese of Central Audit',
            'alias_norm'  => 'diocese of central audit',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $dioceseId = (int) $this->db->insertID();

        $this->db->table('deanery')->insert([
            'diocese_id' => $dioceseId,
            'code'       => 'NORTH',
            'name'       => 'Northern Deanery',
            'active'     => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $deaneryId = (int) $this->db->insertID();

        return [$dioceseId, $deaneryId];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function seedPortalPerson(string $email, string $firstName, string $lastName): array
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('users')->insert([
            'username'   => str_replace(['@', '.'], '_', $email),
            'email'      => $email,
            'first_name' => $firstName,
            'last_name'  => $lastName,
            'active'     => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $userId = (int) $this->db->insertID();

        $this->db->table('auth_identities')->insert([
            'user_id'    => $userId,
            'type'       => 'email_password',
            'secret'     => $email,
            'secret2'    => 'hashed-password-placeholder',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->db->table('person')->insert([
            'first_name' => $firstName,
            'last_name'  => $lastName,
            'is_active'  => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $personId = (int) $this->db->insertID();

        $this->db->table('user_person')->insert([
            'user_id'    => $userId,
            'person_id'  => $personId,
            'is_primary' => 1,
            'linked_at'  => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->db->table('profile')->insert([
            'user_id'       => $userId,
            'person_id'     => $personId,
            'first_name'    => $firstName,
            'last_name'     => $lastName,
            'portal_access' => 'enabled',
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);

        return [$userId, $personId];
    }

    private function seedVerifiedOrdination(int $personId, string $orderCode, string $ordainedOn): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('clergy_ordination')->insert([
            'person_id'           => $personId,
            'order_code'          => $orderCode,
            'ordained_on'         => $ordainedOn,
            'evidence_reference'  => 'Convention Register #1',
            'verification_status' => 'verified',
            'verified_by_user_id' => 1,
            'verified_at'         => $now,
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);
    }

    private function seedCanonicalStanding(int $personId, int $dioceseId, string $statusCode): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('clergy_canonical_status')->insert([
            'person_id'           => $personId,
            'diocese_id'          => $dioceseId,
            'status_code'         => $statusCode,
            'effective_from'      => '2025-01-01',
            'evidence_reference'  => 'Diocesan Journal #1',
            'verified_by_user_id' => 1,
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);
    }
}
