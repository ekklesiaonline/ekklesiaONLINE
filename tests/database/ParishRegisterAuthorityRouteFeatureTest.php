<?php

declare(strict_types=1);

namespace Tests\Database;

use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Authentication\AuthenticatorInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Result;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\Mock\MockCache;
use Config\Services;
use Tests\Support\Database\CanonicalTestSchema;

/**
 * HTTP-layer regression tests for the parish-register authority boundary:
 *
 *   POST /people/transition-status/{profileId}
 *   POST /people/sacrament/{profileId}
 *   POST /visitors/promote/{personId}
 *   GET  /reports, GET /funds, GET /funds/{id}  (finance oversight)
 *   GET  /budgets, GET /budgets/export-csv, GET /budgets/export-pdf
 *   POST /budgets/save, POST /budgets/clone  (budget write boundary)
 *   POST /diocese/parishes/{parishId}/affiliations/{affiliationId}/status
 *     (vacant-parish bootstrap handoff)
 *   legacy member/finance read and write surfaces closed to a verified vicar
 *
 * Pins in particular:
 *  - a verified clergy-in-charge with a live office grant reaches the
 *    canonical transition endpoint and the audit row records
 *    actor_path=office plus the backing source_position_id;
 *  - a parishadmin reaches the same endpoint through the admin path;
 *  - a curate/deacon (clergy group, no in-charge office) is rejected at the
 *    route filter — the generic clergy group never carries these grants;
 *  - a diocesan admin holding bare member.edit is rejected — there is no
 *    member.edit fallback into register authority;
 *  - a non-in-charge cathedral dean is denied even if stray grant/permission
 *    rows exist (charge-only exclusion at authorization time);
 *  - terminal transitions without a recorded reason fail validation;
 *  - non-incumbent clergy are rejected from finance /reports even though the
 *    clergy matrix still carries legacy report.view;
 *  - /funds/{id} donor drilldown stays closed to fund.view-only holders;
 *  - budget oversight is read-only: in-charge clergy may read/export budgets
 *    but cannot save or clone them without finance.manage;
 *  - approving a vicar office immediately closes the vacant-parish bootstrap
 *    exception and provisions the office authority needed for the canonical
 *    register transition endpoint without running any backfill command;
 *  - the same verified vicar remains outside legacy member/finance surfaces
 *    that require member.edit, donation/expense access, finance.view, or
 *    finance.manage rather than the new office oversight capabilities;
 *  - a home-parish finance role does not follow a clergy appointment into
 *    another parish for oversight, dashboard, or bookkeeper write access.
 *
 * @internal
 */
