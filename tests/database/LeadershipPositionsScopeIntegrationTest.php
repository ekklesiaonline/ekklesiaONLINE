<?php

use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Authentication\AuthenticatorInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Result;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;
use Tests\Support\Database\CanonicalTestSchema;

/**
 * Regression test for the "scope_type must be one of: parish,diocese,province"
 * error when saving a new leadership position from a parish admin's portal.
 *
 * @internal
 */
final class LeadershipPositionsScopeIntegrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    protected function setUp(): void
    {
        parent::setUp();

        helper(['auth', 'form']);
        Services::reset(true);
        CanonicalTestSchema::ensure($this->db);
        $this->resetSharedFixtureTables();
        $this->ensureTablesExist();
    }

    protected function tearDown(): void
    {
        Services::reset(true);

        parent::tearDown();
    }

    public function testDioceseAdminCanOpenDiocesanLeadershipWithoutSelectedParish(): void
    {
        $dioceseId = $this->insertDiocese('Leadership Admin Diocese');
        $adminId = $this->insertUser('leadership.diocese.admin');
        $this->upsertProfile($adminId, 0, $dioceseId);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');

        $response = $this->get('leadership?scope=diocese');

        $response->assertOK();
        $response->assertSee(lang('Leadership.positionsTitle'));
    }

    public function testDioceseAdminListingExcludesAnotherDioceseAndRejectsForeignSelectedParish(): void
    {
        $ownDiocese = $this->insertDiocese('Leadership Own Diocese');
        $otherDiocese = $this->insertDiocese('Leadership Other Diocese');
        $ownParish = $this->insertParish($ownDiocese, 'Leadership Own Parish');
        $otherParish = $this->insertParish($otherDiocese, 'Leadership Other Parish');
        $adminId = $this->insertUser('leadership.scoped.diocese.admin');
        $this->upsertProfile($adminId, $ownParish, $ownDiocese);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');

        foreach ([[$ownDiocese, 'Own Diocesan Office'], [$otherDiocese, 'Foreign Diocesan Office']] as [$diocese, $title]) {
            $subject = $this->insertUser('subject.' . strtolower(str_replace(' ', '.', $title)));
            $this->upsertProfile($subject, 0, $diocese);
            $this->db->table('leadership_position')->insert([
                'user_id' => $subject, 'scope_type' => 'diocese',
                'diocese_id' => $diocese, 'title' => $title, 'active' => 1,
            ]);
        }

        $response = $this->get('leadership?scope=diocese');
        $response->assertOK();
        $response->assertSee('Own Diocesan Office');
        $response->assertDontSee('Foreign Diocesan Office');

        $foreignParishResponse = $this->withSession(['selected_parish_id' => $otherParish])
            ->get('leadership?scope=parish');
        $foreignParishResponse->assertStatus(403);

        $this->db->table('parish')->where('id', $otherParish)->update(['deleted_at' => date('Y-m-d H:i:s')]);
        $this->withSession(['selected_parish_id' => $otherParish])
            ->get('leadership?scope=parish')->assertStatus(403);
    }

    public function testDioceseAdminCanFilterParishLeadershipWithoutSwitchingWorkingParish(): void
    {
        $dioceseId = $this->insertDiocese('Filter Diocese');
        $workingParish = $this->insertParish($dioceseId, 'Working Parish');
        $targetParish = $this->insertParish($dioceseId, 'Target Parish');
        $adminId = $this->insertUser('leadership.filter.admin');
        $this->upsertProfile($adminId, $workingParish, $dioceseId);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');

        foreach ([[$workingParish, 'Working Parish Office'], [$targetParish, 'Target Parish Office']] as [$parishId, $title]) {
            $subject = $this->insertUser('filter.subject.' . $parishId);
            $this->upsertProfile($subject, $parishId, $dioceseId);
            $this->db->table('leadership_position')->insert([
                'user_id' => $subject, 'scope_type' => 'parish',
                'parish_id' => $parishId, 'title' => $title, 'active' => 1,
            ]);
        }

        session()->start();
        $response = $this->withSession(['selected_parish_id' => $workingParish])
            ->get('leadership?scope=parish&parish_id=' . $targetParish);
        $response->assertOK();
        $response->assertSee('Target Parish Office');
        $response->assertDontSee('Working Parish Office');
        $response->assertSee('leadershipFilterParish');
        $response->assertSee('Parish: Target Parish');
        $response->assertSessionHas('selected_parish_id', $workingParish);

        $fallback = $this->withSession(['selected_parish_id' => $workingParish])
            ->get('leadership?scope=parish');
        $fallback->assertOK();
        $fallback->assertSee('Working Parish Office');
        $fallback->assertDontSee('Target Parish Office');
        $fallback->assertSee('Current parish context — Working Parish');
    }

    public function testParishFilterPaginationPreservesScopeAndParish(): void
    {
        $dioceseId = $this->insertDiocese('Pagination Filter Diocese');
        $workingParish = $this->insertParish($dioceseId, 'Pagination Working Parish');
        $targetParish = $this->insertParish($dioceseId, 'Pagination Target Parish');
        $adminId = $this->insertUser('leadership.pagination.filter.admin');
        $this->upsertProfile($adminId, $workingParish, $dioceseId);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');
        $subject = $this->insertUser('leadership.pagination.subject');
        $this->upsertProfile($subject, $targetParish, $dioceseId);

        for ($i = 0; $i < 11; $i++) {
            $this->db->table('leadership_position')->insert([
                'user_id' => $subject, 'scope_type' => 'parish',
                'parish_id' => $targetParish, 'title' => 'Paged Office ' . $i, 'active' => 1,
            ]);
        }

        $response = $this->withSession(['selected_parish_id' => $workingParish])
            ->get('leadership?scope=parish&parish_id=' . $targetParish . '&per_page=10');
        $response->assertOK();
        $response->assertSee('Paged Office 0');
        $response->assertSee('parish_id=' . $targetParish . '&amp;scope=parish');
        $response->assertSee('per_page=25');
        $response->assertDontSee('parish_id=' . $workingParish . '&amp;scope=parish');
    }

    public function testParishScopeEmptyStateNamesSelectedParishAndEscapesMarkup(): void
    {
        $dioceseId = $this->insertDiocese('Empty State Diocese');
        $emptyParish = $this->insertParish($dioceseId, 'Empty Parish <script>alert(1)</script>');
        $adminId = $this->insertUser('leadership.empty.state.admin');
        $this->upsertProfile($adminId, $emptyParish, $dioceseId);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');

        $response = $this->withSession(['selected_parish_id' => $emptyParish])
            ->get('leadership?scope=parish&parish_id=' . $emptyParish);

        $response->assertOK();
        $body = $response->getBody();
        self::assertStringContainsString('No leadership positions found for parish', $body);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $body);
        self::assertStringNotContainsString('<script>alert(1)</script>', $body);
    }

    public function testClergyParishOfficeAppearsUnderExplicitParishFilter(): void
    {
        // Mirrors the production report: a diocesan admin whose working
        // parish differs from the target parish must still see that
        // parish's clergy office (e.g. a Vicar) via the page-local filter.
        $dioceseId = $this->insertDiocese('Vicar Filter Diocese');
        $workingParish = $this->insertParish($dioceseId, 'Vicar Working Parish');
        $targetParish = $this->insertParish($dioceseId, 'Vicar Target Parish');
        $adminId = $this->insertUser('leadership.vicar.admin');
        $this->upsertProfile($adminId, $workingParish, $dioceseId);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');

        $subject = $this->insertUser('leadership.vicar.subject');
        $this->upsertProfile($subject, $targetParish, $dioceseId);
        $this->db->table('profile')->where('user_id', $subject)
            ->update(['first_name' => 'Juan', 'last_name' => 'Rosario']);
        $this->db->table('leadership_position')->insert([
            'user_id' => $subject, 'scope_type' => 'parish',
            'parish_id' => $targetParish, 'title' => 'Vicar',
            'role_code' => 'vicar', 'role_category' => 'clergy',
            'clergy_order' => 'priest', 'active' => 1,
            'approved_by_user_id' => $adminId,
            'approved_at' => date('Y-m-d H:i:s'),
            'approval_evidence_reference' => 'diocesan-appointment-register',
        ]);

        session()->start();
        $response = $this->withSession(['selected_parish_id' => $workingParish])
            ->get('leadership?scope=parish&parish_id=' . $targetParish);

        $response->assertOK();
        $response->assertSee('Vicar');
        $response->assertSee('Juan Rosario');
        $response->assertSee('Parish: Vicar Target Parish');
        $response->assertSessionHas('selected_parish_id', $workingParish);
    }

    public function testDeaneryScopeListsOnlyOwnDioceseDeaneryOffices(): void
    {
        $dioceseId = $this->insertDiocese('Deanery Scope Diocese');
        $otherDioceseId = $this->insertDiocese('Deanery Foreign Diocese');
        $ownParish = $this->insertParish($dioceseId, 'Deanery Scope Parish');
        $ownDeanery = $this->insertDeanery($dioceseId, 'Own Deanery');
        $foreignDeanery = $this->insertDeanery($otherDioceseId, 'Foreign Deanery');
        $adminId = $this->insertUser('leadership.deanery.admin');
        $this->upsertProfile($adminId, $ownParish, $dioceseId);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');

        $positions = [
            ['scope_type' => 'deanery', 'deanery_id' => $ownDeanery, 'title' => 'Own Deanery Office'],
            ['scope_type' => 'deanery', 'deanery_id' => $foreignDeanery, 'title' => 'Foreign Deanery Office'],
            ['scope_type' => 'parish', 'parish_id' => $ownParish, 'title' => 'Parish Office Not Deanery'],
            ['scope_type' => 'diocese', 'diocese_id' => $dioceseId, 'title' => 'Diocesan Office Not Deanery'],
        ];
        foreach ($positions as $index => $position) {
            $subject = $this->insertUser('leadership.deanery.subject.' . $index);
            $this->upsertProfile($subject, $ownParish, $dioceseId);
            $this->db->table('leadership_position')->insert($position + [
                'user_id' => $subject, 'active' => 1,
            ]);
        }

        $response = $this->get('leadership?scope=deanery');
        $response->assertOK();
        $response->assertSee('Own Deanery Office');
        $response->assertDontSee('Foreign Deanery Office');
        $response->assertDontSee('Parish Office Not Deanery');
        $response->assertDontSee('Diocesan Office Not Deanery');

        // Deanery scope is a diocesan-admin view; parish operators are denied.
        $parishAdminId = $this->insertUser('leadership.deanery.parishadmin');
        $this->upsertProfile($parishAdminId, $ownParish, $dioceseId);
        $this->injectLeadershipAuth($parishAdminId, 'parishadmin');
        $this->get('leadership?scope=deanery')->assertStatus(403);
    }

    public function testUnrecognizedScopeParamFallsBackToParishScope(): void
    {
        $dioceseId = $this->insertDiocese('Scope Fallback Diocese');
        $parishId = $this->insertParish($dioceseId, 'Scope Fallback Parish');
        $adminId = $this->insertUser('leadership.scope.fallback.admin');
        $this->upsertProfile($adminId, $parishId, $dioceseId);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');
        $subject = $this->insertUser('leadership.scope.fallback.subject');
        $this->upsertProfile($subject, $parishId, $dioceseId);
        $this->db->table('leadership_position')->insert([
            'user_id' => $subject, 'scope_type' => 'parish',
            'parish_id' => $parishId, 'title' => 'Fallback Parish Office', 'active' => 1,
        ]);
        session()->start();

        // Province is a valid stored scope_type but has no listing scope on
        // this page; unknown/case-mismatched values normalize to parish.
        foreach (['scope=bogus', 'scope=province', 'scope=DEANERY', 'scope='] as $query) {
            $response = $this->withSession(['selected_parish_id' => $parishId])
                ->get('leadership?' . $query);
            $response->assertOK();
            $response->assertSee('Fallback Parish Office');
        }
    }

    public function testParishIdParamIsIgnoredOutsideParishScope(): void
    {
        $ownDiocese = $this->insertDiocese('Ignored Filter Own Diocese');
        $otherDiocese = $this->insertDiocese('Ignored Filter Foreign Diocese');
        $foreignParish = $this->insertParish($otherDiocese, 'Ignored Filter Foreign Parish');
        $adminId = $this->insertUser('leadership.ignored.filter.admin');
        $this->upsertProfile($adminId, 0, $ownDiocese);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');
        $subject = $this->insertUser('leadership.ignored.filter.subject');
        $this->upsertProfile($subject, 0, $ownDiocese);
        $this->db->table('leadership_position')->insert([
            'user_id' => $subject, 'scope_type' => 'diocese',
            'diocese_id' => $ownDiocese, 'title' => 'Diocesan Scope Office', 'active' => 1,
        ]);

        // parish_id only applies to scope=parish; on other scopes it is
        // ignored rather than applied as a cross-scope filter.
        $response = $this->get('leadership?scope=diocese&parish_id=' . $foreignParish);
        $response->assertOK();
        $response->assertSee('Diocesan Scope Office');
    }

    public function testPerPageWhitelistFallsBackAndPageClamps(): void
    {
        $dioceseId = $this->insertDiocese('PerPage Diocese');
        $parishId = $this->insertParish($dioceseId, 'PerPage Parish');
        $adminId = $this->insertUser('leadership.perpage.admin');
        $this->upsertProfile($adminId, $parishId, $dioceseId);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');
        $subject = $this->insertUser('leadership.perpage.subject');
        $this->upsertProfile($subject, $parishId, $dioceseId);

        for ($i = 0; $i < 11; $i++) {
            $this->db->table('leadership_position')->insert([
                'user_id' => $subject, 'scope_type' => 'parish',
                'parish_id' => $parishId, 'title' => sprintf('Office %02d', $i), 'active' => 1,
            ]);
        }
        session()->start();

        // Non-whitelisted sizes fall back to the 10-row default.
        foreach (['per_page=999', 'per_page=abc', 'per_page=0'] as $query) {
            $response = $this->withSession(['selected_parish_id' => $parishId])
                ->get('leadership?scope=parish&' . $query);
            $response->assertOK();
            $response->assertSee('Page 1 / 2');
            $response->assertDontSee('Office 10');
        }

        // A whitelisted size shows every row on one page (footer hidden).
        $response = $this->withSession(['selected_parish_id' => $parishId])
            ->get('leadership?scope=parish&per_page=25');
        $response->assertOK();
        $response->assertSee('Office 10');
        $response->assertSee('name="per_page" value="25"');

        // Out-of-range pages clamp to the last page instead of erroring.
        $response = $this->withSession(['selected_parish_id' => $parishId])
            ->get('leadership?scope=parish&per_page=10&page=99');
        $response->assertOK();
        $response->assertSee('Page 2 / 2');
        $response->assertSee('Office 10');
    }

    public function testFreshDioceseAdminSessionDefaultsToAnActiveParish(): void
    {
        $dioceseId = $this->insertDiocese('Default Parish Diocese');
        $deletedParish = $this->insertParish($dioceseId, 'Deleted Default Parish');
        $activeParish = $this->insertParish($dioceseId, 'Active Default Parish');
        $this->db->table('parish')->where('id', $deletedParish)->update(['deleted_at' => date('Y-m-d H:i:s')]);
        $adminId = $this->insertUser('leadership.default.parish.admin');
        $this->upsertProfile($adminId, 0, $dioceseId);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');
        $subject = $this->insertUser('leadership.default.parish.subject');
        $this->upsertProfile($subject, $activeParish, $dioceseId);
        $this->db->table('leadership_position')->insert([
            'user_id' => $subject, 'scope_type' => 'parish',
            'parish_id' => $activeParish, 'title' => 'Active Default Office', 'active' => 1,
        ]);
        session()->start();
        session()->remove('selected_parish_id');
        session()->remove('default_parish_id');

        $response = $this->get('leadership');

        $response->assertOK();
        $response->assertSee('Active Default Office');
        $response->assertSessionMissing('selected_parish_id');
        $response->assertSessionHas('default_parish_id', $activeParish);
    }

    public function testDeletedWorkingParishUsesPageLocalFallback(): void
    {
        $dioceseId = $this->insertDiocese('Deleted Working Parish Diocese');
        $deletedParish = $this->insertParish($dioceseId, 'Deleted Working Parish');
        $activeParish = $this->insertParish($dioceseId, 'Active Working Fallback');
        $this->db->table('parish')->where('id', $deletedParish)->update(['deleted_at' => date('Y-m-d H:i:s')]);
        $adminId = $this->insertUser('leadership.deleted.working.admin');
        $this->upsertProfile($adminId, 0, $dioceseId);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');
        $subject = $this->insertUser('leadership.deleted.working.subject');
        $this->upsertProfile($subject, $activeParish, $dioceseId);
        $this->db->table('leadership_position')->insert([
            'user_id' => $subject, 'scope_type' => 'parish',
            'parish_id' => $activeParish, 'title' => 'Fallback Parish Office', 'active' => 1,
        ]);
        session()->start();

        $response = $this->withSession(['selected_parish_id' => $deletedParish])->get('leadership?scope=parish');

        $response->assertOK();
        $response->assertSee('Fallback Parish Office');
        $response->assertSessionHas('selected_parish_id', $deletedParish);
        $this->withSession(['selected_parish_id' => $deletedParish])
            ->get('leadership?scope=parish&parish_id=' . $deletedParish)->assertStatus(403);
    }

    public function testDeletedWorkingParishWithoutActiveFallbackShowsDiocesanLeadership(): void
    {
        $dioceseId = $this->insertDiocese('No Active Parish Diocese');
        $deletedParish = $this->insertParish($dioceseId, 'Only Deleted Parish');
        $this->db->table('parish')->where('id', $deletedParish)->update(['deleted_at' => date('Y-m-d H:i:s')]);
        $adminId = $this->insertUser('leadership.no.active.parish.admin');
        $this->upsertProfile($adminId, 0, $dioceseId);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');
        $subject = $this->insertUser('leadership.no.active.parish.subject');
        $this->upsertProfile($subject, 0, $dioceseId);
        $this->db->table('leadership_position')->insert([
            'user_id' => $subject, 'scope_type' => 'diocese',
            'diocese_id' => $dioceseId, 'title' => 'Diocesan Fallback Office', 'active' => 1,
        ]);
        session()->start();

        $response = $this->withSession(['selected_parish_id' => $deletedParish])->get('leadership');

        $response->assertOK();
        $response->assertSee('Diocesan Fallback Office');
        $response->assertSessionHas('selected_parish_id', $deletedParish);
    }

    public function testExplicitParishScopeWithDeletedWorkingParishAndNoFallbackIsForbidden(): void
    {
        $dioceseId = $this->insertDiocese('Explicit Scope Diocese');
        $deletedParish = $this->insertParish($dioceseId, 'Explicit Scope Deleted Parish');
        $this->db->table('parish')->where('id', $deletedParish)->update(['deleted_at' => date('Y-m-d H:i:s')]);
        $adminId = $this->insertUser('leadership.explicit.scope.admin');
        $this->upsertProfile($adminId, 0, $dioceseId);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');
        session()->start();

        $this->withSession(['selected_parish_id' => $deletedParish])
            ->get('leadership?scope=parish')->assertStatus(403);
    }

    public function testUnfilteredLeadershipFallsBackWhenStoredDefaultParishIsDeleted(): void
    {
        $dioceseId = $this->insertDiocese('Stale Default Parish Diocese');
        $deletedParish = $this->insertParish($dioceseId, 'Stale Default Parish');
        $activeParish = $this->insertParish($dioceseId, 'Live Fallback Parish');
        $this->db->table('parish')->where('id', $deletedParish)->update(['deleted_at' => date('Y-m-d H:i:s')]);
        $adminId = $this->insertUser('leadership.stale.default.admin');
        $this->upsertProfile($adminId, 0, $dioceseId);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');
        $subject = $this->insertUser('leadership.stale.default.subject');
        $this->upsertProfile($subject, $activeParish, $dioceseId);
        $this->db->table('leadership_position')->insert([
            'user_id' => $subject, 'scope_type' => 'parish',
            'parish_id' => $activeParish, 'title' => 'Live Fallback Office', 'active' => 1,
        ]);
        session()->start();

        $response = $this->withSession(['default_parish_id' => $deletedParish])->get('leadership');

        $response->assertOK();
        $response->assertSee('Live Fallback Office');
        $response->assertSessionHas('default_parish_id', $activeParish);
    }

    public function testUnfilteredLeadershipShowsDiocesanScopeWhenDeletedDefaultLeavesNoParish(): void
    {
        $dioceseId = $this->insertDiocese('Only Deleted Parish Diocese');
        $deletedParish = $this->insertParish($dioceseId, 'Only Deleted Default Parish');
        $this->db->table('parish')->where('id', $deletedParish)->update(['deleted_at' => date('Y-m-d H:i:s')]);
        $adminId = $this->insertUser('leadership.only.deleted.admin');
        $this->upsertProfile($adminId, 0, $dioceseId);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');
        $subject = $this->insertUser('leadership.only.deleted.subject');
        $this->upsertProfile($subject, 0, $dioceseId);
        $this->db->table('leadership_position')->insert([
            'user_id' => $subject, 'scope_type' => 'diocese',
            'diocese_id' => $dioceseId, 'title' => 'Diocesan Only Office', 'active' => 1,
        ]);
        session()->start();

        $response = $this->withSession(['default_parish_id' => $deletedParish])->get('leadership');

        $response->assertOK();
        $response->assertSee('Diocesan Only Office');
    }

    public function testUnfilteredLeadershipFallsBackWhenSelectedParishIsDeletedOutsideDiocese(): void
    {
        $ownDiocese = $this->insertDiocese('Stale Selection Own Diocese');
        $foreignDiocese = $this->insertDiocese('Stale Selection Foreign Diocese');
        $foreignParish = $this->insertParish($foreignDiocese, 'Stale Foreign Parish');
        $this->db->table('parish')->where('id', $foreignParish)->update(['deleted_at' => date('Y-m-d H:i:s')]);
        $adminId = $this->insertUser('leadership.stale.selection.admin');
        $this->upsertProfile($adminId, 0, $ownDiocese);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');
        $subject = $this->insertUser('leadership.stale.selection.subject');
        $this->upsertProfile($subject, 0, $ownDiocese);
        $this->db->table('leadership_position')->insert([
            'user_id' => $subject, 'scope_type' => 'diocese',
            'diocese_id' => $ownDiocese, 'title' => 'Own Diocesan Office', 'active' => 1,
        ]);
        session()->start();

        $response = $this->withSession(['selected_parish_id' => $foreignParish])->get('leadership');

        $response->assertOK();
        $response->assertSee('Own Diocesan Office');
    }

    public function testUnfilteredLeadershipRendersWhenParishAdminParishIsDeleted(): void
    {
        $dioceseId = $this->insertDiocese('Deleted Parishadmin Parish Diocese');
        $deletedParish = $this->insertParish($dioceseId, 'Deleted Parishadmin Parish');
        $this->db->table('parish')->where('id', $deletedParish)->update(['deleted_at' => date('Y-m-d H:i:s')]);
        $adminId = $this->insertUser('leadership.deleted.parishadmin.admin');
        $this->upsertProfile($adminId, $deletedParish, $dioceseId);
        $this->injectLeadershipAuth($adminId, 'parishadmin');
        $subject = $this->insertUser('leadership.deleted.parishadmin.subject');
        $this->upsertProfile($subject, $deletedParish, $dioceseId);
        $this->db->table('leadership_position')->insert([
            'user_id' => $subject, 'scope_type' => 'parish',
            'parish_id' => $deletedParish, 'title' => 'Deleted Parish Office', 'active' => 1,
        ]);
        session()->start();

        $response = $this->get('leadership');

        $response->assertOK();
        $response->assertSee('Deleted Parish Office');
    }

    public function testParishLeadershipFilterRejectsInvalidAndForeignParishes(): void
    {
        $ownDiocese = $this->insertDiocese('Filter Own Diocese');
        $otherDiocese = $this->insertDiocese('Filter Foreign Diocese');
        $ownParish = $this->insertParish($ownDiocese, 'Filter Own Parish');
        $foreignParish = $this->insertParish($otherDiocese, 'Filter Foreign Parish');
        $deletedParish = $this->insertParish($ownDiocese, 'Filter Deleted Parish');
        $this->db->table('parish')->where('id', $deletedParish)->update(['deleted_at' => date('Y-m-d H:i:s')]);
        $adminId = $this->insertUser('leadership.invalid.filter.admin');
        $this->upsertProfile($adminId, $ownParish, $ownDiocese);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');

        foreach (['parish_id=0', 'parish_id=-1', 'parish_id=', 'parish_id=abc', 'parish_id=1.5',
            'parish_id[]=1', 'parish_id=999999999', 'parish_id=' . $foreignParish,
            'parish_id=' . $deletedParish, 'parish_id=%205', 'parish_id=5%20'] as $query) {
            $this->withSession(['selected_parish_id' => $ownParish])
                ->get('leadership?scope=parish&' . $query)->assertStatus(403);
        }
    }

    public function testParishAdminCannotOverrideWorkingParishThroughListingFilter(): void
    {
        $dioceseId = $this->insertDiocese('Parish Filter Diocese');
        $ownParish = $this->insertParish($dioceseId, 'Parish Filter Own');
        $otherParish = $this->insertParish($dioceseId, 'Parish Filter Other');
        $adminId = $this->insertUser('leadership.parish.filter.admin');
        $this->upsertProfile($adminId, $ownParish, $dioceseId);
        $this->injectLeadershipAuth($adminId, 'parishadmin');

        $this->get('leadership?scope=parish&parish_id=' . $otherParish)->assertStatus(403);
        $this->get('leadership?scope=parish&parish_id=' . $ownParish)->assertOK();

        $ownListing = $this->get('leadership?scope=parish');
        $ownListing->assertOK();
        $ownListing->assertDontSee('leadershipFilterParish');
        $ownListing->assertSee('Parish: Parish Filter Own');
    }

    public function testOtherParishOperatorRoutesRemainClosedToDiocesanAdmin(): void
    {
        $dioceseId = $this->insertDiocese('Boundary Diocese');
        $adminId = $this->insertUser('leadership.boundary.diocese.admin');
        $this->upsertProfile($adminId, 0, $dioceseId);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');

        $response = $this->get('members');
        self::assertSame('/dashboard', parse_url((string) $response->getRedirectUrl(), PHP_URL_PATH));
    }

    public function testDioceseAdminWithoutAnAssignedDioceseCannotUseSelectedParishAsJurisdiction(): void
    {
        $dioceseId = $this->insertDiocese('Unassigned Diocese');
        $parishId = $this->insertParish($dioceseId, 'Unassigned Parish');
        $adminId = $this->insertUser('leadership.unassigned.diocese.admin');
        $this->upsertProfile($adminId, 0, 0);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');

        $response = $this->withSession(['selected_parish_id' => $parishId])
            ->get('leadership?scope=diocese');

        $response->assertStatus(403);
        $this->get('leadership?scope=parish&parish_id=' . $parishId)->assertStatus(403);
    }

    public function testDioceseAdminCanCreateOwnParishPositionButNotForeignParishPosition(): void
    {
        $dioceseId = $this->insertDiocese('Appointment Diocese');
        $otherDioceseId = $this->insertDiocese('Foreign Appointment Diocese');
        $parishId = $this->insertParish($dioceseId, 'Appointment Parish');
        $otherParishId = $this->insertParish($otherDioceseId, 'Foreign Appointment Parish');
        $adminId = $this->insertUser('appointment.diocese.admin');
        $this->upsertProfile($adminId, $parishId, $dioceseId);
        $this->injectLeadershipAuth($adminId, 'dioceseadmin');
        $this->grantRectorAuthority($adminId, $parishId, $dioceseId);

        $memberId = $this->insertUser('appointment.warden.member');
        $this->upsertProfile($memberId, $parishId, $dioceseId);
        $this->db->table('person')->insert(['first_name' => 'Lay', 'last_name' => 'Warden']);
        $personId = (int) $this->db->insertID();
        $this->db->table('user_person')->insert([
            'user_id' => $memberId, 'person_id' => $personId, 'is_primary' => 1,
        ]);
        $this->db->table('profile')->where('user_id', $memberId)->update(['person_id' => $personId]);
        $this->db->table('person_membership_details')->insert([
            'person_id' => $personId, 'parish_id' => $parishId,
            'is_baptized' => 1, 'good_standing_override' => 1,
        ]);

        $payload = [
            'user_id' => $memberId, 'scope_type' => 'parish', 'title' => 'Parish Warden',
            'role_category' => 'lay_staff', 'role_code' => 'warden', 'active' => 1,
        ];
        $allowed = $this->withSession(['selected_parish_id' => $parishId])
            ->withHeaders($this->withCsrfHeaders([]))->withBodyFormat('form')
            ->post('leadership/store', $payload);
        self::assertSame('/leadership', parse_url((string) $allowed->getRedirectUrl(), PHP_URL_PATH));
        self::assertNull(session('error'));

        $denied = $this->withSession(['selected_parish_id' => $otherParishId])
            ->withHeaders($this->withCsrfHeaders([]))->withBodyFormat('form')
            ->post('leadership/store', $payload);
        self::assertNotNull(session('error'), (string) $denied->getRedirectUrl());

        $positions = $this->db->table('leadership_position')->where('user_id', $memberId)->get()->getResultArray();
        self::assertCount(1, $positions);
        self::assertSame($parishId, (int) $positions[0]['parish_id']);
    }

    public function testStoringParishScopeLeadershipPositionSucceeds(): void
    {
        $dioceseId = $this->insertDiocese('Leadership Test Diocese');
        $parishId = $this->insertParish($dioceseId, 'Leadership Test Parish');

        $adminId = $this->insertUser('leadership.scope.admin');
        $this->upsertProfile($adminId, $parishId, $dioceseId);
        $this->injectLeadershipAuth($adminId);
        $this->grantRectorAuthority($adminId, $parishId, $dioceseId);

        $memberId = $this->insertUser('leadership.scope.member');
        $this->upsertProfile($memberId, $parishId, $dioceseId);
        $this->db->table('person')->insert(['first_name' => 'Warden', 'last_name' => 'Test']);
        $personId = (int) $this->db->insertID();
        $this->db->table('user_person')->insert([
            'user_id' => $memberId, 'person_id' => $personId, 'is_primary' => 1,
        ]);
        $this->db->table('profile')->where('user_id', $memberId)->update(['person_id' => $personId]);
        $this->db->table('person_membership_details')->insert([
            'person_id' => $personId, 'parish_id' => $parishId,
            'is_baptized' => 1, 'good_standing_override' => 1,
        ]);

        $response = $this->withHeaders($this->withCsrfHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
        ]))->withBodyFormat('form')->post('leadership/store', [
            'user_id' => $memberId,
            'scope_type' => 'parish',
            'title' => 'Parish Warden',
            'role_category' => 'lay_staff',
            'role_code' => 'warden',
            'active' => 1,
        ]);

        $this->assertSame('/leadership', parse_url((string) $response->getRedirectUrl(), PHP_URL_PATH), (string) $response->getRedirectUrl());
        $this->assertNull(session('error'));

        $stored = $this->db->table('leadership_position')
            ->where('user_id', $memberId)
            ->get()
            ->getRowArray();

        $this->assertNotNull($stored);
        $this->assertSame('parish', $stored['scope_type']);
        $this->assertSame($parishId, (int) $stored['parish_id']);
    }

    public function testStoringPositionForMemberWithoutPortalAccessIsRejected(): void
    {
        $dioceseId = $this->insertDiocese('Leadership NoPortal Diocese');
        $parishId = $this->insertParish($dioceseId, 'Leadership NoPortal Parish');

        $adminId = $this->insertUser('leadership.noportal.admin');
        $this->upsertProfile($adminId, $parishId, $dioceseId);
        $this->injectLeadershipAuth($adminId);
        $this->grantRectorAuthority($adminId, $parishId, $dioceseId);

        // Non-portal person shape: a users row exists (so is_not_unique
        // passes) but there is no login identity and no enabled access.
        $memberId = $this->insertUserRowOnly('leadership.noportal.member');
        $this->upsertProfile($memberId, $parishId, $dioceseId, 'none');

        $this->withHeaders($this->withCsrfHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
        ]))->withBodyFormat('form')->post('leadership/store', [
            'user_id' => $memberId,
            'scope_type' => 'parish',
            'title' => 'Parish Warden',
            'role_category' => 'clergy',
            'active' => 1,
        ]);

        $this->assertNotNull(session('error'));
        $this->assertNull(
            $this->db->table('leadership_position')->where('user_id', $memberId)->get()->getRowArray()
        );
    }

    public function testStoringLayPositionWithoutGoodStandingIsRejected(): void
    {
        $dioceseId = $this->insertDiocese('Leadership Lay Diocese');
        $parishId = $this->insertParish($dioceseId, 'Leadership Lay Parish');

        $adminId = $this->insertUser('leadership.lay.admin');
        $this->upsertProfile($adminId, $parishId, $dioceseId);
        $this->injectLeadershipAuth($adminId);
        $this->grantRectorAuthority($adminId, $parishId, $dioceseId);

        // Portal-enabled member with no baptism/standing data — a lay
        // appointment must fail the standing block even though portal
        // access is fine.
        $memberId = $this->insertUser('leadership.lay.member');
        $this->upsertProfile($memberId, $parishId, $dioceseId);

        $this->withHeaders($this->withCsrfHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
        ]))->withBodyFormat('form')->post('leadership/store', [
            'user_id' => $memberId,
            'scope_type' => 'parish',
            'title' => 'Vestry Member',
            'active' => 1,
        ]);

        $this->assertNotNull(session('error'));
        $this->assertNull(
            $this->db->table('leadership_position')->where('user_id', $memberId)->get()->getRowArray()
        );
    }

    public function testReactivatingPositionForMemberWithoutPortalAccessIsRejected(): void
    {
        $dioceseId = $this->insertDiocese('Leadership Reactivate Diocese');
        $parishId = $this->insertParish($dioceseId, 'Leadership Reactivate Parish');

        $adminId = $this->insertUser('leadership.reactivate.admin');
        $this->upsertProfile($adminId, $parishId, $dioceseId);
        $this->injectLeadershipAuth($adminId);
        $this->grantRectorAuthority($adminId, $parishId, $dioceseId);

        $memberId = $this->insertUserRowOnly('leadership.reactivate.member');
        $this->upsertProfile($memberId, $parishId, $dioceseId, 'none');

        $this->db->table('leadership_position')->insert([
            'user_id' => $memberId,
            'scope_type' => 'parish',
            'parish_id' => $parishId,
            'title' => 'Former Warden',
            'role_category' => 'clergy',
            'active' => 0,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $positionId = (int) $this->db->insertID();

        $this->withHeaders($this->withCsrfHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
        ]))->withBodyFormat('form')->post('leadership/update/' . $positionId, [
            'title' => 'Former Warden',
            'active' => 1,
        ]);

        $this->assertNotNull(session('error'));

        $row = $this->db->table('leadership_position')->where('id', $positionId)->get()->getRowArray();
        $this->assertNotNull($row);
        $this->assertSame(0, (int) $row['active']);
    }

    public function testUpdatingOrdinaryEmploymentTypeAtDioceseScopePreservesOrdinaryAppointment(): void
    {
        $dioceseId = $this->insertDiocese('Ordinary Employment Diocese');
        $approverId = $this->insertUser('ordinary.employment.sysadmin');
        $ordinaryId = $this->insertUser('ordinary.employment.bishop');
        $this->upsertProfile($ordinaryId, 0, $dioceseId);

        $this->db->table('person')->insert([
            'first_name' => 'Bishop',
            'last_name' => 'Ordinary',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $personId = (int) $this->db->insertID();
        $this->db->table('profile')->where('user_id', $ordinaryId)->update(['person_id' => $personId]);
        $this->db->table('user_person')->insert([
            'user_id' => $ordinaryId,
            'person_id' => $personId,
            'is_primary' => 1,
        ]);
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $personId,
            'order_code' => 'bishop',
            'verification_status' => 'verified',
            'verified_by_user_id' => $approverId,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('clergy_canonical_status')->insert([
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'status_code' => 'resident',
            'effective_from' => date('Y-m-d', strtotime('-1 year')),
        ]);

        $startedAt = date('Y-m-d', strtotime('-6 months'));
        $approvedAt = date('Y-m-d H:i:s', strtotime('-6 months'));
        $this->db->table('leadership_position')->insert([
            'user_id' => $ordinaryId,
            'person_id' => $personId,
            'scope_type' => 'diocese',
            'diocese_id' => $dioceseId,
            'title' => 'Diocesan Bishop',
            'role_code' => 'diocesan_bishop',
            'role_category' => 'clergy',
            'clergy_order' => 'bishop',
            'pastoral_in_charge' => 0,
            'employment_type' => null,
            'active' => 1,
            'started_at' => $startedAt,
            'ended_at' => null,
            'approved_by_user_id' => $approverId,
            'approved_at' => $approvedAt,
            'approval_evidence_reference' => 'ordinary-install-register',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $positionId = (int) $this->db->insertID();

        foreach (['clergy.appointment.manage', 'governance.diocese.approve'] as $permission) {
            $this->db->table('clergy_access_grant')->insert([
                'user_id' => $ordinaryId,
                'source_position_id' => $positionId,
                'permission' => $permission,
                'scope_type' => 'diocese',
                'scope_id' => $dioceseId,
                'grant_type' => 'office',
                'granted_by_user_id' => $approverId,
                'starts_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
            ]);
        }

        $this->injectLeadershipAuth($ordinaryId, 'dioceseadmin', [
            'clergy.appointment.manage',
            'governance.diocese.approve',
        ]);

        $indexResp = $this->get('leadership?scope=diocese');
        $indexResp->assertOK();
        $indexResp->assertSee('Diocesan Bishop');

        $updateResp = $this->withHeaders($this->withCsrfHeaders([]))
            ->withBodyFormat('form')
            ->post('leadership/update/' . $positionId, [
                'title' => 'Diocesan Bishop',
                'role_code' => 'diocesan_bishop',
                'role_category' => 'clergy',
                'clergy_order' => 'bishop',
                'employment_type' => 'full_time',
                'started_at' => $startedAt,
                'ended_at' => '',
                'notes' => '',
                'active' => '1',
            ]);

        $updateResp->assertRedirect();
        self::assertNull(session('error'), (string) (session('error') ?? ''));

        $after = $this->db->table('leadership_position')->where('id', $positionId)->get()->getRowArray();
        self::assertNotNull($after);
        self::assertSame('full_time', $after['employment_type']);
        self::assertSame($approvedAt, $after['approved_at']);
        self::assertSame($approverId, (int) $after['approved_by_user_id']);
        self::assertNull($after['revoked_at']);

        self::assertSame(
            2,
            $this->db->table('clergy_access_grant')
                ->where('source_position_id', $positionId)
                ->where('revoked_at IS NULL', null, false)
                ->countAllResults()
        );

        $authz = new \App\Services\ClergyAuthorizationService($this->db);
        self::assertTrue($authz->isCurrentOrdinary($ordinaryId, $dioceseId));
        self::assertTrue($authz->hasInstalledOrdinary($dioceseId));
        self::assertTrue($authz->allows($ordinaryId, 'clergy.appointment.manage', 'diocese', $dioceseId));
    }

    private function withCsrfHeaders(array $headers): array
    {
        $headers[csrf_header()] = csrf_hash();

        return $headers;
    }

    private function injectLeadershipAuth(int $userId, string $group = 'parishadmin', array $extraPermissions = []): void
    {
        if ($this->db->tableExists('auth_groups_users')
            && $this->db->table('auth_groups_users')->where('user_id', $userId)->where('group', $group)->countAllResults() === 0) {
            $this->db->table('auth_groups_users')->insert([
                'user_id' => $userId,
                'group' => $group,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }

        $allowedPermissions = array_values(array_unique(array_merge(
            ['member.edit', 'leadership_position.manage', 'pastoral.parish.manage'],
            $extraPermissions
        )));
        $fakeUser = new class($userId, $group, $allowedPermissions) extends User {
            /** @param list<string> $allowedPermissions */
            public function __construct(private int $idForTest, private string $groupForTest, private array $allowedPermissions)
            {
                parent::__construct([
                    'id' => $idForTest,
                    'username' => 'leadership.scope.user.' . $idForTest,
                    'email' => 'leadership.scope.' . $idForTest . '@example.org',
                ]);
            }

            public function can(string ...$permissions): bool
            {
                foreach ($permissions as $permission) {
                    if (! in_array($permission, $this->allowedPermissions, true)) {
                        return false;
                    }
                }

                return true;
            }

            public function inGroup(string ...$groups): bool
            {
                return in_array($this->groupForTest, $groups, true);
            }
        };

        $auth = new class(config('Auth'), $fakeUser, $userId) extends Auth {
            public function __construct($config, private User $fakeUser, private int $testUserId)
            {
                parent::__construct($config);
            }

            public function getAuthenticator(): AuthenticatorInterface
            {
                return new class($this->fakeUser) implements AuthenticatorInterface {
                    public function __construct(private User $fakeUser) {}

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
                        return $this->fakeUser;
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
                return $this->testUserId;
            }

            public function user(): ?User
            {
                return $this->fakeUser;
            }
        };

        Services::injectMock('auth', $auth);
    }

    private function insertDiocese(string $name): int
    {
        $provinceId = $this->insertProvince($name . ' Province');

        $this->db->table('diocese')->insert([
            'province_id' => $provinceId,
            'name' => $name,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertProvince(string $name): int
    {
        $this->db->table('province')->insert([
            'name' => $name,
            'province_number' => '1',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertParish(int $dioceseId, string $name): int
    {
        $this->db->table('parish')->insert([
            'diocese_id' => $dioceseId,
            'name' => $name,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertDeanery(int $dioceseId, string $name): int
    {
        $this->db->table('deanery')->insert([
            'diocese_id' => $dioceseId,
            'code' => 'D' . $dioceseId,
            'name' => $name,
            'active' => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertUser(string $username): int
    {
        $this->db->table('users')->insert([
            'username' => $username,
            'active' => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $userId = (int) $this->db->insertID();
        $this->db->table('auth_identities')->insert([
            'user_id' => $userId,
            'type' => 'email_password',
            'secret' => strtolower($username) . '@example.test',
            'secret2' => password_hash('StrongPass123', PASSWORD_DEFAULT),
            'force_reset' => 0,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return $userId;
    }

    private function insertUserRowOnly(string $username): int
    {
        $this->db->table('users')->insert([
            'username' => $username,
            'active' => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function upsertProfile(int $userId, int $parishId, int $dioceseId, string $portalAccess = 'enabled'): void
    {
        $this->db->table('profile')->insert([
            'user_id' => $userId,
            'parish_id' => $parishId,
            'diocese_id' => $dioceseId,
            'first_name' => 'Test',
            'last_name' => 'User',
            'portal_access' => $portalAccess,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Give the acting admin a verified rector office + office grant for the
     * parish so requests pass the clergyScope gate and reach the
     * service-level eligibility rejections under test.
     */
    private function grantRectorAuthority(int $userId, int $parishId, int $dioceseId): void
    {
        // Office authority must be approved by a different user. Using a
        // hardcoded approver ID makes the fixture order-dependent because the
        // actor is often user 1 in an isolated or freshly reset test database.
        $approverId = $this->insertUser('approver.' . uniqid());
        $this->upsertProfile($approverId, 0, $dioceseId);

        $this->db->table('person')->insert([
            'first_name' => 'Leadership',
            'last_name' => 'Rector',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $personId = (int) $this->db->insertID();
        $this->db->table('user_person')->insert([
            'user_id' => $userId,
            'person_id' => $personId,
            'is_primary' => 1,
        ]);
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $personId,
            'order_code' => 'priest',
            'verification_status' => 'verified',
            'verified_by_user_id' => $approverId,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('clergy_canonical_status')->insert([
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'status_code' => 'licensed',
            'effective_from' => date('Y-m-d', strtotime('-1 year')),
        ]);
        $this->db->table('leadership_position')->insert([
            'user_id' => $userId,
            'person_id' => $personId,
            'scope_type' => 'parish',
            'parish_id' => $parishId,
            'role_code' => 'rector',
            'title' => 'Rector',
            'active' => 1,
            'started_at' => date('Y-m-d', strtotime('-1 month')),
            'approved_by_user_id' => $approverId,
            'approved_at' => date('Y-m-d H:i:s'),
            'approval_evidence_reference' => 'diocesan-appointment-register',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $positionId = (int) $this->db->insertID();
        $this->db->table('clergy_access_grant')->insert([
            'user_id' => $userId,
            'source_position_id' => $positionId,
            'permission' => 'pastoral.parish.manage',
            'scope_type' => 'parish',
            'scope_id' => $parishId,
            'grant_type' => 'office',
            'granted_by_user_id' => $approverId,
            'starts_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
        ]);
    }

    private function resetSharedFixtureTables(): void
    {
        foreach ([
            'province',
            'diocese',
            'parish',
            'deanery',
            'deanery_parish_membership',
            'users',
            'auth_identities',
            'auth_groups_users',
            'auth_permissions_users',
            'profile',
            'person',
            'user_person',
            'parish_affiliation',
            'person_membership_details',
            'sacramental_record',
            'member_standing_summary',
            'annual_pledge',
            'member_discipline',
            'leadership_position',
            'clergy_ordination',
            'clergy_canonical_status',
            'clergy_access_grant',
            'parish_admin_primary',
            'diocese_admin_primary',
            'audit_log',
        ] as $table) {
            CanonicalTestSchema::reset($this->db, $table);
        }
    }

    private function ensureTablesExist(): void
    {
        $tables = $this->db->listTables();
        $prefix = $this->db->getPrefix();

        if (!in_array($prefix . 'province', $tables, true)) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'province (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                province_number TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )');
        }

        if (!in_array($prefix . 'diocese', $tables, true)) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'diocese (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                province_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }

        if (!in_array($prefix . 'parish', $tables, true)) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'parish (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                diocese_id INTEGER NULL,
                name TEXT NOT NULL,
                email TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }

        if (!in_array($prefix . 'users', $tables, true)) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NULL,
                active INTEGER DEFAULT 1,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }

        if (!in_array($prefix . 'auth_identities', $tables, true)) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'auth_identities (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                type TEXT NOT NULL,
                secret TEXT NULL,
                secret2 TEXT NULL,
                force_reset INTEGER DEFAULT 0,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }

        if (!in_array($prefix . 'profile', $tables, true)) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'profile (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                parish_id INTEGER NULL,
                diocese_id INTEGER NULL,
                province_id INTEGER NULL,
                first_name TEXT NULL,
                last_name TEXT NULL,
                portal_access TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }

        if (!in_array($prefix . 'leadership_position', $tables, true)) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'leadership_position (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                person_id INTEGER NULL,
                scope_type TEXT NOT NULL,
                parish_id INTEGER NULL,
                diocese_id INTEGER NULL,
                province_id INTEGER NULL,
                title TEXT NOT NULL,
                role_code TEXT NULL,
                employment_type TEXT NULL,
                role_category TEXT NULL,
                clergy_order TEXT NULL,
                active INTEGER DEFAULT 1,
                started_at TEXT NULL,
                ended_at TEXT NULL,
                notes TEXT NULL,
                appointed_by_user_id INTEGER NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )');
        }
    }
}
