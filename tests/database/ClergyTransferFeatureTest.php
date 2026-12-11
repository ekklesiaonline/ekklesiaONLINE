<?php

declare(strict_types=1);

use App\Services\ClergyReviewService;
use App\Services\ClergyTransferService;
use App\Services\StandingCommitteeService;
use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Authentication\AuthenticatorInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Result;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;

/**
 * CSRF-aware HTTP route integration coverage for:
 * - MemberPortal cleric self-service (/me/clergy-transfer/*)
 * - Diocese Standing Committee roster (/diocese/standing-committee/*)
 * - Diocese Letters Dimissory queue & actions (/diocese/clergy-review/transfers/*)
 *
 * Never disables the security filter; every POST exercises CSRF headers in form format.
 *
 * @internal
 */
final class ClergyTransferFeatureTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    private int $seq = 1;
    /** @var array<string, list<int>> */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();

        helper(['auth', 'form', 'security']);
        Services::reset(true);
    }

    protected function tearDown(): void
    {
        $dioceseIds = array_values(array_unique($this->created['diocese'] ?? []));
        $userIds = array_values(array_unique($this->created['users'] ?? []));
        $personIds = array_values(array_unique($this->created['person'] ?? []));

        if ($dioceseIds !== []) {
            $tIds = array_column($this->db->table('clergy_transfer')->select('id')
                ->whereIn('from_diocese_id', $dioceseIds)->orWhereIn('to_diocese_id', $dioceseIds)
                ->get()->getResultArray(), 'id');
            if ($tIds !== []) {
                $this->db->table('clergy_transfer_attestation')->whereIn('transfer_id', $tIds)->delete();
                $this->db->table('clergy_transfer')->whereIn('id', $tIds)->delete();
            }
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
        Services::reset(true);

        parent::tearDown();
    }

    public function testMemberPortalSelfServiceRequestAndWithdrawRoutes(): void
    {
        $d1 = $this->seedDiocese('Portal From Diocese');
        $d2 = $this->seedDiocese('Portal To Diocese');
        $priest = $this->seedCleric($d1, 'priest', 'resident');

        $this->injectAuth($priest['user_id'], ['clergy'], []);

        // GET self-service page renders 200.
        $page = $this->get('me/clergy-transfer');
        $page->assertStatus(200);

        // POST store with valid CSRF creates transfer (201).
        $create = $this->withHeaders([
            csrf_header()      => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('me/clergy-transfer/store', [
            'to_diocese_id'              => (string) $d2,
            'called_to_cure'             => '1',
            'request_evidence_reference' => 'Call Letter 2026',
        ]);
        $create->assertStatus(201);
        $createJson = json_decode((string) $create->response()->getBody(), true);
        self::assertTrue((bool) ($createJson['success'] ?? false));
        $transferId = (int) ($createJson['data']['transfer_id'] ?? 0);
        self::assertGreaterThan(0, $transferId);

        // Duplicate open transfer returns 409 with OPEN_TRANSFER_EXISTS error.code.
        $dup = $this->withHeaders([
            csrf_header()      => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('me/clergy-transfer/store', [
            'to_diocese_id' => (string) $d2,
        ]);
        $dup->assertStatus(409);
        $dupJson = json_decode((string) $dup->response()->getBody(), true);
        self::assertSame('OPEN_TRANSFER_EXISTS', $dupJson['error']['code'] ?? null);

        // POST withdraw succeeds (200).
        $withdraw = $this->withHeaders([
            csrf_header()      => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('me/clergy-transfer/withdraw/' . $transferId, []);
        $withdraw->assertStatus(200);
        $wJson = json_decode((string) $withdraw->response()->getBody(), true);
        self::assertSame('withdrawn', $wJson['data']['status_code'] ?? null);
    }

    public function testDioceseStandingCommitteeStoreAndEndRoutes(): void
    {
        $dioceseId = $this->seedDiocese('Committee Route Diocese');
        $admin = $this->seedUser($dioceseId, 'sc.route.admin');
        $member = $this->seedUser($dioceseId, 'sc.route.member');

        $this->injectAuth($admin['user_id'], ['dioceseadmin'], ['diocese.admin']);

        $page = $this->get('diocese/standing-committee');
        $page->assertStatus(200);

        // Missing election evidence returns 422 VALIDATION_FAILED.
        $bad = $this->withHeaders([
            csrf_header()      => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/standing-committee/store', [
            'user_id'      => (string) $member['user_id'],
            'role_code'    => StandingCommitteeService::ROLE_PRESIDENT,
            'member_class' => 'clerical',
            'started_at'   => date('Y-m-d'),
        ]);
        $bad->assertStatus(422);
        $badJson = json_decode((string) $bad->response()->getBody(), true);
        self::assertSame('VALIDATION_FAILED', $badJson['error']['code'] ?? null);

        // Valid store returns 201.
        $ok = $this->withHeaders([
            csrf_header()      => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/standing-committee/store', [
            'user_id'                     => (string) $member['user_id'],
            'role_code'                   => StandingCommitteeService::ROLE_PRESIDENT,
            'member_class'                => 'clerical',
            'started_at'                  => date('Y-m-d'),
            'election_evidence_reference' => 'Convention 2026 Journal p.15',
        ]);
        $ok->assertStatus(201);
        $okJson = json_decode((string) $ok->response()->getBody(), true);
        $posId = (int) ($okJson['data']['position_id'] ?? 0);
        self::assertGreaterThan(0, $posId);

        // End seat returns 200.
        $end = $this->withHeaders([
            csrf_header()      => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/standing-committee/end/' . $posId, [
            'ended_on' => date('Y-m-d'),
            'reason'   => 'Term expired',
        ]);
        $end->assertStatus(200);
    }

    public function testDioceseTransferIssueAcceptAndCommitteeAttestRoutes(): void
    {
        $d1 = $this->seedDiocese('Route From Diocese');
        $d2 = $this->seedDiocese('Route To Diocese');
        $sysAdmin = $this->seedUser($d1, 'route.sysadmin')['user_id'];
        $ord1 = $this->seedOrdinary($d1, $sysAdmin);
        $priest = $this->seedCleric($d1, 'priest', 'resident');
        $outsider = $this->seedUser($d2, 'route.outsider');

        // Seed 1-member Standing Committee in vacant d2 (majority = 1 of 1).
        $scMember = $this->seedUser($d2, 'route.sc.member');
        (new StandingCommitteeService($this->db))->addMember(
            $d2,
            $scMember['user_id'],
            StandingCommitteeService::ROLE_PRESIDENT,
            'lay',
            date('Y-m-d', strtotime('-1 month')),
            null,
            'Conv 2026',
            $sysAdmin
        );

        // Outsider cannot view d1 queue (403 SCOPE_FORBIDDEN).
        $this->injectAuth($outsider['user_id'], ['member'], []);
        $forbidden = $this->withHeaders([
            'Accept'           => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
        ])->get('diocese/clergy-review/transfers/' . $d1);
        $forbidden->assertStatus(403);
        $fJson = json_decode((string) $forbidden->response()->getBody(), true);
        self::assertSame('SCOPE_FORBIDDEN', $fJson['error']['code'] ?? null);

        // Cleric submits transfer request.
        $this->injectAuth($priest['user_id'], ['clergy'], []);
        $req = $this->withHeaders([
            csrf_header()      => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('me/clergy-transfer/store', [
            'to_diocese_id' => (string) $d2,
        ]);
        $req->assertStatus(201);
        $transferId = (int) (json_decode((string) $req->response()->getBody(), true)['data']['transfer_id'] ?? 0);

        // Sending Ordinary views queue (200 JSON) and issues Letters Dimissory (200 JSON).
        $this->injectAuth($ord1['user_id'], ['clergy'], ['clergy.transfer.sign', 'clergy.ordination.verify', 'governance.diocese.approve']);
        $queue = $this->withHeaders([
            'Accept'           => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
        ])->get('diocese/clergy-review/transfers/' . $d1);
        $queue->assertStatus(200);

        $issue = $this->withHeaders([
            csrf_header()      => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-review/transfers/issue/' . $transferId, [
            'letters_evidence_reference'  => 'LD-ROUTE-1',
            'pension_statement_reference' => 'CPG-ROUTE-1',
            'good_standing_certified'     => '1',
        ]);
        $issue->assertStatus(200);

        // Receiving Standing Committee lay member (NO clergy.ordination.verify Shield permission!)
        // attests acceptance via /attest/{id} and executes transfer atomically!
        $this->injectAuth($scMember['user_id'], ['member'], []);
        $attest = $this->withHeaders([
            csrf_header()      => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-review/transfers/attest/' . $transferId, [
            'action'                => 'accept',
            'meeting_date'          => date('Y-m-d'),
            'minutes_reference'     => 'SC Minutes 2026-12-08',
            'evidence_reference'    => 'SC-ACC-1',
            'prior_refusal_cleared' => '1',
        ]);
        $attest->assertStatus(200);
        $aJson = json_decode((string) $attest->response()->getBody(), true);
        self::assertTrue((bool) ($aJson['data']['executed'] ?? false));
        self::assertSame('accepted', $aJson['data']['status_code'] ?? null);
    }

    public function testProcessingDelegateCanViewAndReceiveWithoutSigning(): void
    {
        $from = $this->seedDiocese('Process Sending');
        $to = $this->seedDiocese('Process Receiving');
        $admin = $this->seedUser($from, 'process.admin')['user_id'];
        $sendingOrdinary = $this->seedOrdinary($from, $admin);
        $receivingOrdinary = $this->seedOrdinary($to, $admin);
        $priest = $this->seedCleric($from, 'priest', 'resident');
        $delegate = $this->seedUser($from, 'process.delegate');

        $this->injectAuth($receivingOrdinary['user_id'], ['clergy'], ['governance.diocese.approve']);
        $review = new ClergyReviewService($this->db);
        $grantId = $review->issueDelegation($receivingOrdinary['user_id'], $delegate['user_id'], $to,
            'clergy.transfer.process', date('Y-m-d', strtotime('+7 days')), 'Intake delegate');
        self::assertNotNull($grantId);
        self::assertNotNull($review->issueDelegation($receivingOrdinary['user_id'], $priest['user_id'], $to,
            'clergy.transfer.process', date('Y-m-d', strtotime('+7 days')), 'Intake delegate'));

        $this->injectAuth($priest['user_id'], ['clergy'], []);
        $request = $this->withHeaders([
            csrf_header() => csrf_hash(), 'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('me/clergy-transfer/store', ['to_diocese_id' => (string) $to]);
        $request->assertStatus(201);
        $transferId = (int) (json_decode((string) $request->response()->getBody(), true)['data']['transfer_id'] ?? 0);

        $this->injectAuth($sendingOrdinary['user_id'], ['clergy'], ['clergy.transfer.sign']);
        $this->withHeaders([
            csrf_header() => csrf_hash(), 'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-review/transfers/issue/' . $transferId, [
            'letters_evidence_reference' => 'LD-PROCESS',
            'pension_statement_reference' => 'CPG-PROCESS',
            'good_standing_certified' => '1',
        ])->assertStatus(200);

        $this->injectAuth($priest['user_id'], ['clergy'], ['clergy.transfer.process']);
        $service = new ClergyTransferService();
        self::assertFalse($service->markReceived($transferId, $priest['user_id'], date('Y-m-d')));
        self::assertSame('AUTHORITY_REQUIRED', $service->lastErrorCode());

        $this->injectAuth($delegate['user_id'], ['member'], ['clergy.transfer.process']);
        $this->headers = [];
        $landing = $this->withHeaders(['Accept' => 'text/html'])->get('diocese/clergy-transfers');
        $landing->assertStatus(200);
        self::assertStringContainsString('class="dropdown-item js-open-receive"', (string) $landing->response()->getBody());
        $this->headers = [];
        $this->withHeaders(['Accept' => 'application/json'])->get('diocese/clergy-review/transfers/' . $from)->assertStatus(403);
        $this->headers = [];
        $page = $this->withHeaders(['Accept' => 'text/html'])->get('diocese/clergy-review/transfers/' . $to);
        $page->assertStatus(200);
        $body = (string) $page->response()->getBody();
        self::assertStringContainsString('class="dropdown-item js-open-receive"', $body);
        self::assertStringNotContainsString('class="dropdown-item js-open-accept"', $body);
        self::assertStringNotContainsString(lang('Clergy.transferReadOnlyBanner'), $body);

        self::assertFalse($service->acceptLetters($transferId, $delegate['user_id'], 'ACC-PROCESS', true));
        self::assertSame('AUTHORITY_REQUIRED', $service->lastErrorCode());
        $this->withHeaders([
            csrf_header() => csrf_hash(), 'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-review/transfers/receive/' . $transferId, [
            'received_on' => date('Y-m-d'),
        ])->assertStatus(200);
        $row = $this->db->table('clergy_transfer')->where('id', $transferId)->get()->getRowArray();
        self::assertSame(date('Y-m-d'), $row['received_on']);
        self::assertSame('issued', $row['status_code']);

        $this->db->table('clergy_access_grant')->where('id', $grantId)->update(['scope_id' => $from]);
        self::assertFalse($service->markReceived($transferId, $delegate['user_id'], date('Y-m-d')));
        self::assertSame('AUTHORITY_REQUIRED', $service->lastErrorCode());
        $this->db->table('clergy_access_grant')->where('id', $grantId)->update([
            'scope_id' => $to, 'ends_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
        ]);
        self::assertFalse($service->markReceived($transferId, $delegate['user_id'], date('Y-m-d')));
        self::assertSame('AUTHORITY_REQUIRED', $service->lastErrorCode());

        $this->db->table('clergy_access_grant')->where('id', $grantId)->update([
            'ends_at' => date('Y-m-d H:i:s', strtotime('+1 day')), 'revoked_at' => date('Y-m-d H:i:s'),
        ]);
        $this->headers = [];
        $this->withHeaders(['Accept' => 'application/json'])->get('diocese/clergy-review/transfers/' . $to)->assertStatus(403);
        self::assertFalse($service->markReceived($transferId, $delegate['user_id'], date('Y-m-d')));
        self::assertSame('AUTHORITY_REQUIRED', $service->lastErrorCode());
    }

    public function testDualVacantSeeQueueRendersReceivingThresholdNotSendingSnapshot(): void
    {
        $d1 = $this->seedDiocese('Dual Vacant Sending');
        $d2 = $this->seedDiocese('Dual Vacant Receiving');
        $sysAdmin = $this->seedUser($d1, 'dv.sys')['user_id'];
        $committee = new StandingCommitteeService($this->db);

        // Sending diocese has 3 SC members (threshold 2).
        $sMembers = [];
        for ($i = 1; $i <= 3; $i++) {
            $u = $this->seedUser($d1, 'dv.s' . $i);
            $sMembers[] = $u;
            $committee->addMember($d1, $u['user_id'], StandingCommitteeService::ROLE_MEMBER, 'lay', '2026-01-01', null, 'Conv 2026', $sysAdmin);
        }

        // Receiving diocese has 2 SC members (threshold 2, snapshot 2).
        // Make sending diocese 5 members (threshold 3) vs receiving 2 members (threshold 2) so thresholds differ!
        for ($i = 4; $i <= 5; $i++) {
            $u = $this->seedUser($d1, 'dv.s' . $i);
            $sMembers[] = $u;
            $committee->addMember($d1, $u['user_id'], StandingCommitteeService::ROLE_MEMBER, 'lay', '2026-01-01', null, 'Conv 2026', $sysAdmin);
        }

        $rMembers = [];
        for ($i = 1; $i <= 2; $i++) {
            $u = $this->seedUser($d2, 'dv.r' . $i);
            $rMembers[] = $u;
            $committee->addMember($d2, $u['user_id'], StandingCommitteeService::ROLE_MEMBER, 'lay', '2026-01-01', null, 'Conv 2026', $sysAdmin);
        }

        $priest = $this->seedCleric($d1, 'priest', 'resident');
        $this->injectAuth($priest['user_id'], ['clergy'], []);
        $req = $this->withHeaders([
            csrf_header()      => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('me/clergy-transfer/store', [
            'to_diocese_id' => (string) $d2,
        ]);
        $req->assertStatus(201);
        $transferId = (int) (json_decode((string) $req->response()->getBody(), true)['data']['transfer_id'] ?? 0);

        // Sending committee (5 members -> threshold 3) attests issuance.
        $meetingDate = date('Y-m-d');
        for ($i = 0; $i < 3; $i++) {
            $this->injectAuth($sMembers[$i]['user_id'], ['member'], []);
            $res = $this->withHeaders([
                csrf_header()      => csrf_hash(),
                'X-Requested-With' => 'XMLHttpRequest',
            ])->withBodyFormat('form')->post('diocese/clergy-review/transfers/attest/' . $transferId, [
                'action'                      => 'issue',
                'meeting_date'                => $meetingDate,
                'minutes_reference'           => 'SC-SEND-MIN',
                'evidence_reference'          => 'LD-DV-' . $i,
                'pension_statement_reference' => 'CPG-DV-1',
                'good_standing_certified'     => '1',
            ]);
            $res->assertStatus(200);
        }

        // Before any receiving attestation is cast, receiving committee queue HTML MUST render
        // data-threshold="2" (receiving committee's threshold), NOT "3" (sending snapshot)!
        $this->injectAuth($rMembers[0]['user_id'], ['member'], []);
        $this->headers = [];
        $html = $this->withHeaders(['Accept' => 'text/html'])->get('diocese/clergy-review/transfers/' . $d2);
        $html->assertStatus(200);
        $body = (string) $html->response()->getBody();
        self::assertStringContainsString('data-action="accept"', $body);
        self::assertStringContainsString('data-threshold="2"', $body);
        self::assertStringNotContainsString('data-threshold="3"', $body);
    }

    public function testPermissionSeparationAndCertificateAndNegativeAttestRoutes(): void
    {
        $d1 = $this->seedDiocese('Perm Route From');
        $d2 = $this->seedDiocese('Perm Route To');
        $sysAdmin = $this->seedUser($d1, 'perm.sys')['user_id'];
        $ord1 = $this->seedOrdinary($d1, $sysAdmin);
        $ord2 = $this->seedOrdinary($d2, $sysAdmin);
        $verifyOnly = $this->seedUser($d1, 'perm.verifyonly');
        $priest = $this->seedCleric($d1, 'priest', 'resident');

        // Cleric submits transfer request.
        $this->injectAuth($priest['user_id'], ['clergy'], []);
        $req = $this->withHeaders([
            csrf_header()      => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('me/clergy-transfer/store', [
            'to_diocese_id' => (string) $d2,
        ]);
        $req->assertStatus(201);
        $transferId = (int) (json_decode((string) $req->response()->getBody(), true)['data']['transfer_id'] ?? 0);

        // Verify-only user (without clergy.transfer.sign) is blocked at Shield route filter (redirect 302) and transfer stays requested.
        $this->injectAuth($verifyOnly['user_id'], ['clergy'], ['clergy.ordination.verify']);
        $denied = $this->withHeaders([
            csrf_header()      => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-review/transfers/issue/' . $transferId, [
            'letters_evidence_reference'  => 'LD-NOPE',
            'pension_statement_reference' => 'CPG-NOPE',
            'good_standing_certified'     => '1',
        ]);
        $denied->assertRedirect();
        self::assertSame('requested', $this->db->table('clergy_transfer')->select('status_code')->where('id', $transferId)->get()->getRowArray()['status_code'] ?? null);

        // Sending Ordinary issues, receiving Ordinary accepts, then issues Canon III.9.4.e certificate!
        $this->injectAuth($ord1['user_id'], ['clergy'], ['clergy.transfer.sign', 'clergy.ordination.verify']);
        $this->withHeaders([
            csrf_header()      => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-review/transfers/issue/' . $transferId, [
            'letters_evidence_reference'  => 'LD-PERM-1',
            'pension_statement_reference' => 'CPG-PERM-1',
            'good_standing_certified'     => '1',
        ])->assertStatus(200);

        $this->injectAuth($ord2['user_id'], ['clergy'], ['clergy.transfer.sign', 'clergy.ordination.verify']);
        $this->withHeaders([
            csrf_header()      => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-review/transfers/accept/' . $transferId, [
            'acceptance_evidence_reference' => 'ACC-PERM-1',
            'prior_refusal_cleared'         => '1',
        ])->assertStatus(200);

        $certOk = $this->withHeaders([
            csrf_header()      => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-review/transfers/issue-certificate/' . $transferId, []);
        $certOk->assertStatus(200);

        // Duplicate certificate issuance returns 409 CERTIFICATE_ALREADY_ISSUED.
        $certDup = $this->withHeaders([
            csrf_header()      => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-review/transfers/issue-certificate/' . $transferId, []);
        $certDup->assertStatus(409);
        $dupJson = json_decode((string) $certDup->response()->getBody(), true);
        self::assertSame('CERTIFICATE_ALREADY_ISSUED', $dupJson['error']['code'] ?? null);

        // Vacant-see negative attestations ('refuse' and 'decline') + collegial 'resume' route checks.
        $d3 = $this->seedDiocese('Perm Vac Sending');
        $d4 = $this->seedDiocese('Perm Vac Receiving');
        $committee = new StandingCommitteeService($this->db);
        $sPres = $this->seedUser($d3, 'perm.sc.send');
        $rPres = $this->seedUser($d4, 'perm.sc.recv');
        $committee->addMember($d3, $sPres['user_id'], StandingCommitteeService::ROLE_PRESIDENT, 'clerical', '2026-01-01', null, 'Conv 2026', $sysAdmin);
        $committee->addMember($d4, $rPres['user_id'], StandingCommitteeService::ROLE_PRESIDENT, 'clerical', '2026-01-01', null, 'Conv 2026', $sysAdmin);

        $priest2 = $this->seedCleric($d3, 'priest', 'resident');
        $this->injectAuth($priest2['user_id'], ['clergy'], []);
        $req2 = $this->withHeaders([
            csrf_header()      => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('me/clergy-transfer/store', [
            'to_diocese_id' => (string) $d4,
        ]);
        $req2->assertStatus(201);
        $tid2 = (int) (json_decode((string) $req2->response()->getBody(), true)['data']['transfer_id'] ?? 0);

        $this->injectAuth($sPres['user_id'], ['member'], []);
        $refuseRoute = $this->withHeaders([
            csrf_header()      => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-review/transfers/attest/' . $tid2, [
            'action'             => 'refuse',
            'meeting_date'       => date('Y-m-d'),
            'minutes_reference'  => 'SC-REF-ROUTE',
            'evidence_reference' => 'REF-EV',
            'reason_code'        => 'other',
        ]);
        $refuseRoute->assertStatus(200);
        self::assertSame('refused', json_decode((string) $refuseRoute->response()->getBody(), true)['data']['status_code'] ?? null);
    }

    public function testMixedElevatedAdminBlockedAndProcessDelegateSeesAcknowledgeIntentButton(): void
    {
        $from = $this->seedDiocese('Mixed Gate Sending');
        $to = $this->seedDiocese('Mixed Gate Receiving');
        $sysAdmin = $this->seedUser($from, 'sys.mixed')['user_id'];
        $toOrd = $this->seedOrdinary($to, $sysAdmin);
        $delegate = $this->seedUser($to, 'ack.delegate');
        $mixedAdmin = $this->seedUser($to, 'mixed.sys.dio');
        $priest = $this->seedCleric($from, 'priest', 'resident');

        $now = date('Y-m-d H:i:s');
        $this->db->table('auth_groups_users')->insert(['user_id' => $mixedAdmin['user_id'], 'group' => 'systemadmin', 'created_at' => $now]);
        $this->db->table('auth_groups_users')->insert(['user_id' => $mixedAdmin['user_id'], 'group' => 'dioceseadmin', 'created_at' => $now]);

        $this->injectAuth($toOrd['user_id'], ['clergy'], ['governance.diocese.approve']);
        $review = new ClergyReviewService($this->db);
        self::assertNotNull($review->issueDelegation(
            $toOrd['user_id'],
            $delegate['user_id'],
            $to,
            'clergy.transfer.process',
            date('Y-m-d', strtotime('+7 days')),
            'Ack Intent Delegation'
        ));

        $this->injectAuth($priest['user_id'], ['clergy'], []);
        $req = $this->withHeaders([
            csrf_header()      => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('me/clergy-transfer/store', ['to_diocese_id' => (string) $to]);
        $req->assertStatus(201);

        // Mixed systemadmin + dioceseadmin is 403-blocked from reading the diocesan queue.
        $this->injectAuth($mixedAdmin['user_id'], ['systemadmin', 'dioceseadmin'], ['diocese.admin', 'clergy.transfer.process']);
        $this->headers = [];
        $this->withHeaders(['Accept' => 'application/json'])->get('diocese/clergy-review/transfers/' . $to)->assertStatus(403);

        // Process delegate sees js-ack-intent on incoming requested row.
        $this->injectAuth($delegate['user_id'], ['member'], ['clergy.transfer.process']);
        $this->headers = [];
        $page = $this->withHeaders(['Accept' => 'text/html'])->get('diocese/clergy-review/transfers/' . $to);
        $page->assertStatus(200);
        self::assertStringContainsString('js-ack-intent', (string) $page->response()->getBody());
    }

    private function seedDiocese(string $name): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('province')->insert(['name' => 'FProv ' . $this->seq++, 'province_number' => '1', 'created_at' => $now, 'updated_at' => $now]);
        $provId = (int) $this->db->insertID();
        $this->created['province'][] = $provId;
        $this->db->table('diocese')->insert(['province_id' => $provId, 'name' => $name, 'created_at' => $now, 'updated_at' => $now]);
        $dioceseId = (int) $this->db->insertID();
        $this->created['diocese'][] = $dioceseId;

        return $dioceseId;
    }

    /** @return array{user_id: int, person_id: int} */
    private function seedUser(int $dioceseId, string $slug): array
    {
        $n = $this->seq++;
        $now = date('Y-m-d H:i:s');
        $this->db->table('users')->insert(['username' => $slug . '.' . $n, 'active' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $userId = (int) $this->db->insertID();
        $this->created['users'][] = $userId;
        $this->db->table('person')->insert(['first_name' => 'Feat' . $n, 'last_name' => 'User' . $n, 'created_at' => $now, 'updated_at' => $now]);
        $personId = (int) $this->db->insertID();
        $this->created['person'][] = $personId;
        $this->db->table('user_person')->insert(['user_id' => $userId, 'person_id' => $personId, 'is_primary' => 1, 'created_at' => $now]);
        $this->db->table('profile')->insert([
            'user_id' => $userId, 'person_id' => $personId, 'diocese_id' => $dioceseId,
            'first_name' => 'Feat' . $n, 'last_name' => 'User' . $n, 'portal_access' => 'enabled',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('auth_identities')->insert([
            'user_id' => $userId, 'type' => 'email_password',
            'secret' => $slug . '.' . $n . '@example.org', 'secret2' => 'hash',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return ['user_id' => $userId, 'person_id' => $personId];
    }

    /** @return array{user_id: int, person_id: int} */
    private function seedCleric(int $dioceseId, string $orderCode, string $standingCode): array
    {
        $u = $this->seedUser($dioceseId, 'feat.cleric');
        $now = date('Y-m-d H:i:s');
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $u['person_id'], 'order_code' => $orderCode,
            'verification_status' => 'verified', 'verified_by_user_id' => 1, 'verified_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('clergy_canonical_status')->insert([
            'person_id' => $u['person_id'], 'diocese_id' => $dioceseId,
            'status_code' => $standingCode, 'effective_from' => date('Y-m-d', strtotime('-1 year')),
            'verified_by_user_id' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return $u;
    }

    /** @return array{user_id: int, person_id: int} */
    private function seedOrdinary(int $dioceseId, int $approverId): array
    {
        $u = $this->seedUser($dioceseId, 'feat.ordinary');
        $now = date('Y-m-d H:i:s');
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $u['person_id'], 'order_code' => 'bishop',
            'verification_status' => 'verified', 'verified_by_user_id' => $approverId, 'verified_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('clergy_canonical_status')->insert([
            'person_id' => $u['person_id'], 'diocese_id' => $dioceseId,
            'status_code' => 'licensed', 'effective_from' => date('Y-m-d', strtotime('-1 year')),
            'verified_by_user_id' => $approverId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('leadership_position')->insert([
            'user_id' => $u['user_id'], 'person_id' => $u['person_id'],
            'scope_type' => 'diocese', 'diocese_id' => $dioceseId,
            'title' => 'Diocesan Bishop', 'role_code' => 'diocesan_bishop',
            'role_category' => 'clergy', 'clergy_order' => 'bishop',
            'active' => 1, 'started_at' => date('Y-m-d', strtotime('-1 year')),
            'approved_by_user_id' => $approverId, 'approved_at' => $now,
            'approval_evidence_reference' => 'ord-reg', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $posId = (int) $this->db->insertID();
        foreach (ClergyReviewService::OFFICE_PERMISSIONS['diocesan_bishop'] as $perm) {
            $this->db->table('clergy_access_grant')->insert([
                'user_id' => $u['user_id'], 'permission' => $perm,
                'scope_type' => 'diocese', 'scope_id' => $dioceseId,
                'source_position_id' => $posId, 'grant_type' => 'office',
                'granted_by_user_id' => $approverId, 'starts_at' => $now, 'created_at' => $now,
            ]);
        }

        return $u;
    }

    public function testCanonicalRoutesIntakeDossierPrintAndElevatedAdminExclusion(): void
    {
        $now = date('Y-m-d H:i:s');
        $d1 = $this->seedDiocese('Diocese Canonical One');
        $d2 = $this->seedDiocese('Diocese Canonical Two');

        $this->db->table('parish')->insert([
            'diocese_id' => $d2,
            'name'       => 'St. Mark Target Parish',
            'city'       => 'Santo Domingo',
            'state'      => 'DN',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $targetParishId = (int) $this->db->insertID();
        $this->created['parish'][] = $targetParishId;

        $approver = $this->seedUser($d1, 'canon.app');
        $ord1 = $this->seedOrdinary($d1, $approver['user_id']);
        $dioAdmin1 = $this->seedUser($d1, 'canon.dioadmin');
        $this->db->table('auth_groups_users')->insert([
            'user_id' => $dioAdmin1['user_id'], 'group' => 'dioceseadmin', 'created_at' => $now,
        ]);
        if ($this->db->tableExists('diocese_admin_primary')) {
            $this->db->table('diocese_admin_primary')->insert([
                'user_id'    => $dioAdmin1['user_id'],
                'diocese_id' => $d1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // Seed a verified resident priest in d1.
        $priest = $this->seedCleric($d1, 'priest', 'resident');

        // 1. Scoped dioceseadmin: canonical queue, clergy-search, parishes, intake store (with to_parish_id), prepare, withdraw.
        $this->injectAuth($dioAdmin1['user_id'], ['dioceseadmin'], ['diocese.admin', 'clergy.transfer.process']);
        $this->headers = [];
        $queueRes = $this->withHeaders(['Accept' => 'application/json'])->get('diocese/clergy-transfers/diocese/' . $d1);
        $queueRes->assertStatus(200);

        $this->headers = [];
        $searchRes = $this->withHeaders(['Accept' => 'application/json'])->get('diocese/clergy-transfers/clergy-search?diocese_id=' . $d1 . '&q=Feat');
        $searchRes->assertStatus(200);
        $searchJson = json_decode((string) $searchRes->response()->getBody(), true);
        self::assertTrue($searchJson['success'] ?? false);
        self::assertNotEmpty($searchJson['data']['items'] ?? []);

        $this->headers = [];
        $parishRes = $this->withHeaders(['Accept' => 'application/json'])->get('diocese/clergy-transfers/parishes/' . $d2);
        $parishRes->assertStatus(200);
        $parishJson = json_decode((string) $parishRes->response()->getBody(), true);
        self::assertSame($targetParishId, (int) ($parishJson['data']['parishes'][0]['id'] ?? 0));

        $this->headers = [];
        $storeRes = $this->withHeaders([
            csrf_header() => csrf_hash(), 'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-transfers/store', [
            'from_diocese_id'            => (string) $d1,
            'person_id'                  => (string) $priest['person_id'],
            'to_diocese_id'              => (string) $d2,
            'signified_on'               => date('Y-m-d', strtotime('-1 day')),
            'signification_method'       => 'written_letter',
            'request_evidence_reference' => 'Signed Letter #P3-1',
            'called_to_cure'             => '1',
            'to_parish_id'               => (string) $targetParishId,
        ]);
        $storeRes->assertStatus(201);
        $storeJson = json_decode((string) $storeRes->response()->getBody(), true);
        $tid1 = (int) ($storeJson['data']['transfer_id'] ?? 0);
        self::assertGreaterThan(0, $tid1);

        $this->headers = [];
        $this->withHeaders([
            csrf_header() => csrf_hash(), 'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-transfers/' . $tid1 . '/prepare', [
            'pension_statement_reference' => 'CPG-PREP-1',
            'letters_evidence_reference'  => 'LD-PREP-1',
        ])->assertStatus(200);

        $this->headers = [];
        $this->withHeaders([
            csrf_header() => csrf_hash(), 'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-transfers/' . $tid1 . '/withdraw', [
            'evidence_reference' => 'Cleric cancelled move',
        ])->assertStatus(200);

        // 2. Initiate again, issue as Ordinary, record delivery, view dossier + print letters (200) and certificate (409).
        $this->headers = [];
        $store2 = $this->withHeaders([
            csrf_header() => csrf_hash(), 'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-transfers/store', [
            'person_id'                  => (string) $priest['person_id'],
            'to_diocese_id'              => (string) $d2,
            'signified_on'               => date('Y-m-d'),
            'signification_method'       => 'email',
            'request_evidence_reference' => 'Email #P3-2',
        ]);
        $store2->assertStatus(201);
        $tid2 = (int) (json_decode((string) $store2->response()->getBody(), true)['data']['transfer_id'] ?? 0);

        $this->injectAuth($ord1['user_id'], ['clergy'], ['clergy.transfer.sign', 'clergy.transfer.process']);
        $this->headers = [];
        $this->withHeaders([
            csrf_header() => csrf_hash(), 'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-transfers/' . $tid2 . '/issue', [
            'letters_evidence_reference'  => 'LD-P3-2',
            'pension_statement_reference' => 'CPG-P3-2',
            'good_standing_certified'     => '1',
        ])->assertStatus(200);

        $this->headers = [];
        $this->withHeaders([
            csrf_header() => csrf_hash(), 'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-transfers/' . $tid2 . '/deliver', [
            'delivery_method'    => 'certified_mail',
            'delivery_reference' => 'USPS-P3-999',
            'delivered_at'       => date('Y-m-d'),
        ])->assertStatus(200);

        $this->headers = [];
        $showHtml = $this->withHeaders(['Accept' => 'text/html'])->get('diocese/clergy-transfers/' . $tid2);
        $showHtml->assertStatus(200);
        self::assertStringContainsString('LD-P3-2', (string) $showHtml->response()->getBody());

        $this->headers = [];
        $showJson = $this->withHeaders(['Accept' => 'application/json'])->get('diocese/clergy-transfers/' . $tid2);
        $showJson->assertStatus(200);

        $this->headers = [];
        $printLetters = $this->withHeaders(['Accept' => 'text/html'])->get('diocese/clergy-transfers/' . $tid2 . '/print/letters');
        $printLetters->assertStatus(200);
        self::assertStringContainsString('Letters Dimissory #' . $tid2, (string) $printLetters->response()->getBody());

        $this->headers = [];
        $this->withHeaders(['Accept' => 'application/json'])
            ->get('diocese/clergy-transfers/' . $tid2 . '/print/certificate')
            ->assertStatus(409);

        // 3. Hard-exclude elevated admins (systemadmin & provinceadmin) across all canonical routes.
        foreach (['systemadmin', 'provinceadmin'] as $elevatedGroup) {
            $elev = $this->seedUser($d1, 'elev.' . $elevatedGroup);
            $this->db->table('auth_groups_users')->insert([
                'user_id' => $elev['user_id'], 'group' => $elevatedGroup, 'created_at' => $now,
            ]);
            $this->injectAuth($elev['user_id'], [$elevatedGroup], ['diocese.admin', 'clergy.transfer.process', 'clergy.transfer.sign']);

            $this->headers = [];
            $this->withHeaders(['Accept' => 'application/json'])->get('diocese/clergy-transfers')->assertStatus(403);
            $this->headers = [];
            $this->withHeaders(['Accept' => 'application/json'])->get('diocese/clergy-transfers/clergy-search?diocese_id=' . $d1)->assertStatus(403);
            $this->headers = [];
            $this->withHeaders(['Accept' => 'application/json'])->get('diocese/clergy-transfers/parishes/' . $d2)->assertStatus(403);
            $this->headers = [];
            $this->withHeaders(['Accept' => 'application/json'])->get('diocese/clergy-transfers/' . $tid2)->assertStatus(403);
            $this->headers = [];
            $this->withHeaders(['Accept' => 'application/json'])->get('diocese/clergy-transfers/' . $tid2 . '/print/letters')->assertStatus(403);
            $this->headers = [];
            $this->withHeaders([
                csrf_header() => csrf_hash(), 'X-Requested-With' => 'XMLHttpRequest',
            ])->withBodyFormat('form')->post('diocese/clergy-transfers/store', [
                'person_id' => (string) $priest['person_id'], 'to_diocese_id' => (string) $d2,
                'signified_on' => date('Y-m-d'), 'signification_method' => 'email',
                'request_evidence_reference' => 'Blocked',
            ])->assertStatus(403);
            $this->headers = [];
            $this->withHeaders([
                csrf_header() => csrf_hash(), 'X-Requested-With' => 'XMLHttpRequest',
            ])->withBodyFormat('form')->post('diocese/clergy-transfers/' . $tid2 . '/deliver', [
                'delivery_method' => 'email',
            ])->assertStatus(403);
        }
    }

    public function testSidebarVisibilityForDiocesanTransferActorsAndElevatedAdminExclusion(): void
    {
        $now = date('Y-m-d H:i:s');
        $d1 = $this->seedDiocese('Diocese Sidebar');

        $approver = $this->seedUser($d1, 'sb.app');
        $ord = $this->seedOrdinary($d1, $approver['user_id']);

        $dioAdmin = $this->seedUser($d1, 'sb.dioadmin');
        $this->db->table('auth_groups_users')->insert([
            'user_id' => $dioAdmin['user_id'], 'group' => 'dioceseadmin', 'created_at' => $now,
        ]);

        $delegate = $this->seedUser($d1, 'sb.delegate');
        $this->db->table('clergy_access_grant')->insert([
            'user_id' => $delegate['user_id'], 'permission' => 'clergy.transfer.process',
            'scope_type' => 'diocese', 'scope_id' => $d1,
            'grant_type' => 'delegation', 'granted_by_user_id' => $ord['user_id'],
            'starts_at' => $now, 'created_at' => $now,
        ]);

        $scMember = $this->seedUser($d1, 'sb.sc');
        $this->db->table('leadership_position')->insert([
            'user_id' => $scMember['user_id'], 'person_id' => $scMember['person_id'],
            'scope_type' => 'diocese', 'diocese_id' => $d1,
            'title' => 'Standing Committee Member', 'role_code' => 'standing_committee_member',
            'role_category' => 'lay', 'active' => 1, 'started_at' => date('Y-m-d', strtotime('-1 month')),
            'approved_by_user_id' => $ord['user_id'], 'approved_at' => $now,
            'approval_evidence_reference' => 'sc-sb', 'created_at' => $now, 'updated_at' => $now,
        ]);

        $plainMember = $this->seedUser($d1, 'sb.member');
        $plainCleric = $this->seedCleric($d1, 'priest', 'resident');
        $sysAdmin = $this->seedUser($d1, 'sb.sys');
        $this->db->table('auth_groups_users')->insert([
            'user_id' => $sysAdmin['user_id'], 'group' => 'systemadmin', 'created_at' => $now,
        ]);
        $provAdmin = $this->seedUser($d1, 'sb.prov');
        $this->db->table('auth_groups_users')->insert([
            'user_id' => $provAdmin['user_id'], 'group' => 'provinceadmin', 'created_at' => $now,
        ]);

        // Suspended delegate should be denied.
        $suspended = $this->seedCleric($d1, 'priest', 'suspended');
        $this->db->table('clergy_access_grant')->insert([
            'user_id' => $suspended['user_id'], 'permission' => 'clergy.transfer.process',
            'scope_type' => 'diocese', 'scope_id' => $d1,
            'grant_type' => 'delegation', 'granted_by_user_id' => $ord['user_id'],
            'starts_at' => $now, 'created_at' => $now,
        ]);

        $authority = new \App\Services\EcclesiasticalAuthorityService($this->db);

        // Authorized actors: canViewAnyTransfers() = true and sidebar link rendered once.
        foreach ([
            [$ord['user_id'], ['clergy'], ['governance.diocese.approve', 'clergy.transfer.sign', 'clergy.transfer.process']],
            [$delegate['user_id'], ['member'], ['clergy.transfer.process']],
            [$scMember['user_id'], ['member'], []],
            [$dioAdmin['user_id'], ['dioceseadmin'], ['diocese.admin']],
        ] as [$uid, $groups, $perms]) {
            $this->injectAuth($uid, $groups, $perms);
            self::assertTrue($authority->canViewAnyTransfers($uid), 'expected true for uid ' . $uid);
        }

        // Elevated admins, plain users, and suspended delegate: canViewAnyTransfers() = false.
        foreach ([
            [$plainMember['user_id'], ['member'], []],
            [$plainCleric['user_id'], ['clergy'], []],
            [$sysAdmin['user_id'], ['systemadmin'], ['diocese.admin', 'clergy.transfer.process', 'clergy.transfer.sign']],
            [$provAdmin['user_id'], ['provinceadmin'], ['diocese.admin', 'clergy.transfer.process', 'clergy.transfer.sign']],
            [$suspended['user_id'], ['clergy'], ['clergy.transfer.process']],
        ] as [$uid, $groups, $perms]) {
            $this->injectAuth($uid, $groups, $perms);
            self::assertFalse($authority->canViewAnyTransfers($uid), 'expected false for uid ' . $uid);
        }

        $expectedHref = 'href="' . esc(base_url('diocese/clergy-transfers'), 'attr') . '"';

        // Reset the shared renderer so no previous view data supplies the flag.
        foreach ([
            [$ord['user_id'], ['clergy'], ['governance.diocese.approve', 'clergy.transfer.sign', 'clergy.transfer.process']],
            [$delegate['user_id'], ['member'], ['clergy.transfer.process']],
            [$scMember['user_id'], ['member'], []],
            [$dioAdmin['user_id'], ['dioceseadmin'], ['diocese.admin']],
        ] as [$uid, $groups, $perms]) {
            $this->injectAuth($uid, $groups, $perms);
            service('renderer')->resetData();
            $sidebarHtml = view('partials/sidebar');
            self::assertSame(1, substr_count($sidebarHtml, $expectedHref), 'fallback for uid ' . $uid);

            service('renderer')->resetData();
            $sidebarHtml = view('partials/sidebar', ['can_view_diocesan_transfers' => false]);
            self::assertSame(0, substr_count($sidebarHtml, $expectedHref), 'explicit false for uid ' . $uid);
        }

        foreach ([
            [$plainMember['user_id'], ['member'], []],
            [$plainCleric['user_id'], ['clergy'], []],
            [$suspended['user_id'], ['clergy'], ['clergy.transfer.process']],
            [$sysAdmin['user_id'], ['systemadmin'], ['diocese.admin', 'clergy.transfer.process', 'clergy.transfer.sign']],
            [$provAdmin['user_id'], ['provinceadmin'], ['diocese.admin', 'clergy.transfer.process', 'clergy.transfer.sign']],
        ] as [$uid, $groups, $perms]) {
            $this->injectAuth($uid, $groups, $perms);
            service('renderer')->resetData();
            $sidebarHtml = view('partials/sidebar');
            self::assertSame(0, substr_count($sidebarHtml, $expectedHref), 'fallback for uid ' . $uid);
        }

        // Non-dioceseadmin authorized actors see the sidebar link on GET /diocese/clergy-transfers.
        foreach ([
            [$ord['user_id'], ['clergy'], ['governance.diocese.approve', 'clergy.transfer.sign', 'clergy.transfer.process']],
            [$delegate['user_id'], ['member'], ['clergy.transfer.process']],
            [$scMember['user_id'], ['member'], []],
            [$dioAdmin['user_id'], ['dioceseadmin'], ['diocese.admin']],
        ] as [$uid, $groups, $perms]) {
            $this->injectAuth($uid, $groups, $perms);
            $this->headers = [];
            $res = $this->withHeaders(['Accept' => 'text/html'])->get('diocese/clergy-transfers');
            $res->assertStatus(200);
            $html = (string) $res->response()->getBody();
            self::assertSame(1, substr_count($html, $expectedHref));
        }

        // Elevated admins and plain users never see the diocesan transfers link in sidebar.
        foreach ([
            [$sysAdmin['user_id'], ['systemadmin'], ['diocese.admin', 'clergy.transfer.process', 'clergy.transfer.sign']],
            [$provAdmin['user_id'], ['provinceadmin'], ['diocese.admin', 'clergy.transfer.process', 'clergy.transfer.sign']],
            [$plainMember['user_id'], ['member'], []],
            [$plainCleric['user_id'], ['clergy'], []],
        ] as [$uid, $groups, $perms]) {
            $this->injectAuth($uid, $groups, $perms);
            $sidebarHtml = view('partials/sidebar', [
                'can_view_diocesan_transfers' => $authority->canViewAnyTransfers($uid),
            ]);
            self::assertStringNotContainsString($expectedHref, $sidebarHtml);
        }
    }

    public function testEndToEndCanonicalLifecyclePaginationSearchAndCrossDioceseIsolation(): void
    {
        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        $d1 = $this->seedDiocese('E2E Sending Diocese');
        $d2 = $this->seedDiocese('E2E Receiving Diocese');
        $d3 = $this->seedDiocese('E2E Unrelated Diocese');

        $app1 = $this->seedUser($d1, 'e2e.app1');
        $ord1 = $this->seedOrdinary($d1, $app1['user_id']);
        $app2 = $this->seedUser($d2, 'e2e.app2');
        $ord2 = $this->seedOrdinary($d2, $app2['user_id']);

        $del1 = $this->seedUser($d1, 'e2e.del1');
        $this->db->table('clergy_access_grant')->insert([
            'user_id' => $del1['user_id'], 'permission' => 'clergy.transfer.process',
            'scope_type' => 'diocese', 'scope_id' => $d1,
            'grant_type' => 'delegation', 'granted_by_user_id' => $ord1['user_id'],
            'starts_at' => $now, 'created_at' => $now,
        ]);

        $dioAdmin3 = $this->seedUser($d3, 'e2e.dio3');
        $this->db->table('auth_groups_users')->insert([
            'user_id' => $dioAdmin3['user_id'], 'group' => 'dioceseadmin', 'created_at' => $now,
        ]);

        $priest = $this->seedCleric($d1, 'priest', 'resident');

        // 1. Store + Prepare as delegate in d1.
        $this->injectAuth($del1['user_id'], ['member'], ['clergy.transfer.process']);
        $this->headers = [];
        $store = $this->withHeaders([
            csrf_header() => csrf_hash(), 'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-transfers/store', [
            'from_diocese_id'            => (string) $d1,
            'person_id'                  => (string) $priest['person_id'],
            'to_diocese_id'              => (string) $d2,
            'signified_on'               => $today,
            'signification_method'       => 'written_letter',
            'request_evidence_reference' => 'E2E-REQ-1',
        ]);
        $store->assertStatus(201);
        $tid = (int) (json_decode((string) $store->response()->getBody(), true)['data']['transfer_id'] ?? 0);
        self::assertGreaterThan(0, $tid);

        $this->headers = [];
        $this->withHeaders([
            csrf_header() => csrf_hash(), 'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-transfers/' . $tid . '/prepare', [
            'pension_statement_reference' => 'CPG-E2E-DRAFT',
            'letters_evidence_reference'  => 'LD-E2E-DRAFT',
        ])->assertStatus(200);

        // 2. Issue as Ordinary d1, then record delivery as delegate d1.
        $this->injectAuth($ord1['user_id'], ['clergy'], ['governance.diocese.approve', 'clergy.transfer.sign', 'clergy.transfer.process']);
        $this->headers = [];
        $this->withHeaders([
            csrf_header() => csrf_hash(), 'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-transfers/' . $tid . '/issue', [
            'letters_evidence_reference'  => 'LD-E2E-FINAL',
            'pension_statement_reference' => 'CPG-E2E-FINAL',
            'good_standing_certified'     => '1',
        ])->assertStatus(200);

        $this->injectAuth($del1['user_id'], ['member'], ['clergy.transfer.process']);
        $this->headers = [];
        $this->withHeaders([
            csrf_header() => csrf_hash(), 'X-Requested-With' => 'XMLHttpRequest',
        ])->withBodyFormat('form')->post('diocese/clergy-transfers/' . $tid . '/deliver', [
            'delivery_method'    => 'certified_mail',
            'delivery_reference' => 'USPS-E2E-001',
            'delivered_at'       => $today,
        ])->assertStatus(200);

        // 3. Receive -> Hold -> Resume -> Accept -> Issue Certificate -> Print Certificate as Ordinary d2.
        $this->injectAuth($ord2['user_id'], ['clergy'], ['governance.diocese.approve', 'clergy.transfer.sign', 'clergy.transfer.process']);
        foreach ([
            ['receive', ['received_on' => $today]],
            ['hold', ['evidence_reference' => 'E2E-HOLD-1']],
            ['resume', ['evidence_reference' => 'E2E-RESUME-1']],
            ['accept', ['acceptance_evidence_reference' => 'E2E-ACC-1', 'prior_refusal_cleared' => '1', 'received_on' => $today]],
            ['issue-certificate', ['certificate_issued_on' => $today]],
        ] as [$action, $body]) {
            $this->headers = [];
            $this->withHeaders([
                csrf_header() => csrf_hash(), 'X-Requested-With' => 'XMLHttpRequest',
            ])->withBodyFormat('form')->post('diocese/clergy-transfers/' . $tid . '/' . $action, $body)->assertStatus(200);
        }

        $this->headers = [];
        $printCert = $this->withHeaders(['Accept' => 'text/html'])->get('diocese/clergy-transfers/' . $tid . '/print/certificate');
        $printCert->assertStatus(200);
        self::assertStringContainsString('Certificate of Canonical Transfer #' . $tid, (string) $printCert->response()->getBody());

        // 4. Seed 11 additional withdrawn transfers in d1 to exercise pagination & search (12 total).
        for ($i = 1; $i <= 11; $i++) {
            $extra = $this->seedCleric($d1, 'deacon', 'resident');
            $this->db->table('clergy_transfer')->insert([
                'person_id' => $extra['person_id'], 'user_id' => $extra['user_id'],
                'order_code' => 'deacon', 'from_diocese_id' => $d1, 'to_diocese_id' => $d2,
                'status_code' => 'withdrawn', 'initiation_channel' => 'diocesan_office',
                'signification_method' => 'email', 'signified_on' => $today,
                'request_evidence_reference' => 'EXTRA-WITHDRAWN-' . $i,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $this->injectAuth($ord1['user_id'], ['clergy'], ['governance.diocese.approve', 'clergy.transfer.sign', 'clergy.transfer.process']);
        $this->headers = [];
        $p1Res = $this->withHeaders(['Accept' => 'application/json'])
            ->get('diocese/clergy-transfers/diocese/' . $d1 . '?per_page=10&page=1');
        $p1Res->assertStatus(200);
        $p1Json = json_decode((string) $p1Res->response()->getBody(), true);
        self::assertSame(12, (int) ($p1Json['data']['pagination']['total'] ?? 0));
        self::assertSame(2, (int) ($p1Json['data']['pagination']['total_pages'] ?? 0));
        self::assertCount(10, $p1Json['data']['transfers'] ?? []);

        $this->headers = [];
        $p1HtmlRes = $this->withHeaders(['Accept' => 'text/html'])
            ->get('diocese/clergy-transfers/diocese/' . $d1 . '?per_page=10&page=1');
        $p1HtmlRes->assertStatus(200);
        self::assertStringContainsString('Page 1 / 2', (string) $p1HtmlRes->response()->getBody());

        $this->headers = [];
        $p2Res = $this->withHeaders(['Accept' => 'application/json'])
            ->get('diocese/clergy-transfers/diocese/' . $d1 . '?per_page=10&page=2');
        $p2Res->assertStatus(200);
        $p2Json = json_decode((string) $p2Res->response()->getBody(), true);
        self::assertCount(2, $p2Json['data']['transfers'] ?? []);

        $this->headers = [];
        $searchRes = $this->withHeaders(['Accept' => 'application/json'])
            ->get('diocese/clergy-transfers/diocese/' . $d1 . '?q=LD-E2E-FINAL');
        $searchRes->assertStatus(200);
        $searchJson = json_decode((string) $searchRes->response()->getBody(), true);
        self::assertSame(1, (int) ($searchJson['data']['pagination']['total'] ?? 0));
        self::assertSame($tid, (int) ($searchJson['data']['transfers'][0]['id'] ?? 0));

        // 5. Cross-diocese isolation: d3 dioceseadmin gets 403 on d1/d2 dossiers, prints, queue, and clergy-search.
        $this->injectAuth($dioAdmin3['user_id'], ['dioceseadmin'], ['diocese.admin']);
        foreach ([
            'diocese/clergy-transfers/' . $tid,
            'diocese/clergy-transfers/' . $tid . '/print/letters',
            'diocese/clergy-transfers/' . $tid . '/print/certificate',
            'diocese/clergy-transfers/diocese/' . $d1,
            'diocese/clergy-transfers/clergy-search?diocese_id=' . $d1,
        ] as $uri) {
            $this->headers = [];
            $this->withHeaders(['Accept' => 'application/json'])->get($uri)->assertStatus(403);
        }
    }

    /**
     * @param list<string> $groups
     * @param list<string> $permissions
     */
    private function injectAuth(int $userId, array $groups, array $permissions): void
    {
        $fakeUser = new class($userId, $groups, $permissions) extends User {
            /**
             * @param list<string> $groupsForTest
             * @param list<string> $permsForTest
             */
            public function __construct(
                private int $idForTest,
                private array $groupsForTest,
                private array $permsForTest
            ) {
                parent::__construct([
                    'id'       => $idForTest,
                    'username' => 'feat.user.' . $idForTest,
                    'email'    => 'feat.user.' . $idForTest . '@example.org',
                ]);
            }

            public function can(string ...$permissions): bool
            {
                foreach ($permissions as $permission) {
                    if (! in_array($permission, $this->permsForTest, true)) {
                        return false;
                    }
                }

                return true;
            }

            public function inGroup(string ...$groups): bool
            {
                foreach ($groups as $g) {
                    if (in_array($g, $this->groupsForTest, true)) {
                        return true;
                    }
                }

                return false;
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

                    public function forget(?User $user = null): void {}

                    public function getUserId(): ?int
                    {
                        return (int) $this->fakeUser->id;
                    }

                    public function checkAction(User $user, string $type): bool
                    {
                        return false;
                    }

                    public function startLogin(User $user): void {}

                    public function completeLogin(User $user): void {}

                    public function pending(): bool
                    {
                        return false;
                    }

                    public function getPendingMessage(): string
                    {
                        return '';
                    }

                    public function setProvider($provider): void {}

                    public function recordActiveDate(): void {}
                };
            }

            public function loggedIn(): bool
            {
                return true;
            }

            public function user(): ?User
            {
                return $this->fakeUser;
            }

            public function id(): ?int
            {
                return $this->testUserId;
            }
        };

        Services::injectMock('auth', $auth);
    }
}