final class ParishRegisterAuthorityRouteFeatureTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $refresh = true;
    private string $previousDefaultGroup = 'default';

    /** @var array<string, list<int>> */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        $databaseConfig = config('Database');
        $this->previousDefaultGroup = (string) ($databaseConfig->defaultGroup ?? 'default');
        $databaseConfig->defaultGroup = 'tests';
        helper(['auth', 'form', 'security']);
        Services::reset(true);
        Services::injectMock('cache', new MockCache());
        session()->remove('operational_parish_id');
        session()->remove('selected_parish_id');
    }

    protected function tearDown(): void
    {
        session()->remove('operational_parish_id');
        session()->remove('selected_parish_id');
        $databaseConfig = config('Database');
        $databaseConfig->defaultGroup = $this->previousDefaultGroup;

        if (! empty($this->created['users'])) {
            $this->db->table('parish_affiliation')->whereIn('linked_user_id', $this->created['users'])->delete();
            if ($this->db->tableExists('permission_role_sync_managed')) {
                $this->db->table('permission_role_sync_managed')->whereIn('user_id', $this->created['users'])->delete();
            }
            if ($this->db->tableExists('clergy_access_grant')) {
                $this->db->table('clergy_access_grant')->whereIn('user_id', $this->created['users'])->delete();
            }
            $this->db->table('auth_permissions_users')->whereIn('user_id', $this->created['users'])->delete();
            $this->db->table('auth_groups_users')->whereIn('user_id', $this->created['users'])->delete();
        }
        if (! empty($this->created['person'])) {
            foreach (['sacramental_participant', 'sacramental_record', 'person_status_history', 'followup_log', 'call_task', 'person_note', 'person_visit', 'parish_affiliation'] as $table) {
                if ($this->db->tableExists($table)) {
                    $this->db->table($table)->whereIn('person_id', $this->created['person'])->delete();
                }
            }
        }
        foreach (['donation', 'expense', 'parish_budget', 'fund', 'chart_of_accounts'] as $table) {
            if (! empty($this->created[$table]) && $this->db->tableExists($table)) {
                $this->db->table($table)->whereIn('id', $this->created[$table])->delete();
            }
        }
        foreach ([
            'clergy_access_grant',
            'clergy_ordination',
            'clergy_canonical_status',
            'leadership_position',
            'sacramental_participant',
            'sacramental_record',
            'followup_action',
            'followup_sequence',
            'user_person',
            'profile',
            'auth_identities',
            'users',
            'person',
            'parish',
            'diocese',
            'province',
        ] as $table) {
            if (! empty($this->created[$table])) {
                $this->db->table($table)->whereIn('id', $this->created[$table])->delete();
            }
        }
        if ($this->db->tableExists('audit_log')) {
            $this->db->table('audit_log')->truncate();
        }
        $this->created = [];

        \CodeIgniter\Config\Factories::reset('models');
        Services::reset(true);
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Canonical register transition endpoint
    // ------------------------------------------------------------------

    public function testOfficePathTransitionStatusSucceedsAndAuditsProvenance(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        [$clericId, $positionId] = $this->createOfficeCleric($dioceseId, $parishId, [
            'parish.register.edit',
            'parish.sacrament.edit',
        ]);
        $target = $this->createTargetPerson($parishId, 'visitor');
        $this->injectRealAuth($clericId);

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/transition-status/' . $target['profileId'], [
                'membership_status' => 'member',
                'status_reason' => 'Baptized adult received into membership',
            ]);

        self::assertSame(200, $response->response()->getStatusCode(), 'Office-path transition must succeed: ' . $response->response()->getBody());

        $affiliation = $this->db->table('parish_affiliation')
            ->where('person_id', $target['personId'])
            ->where('parish_id', $parishId)
            ->get()->getRowArray();
        self::assertSame('member', (string) ($affiliation['membership_status'] ?? ''));

        $audit = $this->db->table('audit_log')
            ->where('action', 'people.membership_status.transition')
            ->where('entity_id', $target['personId'])
            ->get()->getRowArray();
        self::assertNotNull($audit, 'Transition must write an audit_log row.');
        $newValues = (string) ($audit['new_values'] ?? '');
        self::assertStringContainsString('office', $newValues);
        self::assertStringContainsString((string) $positionId, $newValues);
        self::assertStringNotContainsString('Baptized adult received', $newValues, 'Freeform reason must never enter the audit payload.');
    }

    public function testAdminPathTransitionStatusSucceeds(): void
    {
        [, $parishId] = $this->seedHierarchy();
        $adminId = $this->createParishAdmin($parishId);
        $target = $this->createTargetPerson($parishId, 'visitor');
        $this->injectRealAuth($adminId);

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/transition-status/' . $target['profileId'], [
                'membership_status' => 'member',
            ]);

        self::assertSame(200, $response->response()->getStatusCode(), 'Admin-path transition must succeed: ' . $response->response()->getBody());

        $affiliation = $this->db->table('parish_affiliation')
            ->where('person_id', $target['personId'])
            ->where('parish_id', $parishId)
            ->get()->getRowArray();
        self::assertSame('member', (string) ($affiliation['membership_status'] ?? ''));

        $audit = $this->db->table('audit_log')
            ->where('action', 'people.membership_status.transition')
            ->get()->getRowArray();
        self::assertNotNull($audit);
        self::assertStringContainsString('admin', (string) ($audit['new_values'] ?? ''));
    }

    public function testCurateRejectedAtRouteFilterOnTransitionStatus(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        $curateId = $this->createPlainCleric($dioceseId, $parishId);
        $target = $this->createTargetPerson($parishId, 'visitor');
        $this->injectRealAuth($curateId);

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/transition-status/' . $target['profileId'], [
                'membership_status' => 'member',
            ]);

        $affiliation = $this->db->table('parish_affiliation')
            ->where('person_id', $target['personId'])
            ->where('parish_id', $parishId)
            ->get()->getRowArray();
        self::assertSame('visitor', (string) ($affiliation['membership_status'] ?? ''), 'A curate must never cross the canonical register boundary.');
        self::assertTrue($response->isRedirect() || $response->response()->getStatusCode() >= 400);
    }

    public function testDioceseAdminWithMemberEditRejectedOnTransitionStatus(): void
    {
        [, $parishId] = $this->seedHierarchy();
        $dioceseAdminId = $this->createDioceseAdmin();
        $target = $this->createTargetPerson($parishId, 'visitor');
        $this->injectRealAuth($dioceseAdminId);

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/transition-status/' . $target['profileId'], [
                'membership_status' => 'member',
            ]);

        $affiliation = $this->db->table('parish_affiliation')
            ->where('person_id', $target['personId'])
            ->where('parish_id', $parishId)
            ->get()->getRowArray();
        self::assertSame('visitor', (string) ($affiliation['membership_status'] ?? ''), 'Bare member.edit must never unlock the canonical register endpoint.');
        self::assertTrue($response->isRedirect() || $response->response()->getStatusCode() >= 400);
    }

    public function testTerminalTransitionWithoutReasonReturns422(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        [$clericId] = $this->createOfficeCleric($dioceseId, $parishId, ['parish.register.edit']);
        $target = $this->createTargetPerson($parishId, 'member');
        $this->injectRealAuth($clericId);

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/transition-status/' . $target['profileId'], [
                'membership_status' => 'deceased',
                'status_reason' => '',
            ]);

        self::assertSame(422, $response->response()->getStatusCode(), 'Terminal transitions require a recorded reason.');

        $affiliation = $this->db->table('parish_affiliation')
            ->where('person_id', $target['personId'])
            ->where('parish_id', $parishId)
            ->get()->getRowArray();
        self::assertSame('member', (string) ($affiliation['membership_status'] ?? ''));
    }

    // ------------------------------------------------------------------
    // Sacramental register
    // ------------------------------------------------------------------

    public function testOfficePathSacramentCreateSucceeds(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        [$clericId] = $this->createOfficeCleric($dioceseId, $parishId, [
            'parish.register.edit',
            'parish.sacrament.edit',
        ]);
        $target = $this->createTargetPerson($parishId, 'member');
        $this->injectRealAuth($clericId);

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/sacrament/' . $target['profileId'], [
                'sacrament_type' => 'baptism',
                'sacrament_date' => '2026-01-11',
                'notes' => 'Private pastoral note that must be redacted',
            ]);

        self::assertSame(200, $response->response()->getStatusCode(), 'Office-path sacrament create must succeed: ' . $response->response()->getBody());

        $record = $this->db->table('sacramental_record')
            ->where('person_id', $target['personId'])
            ->where('parish_id', $parishId)
            ->get()->getRowArray();
        self::assertNotNull($record, 'Sacramental record must be created.');

        $audit = $this->db->table('audit_log')
            ->where('action', 'sacramental_record.create')
            ->get()->getRowArray();
        self::assertNotNull($audit);
        self::assertStringNotContainsString(
            'Private pastoral note',
            (string) ($audit['new_values'] ?? ''),
            'Sacrament notes must be redacted from the audit payload.'
        );
    }

    public function testCurateRejectedOnSacramentCreate(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        $curateId = $this->createPlainCleric($dioceseId, $parishId);
        $target = $this->createTargetPerson($parishId, 'member');
        $this->injectRealAuth($curateId);

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/sacrament/' . $target['profileId'], [
                'sacrament_type' => 'baptism',
                'sacrament_date' => '2026-01-11',
            ]);

        $count = $this->db->table('sacramental_record')
            ->where('person_id', $target['personId'])
            ->countAllResults();
        self::assertSame(0, $count, 'A curate must never write the sacramental register.');
        self::assertTrue($response->isRedirect() || $response->response()->getStatusCode() >= 400);
    }

    public function testCathedralDeanNotInChargeDeniedEvenWithStrayGrantRows(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        // A cathedral dean WITHOUT pastoral_in_charge must be excluded at
        // authorization time even if stray grant + Shield rows exist (the
        // charge-only invariant is defense in depth against provisioning bugs).
        [$deanId] = $this->createOfficeCleric($dioceseId, $parishId, ['parish.register.edit'], [
            'role_code' => 'cathedral_dean',
            'pastoral_in_charge' => 0,
        ]);
        $target = $this->createTargetPerson($parishId, 'visitor');
        $this->injectRealAuth($deanId);

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/transition-status/' . $target['profileId'], [
                'membership_status' => 'member',
            ]);

        $affiliation = $this->db->table('parish_affiliation')
            ->where('person_id', $target['personId'])
            ->where('parish_id', $parishId)
            ->get()->getRowArray();
        self::assertSame('visitor', (string) ($affiliation['membership_status'] ?? ''), 'A non-in-charge cathedral dean must never exercise parish-charge authority.');
    }

    // ------------------------------------------------------------------
    // Visitor conversion boundary
    // ------------------------------------------------------------------

    public function testCurateRejectedOnVisitorPromote(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        $curateId = $this->createPlainCleric($dioceseId, $parishId);
        $target = $this->createTargetPerson($parishId, 'visitor');
        $this->injectRealAuth($curateId);

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('visitors/promote/' . $target['personId'], [
                'mode' => 'existing',
            ]);

        $affiliation = $this->db->table('parish_affiliation')
            ->where('person_id', $target['personId'])
            ->where('parish_id', $parishId)
            ->get()->getRowArray();
        self::assertSame('visitor', (string) ($affiliation['membership_status'] ?? ''), 'Visitor promotion is a canonical register act — curates must be rejected.');
        self::assertTrue($response->isRedirect() || $response->response()->getStatusCode() >= 400);
    }

    public function testCurateRetainsPastoralVisitorCareRoutes(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        $curateId = $this->createPlainCleric($dioceseId, $parishId);
        $target = $this->createTargetPerson($parishId, 'visitor');
        $this->injectRealAuth($curateId);

        // promote-attender is pastoral visitor care (visitor ⇄ attender),
        // NOT a canonical register transition — it stays under visitor.edit,
        // which the clergy matrix legitimately carries.
        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('visitors/promote-attender/' . $target['personId']);

        $affiliation = $this->db->table('parish_affiliation')
            ->where('person_id', $target['personId'])
            ->where('parish_id', $parishId)
            ->get()->getRowArray();
        self::assertSame('regular_attender', (string) ($affiliation['membership_status'] ?? ''), 'Pastoral visitor care must remain available to clergy: ' . $response->response()->getStatusCode());
    }

    public function testMultiParishClericCanSwitchParishesAndUpdateRegister(): void
    {
        [$dioceseId, $parishA] = $this->seedHierarchy();
        $parishB = $this->insertRow('parish', [
            'diocese_id' => $dioceseId,
            'name' => 'St. Mark Secondary',
            'congregation_type' => 'parish',
        ]);

        // Cleric has home parish A (so BaseTenantModel::currentParishId() resolves to A)
        // and holds live parish.register.edit offices in both A and B.
        [$clericId] = $this->createOfficeCleric($dioceseId, $parishA, ['parish.register.edit'], [], true);
        $positionB = $this->grantAdditionalParishOffice($clericId, $parishB, ['parish.register.edit']);

        $targetA = $this->createTargetPerson($parishA, 'member');
        $targetB = $this->createTargetPerson($parishB, 'member');
        $this->injectRealAuth($clericId);

        // Switch operational context to Parish B via the context controller.
        $switchResponse = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('context/set-operational-parish', [
                'parish_id' => (string) $parishB,
                'return_to' => '/people',
            ]);
        $switchResponse->assertRedirectTo('/people');
        self::assertSame($parishB, (int) session()->get('operational_parish_id'));

        // Transition Parish B member to inactive while home/BaseTenantModel parish is still A.
        $responseB = $this->withSession(['operational_parish_id' => $parishB])
            ->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/transition-status/' . $targetB['profileId'], [
                'membership_status' => 'inactive',
                'status_reason' => 'Inactive in secondary parish',
            ]);

        self::assertSame(200, $responseB->response()->getStatusCode(), 'Switched-parish register update must succeed: ' . $responseB->response()->getBody());

        $affiliationB = $this->db->table('parish_affiliation')
            ->where('person_id', $targetB['personId'])
            ->where('parish_id', $parishB)
            ->get()->getRowArray();
        self::assertSame('inactive', (string) ($affiliationB['membership_status'] ?? ''));

        $historyB = $this->db->table('person_status_history')
            ->where('person_id', $targetB['personId'])
            ->where('parish_id', $parishB)
            ->get()->getRowArray();
        self::assertNotNull($historyB);
        self::assertSame('member', (string) ($historyB['from_status'] ?? ''));
        self::assertSame('inactive', (string) ($historyB['to_status'] ?? ''));

        $auditB = $this->db->table('audit_log')
            ->where('action', 'people.membership_status.transition')
            ->where('entity_id', $targetB['personId'])
            ->get()->getRowArray();
        self::assertNotNull($auditB);
        self::assertSame($parishB, (int) ($auditB['parish_id'] ?? 0));
        $newValues = (string) ($auditB['new_values'] ?? '');
        self::assertStringContainsString('office', $newValues);
        self::assertStringContainsString((string) $positionB, $newValues);

        // Parish A target must be unreachable (404) while operational context is Parish B.
        $responseA = $this->withSession(['operational_parish_id' => $parishB])
            ->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/transition-status/' . $targetA['profileId'], [
                'membership_status' => 'inactive',
            ]);

        self::assertSame(404, $responseA->response()->getStatusCode());

        $affiliationA = $this->db->table('parish_affiliation')
            ->where('person_id', $targetA['personId'])
            ->where('parish_id', $parishA)
            ->get()->getRowArray();
        self::assertSame('member', (string) ($affiliationA['membership_status'] ?? ''));
    }

    public function testMultiParishClericVisitorPromoteRevertAndAttenderTransitionsInSecondaryParish(): void
    {
        [$dioceseId, $parishA] = $this->seedHierarchy();
        $parishB = $this->insertRow('parish', [
            'diocese_id' => $dioceseId,
            'name' => 'St. Mark Visitor Parish',
            'congregation_type' => 'parish',
        ]);

        [$clericId] = $this->createOfficeCleric($dioceseId, $parishA, ['parish.register.edit'], [], true);
        $this->grantAdditionalParishOffice($clericId, $parishB, ['parish.register.edit']);

        $visitorB = $this->createTargetPerson($parishB, 'visitor');
        $this->injectRealAuth($clericId);

        // 1. Promote to regular_attender in secondary parish.
        $attenderResponse = $this->withSession(['operational_parish_id' => $parishB])
            ->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('visitors/promote-attender/' . $visitorB['personId']);
        self::assertTrue($attenderResponse->isRedirect());

        $row = $this->db->table('parish_affiliation')
            ->where('person_id', $visitorB['personId'])
            ->where('parish_id', $parishB)
            ->get()->getRowArray();
        self::assertSame('regular_attender', (string) ($row['membership_status'] ?? ''));

        // 2. Demote back to visitor in secondary parish.
        $demoteResponse = $this->withSession(['operational_parish_id' => $parishB])
            ->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('visitors/demote/' . $visitorB['personId']);
        self::assertTrue($demoteResponse->isRedirect());

        $row = $this->db->table('parish_affiliation')
            ->where('person_id', $visitorB['personId'])
            ->where('parish_id', $parishB)
            ->get()->getRowArray();
        self::assertSame('visitor', (string) ($row['membership_status'] ?? ''));

        // 3. Promote visitor to member in secondary parish.
        $promoteResponse = $this->withSession(['operational_parish_id' => $parishB])
            ->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('visitors/promote/' . $visitorB['personId'], [
                'mode' => 'mark_member',
            ]);
        self::assertTrue($promoteResponse->isRedirect());

        $row = $this->db->table('parish_affiliation')
            ->where('person_id', $visitorB['personId'])
            ->where('parish_id', $parishB)
            ->get()->getRowArray();
        self::assertSame('member', (string) ($row['membership_status'] ?? ''));
        self::assertNotNull($row['converted_to_member_at'] ?? null);

        $promoteAudit = $this->db->table('audit_log')
            ->where('action', 'visitor.promote_member')
            ->where('entity_id', $visitorB['personId'])
            ->get()->getRowArray();
        self::assertNotNull($promoteAudit);
        self::assertSame($parishB, (int) ($promoteAudit['parish_id'] ?? 0));

        // 4. Revert visitor conversion in secondary parish.
        $revertResponse = $this->withSession(['operational_parish_id' => $parishB])
            ->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('visitors/revert-conversion/' . $visitorB['personId']);
        $revertResponse->assertRedirectTo('/visitors/view/' . $visitorB['personId']);
        self::assertSame(lang('Visitors.conversionRevertSuccess'), session()->getFlashdata('success'));

        $row = $this->db->table('parish_affiliation')
            ->where('person_id', $visitorB['personId'])
            ->where('parish_id', $parishB)
            ->get()->getRowArray();
        self::assertSame('visitor', (string) ($row['membership_status'] ?? ''));
        self::assertNull($row['converted_to_member_at'] ?? null);

        $revertAudit = $this->db->table('audit_log')
            ->where('action', 'visitor.revert_conversion')
            ->where('entity_id', $visitorB['personId'])
            ->get()->getRowArray();
        self::assertNotNull($revertAudit);
        self::assertSame($parishB, (int) ($revertAudit['parish_id'] ?? 0));
    }

    public function testTransitionStatusAndVisitorPromoteBothStopPendingOutreachAndRetainConversionRecord(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        [$clericId] = $this->createOfficeCleric($dioceseId, $parishId, ['parish.register.edit']);
        $this->injectRealAuth($clericId);

        $attenderTarget = $this->createTargetPerson($parishId, 'regular_attender');
        $visitorTarget  = $this->createTargetPerson($parishId, 'visitor');

        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        $now      = date('Y-m-d H:i:s');

        $this->db->table('followup_log')->insert([
            'person_id'      => $attenderTarget['personId'],
            'parish_id'      => $parishId,
            'action_id'      => null,
            'status'         => 'pending',
            'notes'          => 'Family asked us to call after their move.',
            'scheduled_date' => $tomorrow,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
        $attenderLogId = (int) $this->db->insertID();

        $this->db->table('call_task')->insert([
            'parish_id'      => $parishId,
            'person_id'      => $attenderTarget['personId'],
            'log_id'         => $attenderLogId,
            'task_type'      => 'call',
            'status'         => 'pending',
            'scheduled_date' => $tomorrow,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
        $attenderTaskId = (int) $this->db->insertID();

        $this->db->table('followup_log')->insert([
            'person_id'      => $visitorTarget['personId'],
            'parish_id'      => $parishId,
            'action_id'      => null,
            'status'         => 'pending',
            'scheduled_date' => $tomorrow,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
        $visitorLogId = (int) $this->db->insertID();

        $this->db->table('call_task')->insert([
            'parish_id'      => $parishId,
            'person_id'      => $visitorTarget['personId'],
            'log_id'         => $visitorLogId,
            'task_type'      => 'call',
            'status'         => 'pending',
            'scheduled_date' => $tomorrow,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
        $visitorTaskId = (int) $this->db->insertID();

        // 1. Admit regular attender through Change Status modal endpoint.
        $transitionResponse = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/transition-status/' . $attenderTarget['profileId'], [
                'membership_status' => 'member',
                'status_reason'     => 'Received by confirmation',
            ]);
        self::assertSame(200, $transitionResponse->response()->getStatusCode(), 'transitionStatus must succeed: ' . $transitionResponse->response()->getBody());

        // 2. Admit visitor through VisitorLifecycle::promote endpoint.
        $promoteResponse = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('visitors/promote/' . $visitorTarget['personId'], [
                'mode' => 'mark_member',
            ]);
        self::assertTrue($promoteResponse->isRedirect());

        foreach ([$attenderTarget['personId'], $visitorTarget['personId']] as $personId) {
            $affiliation = $this->db->table('parish_affiliation')
                ->where('person_id', $personId)
                ->where('parish_id', $parishId)
                ->get()
                ->getRowArray();

            self::assertSame('member', (string) ($affiliation['membership_status'] ?? ''));
            self::assertSame(1, (int) ($affiliation['followed_up'] ?? 0));
            self::assertNotNull($affiliation['converted_to_member_at'] ?? null);
            self::assertSame($clericId, (int) ($affiliation['converted_by_user_id'] ?? 0));
        }

        $attenderLog = $this->db->table('followup_log')->where('id', $attenderLogId)->get()->getRowArray();
        self::assertSame('skipped', (string) ($attenderLog['status'] ?? ''));
        self::assertSame('Family asked us to call after their move.', (string) ($attenderLog['notes'] ?? ''));
        $attenderTask = $this->db->table('call_task')->where('id', $attenderTaskId)->get()->getRowArray();
        self::assertSame('cancelled', (string) ($attenderTask['status'] ?? ''));

        $visitorLog = $this->db->table('followup_log')->where('id', $visitorLogId)->get()->getRowArray();
        self::assertSame('skipped', (string) ($visitorLog['status'] ?? ''));
        $visitorTask = $this->db->table('call_task')->where('id', $visitorTaskId)->get()->getRowArray();
        self::assertSame('cancelled', (string) ($visitorTask['status'] ?? ''));

        $attenderHistory = $this->db->table('person_status_history')
            ->where('person_id', $attenderTarget['personId'])
            ->where('parish_id', $parishId)
            ->get()
            ->getRowArray();
        self::assertNotNull($attenderHistory);
        self::assertSame('Received by confirmation', (string) ($attenderHistory['reason'] ?? ''));

        $dueTomorrow = model(\App\Models\FollowupLogModel::class)
            ->getPendingDueForParish($parishId, date('Y-m-d', strtotime('+2 days')));
        self::assertSame([], $dueTomorrow, 'Neither admitted person may remain eligible for daily follow-up dispatch.');

        $convertedRows = (new \App\Services\VisitorDirectoryService())
            ->paginateForParish($parishId, ['lifecycle' => 'converted'], 20, 1)['rows'];
        $convertedIds = array_map(static fn (array $r): int => (int) ($r['person_id'] ?? 0), $convertedRows);
        self::assertContains($attenderTarget['personId'], $convertedIds);
        self::assertContains($visitorTarget['personId'], $convertedIds);
    }

    // ------------------------------------------------------------------
    // Finance oversight boundary
    // ------------------------------------------------------------------

    public function testLayFinanceAccessDoesNotFollowClergyAppointmentIntoAnotherParish(): void
    {
        [$dioceseId, $parishA] = $this->seedHierarchy();
        $parishB = $this->insertRow('parish', [
            'diocese_id' => $dioceseId,
            'name' => 'St. Mark Appointed Cure',
            'congregation_type' => 'parish',
        ]);

        [$clericId] = $this->createOfficeCleric($dioceseId, $parishB, []);
        $userPerson = $this->db->table('user_person')
            ->select('person_id')
            ->where('user_id', $clericId)
            ->orderBy('is_primary', 'DESC')
            ->get()
            ->getRowArray();
        $personId = (int) ($userPerson['person_id'] ?? 0);
        $this->db->table('profile')->where('user_id', $clericId)->update(['parish_id' => $parishA]);
        $this->insertRow('parish_affiliation', [
            'person_id' => $personId,
            'parish_id' => $parishA,
            'linked_user_id' => $clericId,
            'membership_status' => 'member',
            'is_primary' => 1,
            'start_date' => date('Y-m-d', strtotime('-1 year')),
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->insertRow('auth_groups_users', [
            'user_id' => $clericId,
            'group' => 'finance',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->seedBudgetableChartAccounts($parishA);
        $this->injectRealAuth($clericId);

        $probe = new class () extends \App\Controllers\BaseController {
            public function operationalId(): ?int
            {
                return $this->getOperationalParishId();
            }
        };
        $probe->initController(Services::request(), Services::response(), Services::logger());
        self::assertSame($parishB, $probe->operationalId(), 'Fixture must reproduce the appointed-parish operational default.');

        $this->get('/')->assertRedirectTo('/parish/worship');

        $appointedParishResponse = $this->get('budgets');
        self::assertTrue(
            $appointedParishResponse->isRedirect() || $appointedParishResponse->response()->getStatusCode() >= 400,
            'A lay finance role in the home parish must not expand into an appointed clergy parish without a scoped oversight grant.'
        );

        $financeDashboardResponse = $this->get('parish/finance');
        self::assertTrue(
            $financeDashboardResponse->isRedirect() || $financeDashboardResponse->response()->getStatusCode() >= 400,
            'The finance dashboard must not expose the appointed parish through a home-parish finance role.'
        );

        $targetPersonId = $this->insertRow('person', ['first_name' => 'Finance', 'last_name' => 'Boundary']);
        $targetProfileId = $this->insertRow('profile', [
            'user_id' => null,
            'person_id' => $targetPersonId,
            'parish_id' => $parishB,
            'first_name' => 'Finance',
            'last_name' => 'Boundary',
        ]);
        $this->insertRow('parish_affiliation', [
            'person_id' => $targetPersonId,
            'parish_id' => $parishB,
            'linked_user_id' => null,
            'membership_status' => 'member',
            'start_date' => date('Y-m-d', strtotime('-6 months')),
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $profileResponse = $this->get('people/view/' . $targetProfileId);
        self::assertSame(200, $profileResponse->response()->getStatusCode(), 'The clergy office must still permit pastoral profile access: ' . $profileResponse->response()->getBody());
        $profileBody = (string) $profileResponse->response()->getBody();
        self::assertStringNotContainsString('id="addDonationBtn"', $profileBody, 'Home-parish donation controls must not render in the appointed parish.');
        self::assertStringNotContainsString('id="donationModal"', $profileBody, 'The donation modal must not render without usable scoped funds.');
        self::assertStringNotContainsString('id="addPledgeBtn"', $profileBody, 'Home-parish pledge controls must not render in the appointed parish.');

        $accounts = $this->seedBudgetableChartAccounts($parishB);
        $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('budgets/save', [
                'fiscal_year' => (string) ((int) date('Y') + 1),
                'budget_amounts' => [
                    (string) $accounts['income'] => '1500.00',
                ],
            ]);
        self::assertSame(
            0,
            $this->db->table('parish_budget')->where('parish_id', $parishB)->countAllResults(),
            'The appointed clergy parish must not inherit bookkeeper writes from the home-parish finance role.'
        );

        $homeParishResponse = $this->withSession(['operational_parish_id' => $parishA])->get('budgets');
        self::assertSame(
            200,
            $homeParishResponse->response()->getStatusCode(),
            'The same finance officer must retain ordinary access in their home parish: ' . $homeParishResponse->response()->getBody()
        );
    }

    public function testBudgetFixtureExposesSystemScopedBudgetableAccountsToParish(): void
    {
        [, $parishId] = $this->seedHierarchy();
        $accounts = $this->seedBudgetableChartAccounts($parishId);

        $lines = model('ParishBudgetModel')->getBudgetLinesWithActuals($parishId, (int) date('Y'));
        $typesByAccount = [];
        foreach ($lines as $line) {
            $typesByAccount[(int) ($line['chart_account_id'] ?? 0)] = (string) ($line['account_type'] ?? '');
        }

        self::assertSame('income', $typesByAccount[$accounts['income']] ?? null, 'The income fixture must be active, budgetable, and visible to the parish.');
        self::assertSame('expense', $typesByAccount[$accounts['expense']] ?? null, 'The expense fixture must be active, budgetable, and visible to the parish.');
    }

    public function testOfficeClericReachesBudgetReadSurfacesThroughOversightGrant(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        [$clericId] = $this->createOfficeCleric($dioceseId, $parishId, ['budget.view']);
        $accounts = $this->seedBudgetableChartAccounts($parishId);
        $year = (int) date('Y');
        $now = date('Y-m-d H:i:s');
        $this->insertRow('parish_budget', [
            'parish_id' => $parishId,
            'chart_account_id' => $accounts['income'],
            'fiscal_year' => $year,
            'budget_amount' => 12500.00,
            'created_by' => $clericId,
            'updated_by' => $clericId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->insertRow('parish_budget', [
            'parish_id' => $parishId,
            'chart_account_id' => $accounts['expense'],
            'fiscal_year' => $year,
            'budget_amount' => 8300.00,
            'created_by' => $clericId,
            'updated_by' => $clericId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $accountRows = $this->db->table('chart_of_accounts')
            ->whereIn('id', array_values($accounts))
            ->get()
            ->getResultArray();
        $accountNames = array_column($accountRows, 'name');
        $accountCodes = array_column($accountRows, 'code');
        $this->injectRealAuth($clericId);

        $response = $this->get('budgets');

        self::assertSame(200, $response->response()->getStatusCode(), 'Clergy-in-charge must reach the budget read surface through budget.view: ' . $response->response()->getBody());
        $body = (string) $response->response()->getBody();
        foreach ($accountNames as $name) {
            self::assertStringContainsString($name, $body);
        }
        self::assertStringContainsString('budgets/export-csv', $body);
        self::assertStringContainsString('budgets/export-pdf', $body);
        self::assertStringNotContainsString('name="budget_amounts[', $body, 'Oversight readers must not see editable budget amount inputs.');
        self::assertStringNotContainsString('cloneBudgetModal', $body, 'Oversight readers must not see the clone-budget modal.');
        self::assertStringNotContainsString(lang('Treasurer.saveBudget'), $body, 'Oversight readers must not see save controls.');

        $csvResponse = $this->get('budgets/export-csv');
        self::assertSame(200, $csvResponse->response()->getStatusCode());
        self::assertStringContainsString('text/csv', (string) $csvResponse->response()->header('Content-Type'));
        $csv = (string) $csvResponse->response()->getBody();
        foreach ($accountNames as $name) {
            self::assertStringContainsString($name, $csv);
        }
        foreach ($accountCodes as $code) {
            self::assertStringContainsString($code, $csv);
        }

        $pdfResponse = $this->get('budgets/export-pdf');
        self::assertSame(200, $pdfResponse->response()->getStatusCode());
        self::assertStringContainsString('application/pdf', (string) $pdfResponse->response()->header('Content-Type'));
        self::assertStringStartsWith('%PDF', (string) $pdfResponse->response()->getBody());
    }

    public function testOfficeClericCannotSaveOrCloneBudgetsThroughOversightGrant(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        [$clericId] = $this->createOfficeCleric($dioceseId, $parishId, ['budget.view']);
        $accounts = $this->seedBudgetableChartAccounts($parishId);
        $year = (int) date('Y');
        $this->injectRealAuth($clericId);

        $readResponse = $this->get('budgets');
        self::assertSame(200, $readResponse->response()->getStatusCode(), 'The office cleric must pass the read gate before write denial is asserted.');

        $saveResponse = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('budgets/save', [
                'fiscal_year' => (string) $year,
                'budget_amounts' => [
                    (string) $accounts['income'] => '1500.00',
                    (string) $accounts['expense'] => '900.00',
                ],
            ]);

        self::assertTrue(
            $saveResponse->isRedirect() || $saveResponse->response()->getStatusCode() >= 400,
            'budget.view oversight must never satisfy the finance.manage write gate.'
        );
        self::assertSame(0, $this->db->table('parish_budget')->countAllResults());

        $cloneResponse = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('budgets/clone', [
                'source_year' => (string) ($year - 1),
                'target_year' => (string) $year,
                'source_basis' => 'budget',
                'adjustment_percent' => '3.0',
            ]);

        self::assertTrue(
            $cloneResponse->isRedirect() || $cloneResponse->response()->getStatusCode() >= 400,
            'budget.view oversight must never satisfy the finance.manage clone gate.'
        );
        self::assertSame(0, $this->db->table('parish_budget')->countAllResults());
        self::assertSame(0, $this->db->table('audit_log')->where('action', 'budget.save')->countAllResults());
        self::assertSame(0, $this->db->table('audit_log')->where('action', 'budget.cloned')->countAllResults());
    }

    public function testCurateWithoutBudgetOversightRejectedFromBudgets(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        $curateId = $this->createPlainCleric($dioceseId, $parishId);
        $this->injectRealAuth($curateId);

        foreach (['budgets', 'budgets/export-csv', 'budgets/export-pdf'] as $path) {
            $response = $this->get($path);
            self::assertTrue(
                $response->isRedirect() || $response->response()->getStatusCode() >= 400,
                'A curate without an in-charge budget.view office grant must be rejected from ' . $path . '.'
            );
        }
    }

    public function testCurateRejectedFromFinanceReportsDespiteLegacyReportView(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        $curateId = $this->createPlainCleric($dioceseId, $parishId);
        $this->injectRealAuth($curateId);

        $response = $this->get('reports');

        self::assertTrue(
            $response->isRedirect() || $response->response()->getStatusCode() >= 400,
            'Non-incumbent clergy must be rejected from finance /reports even though the clergy matrix carries legacy report.view.'
        );
    }

    public function testOfficeClericReachesFundsIndexThroughOversightGrant(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        [$clericId] = $this->createOfficeCleric($dioceseId, $parishId, ['fund.view']);
        $this->ensureFinanceTables();
        $fundId = $this->insertRow('fund', [
            'parish_id' => $parishId,
            'name' => 'Operating Fund',
            'fund_type' => 'operating',
            'is_active' => 1,
            'is_locked' => 0,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->injectRealAuth($clericId);

        $response = $this->get('funds');

        self::assertSame(200, $response->response()->getStatusCode(), 'Clergy-in-charge must reach the aggregate fund index through the oversight grant: ' . $response->response()->getStatusCode());
        $body = (string) $response->response()->getBody();
        self::assertStringContainsString('Operating Fund', $body);
        self::assertStringNotContainsString('funds/' . $fundId, $body, 'Oversight readers without finance.view must not see dead donor-ledger links.');

        // A parish admin with finance.view still receives the donor-ledger link.
        $adminId = $this->createParishAdmin($parishId);
        $this->injectRealAuth($adminId);
        $adminResponse = $this->get('funds');
        self::assertSame(200, $adminResponse->response()->getStatusCode());
        self::assertStringContainsString('funds/' . $fundId, (string) $adminResponse->response()->getBody());
    }

    public function testFundDrilldownStaysClosedToFundViewOnlyHolders(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        [$clericId] = $this->createOfficeCleric($dioceseId, $parishId, ['fund.view']);
        $this->ensureFinanceTables();
        $fundId = $this->insertRow('fund', [
            'parish_id' => $parishId,
            'name' => 'Operating Fund',
            'fund_type' => 'operating',
            'is_active' => 1,
            'is_locked' => 0,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->injectRealAuth($clericId);

        $response = $this->get('funds/' . $fundId);

        self::assertTrue(
            $response->isRedirect() || $response->response()->getStatusCode() >= 400,
            'The donor-level drilldown exposes individual donor names and decrypted amounts — it must stay strictly finance.view.'
        );
    }

    public function testOfficeClericWithoutFundGrantRejectedFromFundsIndex(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        // Register/sacrament-only incumbent: no finance oversight grants.
        [$clericId] = $this->createOfficeCleric($dioceseId, $parishId, ['parish.register.edit']);
        $this->injectRealAuth($clericId);

        $response = $this->get('funds');

        self::assertTrue(
            $response->isRedirect() || $response->response()->getStatusCode() >= 400,
            'Fund oversight requires its own grant — register authority alone must not open finance surfaces.'
        );
    }

    public function testSecretaryDashboardHidesFinanceExportWithoutFinanceOversightAndShowsWithOversight(): void
    {
        [, $parishId] = $this->seedHierarchy();

        $userId = $this->insertRow('users', ['username' => 'vsec.' . uniqid(), 'active' => 1]);
        $this->insertRow('auth_identities', ['user_id' => $userId, 'type' => 'email_password', 'secret' => 'vsec.' . uniqid() . '@example.org']);
        $this->insertRow('profile', ['user_id' => $userId, 'parish_id' => $parishId, 'first_name' => 'Vestry', 'last_name' => 'Secretary']);
        $this->insertRow('auth_groups_users', ['user_id' => $userId, 'group' => 'vestry_secretary', 'created_at' => date('Y-m-d H:i:s')]);
        $this->injectRealAuth($userId);

        $dashboardResponse = $this->get('parish/secretary');
        self::assertSame(200, $dashboardResponse->response()->getStatusCode());
        self::assertStringNotContainsString(
            'reports/export',
            (string) $dashboardResponse->response()->getBody(),
            'Standard vestry secretary without finance oversight must not see a dead reports/export link.'
        );

        $exportResponse = $this->get('reports/export');
        self::assertTrue(
            $exportResponse->isRedirect() || $exportResponse->response()->getStatusCode() >= 400,
            'Standard vestry secretary must remain blocked from reports/export.'
        );

        // Granting the finance group enables effective finance oversight in that parish.
        $this->insertRow('auth_groups_users', ['user_id' => $userId, 'group' => 'finance', 'created_at' => date('Y-m-d H:i:s')]);
        $this->injectRealAuth($userId);

        $oversightDashboard = $this->get('parish/secretary');
        self::assertSame(200, $oversightDashboard->response()->getStatusCode());
        self::assertStringContainsString(
            'reports/export',
            (string) $oversightDashboard->response()->getBody(),
            'Secretary with effective finance oversight should see the reports/export action.'
        );
    }

    public function testSwitchedParishClericWithViewOnlyAuthorityIsBlockedFromPeopleExport(): void
    {
        [$dioceseId, $parishA] = $this->seedHierarchy();
        $parishB = $this->insertRow('parish', [
            'diocese_id' => $dioceseId,
            'name' => 'St. Mark View-Only Cathedral',
            'congregation_type' => 'cathedral',
        ]);

        // Cleric has full manage authority in home Parish A, and view-only
        // authority (non-in-charge cathedral_dean) in Parish B.
        [$clericId] = $this->createOfficeCleric($dioceseId, $parishA, ['pastoral.parish.manage'], [], true);

        $userPerson = $this->db->table('user_person')
            ->select('person_id')
            ->where('user_id', $clericId)
            ->orderBy('is_primary', 'DESC')
            ->get()
            ->getRowArray();
        $clericPersonId = (int) ($userPerson['person_id'] ?? 0);

        $viewPositionB = $this->insertRow('leadership_position', [
            'user_id'                     => $clericId,
            'person_id'                   => $clericPersonId,
            'scope_type'                  => 'parish',
            'parish_id'                   => $parishB,
            'role_code'                   => 'cathedral_dean',
            'title'                       => 'Cathedral Dean',
            'role_category'               => 'clergy',
            'pastoral_in_charge'          => 0,
            'active'                      => 1,
            'started_at'                  => date('Y-m-d', strtotime('-1 month')),
            'ended_at'                    => null,
            'approved_by_user_id'         => 999,
            'approved_at'                 => date('Y-m-d H:i:s'),
            'approval_evidence_reference' => 'ev-' . uniqid(),
        ]);
        $this->insertRow('clergy_access_grant', [
            'user_id'            => $clericId,
            'permission'         => 'pastoral.parish.view',
            'grant_type'         => 'office',
            'scope_type'         => 'parish',
            'scope_id'           => $parishB,
            'source_position_id' => $viewPositionB,
            'granted_by_user_id' => 999,
            'starts_at'          => date('Y-m-d H:i:s', strtotime('-1 month')),
            'ends_at'            => null,
            'revoked_at'         => null,
            'created_at'         => date('Y-m-d H:i:s'),
        ]);

        $targetB = $this->createTargetPerson($parishB, 'member');
        $this->injectRealAuth($clericId);

        // Switch operational parish to Parish B.
        $switchResponse = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('context/set-operational-parish', [
                'parish_id' => (string) $parishB,
                'return_to' => '/people',
            ]);
        $switchResponse->assertRedirectTo('/people');
        self::assertSame($parishB, (int) session()->get('operational_parish_id'));

        // Export in Parish B must be blocked (view-only authority there).
        $blockedExport = $this->withSession(['operational_parish_id' => $parishB])
            ->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/export', [
                'user_ids' => [(string) $targetB['userId']],
            ]);
        self::assertTrue($blockedExport->isRedirect() || $blockedExport->response()->getStatusCode() >= 400);
        $blockedBody = (string) $blockedExport->response()->getBody();
        self::assertStringNotContainsString('First Name', $blockedBody);
        self::assertStringNotContainsString('Target', $blockedBody);

        $deniedAudit = $this->db->table('audit_log')
            ->where('action', 'clergy.scope.denied')
            ->orderBy('id', 'DESC')
            ->get()
            ->getRowArray();
        self::assertNotNull($deniedAudit);
        self::assertSame($parishB, (int) ($deniedAudit['parish_id'] ?? 0));

        // Granting in-charge manage authority in Parish B allows export there.
        $this->grantAdditionalParishOffice($clericId, $parishB, ['pastoral.parish.manage']);
        $this->injectRealAuth($clericId);

        $allowedExport = $this->withSession(['operational_parish_id' => $parishB])
            ->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/export', [
                'user_ids' => [(string) $targetB['userId']],
            ]);
        self::assertSame(200, $allowedExport->response()->getStatusCode(), 'Export must succeed once Parish B has manage authority.');
        $csv = (string) $allowedExport->response()->getBody();
        self::assertStringContainsString('First Name', $csv);
        self::assertStringContainsString('Target,Person', $csv);
    }

    public function testParticipantUpdateAndDeleteEnforceSacramentSubjectHierarchyGuard(): void
    {
        $this->ensureSacramentalParticipantTable();
        [$dioceseId, $parishId] = $this->seedHierarchy();
        [$clericId] = $this->createOfficeCleric($dioceseId, $parishId, ['parish.sacrament.edit']);

        // Higher-ranked subject: dioceseadmin linked to a person in this parish.
        $highPersonId = $this->insertRow('person', ['first_name' => 'High', 'last_name' => 'Subject']);
        $highUserId = $this->createDioceseAdmin();
        $this->insertRow('user_person', ['user_id' => $highUserId, 'person_id' => $highPersonId, 'is_primary' => 1]);
        $this->db->table('profile')->where('user_id', $highUserId)->update([
            'person_id' => $highPersonId,
            'parish_id' => $parishId,
        ]);
        $this->db->table('parish_affiliation')->insert([
            'person_id' => $highPersonId,
            'parish_id' => $parishId,
            'linked_user_id' => $highUserId,
            'membership_status' => 'member',
            'start_date' => date('Y-m-d', strtotime('-1 month')),
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        // Lower-ranked lay participant and lay subject.
        $lowParticipant = $this->createTargetPerson($parishId, 'member');
        $lowSubject = $this->createTargetPerson($parishId, 'member');

        $highRecordId = $this->insertRow('sacramental_record', [
            'parish_id' => $parishId,
            'person_id' => $highPersonId,
            'sacrament_type' => 'baptism',
            'sacrament_date' => '2026-01-11',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $guardedParticipantId = $this->insertRow('sacramental_participant', [
            'sacramental_record_id' => $highRecordId,
            'person_id' => $lowParticipant['personId'],
            'participant_role' => 'sponsor',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $lowRecordId = $this->insertRow('sacramental_record', [
            'parish_id' => $parishId,
            'person_id' => $lowSubject['personId'],
            'sacrament_type' => 'baptism',
            'sacrament_date' => '2026-01-12',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $allowedParticipantId = $this->insertRow('sacramental_participant', [
            'sacramental_record_id' => $lowRecordId,
            'person_id' => $lowParticipant['personId'],
            'participant_role' => 'sponsor',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->injectRealAuth($clericId);

        // Updating a lower-ranked participant on a higher-ranked subject's record must be blocked.
        $blockedUpdate = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/sacrament/participant/' . $guardedParticipantId . '/update', [
                'participant_role' => 'godparent',
            ]);
        self::assertSame(403, $blockedUpdate->response()->getStatusCode());
        self::assertStringContainsString('TARGET_OUTRANKS_ACTOR', (string) $blockedUpdate->response()->getBody());

        $stillSponsor = $this->db->table('sacramental_participant')->where('id', $guardedParticipantId)->get()->getRowArray();
        self::assertSame('sponsor', (string) ($stillSponsor['participant_role'] ?? ''));

        // Deleting a lower-ranked participant on a higher-ranked subject's record must be blocked.
        $blockedDelete = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/sacrament/participant/' . $guardedParticipantId . '/delete');
        self::assertSame(403, $blockedDelete->response()->getStatusCode());
        self::assertStringContainsString('TARGET_OUTRANKS_ACTOR', (string) $blockedDelete->response()->getBody());

        $stillExists = $this->db->table('sacramental_participant')->where('id', $guardedParticipantId)->get()->getRowArray();
        self::assertNotNull($stillExists);

        // Updating and deleting a participant on a lower-ranked subject's record succeeds.
        $allowedUpdate = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/sacrament/participant/' . $allowedParticipantId . '/update', [
                'participant_role' => 'witness',
            ]);
        self::assertSame(200, $allowedUpdate->response()->getStatusCode());

        $updatedRow = $this->db->table('sacramental_participant')->where('id', $allowedParticipantId)->get()->getRowArray();
        self::assertSame('witness', (string) ($updatedRow['participant_role'] ?? ''));

        $allowedDelete = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/sacrament/participant/' . $allowedParticipantId . '/delete');
        self::assertSame(200, $allowedDelete->response()->getStatusCode());

        $deletedRow = $this->db->table('sacramental_participant')->where('id', $allowedParticipantId)->get()->getRowArray();
        self::assertNull($deletedRow);
    }

    public function testSacramentOfficiantAndParticipantRejectOutOfParishPersonsAndAllowInParishPersons(): void
    {
        $this->ensureSacramentalParticipantTable();
        [$dioceseId, $parishA] = $this->seedHierarchy();
        $parishB = $this->insertRow('parish', [
            'diocese_id' => $dioceseId,
            'name' => 'St. Mark Other Parish',
            'congregation_type' => 'parish',
        ]);

        // Cleric has office in Parish A (no parish_affiliation in Parish A).
        [$clericId] = $this->createOfficeCleric($dioceseId, $parishA, ['parish.sacrament.edit']);
        $clericPersonId = (int) ($this->db->table('user_person')
            ->select('person_id')
            ->where('user_id', $clericId)
            ->orderBy('is_primary', 'DESC')
            ->get()
            ->getRowArray()['person_id'] ?? 0);

        $subjectA = $this->createTargetPerson($parishA, 'member');
        $inParishA = $this->createTargetPerson($parishA, 'member');
        $outsiderB = $this->createTargetPerson($parishB, 'member');
        $this->db->table('person')->where('id', $outsiderB['personId'])->update([
            'first_name' => 'Secret',
            'last_name' => 'Outsider',
        ]);

        $this->injectRealAuth($clericId);

        // 1. Out-of-parish officiant on addSacrament is rejected with 422 PERSON_OUT_OF_SCOPE.
        $badAdd = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/sacrament/' . $subjectA['profileId'], [
                'sacrament_type' => 'baptism',
                'sacrament_date' => '2026-01-11',
                'officiant_person_id' => (string) $outsiderB['personId'],
            ]);
        self::assertSame(422, $badAdd->response()->getStatusCode());
        $badAddJson = json_decode((string) $badAdd->response()->getBody(), true);
        self::assertSame('PERSON_OUT_OF_SCOPE', $badAddJson['error']['code'] ?? null);
        self::assertArrayHasKey('officiant_person_id', $badAddJson['errors'] ?? []);
        self::assertSame(0, $this->db->table('sacramental_record')->where('person_id', $subjectA['personId'])->countAllResults());

        // 2. In-parish officiant on addSacrament succeeds.
        $goodAdd = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/sacrament/' . $subjectA['profileId'], [
                'sacrament_type' => 'baptism',
                'sacrament_date' => '2026-01-11',
                'officiant_person_id' => (string) $inParishA['personId'],
            ]);
        self::assertSame(200, $goodAdd->response()->getStatusCode());

        $record = $this->db->table('sacramental_record')
            ->where('person_id', $subjectA['personId'])
            ->where('parish_id', $parishA)
            ->get()
            ->getRowArray();
        self::assertNotNull($record);
        $recordId = (int) $record['id'];

        // 3. Out-of-parish officiant on updateSacrament is rejected and leaves officiant unchanged.
        $badUpdate = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/sacrament/' . $recordId . '/update', [
                'sacrament_type' => 'baptism',
                'sacrament_date' => '2026-01-11',
                'officiant_person_id' => (string) $outsiderB['personId'],
            ]);
        self::assertSame(422, $badUpdate->response()->getStatusCode());
        $badUpdateJson = json_decode((string) $badUpdate->response()->getBody(), true);
        self::assertSame('PERSON_OUT_OF_SCOPE', $badUpdateJson['error']['code'] ?? null);
        self::assertArrayHasKey('officiant_person_id', $badUpdateJson['errors'] ?? []);
        $unchanged = $this->db->table('sacramental_record')->where('id', $recordId)->get()->getRowArray();
        self::assertSame($inParishA['personId'], (int) ($unchanged['officiant_person_id'] ?? 0));

        // 4. Appointed parish cleric (leadership_position in Parish A without affiliation) is allowed as officiant.
        $goodUpdate = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/sacrament/' . $recordId . '/update', [
                'sacrament_type' => 'baptism',
                'sacrament_date' => '2026-01-11',
                'officiant_person_id' => (string) $clericPersonId,
            ]);
        self::assertSame(200, $goodUpdate->response()->getStatusCode());
        $updated = $this->db->table('sacramental_record')->where('id', $recordId)->get()->getRowArray();
        self::assertSame($clericPersonId, (int) ($updated['officiant_person_id'] ?? 0));

        // 5. Out-of-parish participant and nonexistent participant both return 422 PERSON_OUT_OF_SCOPE (no oracle).
        $badParticipant = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/sacrament/' . $recordId . '/participant', [
                'person_id' => (string) $outsiderB['personId'],
                'participant_role' => 'Sponsor',
            ]);
        self::assertSame(422, $badParticipant->response()->getStatusCode());
        $badParticipantJson = json_decode((string) $badParticipant->response()->getBody(), true);
        self::assertSame('PERSON_OUT_OF_SCOPE', $badParticipantJson['error']['code'] ?? null);
        self::assertArrayHasKey('person_id', $badParticipantJson['errors'] ?? []);

        $missingParticipant = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/sacrament/' . $recordId . '/participant', [
                'person_id' => '999999',
                'participant_role' => 'Sponsor',
            ]);
        self::assertSame(422, $missingParticipant->response()->getStatusCode());
        $missingParticipantJson = json_decode((string) $missingParticipant->response()->getBody(), true);
        self::assertSame('PERSON_OUT_OF_SCOPE', $missingParticipantJson['error']['code'] ?? null);
        self::assertArrayHasKey('person_id', $missingParticipantJson['errors'] ?? []);
        self::assertSame(0, $this->db->table('sacramental_participant')->where('sacramental_record_id', $recordId)->countAllResults());

        // 6. In-parish participant succeeds.
        $goodParticipant = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/sacrament/' . $recordId . '/participant', [
                'person_id' => (string) $inParishA['personId'],
                'participant_role' => 'Sponsor',
            ]);
        self::assertSame(200, $goodParticipant->response()->getStatusCode());
        self::assertSame(1, $this->db->table('sacramental_participant')->where('sacramental_record_id', $recordId)->countAllResults());
    }

    public function testTransitionStatusRouteIsCoveredByApiRateLimitFilter(): void
    {
        $filters = new \Config\Filters();
        $before = $filters->filters['apiRateLimit']['before'] ?? [];

        self::assertContains('people/transition-status/*', $before);
        self::assertContains('context/set-operational-parish', $before);

        [, $parishId] = $this->seedHierarchy();
        $adminId = $this->createParishAdmin($parishId);
        $this->injectRealAuth($adminId);

        $request = $this->createStub(\CodeIgniter\HTTP\IncomingRequest::class);
        $request->method('getMethod')->willReturn('POST');
        $request->method('getPath')->willReturn('people/transition-status/123');
        $request->method('getIPAddress')->willReturn('203.0.113.55');

        $rateLimitFilter = new \App\Filters\ApiRateLimitFilter();
        for ($attempt = 1; $attempt <= 30; $attempt++) {
            self::assertNull(
                $rateLimitFilter->before($request),
                "Attempt #{$attempt} should be within the 30/min transition-status rate limit."
            );
        }

        $throttled = $rateLimitFilter->before($request);
        self::assertInstanceOf(\CodeIgniter\HTTP\ResponseInterface::class, $throttled);
        self::assertSame(429, $throttled->getStatusCode());
        self::assertStringContainsString('RATE_LIMITED', (string) $throttled->getBody());
    }

    public function testOperationalParishContextChangeSkipsNoopAuditAndIsThrottled(): void
    {
        [$dioceseId, $parishA] = $this->seedHierarchy();
        $parishB = $this->insertRow('parish', [
            'diocese_id' => $dioceseId,
            'name' => 'St. Mark Context Parish',
            'congregation_type' => 'parish',
        ]);

        [$clericId] = $this->createOfficeCleric($dioceseId, $parishA, ['parish.register.edit'], [], true);
        $this->grantAdditionalParishOffice($clericId, $parishB, ['parish.register.edit']);
        $this->injectRealAuth($clericId);

        // Switching from Parish A to Parish B writes 1 audit row.
        $firstSwitch = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('context/set-operational-parish', [
                'parish_id' => (string) $parishB,
                'return_to' => '/people',
            ]);
        $firstSwitch->assertRedirectTo('/people');

        $auditCountAfterSwitch = $this->db->table('audit_log')
            ->where('action', 'parish.operational_context.changed')
            ->countAllResults();
        self::assertSame(1, $auditCountAfterSwitch);

        // Reselecting already-active Parish B does not write a duplicate audit row.
        $noopSwitch = $this->withSession(['operational_parish_id' => $parishB])
            ->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('context/set-operational-parish', [
                'parish_id' => (string) $parishB,
                'return_to' => '/people',
            ]);
        $noopSwitch->assertRedirectTo('/people');

        $auditCountAfterNoop = $this->db->table('audit_log')
            ->where('action', 'parish.operational_context.changed')
            ->countAllResults();
        self::assertSame(1, $auditCountAfterNoop, 'Reselecting the active operational parish must not write a duplicate audit log.');

        // Verify explicit 30/min throttle in ApiRateLimitFilter.
        $request = $this->createStub(\CodeIgniter\HTTP\IncomingRequest::class);
        $request->method('getMethod')->willReturn('POST');
        $request->method('getPath')->willReturn('context/set-operational-parish');
        $request->method('getIPAddress')->willReturn('203.0.113.77');

        $rateLimitFilter = new \App\Filters\ApiRateLimitFilter();
        for ($attempt = 1; $attempt <= 30; $attempt++) {
            self::assertNull($rateLimitFilter->before($request));
        }

        $throttled = $rateLimitFilter->before($request);
        self::assertInstanceOf(\CodeIgniter\HTTP\ResponseInterface::class, $throttled);
        self::assertSame(429, $throttled->getStatusCode());
        self::assertStringContainsString('RATE_LIMITED', (string) $throttled->getBody());
    }

    public function testAssignSequenceRejectsConvertedMemberAndCreatesNoLogsOrTasks(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        $clericId = $this->createPlainCleric($dioceseId, $parishId);

        $now = date('Y-m-d H:i:s');
        $globalSequenceId = $this->insertRow('followup_sequence', [
            'parish_id'  => null,
            'diocese_id' => null,
            'name'       => 'Global Welcome Sequence',
            'is_active'  => 1,
            'is_default' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->insertRow('followup_action', [
            'sequence_id'  => $globalSequenceId,
            'week_number'  => 1,
            'day_offset'   => 0,
            'channel'      => 'email',
            'instructions' => 'Send welcome email',
            'created_at'   => $now,
            'updated_at'   => $now,
        ]);
        $this->insertRow('followup_action', [
            'sequence_id'  => $globalSequenceId,
            'week_number'  => 1,
            'day_offset'   => 1,
            'channel'      => 'call',
            'instructions' => 'Call visitor',
            'created_at'   => $now,
            'updated_at'   => $now,
        ]);

        // Converted member visible in VisitorDirectoryService via converted_to_member_at.
        $convertedTarget = $this->createTargetPerson($parishId, 'member');
        $this->db->table('parish_affiliation')
            ->where('person_id', $convertedTarget['personId'])
            ->where('parish_id', $parishId)
            ->update([
                'followed_up'            => 1,
                'converted_to_member_at' => $now,
                'converted_by_user_id'   => $clericId,
            ]);

        $eligibleVisitor = $this->createTargetPerson($parishId, 'visitor');
        $this->injectRealAuth($clericId);

        // Converted profile view hides the sequence assignment form.
        $convertedView = $this->get('visitors/view/' . $convertedTarget['personId']);
        self::assertSame(200, $convertedView->response()->getStatusCode());
        self::assertStringNotContainsString('id="assignSeqForm"', (string) $convertedView->response()->getBody());

        // Direct POST to assign-sequence on converted member is rejected before cloning or scheduling.
        $rejectedAssign = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('visitors/assign-sequence/' . $convertedTarget['personId'], [
                'sequence_id' => (string) $globalSequenceId,
            ]);
        self::assertSame(422, $rejectedAssign->response()->getStatusCode());
        $rejectedJson = json_decode((string) $rejectedAssign->response()->getBody(), true);
        self::assertSame('VISITOR_FOLLOWUP_INELIGIBLE', $rejectedJson['error']['code'] ?? null);

        self::assertSame(
            0,
            $this->db->table('followup_log')->where('person_id', $convertedTarget['personId'])->countAllResults(),
            'Rejected assignment must not create followup_log rows.'
        );
        self::assertSame(
            0,
            $this->db->table('call_task')->where('person_id', $convertedTarget['personId'])->countAllResults(),
            'Rejected assignment must not create call_task rows.'
        );
        self::assertSame(
            0,
            $this->db->table('followup_sequence')->where('parish_id', $parishId)->countAllResults(),
            'Rejected assignment must not clone upstream sequence into the parish.'
        );

        // Eligible visitor view shows the form and direct assignment succeeds.
        $visitorView = $this->get('visitors/view/' . $eligibleVisitor['personId']);
        self::assertSame(200, $visitorView->response()->getStatusCode());
        self::assertStringContainsString('id="assignSeqForm"', (string) $visitorView->response()->getBody());

        $acceptedAssign = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('visitors/assign-sequence/' . $eligibleVisitor['personId'], [
                'sequence_id' => (string) $globalSequenceId,
            ]);
        self::assertSame(200, $acceptedAssign->response()->getStatusCode());
        self::assertSame(
            2,
            $this->db->table('followup_log')->where('person_id', $eligibleVisitor['personId'])->countAllResults()
        );
    }

    public function testChangeStatusRoundTripClearsConversionMarkerRestoresVisitorListingAndAllowsRepromotion(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        [$clericId] = $this->createOfficeCleric($dioceseId, $parishId, ['parish.register.edit']);
        $target = $this->createTargetPerson($parishId, 'regular_attender');
        $this->injectRealAuth($clericId);

        // 1. Admit regular attender to member via Change Status.
        $admit = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/transition-status/' . $target['profileId'], [
                'membership_status' => 'member',
                'status_reason'     => 'Admitted in error',
            ]);
        self::assertSame(200, $admit->response()->getStatusCode());

        // 2. Correct back to regular_attender via Change Status.
        $correct = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/transition-status/' . $target['profileId'], [
                'membership_status' => 'regular_attender',
                'status_reason'     => 'Returned to regular attender',
            ]);
        self::assertSame(200, $correct->response()->getStatusCode());

        $affiliation = $this->db->table('parish_affiliation')
            ->where('person_id', $target['personId'])
            ->where('parish_id', $parishId)
            ->get()
            ->getRowArray();
        self::assertSame('regular_attender', (string) ($affiliation['membership_status'] ?? ''));
        self::assertNull($affiliation['converted_to_member_at'] ?? null);
        self::assertNull($affiliation['converted_by_user_id'] ?? null);

        $history = $this->db->table('person_status_history')
            ->where('person_id', $target['personId'])
            ->where('parish_id', $parishId)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();
        self::assertCount(2, $history);
        self::assertSame('member', (string) ($history[0]['to_status'] ?? ''));
        self::assertSame('regular_attender', (string) ($history[1]['to_status'] ?? ''));

        // 3. Visitor directory puts them back in the active pipeline and out of Converted.
        $directory = new \App\Services\VisitorDirectoryService();
        $activeIds = array_map(
            static fn (array $r): int => (int) ($r['person_id'] ?? 0),
            $directory->paginateForParish($parishId, ['lifecycle' => ''], 20, 1)['rows']
        );
        $convertedIds = array_map(
            static fn (array $r): int => (int) ($r['person_id'] ?? 0),
            $directory->paginateForParish($parishId, ['lifecycle' => 'converted'], 20, 1)['rows']
        );
        self::assertContains($target['personId'], $activeIds);
        self::assertNotContains($target['personId'], $convertedIds);

        // 4. Visitor page shows promotion controls and re-promotion succeeds.
        $visitorView = $this->get('visitors/view/' . $target['personId']);
        self::assertSame(200, $visitorView->response()->getStatusCode());
        self::assertStringContainsString('visitors/promote/' . $target['personId'], (string) $visitorView->response()->getBody());

        $repromote = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('visitors/promote/' . $target['personId'], [
                'mode' => 'mark_member',
            ]);
        self::assertTrue($repromote->isRedirect());

        $repromoted = $this->db->table('parish_affiliation')
            ->where('person_id', $target['personId'])
            ->where('parish_id', $parishId)
            ->get()
            ->getRowArray();
        self::assertSame('member', (string) ($repromoted['membership_status'] ?? ''));
        self::assertNotNull($repromoted['converted_to_member_at'] ?? null);
    }

    public function testDetachedMemberReturningViaVisitorIntakeReopensAffiliationForSequenceAndNote(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        $clericId = $this->createPlainCleric($dioceseId, $parishId);

        $now = date('Y-m-d H:i:s');
        $sequenceId = $this->insertRow('followup_sequence', [
            'parish_id'  => $parishId,
            'name'       => 'Welcome Back Sequence',
            'is_active'  => 1,
            'is_default' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->insertRow('followup_action', [
            'sequence_id'  => $sequenceId,
            'week_number'  => 1,
            'day_offset'   => 0,
            'channel'      => 'email',
            'instructions' => 'Welcome back email',
            'created_at'   => $now,
            'updated_at'   => $now,
        ]);

        // Detached member: parish_affiliation has membership_status='visitor' and past end_date.
        $email = 'alex.returning@example.org';
        $alex = $this->createTargetPerson($parishId, 'visitor');
        $this->db->table('person')->where('id', $alex['personId'])->update([
            'first_name' => 'Alex',
            'last_name'  => 'Returning',
            'email'      => \App\Services\PersonContactService::encrypt($email),
            'email_hash' => \App\Services\PersonContactService::emailIndex($email),
        ]);
        $this->db->table('parish_affiliation')
            ->where('person_id', $alex['personId'])
            ->where('parish_id', $parishId)
            ->update([
                'end_date' => date('Y-m-d', strtotime('-1 day')),
            ]);

        $this->injectRealAuth($clericId);
        $directory = new \App\Services\VisitorDirectoryService();

        // Before returning: affiliation is ended, so controls are hidden and mutations are rejected.
        self::assertFalse($directory->visitorAffiliationExists($alex['personId'], $parishId));

        $preView = $this->get('visitors/view/' . $alex['personId']);
        self::assertSame(200, $preView->response()->getStatusCode());
        self::assertStringNotContainsString('id="assignSeqForm"', (string) $preView->response()->getBody());
        self::assertStringNotContainsString('visitors/notes/add/' . $alex['personId'], (string) $preView->response()->getBody());

        $preAssign = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('visitors/assign-sequence/' . $alex['personId'], [
                'sequence_id' => (string) $sequenceId,
            ]);
        self::assertSame(422, $preAssign->response()->getStatusCode());
        $preAssignJson = json_decode((string) $preAssign->response()->getBody(), true);
        self::assertSame('VISITOR_FOLLOWUP_INELIGIBLE', $preAssignJson['error']['code'] ?? null);

        $preNote = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('visitors/notes/add/' . $alex['personId'], [
                'note' => 'Should be rejected while ended',
            ]);
        self::assertTrue($preNote->isRedirect());
        self::assertSame(0, $this->db->table('person_note')->where('person_id', $alex['personId'])->countAllResults());

        // Record Alex's returning visit through visitor intake.
        $intakeResponse = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('visitors/store', [
                'first_name' => 'Alex',
                'last_name'  => 'Returning',
                'email'      => $email,
                'visit_date' => date('Y-m-d'),
            ]);
        $intakeResponse->assertRedirectTo('/visitors/view/' . $alex['personId']);

        // Affiliation is reopened as visitor (end_date cleared), without granting membership.
        $reopened = $this->db->table('parish_affiliation')
            ->where('person_id', $alex['personId'])
            ->where('parish_id', $parishId)
            ->get()
            ->getRowArray();
        self::assertSame('visitor', (string) ($reopened['membership_status'] ?? ''));
        self::assertSame(0, (int) ($reopened['is_member'] ?? 0));
        self::assertNull($reopened['end_date'] ?? null);

        // View now exposes both sequence assignment and staff note form, and both succeed.
        $postView = $this->get('visitors/view/' . $alex['personId']);
        self::assertSame(200, $postView->response()->getStatusCode());
        self::assertStringContainsString('id="assignSeqForm"', (string) $postView->response()->getBody());
        self::assertStringContainsString('visitors/notes/add/' . $alex['personId'], (string) $postView->response()->getBody());

        $postAssign = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('visitors/assign-sequence/' . $alex['personId'], [
                'sequence_id' => (string) $sequenceId,
            ]);
        self::assertSame(200, $postAssign->response()->getStatusCode());
        self::assertSame(1, $this->db->table('followup_log')->where('person_id', $alex['personId'])->countAllResults());

        $postNote = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('visitors/notes/add/' . $alex['personId'], [
                'note' => 'Returned on Sunday, glad to reconnect.',
            ]);
        $postNote->assertRedirectTo('visitors/view/' . $alex['personId']);
        self::assertSame(1, $this->db->table('person_note')->where('person_id', $alex['personId'])->countAllResults());
    }

    public function testHistoricalAndSameDayVisitsDoNotReopenEndedVisitorAffiliation(): void
    {
        [, $parishId] = $this->seedHierarchy();
        $endDate = date('Y-m-d', strtotime('-10 days'));

        $historicalEmail = 'historical.visitor@example.org';
        $historical = $this->createTargetPerson($parishId, 'visitor');
        $this->db->table('person')->where('id', $historical['personId'])->update([
            'first_name' => 'Alex',
            'last_name'  => 'Historical',
            'email'      => \App\Services\PersonContactService::encrypt($historicalEmail),
            'email_hash' => \App\Services\PersonContactService::emailIndex($historicalEmail),
        ]);
        $this->db->table('parish_affiliation')
            ->where('person_id', $historical['personId'])
            ->where('parish_id', $parishId)
            ->update(['end_date' => $endDate]);

        $sameDayEmail = 'sameday.visitor@example.org';
        $sameDay = $this->createTargetPerson($parishId, 'visitor');
        $this->db->table('person')->where('id', $sameDay['personId'])->update([
            'first_name' => 'Sam',
            'last_name'  => 'SameDay',
            'email'      => \App\Services\PersonContactService::encrypt($sameDayEmail),
            'email_hash' => \App\Services\PersonContactService::emailIndex($sameDayEmail),
        ]);
        $this->db->table('parish_affiliation')
            ->where('person_id', $sameDay['personId'])
            ->where('parish_id', $parishId)
            ->update(['end_date' => $endDate]);

        $directory = new \App\Services\VisitorDirectoryService();

        // 1. Historical visit before end_date must NOT clear end_date.
        \App\Services\VisitorIntakeService::record([
            'first_name' => 'Alex',
            'last_name'  => 'Historical',
            'email'      => $historicalEmail,
            'visit_date' => date('Y-m-d', strtotime('-17 days')),
        ], $parishId);

        $historicalRow = $this->db->table('parish_affiliation')
            ->where('person_id', $historical['personId'])
            ->where('parish_id', $parishId)
            ->get()
            ->getRowArray();
        self::assertSame($endDate, (string) ($historicalRow['end_date'] ?? ''));
        self::assertFalse($directory->visitorAffiliationExists($historical['personId'], $parishId));

        // 2. Same-day visit (visit_date === end_date) must NOT clear end_date.
        \App\Services\VisitorIntakeService::record([
            'first_name' => 'Sam',
            'last_name'  => 'SameDay',
            'email'      => $sameDayEmail,
            'visit_date' => $endDate,
        ], $parishId);

        $sameDayRow = $this->db->table('parish_affiliation')
            ->where('person_id', $sameDay['personId'])
            ->where('parish_id', $parishId)
            ->get()
            ->getRowArray();
        self::assertSame($endDate, (string) ($sameDayRow['end_date'] ?? ''));
        self::assertFalse($directory->visitorAffiliationExists($sameDay['personId'], $parishId));

        // 3. A subsequent visit strictly after end_date reopens the visitor affiliation.
        \App\Services\VisitorIntakeService::record([
            'first_name' => 'Alex',
            'last_name'  => 'Historical',
            'email'      => $historicalEmail,
            'visit_date' => date('Y-m-d', strtotime('-3 days')),
        ], $parishId);

        $reopenedRow = $this->db->table('parish_affiliation')
            ->where('person_id', $historical['personId'])
            ->where('parish_id', $parishId)
            ->get()
            ->getRowArray();
        self::assertNull($reopenedRow['end_date'] ?? null);
        self::assertSame('visitor', (string) ($reopenedRow['membership_status'] ?? ''));
        self::assertSame(0, (int) ($reopenedRow['is_member'] ?? 0));
        self::assertTrue($directory->visitorAffiliationExists($historical['personId'], $parishId));
    }

    // ------------------------------------------------------------------
    // Bootstrap handoff and vicar legacy-write boundary
    // ------------------------------------------------------------------

    public function testVicarApprovalClosesBootstrapAndUnlocksRegisterTransition(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        $diocesanAdminId = $this->createOperationalDioceseAdmin($dioceseId);
        $target = $this->createTargetPerson($parishId, 'visitor');
        $affiliationId = (int) ($this->db->table('parish_affiliation')
            ->select('id')
            ->where('person_id', $target['personId'])
            ->where('parish_id', $parishId)
            ->get()
            ->getRowArray()['id'] ?? 0);
        self::assertGreaterThan(0, $affiliationId);

        // While the parish is genuinely vacant, the narrowly scoped diocesan
        // bootstrap endpoint can perform the initial register transition.
        $this->injectRealAuth($diocesanAdminId);
        $vacantResponse = $this->postBootstrapAffiliationStatus(
            $parishId,
            $affiliationId,
            'member',
            'Vacant parish bootstrap admission'
        );
        self::assertSame(200, $vacantResponse->response()->getStatusCode(), 'Vacant-parish bootstrap transition must succeed: ' . $vacantResponse->response()->getBody());
        $this->assertAffiliationMembershipStatus($affiliationId, 'member');

        // Approve a staged vicar through the canonical review service. The
        // helper asserts that approval starts with no pre-existing direct
        // grants and uses a properly provisioned diocesan ordinary reviewer.
        [$vicarId, , $vicarPositionId] = $this->createApprovedVicarThroughReview($dioceseId, $parishId);

        $expectedOfficePermissions = \App\Services\ClergyReviewService::OFFICE_PERMISSIONS['vicar'];
        self::assertSame(
            count($expectedOfficePermissions),
            $this->db->table('clergy_access_grant')
                ->where('source_position_id', $vicarPositionId)
                ->where('revoked_at', null)
                ->countAllResults(),
            'Office approval must provision the complete vicar permission set immediately.'
        );
        foreach ($expectedOfficePermissions as $permission) {
            self::assertSame(
                1,
                $this->db->table('auth_permissions_users')
                    ->where('user_id', $vicarId)
                    ->where('permission', $permission)
                    ->countAllResults(),
                'Office approval must sync Shield permission ' . $permission . ' without a backfill command.'
            );
        }
        self::assertSame(
            count($expectedOfficePermissions),
            $this->db->table('permission_role_sync_managed')
                ->where('user_id', $vicarId)
                ->where('source_type', 'office')
                ->where('source_key', (string) $vicarPositionId)
                ->countAllResults(),
            'Every synced office permission must retain managed office provenance.'
        );

        // The approved incumbent immediately closes the elevated bootstrap
        // exception; the diocesan admin cannot mutate the register anymore.
        $this->injectRealAuth($diocesanAdminId);
        $closedResponse = $this->postBootstrapAffiliationStatus(
            $parishId,
            $affiliationId,
            'regular_attender',
            'This mutation must never be applied'
        );
        self::assertSame(409, $closedResponse->response()->getStatusCode());
        $closedJson = json_decode((string) $closedResponse->response()->getBody(), true);
        self::assertSame('PARISH_OPERATOR_EXISTS', $closedJson['error']['code'] ?? null);
        $this->assertAffiliationMembershipStatus($affiliationId, 'member');

        // The newly approved vicar can immediately use the canonical parish
        // register endpoint through office-path authority and provenance.
        $this->injectRealAuth($vicarId);
        $transitionResponse = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('people/transition-status/' . $target['profileId'], [
                'membership_status' => 'regular_attender',
                'status_reason'     => 'Bootstrap admission corrected by the installed vicar',
            ]);
        self::assertSame(200, $transitionResponse->response()->getStatusCode(), 'Newly approved vicar must reach the register transition endpoint without a backfill: ' . $transitionResponse->response()->getBody());
        $this->assertAffiliationMembershipStatus($affiliationId, 'regular_attender');

        $audit = $this->db->table('audit_log')
            ->where('action', 'people.membership_status.transition')
            ->where('entity_id', $target['personId'])
            ->orderBy('id', 'DESC')
            ->get()
            ->getRowArray();
        self::assertIsArray($audit);
        $newValues = (string) ($audit['new_values'] ?? '');
        self::assertStringContainsString('office', $newValues);
        self::assertStringContainsString((string) $vicarPositionId, $newValues);
        self::assertStringNotContainsString('Bootstrap admission corrected', $newValues, 'The freeform pastoral reason must remain outside the audit payload.');
    }

    public function testVerifiedVicarRejectedFromLegacyMemberAndFinanceSurfaces(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        [$vicarId] = $this->createApprovedVicarThroughReview($dioceseId, $parishId);
        $target = $this->createTargetPerson($parishId, 'member');
        $this->injectRealAuth($vicarId);

        $user = auth()->user();
        self::assertNotNull($user);
        self::assertTrue($user->can('parish.register.edit'), 'Positive control: the approved vicar must hold the new register capability.');
        self::assertTrue($user->can('finance.report.view'), 'Positive control: the approved vicar must hold finance oversight.');
        self::assertFalse($user->can('member.edit'), 'Office authority must not imply legacy member.edit.');
        self::assertFalse($user->can('donation.view'), 'Office oversight must not imply donor-level donation access.');
        self::assertFalse($user->can('expense.view'), 'Office oversight must not imply expense access.');
        self::assertFalse($user->can('finance.view'), 'Office oversight must not imply bookkeeper finance.view.');
        self::assertFalse($user->can('finance.manage'), 'Office oversight must not imply finance.manage.');

        foreach ([
            'members/edit/' . $target['profileId'],
            'donations',
            'expenses',
            'banking',
            'journal-entries',
            'accounting-periods',
            'pledges',
        ] as $path) {
            $response = $this->get($path);
            self::assertTrue(
                $response->isRedirect() || $response->response()->getStatusCode() >= 400,
                'Verified vicar office authority must remain closed to GET ' . $path . '.'
            );
        }

        $posts = [
            'members/attach-parish' => [
                'user_id' => (string) $target['userId'],
                'parish_id' => (string) $parishId,
            ],
            'donations/store' => [
                'amount' => '10.00',
                'date' => date('Y-m-d'),
            ],
            'expenses/store' => [
                'amount' => '10.00',
                'date' => date('Y-m-d'),
            ],
            'banking/store' => [
                'account_name' => 'Boundary Account',
                'account_type' => 'checking',
            ],
            'accounting-periods/store' => [
                'period_name' => 'Boundary Period',
                'start_date' => date('Y-01-01'),
                'end_date' => date('Y-12-31'),
            ],
            'pledges/store' => [
                'amount' => '10.00',
                'pledge_year' => date('Y'),
            ],
        ];

        foreach ($posts as $path => $payload) {
            $response = $this->withHeaders([csrf_header() => csrf_hash()])
                ->withBodyFormat('form')
                ->post($path, $payload);
            self::assertTrue(
                $response->isRedirect() || $response->response()->getStatusCode() >= 400,
                'Verified vicar office authority must remain closed to POST ' . $path . '.'
            );
        }
    }

    // ------------------------------------------------------------------
    // Seeding helpers
    // ------------------------------------------------------------------

    /**
     * @return array{0:int,1:int} [dioceseId, parishId]
     */
    private function seedHierarchy(): array
    {
        $provinceId = $this->insertRow('province', ['name' => 'Prov Reg', 'province_number' => 'PG']);
        $dioceseId  = $this->insertRow('diocese', ['province_id' => $provinceId, 'name' => 'Diocese Reg']);
        $parishId   = $this->insertRow('parish', ['diocese_id' => $dioceseId, 'name' => 'Parish Reg', 'congregation_type' => 'parish']);

        return [$dioceseId, $parishId];
    }

    private function createParishAdmin(int $parishId): int
    {
        $userId = $this->insertRow('users', ['username' => 'padm.' . uniqid(), 'active' => 1]);
        $this->insertRow('auth_identities', ['user_id' => $userId, 'type' => 'email_password', 'secret' => 'padm.' . uniqid() . '@example.org']);
        $this->insertRow('profile', ['user_id' => $userId, 'parish_id' => $parishId, 'first_name' => 'Parish', 'last_name' => 'Admin']);
        $this->insertRow('auth_groups_users', ['user_id' => $userId, 'group' => 'parishadmin', 'created_at' => date('Y-m-d H:i:s')]);

        return $userId;
    }

    private function createDioceseAdmin(): int
    {
        $userId = $this->insertRow('users', ['username' => 'dadm.' . uniqid(), 'active' => 1]);
        $this->insertRow('auth_identities', ['user_id' => $userId, 'type' => 'email_password', 'secret' => 'dadm.' . uniqid() . '@example.org']);
        $this->insertRow('profile', ['user_id' => $userId, 'first_name' => 'Diocese', 'last_name' => 'Admin']);
        $this->insertRow('auth_groups_users', ['user_id' => $userId, 'group' => 'dioceseadmin', 'created_at' => date('Y-m-d H:i:s')]);

        return $userId;
    }

    /**
     * A clergy-group member with no parish-charge office: the curate/deacon
     * case. They hold whatever the clergy matrix grants (visitor.edit,
     * report.view, ...) but never any charge-only capability.
     */
    private function createPlainCleric(int $dioceseId, int $parishId): int
    {
        $personId = $this->insertRow('person', ['first_name' => 'Curate', 'last_name' => 'Plain']);
        $userId   = $this->insertRow('users', ['username' => 'curate.' . uniqid(), 'active' => 1]);
        $this->insertRow('auth_identities', ['user_id' => $userId, 'type' => 'email_password', 'secret' => 'curate.' . uniqid() . '@example.org']);
        $this->insertRow('user_person', ['user_id' => $userId, 'person_id' => $personId, 'is_primary' => 1]);
        $this->insertRow('profile', ['user_id' => $userId, 'person_id' => $personId, 'parish_id' => $parishId, 'diocese_id' => $dioceseId, 'portal_access' => 'enabled']);
        $this->insertRow('auth_groups_users', ['user_id' => $userId, 'group' => 'clergy', 'created_at' => date('Y-m-d H:i:s')]);

        return $userId;
    }

    /**
     * Verified clergy-in-charge with an approved office, live office grants
     * for the given permissions, and the synced Shield permission rows — the
     * state the provisioning pipeline produces.
     *
     * @param list<string> $permissions
     * @param array<string, mixed> $positionOverrides
     * @return array{0:int,1:int} [userId, positionId]
     */
    private function createOfficeCleric(int $dioceseId, int $parishId, array $permissions, array $positionOverrides = [], bool $seedHomeAffiliation = false): array
    {
        $personId = $this->insertRow('person', ['first_name' => 'Cleric', 'last_name' => 'Reg']);
        $userId   = $this->insertRow('users', ['username' => 'cleric.' . uniqid(), 'active' => 1]);
        $this->insertRow('auth_identities', ['user_id' => $userId, 'type' => 'email_password', 'secret' => 'cleric.' . uniqid() . '@example.org']);
        $this->insertRow('user_person', ['user_id' => $userId, 'person_id' => $personId, 'is_primary' => 1]);
        $this->insertRow('profile', [
            'user_id' => $userId,
            'person_id' => $personId,
            'parish_id' => $seedHomeAffiliation ? $parishId : null,
            'diocese_id' => $dioceseId,
            'portal_access' => 'enabled',
        ]);
        if ($seedHomeAffiliation) {
            $this->db->table('parish_affiliation')->insert([
                'person_id'         => $personId,
                'parish_id'         => $parishId,
                'linked_user_id'    => $userId,
                'membership_status' => 'member',
                'is_primary'        => 1,
                'start_date'        => date('Y-m-d', strtotime('-1 year')),
                'created_at'        => date('Y-m-d H:i:s'),
                'updated_at'        => date('Y-m-d H:i:s'),
            ]);
        }
        $this->insertRow('auth_groups_users', ['user_id' => $userId, 'group' => 'clergy', 'created_at' => date('Y-m-d H:i:s')]);
        $this->insertRow('clergy_ordination', [
            'person_id'           => $personId,
            'order_code'          => 'priest',
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at'         => date('Y-m-d H:i:s'),
        ]);
        $this->insertRow('clergy_canonical_status', [
            'person_id'      => $personId,
            'diocese_id'     => $dioceseId,
            'status_code'    => 'resident',
            'effective_from' => date('Y-m-d', strtotime('-1 month')),
        ]);
        $positionId = $this->insertRow('leadership_position', array_merge([
            'user_id'                     => $userId,
            'person_id'                   => $personId,
            'scope_type'                  => 'parish',
            'parish_id'                   => $parishId,
            'role_code'                   => 'rector',
            'title'                       => 'Rector',
            'role_category'               => 'clergy',
            'pastoral_in_charge'          => 1,
            'active'                      => 1,
            'started_at'                  => date('Y-m-d', strtotime('-2 months')),
            'ended_at'                    => null,
            'approved_by_user_id'         => 999,
            'approved_at'                 => date('Y-m-d H:i:s'),
            'approval_evidence_reference' => 'ev-' . uniqid(),
        ], $positionOverrides));

        // pastoral.parish.view backs operational-parish resolution for clergy
        // without a home parish affiliation.
        $this->insertRow('clergy_access_grant', [
            'user_id'            => $userId,
            'permission'         => 'pastoral.parish.view',
            'grant_type'         => 'office',
            'scope_type'         => 'parish',
            'scope_id'           => $parishId,
            'source_position_id' => $positionId,
            'granted_by_user_id' => 999,
            'starts_at'          => date('Y-m-d H:i:s', strtotime('-2 months')),
            'ends_at'            => null,
            'revoked_at'         => null,
            'created_at'         => date('Y-m-d H:i:s'),
        ]);
        $this->insertRow('auth_permissions_users', [
            'user_id'    => $userId,
            'permission' => 'pastoral.parish.view',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        foreach ($permissions as $permission) {
            $this->insertRow('clergy_access_grant', [
                'user_id'            => $userId,
                'permission'         => $permission,
                'grant_type'         => 'office',
                'scope_type'         => 'parish',
                'scope_id'           => $parishId,
                'source_position_id' => $positionId,
                'granted_by_user_id' => 999,
                'starts_at'          => date('Y-m-d H:i:s', strtotime('-1 month')),
                'ends_at'            => null,
                'revoked_at'         => null,
                'created_at'         => date('Y-m-d H:i:s'),
            ]);
            $this->insertRow('auth_permissions_users', [
                'user_id'    => $userId,
                'permission' => $permission,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }

        return [$userId, $positionId];
    }

    /**
     * Grant an additional in-charge parish office + live grants to an existing cleric.
     *
     * @param list<string> $permissions
     */
    private function grantAdditionalParishOffice(int $clericId, int $parishId, array $permissions): int
    {
        $userPerson = $this->db->table('user_person')
            ->select('person_id')
            ->where('user_id', $clericId)
            ->orderBy('is_primary', 'DESC')
            ->get()
            ->getRowArray();
        $personId = (int) ($userPerson['person_id'] ?? 0);

        $positionId = $this->insertRow('leadership_position', [
            'user_id'                     => $clericId,
            'person_id'                   => $personId,
            'scope_type'                  => 'parish',
            'parish_id'                   => $parishId,
            'role_code'                   => 'rector',
            'title'                       => 'Rector',
            'role_category'               => 'clergy',
            'pastoral_in_charge'          => 1,
            'active'                      => 1,
            'started_at'                  => date('Y-m-d', strtotime('-2 months')),
            'ended_at'                    => null,
            'approved_by_user_id'         => 999,
            'approved_at'                 => date('Y-m-d H:i:s'),
            'approval_evidence_reference' => 'ev-' . uniqid(),
        ]);

        foreach (array_unique(array_merge(['pastoral.parish.view'], $permissions)) as $permission) {
            $this->insertRow('clergy_access_grant', [
                'user_id'            => $clericId,
                'permission'         => $permission,
                'grant_type'         => 'office',
                'scope_type'         => 'parish',
                'scope_id'           => $parishId,
                'source_position_id' => $positionId,
                'granted_by_user_id' => 999,
                'starts_at'          => date('Y-m-d H:i:s', strtotime('-1 month')),
                'ends_at'            => null,
                'revoked_at'         => null,
                'created_at'         => date('Y-m-d H:i:s'),
            ]);

            $exists = $this->db->table('auth_permissions_users')
                ->where('user_id', $clericId)
                ->where('permission', $permission)
                ->countAllResults() > 0;
            if (! $exists) {
                $this->insertRow('auth_permissions_users', [
                    'user_id'    => $clericId,
                    'permission' => $permission,
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
            }
        }

        return $positionId;
    }

    /**
     * Target person with a profile and a parish affiliation in the given
     * canonical status — the subject of register transitions.
     *
     * @return array{personId:int, profileId:int, userId:int}
     */
    private function createTargetPerson(int $parishId, string $membershipStatus): array
    {
        $personId = $this->insertRow('person', ['first_name' => 'Target', 'last_name' => 'Person']);
        $userId   = $this->insertRow('users', ['username' => 'target.' . uniqid(), 'active' => 0]);
        $this->insertRow('user_person', ['user_id' => $userId, 'person_id' => $personId, 'is_primary' => 1]);
        $profileId = $this->insertRow('profile', [
            'user_id'    => $userId,
            'person_id'  => $personId,
            'parish_id'  => $parishId,
            'first_name' => 'Target',
            'last_name'  => 'Person',
        ]);
        $this->insertRow('parish_affiliation', [
            'person_id'         => $personId,
            'parish_id'         => $parishId,
            'linked_user_id'    => $userId,
            'membership_status' => $membershipStatus,
            'start_date'        => date('Y-m-d', strtotime('-6 months')),
            'created_at'        => date('Y-m-d H:i:s'),
            'updated_at'        => date('Y-m-d H:i:s'),
        ]);

        return ['personId' => $personId, 'profileId' => $profileId, 'userId' => $userId];
    }

    /**
     * Inject mock auth around the REAL Shield user entity so that can() and
     * inGroup() reflect actual auth_groups_users / auth_permissions_users
     * rows and the AuthGroups matrix — the same inputs the production
     * permission filter evaluates.
     */
    private function injectRealAuth(int $userId): void
    {
        $realUser = auth()->getProvider()->findById($userId);
        self::assertNotNull($realUser, 'Seeded user must load through the Shield provider.');

        $auth = new class(config('Auth'), $realUser, $userId) extends Auth {
            public function __construct($config, private User $realUser, private int $uid)
            {
                parent::__construct($config);
            }

            public function getAuthenticator(): AuthenticatorInterface
            {
                return new class($this->realUser) implements AuthenticatorInterface {
                    public function __construct(private User $realUser) {}

                    public function attempt(array $credentials): Result
                    {
                        return new Result(['success' => false, 'reason' => 'not-used-in-test']);
                    }

                    public function check(array $credentials): Result
                    {
                        return new Result(['success' => false, 'reason' => 'not-used-in-test']);
                    }

                    public function loggedIn(): bool
                    {
                        return true;
                    }

                    public function login(User $user): void {}

                    public function loginById($userId): void {}

                    public function logout(): void {}

                    public function getUser(): ?User
                    {
                        return $this->realUser;
                    }

                    public function recordActiveDate(): void {}

                    public function isPending(): bool
                    {
                        return false;
                    }

                    public function getPendingMessage(): string
                    {
                        return '';
                    }

                    public function startUpAction(string $type, User $user): bool
                    {
                        return false;
                    }
                };
            }

            public function setAuthenticator(?string $alias = null): self
            {
                return $this;
            }

            public function loggedIn(): bool
            {
                return true;
            }

            public function id(): ?int
            {
                return $this->uid;
            }

            public function user(): ?User
            {
                return $this->realUser;
            }
        };

        Services::injectMock('auth', $auth);
    }

    /**
     * Operational diocesan administrator account satisfying the stricter
     * vacant-parish bootstrap predicate: active user, email identity, linked
     * canonical person, enabled portal access, exact diocesan profile scope,
     * and the real dioceseadmin Shield group.
     */
    private function createOperationalDioceseAdmin(int $dioceseId): int
    {
        $account = $this->createPortalLinkedAccount('bootstrap.diocese.admin', $dioceseId, null, ['dioceseadmin']);

        return $account['userId'];
    }

    /**
     * Properly provisioned diocesan ordinary reviewer: verified bishop order,
     * current positive standing, approved diocesan_bishop office, scoped
     * clergy_access_grant rows, and the Shield permission rows those grants
     * synchronize. The reviewer deliberately receives no admin group.
     *
     * @return array{0:int,1:int,2:int} [userId, personId, positionId]
     */
    private function createInstalledOrdinaryReviewer(int $dioceseId): array
    {
        $account = $this->createPortalLinkedAccount('ordinary.reviewer', $dioceseId, null, ['clergy']);
        $userId = $account['userId'];
        $personId = $account['personId'];
        $now = date('Y-m-d H:i:s');

        $this->insertRow('clergy_ordination', [
            'person_id' => $personId,
            'order_code' => 'bishop',
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at' => $now,
        ]);
        $this->insertRow('clergy_canonical_status', [
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'status_code' => 'resident',
            'effective_from' => date('Y-m-d', strtotime('-1 year')),
        ]);
        $positionId = $this->insertRow('leadership_position', [
            'user_id' => $userId,
            'person_id' => $personId,
            'scope_type' => 'diocese',
            'diocese_id' => $dioceseId,
            'title' => 'Diocesan Bishop',
            'role_code' => 'diocesan_bishop',
            'role_category' => 'clergy',
            'clergy_order' => 'bishop',
            'active' => 1,
            'started_at' => date('Y-m-d', strtotime('-1 year')),
            'ended_at' => null,
            'approved_by_user_id' => 999,
            'approved_at' => $now,
            'approval_evidence_reference' => 'ordinary-installation-' . uniqid(),
        ]);

        foreach (\App\Services\ClergyReviewService::OFFICE_PERMISSIONS['diocesan_bishop'] as $permission) {
            $this->insertRow('clergy_access_grant', [
                'user_id' => $userId,
                'permission' => $permission,
                'grant_type' => 'office',
                'scope_type' => 'diocese',
                'scope_id' => $dioceseId,
                'source_position_id' => $positionId,
                'granted_by_user_id' => 999,
                'starts_at' => date('Y-m-d H:i:s', strtotime('-1 year')),
                'ends_at' => null,
                'revoked_at' => null,
                'created_at' => $now,
            ]);
            $permissionUserId = $this->insertRow('auth_permissions_users', [
                'user_id' => $userId,
                'permission' => $permission,
                'created_at' => $now,
            ]);
            if ($this->db->tableExists('permission_role_sync_managed')) {
                $this->db->table('permission_role_sync_managed')->insert([
                    'user_id' => $userId,
                    'permission' => $permission,
                    'permission_user_id' => $permissionUserId,
                    'source_type' => 'office',
                    'source_key' => (string) $positionId,
                ]);
            }
        }

        return [$userId, $personId, $positionId];
    }

    /**
     * Staged, unapproved vicar office for a verified priest with current
     * positive standing and an active linked portal account.
     *
     * @return array{0:int,1:int,2:int} [userId, personId, positionId]
     */
    private function createStagedVicarOffice(int $dioceseId, int $parishId): array
    {
        $account = $this->createPortalLinkedAccount('staged.vicar', $dioceseId, null, ['clergy']);
        $userId = $account['userId'];
        $personId = $account['personId'];

        $this->insertRow('clergy_ordination', [
            'person_id' => $personId,
            'order_code' => 'priest',
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $this->insertRow('clergy_canonical_status', [
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'status_code' => 'resident',
            'effective_from' => date('Y-m-d', strtotime('-1 month')),
        ]);
        $positionId = $this->insertRow('leadership_position', [
            'user_id' => $userId,
            'person_id' => $personId,
            'scope_type' => 'parish',
            'parish_id' => $parishId,
            'title' => 'Vicar',
            'role_code' => 'vicar',
            'role_category' => 'clergy',
            'clergy_order' => 'priest',
            'pastoral_in_charge' => 0,
            'active' => 1,
            'started_at' => date('Y-m-d'),
            'ended_at' => null,
            'approved_by_user_id' => null,
            'approved_at' => null,
            'approval_evidence_reference' => null,
        ]);

        return [$userId, $personId, $positionId];
    }

    /**
     * Approve a staged vicar through ClergyReviewService using a properly
     * provisioned diocesan ordinary reviewer. This mirrors the immediate
     * installation handoff: no backfill command is invoked or needed.
     *
     * @return array{0:int,1:int,2:int,3:int} [vicarUserId, vicarPersonId, vicarPositionId, ordinaryUserId]
     */
    private function createApprovedVicarThroughReview(int $dioceseId, int $parishId): array
    {
        [$ordinaryUserId] = $this->createInstalledOrdinaryReviewer($dioceseId);
        [$vicarUserId, $vicarPersonId, $vicarPositionId] = $this->createStagedVicarOffice($dioceseId, $parishId);

        self::assertNull(
            $this->db->table('leadership_position')->where('id', $vicarPositionId)->get()->getRow('approved_at'),
            'The vicar office must begin as a staged unapproved office.'
        );
        self::assertSame(0, $this->db->table('clergy_access_grant')->where('user_id', $vicarUserId)->countAllResults());
        self::assertSame(0, $this->db->table('auth_permissions_users')->where('user_id', $vicarUserId)->countAllResults());

        $this->injectRealAuth($ordinaryUserId);
        self::assertTrue(
            (new \App\Services\ClergyReviewService())->approveOffice(
                $vicarPositionId,
                $ordinaryUserId,
                'vicar-letter-of-institution-' . $vicarPositionId
            ),
            'Canonical office approval must succeed for the properly provisioned ordinary reviewer.'
        );

        return [$vicarUserId, $vicarPersonId, $vicarPositionId, $ordinaryUserId];
    }

    /**
     * Active linked portal account with a canonical person and optional Shield
     * groups, suitable for exercising the real Shield permission matrix.
     *
     * @param list<string> $groups
     * @return array{userId:int, personId:int}
     */
    private function createPortalLinkedAccount(string $slug, ?int $dioceseId, ?int $parishId, array $groups): array
    {
        $suffix = substr(uniqid(), -8);
        $now = date('Y-m-d H:i:s');
        $personId = $this->insertRow('person', [
            'first_name' => 'Portal',
            'last_name' => 'Account ' . $suffix,
        ]);
        $userId = $this->insertRow('users', [
            'username' => $slug . '.' . $suffix,
            'active' => 1,
        ]);
        $this->insertRow('auth_identities', [
            'user_id' => $userId,
            'type' => 'email_password',
            'secret' => $slug . '.' . $suffix . '@example.org',
        ]);
        $this->insertRow('user_person', [
            'user_id' => $userId,
            'person_id' => $personId,
            'is_primary' => 1,
        ]);
        $this->insertRow('profile', [
            'user_id' => $userId,
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'parish_id' => $parishId,
            'first_name' => 'Portal',
            'last_name' => 'Account ' . $suffix,
            'portal_access' => 'enabled',
        ]);
        foreach ($groups as $group) {
            $this->insertRow('auth_groups_users', [
                'user_id' => $userId,
                'group' => $group,
                'created_at' => $now,
            ]);
        }

        return ['userId' => $userId, 'personId' => $personId];
    }

    private function postBootstrapAffiliationStatus(int $parishId, int $affiliationId, string $status, ?string $reason = null)
    {
        $body = ['membership_status' => $status];
        if ($reason !== null) {
            $body['reason'] = $reason;
        }

        return $this->withHeaders([
            csrf_header() => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->withBodyFormat('form')->post(
            'diocese/parishes/' . $parishId . '/affiliations/' . $affiliationId . '/status',
            $body
        );
    }

    private function assertAffiliationMembershipStatus(int $affiliationId, string $expected): void
    {
        $row = $this->db->table('parish_affiliation')->where('id', $affiliationId)->get()->getRowArray();
        self::assertSame($expected, (string) ($row['membership_status'] ?? ''));
    }

    /**
     * The fund/donation/expense/chart_of_accounts/parish_budget tables predate
     * the migration stream (same fixture pattern as DonationCreationParishAdminTest).
     */
    private function ensureFinanceTables(): void
    {
        CanonicalTestSchema::ensure($this->db);
        $forge = \Config\Database::forge();

        if (! $this->db->tableExists('chart_of_accounts')) {
            $forge->addField([
                'id' => ['type' => 'INTEGER', 'auto_increment' => true],
                'code' => ['type' => 'VARCHAR', 'constraint' => 20],
                'name' => ['type' => 'VARCHAR', 'constraint' => 255],
                'account_type' => ['type' => 'VARCHAR', 'constraint' => 20],
                'category' => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
                'category_id' => ['type' => 'INTEGER', 'null' => true],
                'description' => ['type' => 'TEXT', 'null' => true],
                'allow_budget' => ['type' => 'INTEGER', 'constraint' => 1, 'default' => 1],
                'is_active' => ['type' => 'INTEGER', 'constraint' => 1, 'default' => 1],
                'sort_order' => ['type' => 'INTEGER', 'null' => false, 'default' => 0],
                'scope_type' => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => false, 'default' => 'system'],
                'scope_id' => ['type' => 'INTEGER', 'null' => false, 'default' => 0],
                'parent_account_id' => ['type' => 'INTEGER', 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addKey('id', true);
            $forge->createTable('chart_of_accounts', true);
        }

        if (! $this->db->tableExists('parish_budget')) {
            $forge->addField([
                'id' => ['type' => 'INTEGER', 'auto_increment' => true],
                'parish_id' => ['type' => 'INTEGER', 'null' => false],
                'chart_account_id' => ['type' => 'INTEGER', 'null' => false],
                'fiscal_year' => ['type' => 'INTEGER', 'null' => false],
                'budget_amount' => ['type' => 'DECIMAL', 'constraint' => '12,2', 'default' => 0],
                'created_by' => ['type' => 'INTEGER', 'null' => true],
                'updated_by' => ['type' => 'INTEGER', 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addKey('id', true);
            $forge->createTable('parish_budget', true);
        }

        if (! $this->db->tableExists('fund')) {
            $forge->addField([
                'id' => ['type' => 'INTEGER', 'auto_increment' => true],
                'parish_id' => ['type' => 'INTEGER', 'null' => false],
                'name' => ['type' => 'VARCHAR', 'constraint' => 255],
                'description' => ['type' => 'TEXT', 'null' => true],
                'fund_type' => ['type' => 'VARCHAR', 'constraint' => 20],
                'restriction_purpose' => ['type' => 'TEXT', 'null' => true],
                'chart_account_id' => ['type' => 'INTEGER', 'null' => true],
                'is_active' => ['type' => 'INTEGER', 'constraint' => 1, 'default' => 1],
                'is_locked' => ['type' => 'INTEGER', 'constraint' => 1, 'default' => 0],
                'created_by' => ['type' => 'INTEGER', 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addKey('id', true);
            $forge->createTable('fund', true);
        }

        if (! $this->db->tableExists('donation')) {
            $forge->addField([
                'id' => ['type' => 'INTEGER', 'auto_increment' => true],
                'parish_id' => ['type' => 'INTEGER', 'null' => false],
                'fund_id' => ['type' => 'INTEGER', 'null' => false],
                'user_id' => ['type' => 'INTEGER', 'null' => true],
                'amount' => ['type' => 'TEXT', 'null' => false],
                'date' => ['type' => 'DATE'],
                'category' => ['type' => 'VARCHAR', 'constraint' => 100, 'default' => 'offering'],
                'chart_account_id' => ['type' => 'INTEGER', 'null' => true],
                'payment_method' => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => true],
                'notes' => ['type' => 'TEXT', 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
                'deleted_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addKey('id', true);
            $forge->createTable('donation', true);
        }

        if (! $this->db->tableExists('expense')) {
            $forge->addField([
                'id' => ['type' => 'INTEGER', 'auto_increment' => true],
                'parish_id' => ['type' => 'INTEGER', 'null' => false],
                'fund_id' => ['type' => 'INTEGER', 'null' => true],
                'amount' => ['type' => 'DECIMAL', 'constraint' => '12,2', 'default' => 0],
                'date' => ['type' => 'DATE', 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addKey('id', true);
            $forge->createTable('expense', true);
        }
    }

    /**
     * Seed one active, budgetable income account and one expense account that
     * are visible to every parish through the system chart-of-accounts scope.
     *
     * @return array{income:int, expense:int}
     */
    private function seedBudgetableChartAccounts(int $parishId): array
    {
        $this->ensureFinanceTables();
        $suffix = substr(uniqid(), -6);
        $now = date('Y-m-d H:i:s');

        $incomeId = $this->insertRow('chart_of_accounts', [
            'code' => 'IN' . $suffix,
            'name' => 'Budget Income P' . $parishId . ' ' . $suffix,
            'account_type' => 'income',
            'category' => 'income',
            'category_id' => null,
            'allow_budget' => 1,
            'is_active' => 1,
            'sort_order' => 10,
            'scope_type' => 'system',
            'scope_id' => 0,
            'parent_account_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $expenseId = $this->insertRow('chart_of_accounts', [
            'code' => 'EX' . $suffix,
            'name' => 'Budget Expense P' . $parishId . ' ' . $suffix,
            'account_type' => 'expense',
            'category' => 'expense',
            'category_id' => null,
            'allow_budget' => 1,
            'is_active' => 1,
            'sort_order' => 20,
            'scope_type' => 'system',
            'scope_id' => 0,
            'parent_account_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return ['income' => $incomeId, 'expense' => $expenseId];
    }

    private function ensureSacramentalParticipantTable(): void
    {
        if ($this->db->tableExists('sacramental_participant')) {
            return;
        }

        $forge = \Config\Database::forge();
        $forge->addField([
            'id'                    => ['type' => 'INTEGER', 'auto_increment' => true],
            'sacramental_record_id' => ['type' => 'INTEGER', 'null' => false],
            'person_id'             => ['type' => 'INTEGER', 'null' => false],
            'participant_role'      => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => false],
            'created_at'            => ['type' => 'DATETIME', 'null' => true],
            'updated_at'            => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('sacramental_participant', true);
    }

    private function insertRow(string $table, array $data): int
    {
        $this->db->table($table)->insert($data);
        $id = (int) $this->db->insertID();
        $this->created[$table][] = $id;

        return $id;
    }
}
