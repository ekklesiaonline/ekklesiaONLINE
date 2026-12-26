<?php

namespace Diocese\Controllers;

use App\Controllers\AdminHierarchyGuard;
use App\Controllers\BaseController;
use App\Services\AccountCreationService;
use App\Services\ClergyAuthorizationService;
use App\Services\ClergyInvitationService;
use App\Services\ClergyReviewService;

/**
 * ClergyAccounts — diocesan clergy account management.
 *
 * Clergy are a diocese-domain entity: accounts are created only here, only
 * by diocesan admins, and always through an email invitation — never an
 * admin-set password. The admin's diocese is resolved server-side on every
 * action; no request parameter can move a cleric across dioceses.
 */
class ClergyAccounts extends BaseController
{
    use AdminHierarchyGuard;

    /**
     * Resolve the acting admin's diocese server-side
     * (same pattern as BaseController::resolveDashboardScope()).
     */
    private function adminDioceseId(): int
    {
        $dioceseId = 0;
        try {
            $row = model('DioceseAdminPrimaryModel')->getByUser((int) auth()->id());
            $dioceseId = (int) ($row['diocese_id'] ?? 0);
        } catch (\Throwable $e) {
            $dioceseId = 0;
        }

        if ($dioceseId <= 0) {
            try {
                $profile = model('ProfileModel')->where('user_id', (int) auth()->id())->first();
                $dioceseId = (int) ($profile['diocese_id'] ?? 0);
            } catch (\Throwable $e) {
                $dioceseId = 0;
            }
        }

        return $dioceseId;
    }

    /**
     * Common gate: logged-in user with clergy.manage over a resolvable diocese.
     * Returns the admin diocese id, or 0 after issuing the failure redirect.
     */
    private function authorizedDiocese(): int
    {
        if (! auth()->loggedIn()) {
            return 0;
        }
        if ($this->requirePermission('clergy.manage')) {
            return 0;
        }
        return $this->adminDioceseId();
    }

    private function denyOrRedirect()
    {
        return redirect()->to('/diocese/dashboard')
            ->with('error', lang('Clergy.dioceseScopeRequired'));
    }

    /**
     * Load a clergy account scoped to the admin's diocese, or null.
     * The target must hold the clergy group and have profile.diocese_id =
     * the admin's diocese — diocese A never reads or mutates diocese B.
     */
    private function clergyInScope(int $userId, int $dioceseId): ?array
    {
        return db_connect()->table('users u')
            ->select('u.id, u.active, u.username, p.id AS profile_id, p.user_id, p.person_id, p.diocese_id,
                p.first_name, p.middle_name, p.last_name, p.portal_access, p.phone, p.address, p.city, p.state, p.country')
            ->join('profile p', 'p.user_id = u.id', 'inner')
            ->join('auth_groups_users g', "g.user_id = u.id AND g.group = 'clergy'", 'inner')
            ->where('u.id', $userId)
            ->where('p.diocese_id', $dioceseId)
            ->get()->getRowArray();
    }

    public function index()
    {
        $dioceseId = $this->authorizedDiocese();
        if ($dioceseId <= 0) {
            return $this->denyOrRedirect();
        }

        $q = trim((string) $this->request->getGet('q'));

        $base = fn () => db_connect()->table('users u')
            ->select('u.id, u.active, p.first_name, p.last_name, p.portal_access, i.secret AS email, i.invitation_sent_at')
            ->join('profile p', 'p.user_id = u.id', 'inner')
            ->join('auth_groups_users g', "g.user_id = u.id AND g.group = 'clergy'", 'inner')
            ->join('auth_identities i', "i.user_id = u.id AND i.type = 'email_password'", 'left')
            ->where('p.diocese_id', $dioceseId)
            ->orderBy('p.last_name', 'ASC')
            ->orderBy('p.first_name', 'ASC');

        // Overview cards always reflect the full diocesan roster, not the
        // filtered view.
        $statsRoster = $this->enrichRoster($base()->get()->getResultArray(), $dioceseId);

        $builder = $base();
        if ($q !== '') {
            $builder->groupStart()
                ->like('p.first_name', $q)
                ->orLike('p.last_name', $q)
                ->orLike('i.secret', $q)
                ->groupEnd();
        }

        // Without a search term the filtered roster equals the full roster:
        // reuse it instead of re-querying and re-enriching.
        if ($q === '') {
            $roster = $statsRoster;
        } else {
            $roster = $this->enrichRoster($builder->get()->getResultArray(), $dioceseId);
        }

        return view('Diocese\Views\Clergy/index', array_merge(
            $this->getCommonViewData(lang('Clergy.manageTitle')),
            [
                'clergy' => $roster,
                'q'      => $q,
                'stats'  => $this->dashboardStats($statsRoster, $dioceseId),
                'queues'     => $this->workQueues($dioceseId, $statsRoster),
                'dioceseId'  => $dioceseId,
            ]
        ));
    }

    /**
     * Attach office, canonical standing, ordination, and licensed
     * appointment summaries to each roster row (read-only, batched).
     *
     * @param array<int, array<string, mixed>> $clergy
     * @return array<int, array<string, mixed>>
     */
    private function enrichRoster(array $clergy, int $dioceseId): array
    {
        if ($clergy === []) {
            return $clergy;
        }

        $db      = db_connect();
        $userIds = array_map(static fn (array $row): int => (int) $row['id'], $clergy);

        $personIds = [];
        foreach (db_connect()->table('profile')
            ->select('user_id, person_id')->whereIn('user_id', $userIds)->get()->getResultArray() as $p) {
            if ((int) ($p['person_id'] ?? 0) > 0) {
                $personIds[(int) $p['user_id']] = (int) $p['person_id'];
            }
        }

        $now = date('Y-m-d');

        // Only offices inside this diocese and currently in force:
        // approved, started, and not yet ended.
        $positions = [];
        foreach ($db->table('leadership_position lp')
            ->select('lp.user_id, lp.title, lp.scope_type, lp.pastoral_in_charge, c.name AS parish_name, dn.name AS deanery_name')
            ->join('parish c', 'c.id = lp.parish_id', 'left')
            ->join('deanery dn', 'dn.id = lp.deanery_id', 'left')
            ->where('lp.active', 1)
            ->where('lp.approved_at IS NOT NULL', null, false)
            ->where('lp.revoked_at IS NULL', null, false)
            ->groupStart()->where('lp.started_at IS NULL', null, false)->orWhere('lp.started_at <=', $now)->groupEnd()
            ->groupStart()->where('lp.ended_at IS NULL', null, false)->orWhere('lp.ended_at >=', $now)->groupEnd()
            ->whereIn('lp.user_id', $userIds)
            ->groupStart()
                ->groupStart()->where('lp.scope_type', 'diocese')->where('lp.diocese_id', $dioceseId)->groupEnd()
                ->orGroupStart()->where('lp.scope_type', 'parish')->where('c.diocese_id', $dioceseId)->groupEnd()
                ->orGroupStart()->where('lp.scope_type', 'deanery')->where('dn.diocese_id', $dioceseId)->groupEnd()
            ->groupEnd()
            ->orderBy('lp.scope_type', 'ASC')
            ->orderBy('lp.title', 'ASC')
            ->get()->getResultArray() as $pos) {
            $positions[(int) $pos['user_id']][] = $pos;
        }

        $standings = $ordinations = $appointments = [];
        $personIdList = array_values($personIds);
        if ($personIdList !== [] && $db->tableExists('clergy_canonical_status')) {
            $today = date('Y-m-d');
            $rows = $db->table('clergy_canonical_status')
                ->whereIn('person_id', $personIdList)
                ->where('diocese_id', $dioceseId)
                ->orderBy("(effective_to IS NULL OR effective_to >= " . $db->escape($today) . ") DESC", '', false)
                ->orderBy('effective_from', 'DESC')
                ->get()->getResultArray();
            foreach ($rows as $row) {
                $standings[(int) $row['person_id']] ??= $row;
            }
        }
        if ($personIdList !== [] && $db->tableExists('clergy_ordination')) {
            foreach ($db->table('clergy_ordination')
                ->whereIn('person_id', $personIdList)
                ->orderBy('ordained_on', 'DESC')
                ->get()->getResultArray() as $row) {
                $ordinations[(int) $row['person_id']][] = $row;
            }
        }
        if ($personIdList !== [] && $db->tableExists('clergy_appointment')) {
            $rows = $db->table('clergy_appointment ca')
                ->select('ca.person_id, ca.appointment_type, ca.status, ca.licensed_on, c.name AS parish_name')
                ->join('parish c', 'c.id = ca.parish_id', 'inner')
                ->where('c.diocese_id', $dioceseId)
                ->where('ca.licensed_on IS NOT NULL', null, false)
                ->whereIn('ca.person_id', $personIdList)
                ->orderBy('ca.started_on', 'DESC')
                ->get()->getResultArray();
            foreach ($rows as $row) {
                $appointments[(int) $row['person_id']] ??= $row;
            }
        }

        foreach ($clergy as &$row) {
            $uid = (int) $row['id'];
            $pid = $personIds[$uid] ?? 0;
            $row['person_id']    = $pid;
            $row['positions']    = $positions[$uid] ?? [];
            $row['standing']     = $pid > 0 ? ($standings[$pid] ?? null) : null;
            $row['ordination']   = $pid > 0 ? $this->selectRosterOrdination($ordinations[$pid] ?? []) : null;
            $row['appointment']  = $pid > 0 ? ($appointments[$pid] ?? null) : null;
        }
        unset($row);

        return $clergy;
    }

    /**
     * Pick the ordination row that should represent a cleric on the roster.
     * Any unverified row takes precedence so the work queue cannot be hidden
     * by an earlier verified lower order; within each group the highest order
     * is shown first.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private function selectRosterOrdination(array $rows): ?array
    {
        if ($rows === []) {
            return null;
        }

        $unverified = array_values(array_filter(
            $rows,
            static fn (array $row): bool => (string) ($row['verification_status'] ?? '') !== 'verified'
        ));
        $pool = $unverified !== [] ? $unverified : $rows;
        $rank = static fn (?array $row): int => [
            'deacon' => 1,
            'priest' => 2,
            'bishop' => 3,
        ][(string) ($row['order_code'] ?? '')] ?? 0;

        usort($pool, static function (array $a, array $b) use ($rank): int {
            return $rank($b) <=> $rank($a)
                ?: strcmp((string) ($b['ordained_on'] ?? ''), (string) ($a['ordained_on'] ?? ''))
                ?: ((int) ($b['id'] ?? 0) <=> (int) ($a['id'] ?? 0));
        });

        return $pool[0];
    }

    /**
     * Work queues rendered on the dashboard, each gated by the same
     * permission as its ClergyReview action endpoints. All lists are
     * resolved against the admin's diocese server-side.
     *
     * @param array<int, array<string, mixed>> $statsRoster enriched full roster
     * @return array<string, mixed>
     */
    private function workQueues(int $dioceseId, array $statsRoster): array
    {
        $user = auth()->user();
        $db   = db_connect();
        $now  = date('Y-m-d');

        // A queue is actionable only when the viewer holds the coarse
        // permission AND a live office/delegation grant for this diocese
        // (the same check the ClergyReview endpoints enforce).
        $authz    = new ClergyAuthorizationService();
        $actorId  = (int) auth()->id();
        $actionable = static fn (string $permission): bool => $user->can($permission)
            && $authz->allows($actorId, $permission, 'diocese', $dioceseId);

        $queues = [
            'ordinary_installed' => $authz->hasInstalledOrdinary($dioceseId),
            'can_appointments'   => $actionable('clergy.appointment.manage'),
            'can_ordination'     => $actionable('clergy.ordination.verify'),
            'can_governance'     => $actionable('governance.diocese.approve'),
        ];

        if ($queues['can_appointments'] && $db->tableExists('clergy_appointment_request')) {
            $queues['appointment_requests'] = $db->table('clergy_appointment_request r')
                ->select('r.id, r.person_id, r.proposed_office, r.created_at, p.first_name, p.last_name, pa.name AS parish_name')
                ->join('person p', 'p.id = r.person_id', 'left')
                ->join('parish pa', 'pa.id = r.parish_id', 'left')
                ->where('r.diocese_id', $dioceseId)
                ->where('r.review_status', 'pending')
                ->orderBy('r.id', 'ASC')
                ->get()->getResultArray();

            // Offices recorded but not yet approved, inside this diocese:
            // permission-bearing offices approve via approveOffice() and
            // title-only notice offices (diocese scope only) via
            // approveDiocesanNoticeOffice() — the endpoint dispatches on
            // role_code. Lay offices follow their own workflows.
            $queues['pending_offices'] = $db->table('leadership_position lp')
                ->select('lp.id, lp.user_id, lp.title, lp.role_code, lp.scope_type, lp.started_at,
                    pr.first_name, pr.last_name, c.name AS parish_name, dn.name AS deanery_name')
                ->join('profile pr', 'pr.user_id = lp.user_id', 'left')
                ->join('parish c', 'c.id = lp.parish_id', 'left')
                ->join('deanery dn', 'dn.id = lp.deanery_id', 'left')
                ->where('lp.active', 1)
                ->groupStart()
                    ->whereIn('lp.role_code', array_keys(ClergyReviewService::OFFICE_PERMISSIONS))
                    ->orGroupStart()
                        ->whereIn('lp.role_code', ClergyReviewService::NOTICE_OFFICES)
                        ->where('lp.scope_type', 'diocese')
                    ->groupEnd()
                ->groupEnd()
                ->where('lp.approved_at IS NULL', null, false)
                ->where('lp.revoked_at IS NULL', null, false)
                ->groupStart()
                    ->groupStart()->where('lp.scope_type', 'diocese')->where('lp.diocese_id', $dioceseId)->groupEnd()
                    ->orGroupStart()->where('lp.scope_type', 'parish')->where('c.diocese_id', $dioceseId)->groupEnd()
                    ->orGroupStart()->where('lp.scope_type', 'deanery')->where('dn.diocese_id', $dioceseId)->groupEnd()
                ->groupEnd()
                ->orderBy('lp.id', 'ASC')
                ->get()->getResultArray();

            // Clergy on this diocese's roster holding no current office and
            // no pending hire request or staged office — the same population
            // the member portal "awaiting appointment" badge describes.
            // Exclusions mirror the other two queues so nobody is listed twice.
            $rosterUserIds = array_map(static fn (array $row): int => (int) $row['id'], $statsRoster);
            $personIdsByUser = [];
            foreach ($statsRoster as $row) {
                $pid = (int) ($row['person_id'] ?? 0);
                if ($pid > 0) {
                    $personIdsByUser[(int) $row['id']][$pid] = true;
                }
            }
            if ($db->tableExists('user_person') && $rosterUserIds !== []) {
                foreach ($db->table('user_person')->select('user_id, person_id')
                    ->whereIn('user_id', $rosterUserIds)->get()->getResultArray() as $link) {
                    $personIdsByUser[(int) $link['user_id']][(int) $link['person_id']] = true;
                }
            }
            $pendingRequestPersonIds = [];
            foreach (($queues['appointment_requests'] ?? []) as $req) {
                $pendingRequestPersonIds[(int) ($req['person_id'] ?? 0)] = true;
            }
            $pendingOfficeUserIds = [];
            foreach (($queues['pending_offices'] ?? []) as $office) {
                $pendingOfficeUserIds[(int) ($office['user_id'] ?? 0)] = true;
            }
            $appointedUserIds = (new ClergyReviewService())->appointedUserIds($rosterUserIds);
            $queues['awaiting_appointment'] = [];
            foreach ($statsRoster as $row) {
                $uid = (int) $row['id'];
                if (isset($appointedUserIds[$uid]) || isset($pendingOfficeUserIds[$uid])) {
                    continue;
                }
                $hasPendingRequest = false;
                foreach (array_keys($personIdsByUser[$uid] ?? []) as $pid) {
                    if (isset($pendingRequestPersonIds[$pid])) {
                        $hasPendingRequest = true;
                        break;
                    }
                }
                if ($hasPendingRequest) {
                    continue;
                }
                $queues['awaiting_appointment'][] = [
                    'id'            => $uid,
                    'first_name'    => $row['first_name'] ?? '',
                    'last_name'     => $row['last_name'] ?? '',
                    'email'         => $row['email'] ?? '',
                    'portal_access' => (string) ($row['portal_access'] ?? 'none'),
                ];
            }
        }

        if ($queues['can_ordination'] && $db->tableExists('clergy_transition_candidate')) {
            // Same jurisdiction predicate as ClergyReview::candidates.
            $queues['candidates'] = $db->table('clergy_transition_candidate tc')
                ->distinct()
                ->select('tc.id, tc.source_type, tc.user_id, tc.person_id, tc.proposed_order, tc.proposed_office, tc.scope_type, tc.scope_id,
                    pr.first_name, pr.last_name, pn.first_name AS person_first_name, pn.last_name AS person_last_name, pa.name AS parish_name')
                ->join('parish p', "tc.scope_type = 'parish' AND p.id = tc.scope_id", 'left')
                ->join('profile pr', 'pr.user_id = tc.user_id', 'left')
                ->join('parish pp', 'pp.id = pr.parish_id', 'left')
                ->join('person pn', 'pn.id = tc.person_id', 'left')
                ->join('parish pa', 'pa.id = tc.scope_id', 'left')
                ->where('tc.review_status', 'pending')
                ->groupStart()
                    ->groupStart()->where('tc.scope_type', 'diocese')->where('tc.scope_id', $dioceseId)->groupEnd()
                    ->orGroupStart()->where('tc.scope_type', 'parish')->where('p.diocese_id', $dioceseId)->groupEnd()
                    ->orGroupStart()->where('tc.scope_type', null)
                        ->groupStart()->where('pr.diocese_id', $dioceseId)->orWhere('pp.diocese_id', $dioceseId)->groupEnd()
                    ->groupEnd()
                ->groupEnd()
                ->orderBy('tc.id', 'ASC')
                ->get()->getResultArray();

            // Clergy on the register whose ordination is missing or unverified.
            $queues['unverified_ordinations'] = [];
            foreach ($statsRoster as $row) {
                $ordination = $row['ordination'] ?? null;
                if ((int) ($row['person_id'] ?? 0) > 0
                    && ($ordination === null || ($ordination['verification_status'] ?? '') !== 'verified')) {
                    $queues['unverified_ordinations'][] = [
                        'person_id'  => (int) $row['person_id'],
                        'name'       => trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? '')),
                        'order_code' => $ordination['order_code'] ?? null,
                        'verification_status' => $ordination['verification_status'] ?? null,
                    ];
                }
            }
        }

        if ($queues['can_governance'] && $db->tableExists('clergy_access_grant')) {
            $queues['delegations'] = $db->table('clergy_access_grant g')
                ->select('g.id, g.permission, g.ends_at, pr.first_name, pr.last_name, gpr.first_name AS grantor_first_name, gpr.last_name AS grantor_last_name')
                ->join('profile pr', 'pr.user_id = g.user_id', 'inner')
                ->join('profile gpr', 'gpr.user_id = g.granted_by_user_id', 'left')
                ->where('g.grant_type', 'delegation')
                ->where('g.scope_type', 'diocese')
                ->where('g.scope_id', $dioceseId)
                ->where('g.revoked_at IS NULL', null, false)
                ->groupStart()->where('g.ends_at IS NULL', null, false)->orWhere('g.ends_at >=', $now)->groupEnd()
                ->orderBy('g.ends_at', 'ASC')
                ->get()->getResultArray();

            // Delegation targets: active accounts belonging to this diocese.
            $queues['delegation_targets'] = $db->table('users u')
                ->select('u.id, p.first_name, p.last_name')
                ->join('profile p', 'p.user_id = u.id', 'inner')
                ->where('u.active', 1)
                ->where('p.diocese_id', $dioceseId)
                ->orderBy('p.last_name', 'ASC')
                ->orderBy('p.first_name', 'ASC')
                ->get()->getResultArray();
        }

        return $queues;
    }

    /**
     * Overview-card metrics for the diocesan clergy dashboard.
     *
     * @param array<int, array<string, mixed>> $roster enriched roster rows
     * @return array<string, int>
     */
    private function dashboardStats(array $roster, int $dioceseId): array
    {
        $db = db_connect();

        $active = $awaiting = $invited = 0;
        foreach ($roster as $row) {
            if ((int) ($row['active'] ?? 0) === 1) {
                $active++;
            }
            $hasParishOffice = false;
            foreach (($row['positions'] ?? []) as $pos) {
                if (($pos['scope_type'] ?? '') === 'parish') {
                    $hasParishOffice = true;
                    break;
                }
            }
            if (! $hasParishOffice) {
                $awaiting++;
            }
            if (($row['portal_access'] ?? '') === 'invited') {
                $invited++;
            }
        }

        $pendingRequests = 0;
        if ($db->tableExists('clergy_appointment_request')) {
            $pendingRequests = (int) $db->table('clergy_appointment_request')
                ->where('diocese_id', $dioceseId)
                ->where('review_status', 'pending')
                ->countAllResults();
        }

        // Same jurisdiction predicate as ClergyReview::candidates: diocese and
        // parish scopes resolve directly; legacy group candidates resolve
        // through the candidate's profile diocese or profile parish.
        $pendingCandidates = 0;
        if ($db->tableExists('clergy_transition_candidate')) {
            // countAllResults() would reset the select and count joined rows, so
            // count distinct candidate ids instead — mirrors the candidates
            // work-queue query in workQueues().
            $pendingCandidates = (int) ($db->table('clergy_transition_candidate tc')
                ->select('COUNT(DISTINCT tc.id) AS cnt', false)
                ->join('parish p', "tc.scope_type = 'parish' AND p.id = tc.scope_id", 'left')
                ->join('profile pr', 'pr.user_id = tc.user_id', 'left')
                ->join('parish pp', 'pp.id = pr.parish_id', 'left')
                ->join('person pn', 'pn.id = tc.person_id', 'left')
                ->join('parish pa', 'pa.id = tc.scope_id', 'left')
                ->where('tc.review_status', 'pending')
                ->groupStart()
                    ->groupStart()->where('tc.scope_type', 'diocese')->where('tc.scope_id', $dioceseId)->groupEnd()
                    ->orGroupStart()->where('tc.scope_type', 'parish')->where('p.diocese_id', $dioceseId)->groupEnd()
                    ->orGroupStart()->where('tc.scope_type', null)
                        ->groupStart()->where('pr.diocese_id', $dioceseId)->orWhere('pp.diocese_id', $dioceseId)->groupEnd()
                    ->groupEnd()
                ->groupEnd()
                ->get()->getRow()->cnt ?? 0);
        }

        $expiringGrants = 0;
        if ($db->tableExists('clergy_access_grant')) {
            $expiringGrants = (int) $db->table('clergy_access_grant g')
                ->join('profile p', 'p.user_id = g.user_id', 'inner')
                ->where('p.diocese_id', $dioceseId)
                ->where('g.revoked_at IS NULL', null, false)
                ->where('g.ends_at IS NOT NULL', null, false)
                ->where('g.ends_at <=', date('Y-m-d H:i:s', strtotime('+30 days')))
                ->where('g.ends_at >=', date('Y-m-d H:i:s'))
                ->countAllResults();
        }

        return [
            'total'             => count($roster),
            'active'            => $active,
            'awaiting'          => $awaiting,
            'invited'           => $invited,
            'pending_requests'  => $pendingRequests,
            'pending_candidates' => $pendingCandidates,
            'expiring_grants'   => $expiringGrants,
        ];
    }

    public function create()
    {
        $dioceseId = $this->authorizedDiocese();
        if ($dioceseId <= 0) {
            return $this->denyOrRedirect();
        }

        return view('Diocese\Views\Clergy/create', array_merge(
            $this->getCommonViewData(lang('Clergy.createTitle')),
            ['diocese' => model('DiocesesModel')->find($dioceseId)]
        ));
    }

    public function store()
    {
        $dioceseId = $this->authorizedDiocese();
        if ($dioceseId <= 0) {
            return $this->denyOrRedirect();
        }

        $rules = [
            'email' => 'required|valid_email',
            'first_name' => 'required|min_length[2]|max_length[255]',
            'last_name' => 'required|min_length[2]|max_length[255]',
            'person_id' => 'permit_empty|is_natural_no_zero|is_not_unique[person.id]',
            'expected_order' => 'required|in_list[deacon,priest,bishop]',
        ];
        if (! $this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $email = $this->normalizeEmail((string) $this->request->getPost('email'));
        if ($this->emailIdentityExists($email)) {
            return redirect()->back()->withInput()->with('errors', ['email' => lang('Clergy.emailInUse')]);
        }

        // "Link to existing person": only a canonical-registry person of THIS
        // diocese with no linked user_person may be attached.
        $personId = (int) ($this->request->getPost('person_id') ?: 0);
        if ($personId > 0 && ! $this->linkablePerson($personId, $dioceseId)) {
            return redirect()->back()->withInput()->with('errors', [
                'person_id' => lang('Clergy.personNotLinkable'),
            ]);
        }

        try {
            $created = (new AccountCreationService())->createAccount([
                'email' => $email,
                'role' => 'clergy',
                'invited' => true,
                'diocese_id' => $dioceseId,
                'person_id' => $personId > 0 ? $personId : null,
                'create_person' => true,
                'portal_access' => 'invited',
                'expected_order' => (string) $this->request->getPost('expected_order'),
                'profile' => [
                    'first_name' => $this->request->getPost('first_name'),
                    'middle_name' => $this->request->getPost('middle_name'),
                    'last_name' => $this->request->getPost('last_name'),
                ],
            ]);
        } catch (\RuntimeException $e) {
            return $this->safeRedirectError(lang('Clergy.createFailed'), $e);
        }

        try {
            (new ClergyInvitationService())->send((int) $created['user_id'], $email);
            $sent = true;
        } catch (\Throwable $e) {
            $sent = false;
        }

        $this->audit()->log('clergy.account.create', [
            'diocese_id' => $dioceseId,
            'entity_type' => 'user',
            'entity_id' => (int) $created['user_id'],
            'new_values' => [
                'role' => 'clergy',
                'portal_access' => 'invited',
                'linked_person_id' => $personId > 0 ? $personId : ($created['person_id'] ?? null),
                'expected_order' => (string) $this->request->getPost('expected_order'),
                'invitation_sent' => $sent,
            ],
        ]);

        $message = $sent ? lang('Clergy.invitationSent') : lang('Clergy.invitationSendFailed');

        return redirect()->to('/diocese/clergy')->with($sent ? 'success' : 'error', $message);
    }

    /**
     * Diocese-scoped picker: canonical-registry persons (ordination or
     * canonical-status rows in this diocese) without a linked user_person.
     */
    public function personSearch()
    {
        $dioceseId = $this->authorizedDiocese();
        if ($dioceseId <= 0) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403);
        }

        $q = trim((string) $this->request->getGet('q'));

        $persons = array_values(array_filter(
            db_connect()->table('person p')
                ->distinct()
                ->select('p.id, p.first_name, p.last_name')
                ->join('user_person up', 'up.person_id = p.id', 'left')
                ->where('up.person_id', null)
                ->groupStart()
                    ->like('p.first_name', $q)
                    ->orLike('p.last_name', $q)
                ->groupEnd()
                ->orderBy('p.last_name', 'ASC')
                ->orderBy('p.first_name', 'ASC')
                ->limit(50)
                ->get()->getResultArray(),
            static fn (array $person): bool => self::personInRegistry((int) $person['id'], $dioceseId)
        ));

        return $this->jsonResponse(['success' => true, 'data' => $persons]);
    }

    /**
     * Diocese-scoped picker for existing non-clergy, non-admin portal accounts
     * eligible to be enrolled/converted into the diocesan clergy roster.
     */
    public function accountSearch()
    {
        $dioceseId = $this->authorizedDiocese();
        if ($dioceseId <= 0) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403);
        }

        $q = trim((string) $this->request->getGet('q'));
        $accounts = (new \App\Services\ClergyAccountConversionService())->searchConvertibleAccounts($dioceseId, $q);

        return $this->jsonResponse(['success' => true, 'data' => $accounts]);
    }

    /**
     * Convert an existing registered lay account into a diocesan clergy account.
     */
    public function convert()
    {
        $dioceseId = $this->authorizedDiocese();
        if ($dioceseId <= 0) {
            return $this->denyOrRedirect();
        }

        $rules = [
            'user_id'                 => 'required|is_natural_no_zero|is_not_unique[users.id]',
            'expected_order'          => 'required|in_list[deacon,priest,bishop]',
            'affiliation_disposition' => 'required|in_list[close_transferred,retain_historical_personal]',
            'disposition_reason'      => 'permit_empty|max_length[500]',
        ];
        if (! $this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $targetUserId = (int) $this->request->getPost('user_id');
        $expectedOrder = (string) $this->request->getPost('expected_order');
        $disposition = (string) $this->request->getPost('affiliation_disposition');
        $reason = (string) ($this->request->getPost('disposition_reason') ?? '');

        $result = (new \App\Services\ClergyAccountConversionService())->convertToClergy(
            (int) auth()->id(),
            $dioceseId,
            $targetUserId,
            $expectedOrder,
            $disposition,
            $reason
        );

        if (! ($result['ok'] ?? false)) {
            return redirect()->back()->withInput()->with('error', (string) ($result['message'] ?? lang('Clergy.convertFailed')));
        }

        $this->audit()->log('clergy.account.converted_from_lay', [
            'diocese_id'  => $dioceseId,
            'entity_type' => 'user',
            'entity_id'   => $targetUserId,
            'new_values'  => [
                'role'                    => 'clergy',
                'linked_person_id'        => $result['person_id'],
                'expected_order'          => $expectedOrder,
                'affiliation_disposition' => $disposition,
                'affected_parish_ids'     => $result['affected_parish_ids'],
            ],
        ]);

        return redirect()->to('/diocese/clergy/' . $targetUserId)->with('success', lang('Clergy.convertSuccess'));
    }

    public function show(int $id)
    {
        $dioceseId = $this->authorizedDiocese();
        if ($dioceseId <= 0) {
            return $this->denyOrRedirect();
        }

        $clergy = $this->clergyInScope($id, $dioceseId);
        if ($clergy === null) {
            return redirect()->to('/diocese/clergy')->with('error', lang('Clergy.notFound'));
        }

        $db = db_connect();
        $parishes = $db->table('parish')
            ->select('id, name')
            ->where('diocese_id', $dioceseId)
            ->where('deleted_at', null)
            ->orderBy('name', 'ASC')
            ->get()
            ->getResultArray();
        $deaneries = $db->tableExists('deanery')
            ? $db->table('deanery')
                ->select('id, name')
                ->where('diocese_id', $dioceseId)
                ->where('active', 1)
                ->orderBy('name', 'ASC')
                ->get()
                ->getResultArray()
            : [];

        $transfers = (new \App\Services\ClergyTransferService($db))->listForPerson((int) ($clergy['person_id'] ?? 0));

        return view('Diocese\Views\Clergy/detail', array_merge(
            $this->getCommonViewData(lang('Clergy.detailTitle')),
            [
                'clergy'    => $clergy,
                'dioceseId' => $dioceseId,
                'parishes'  => $parishes,
                'deaneries' => $deaneries,
                'identity'  => $db->table('auth_identities')
                    ->where('user_id', $id)->where('type', 'email_password')->get()->getRowArray(),
                'canonical' => $this->canonicalSummary((int) ($clergy['person_id'] ?? 0), $dioceseId, (int) $clergy['id']),
                'transfers' => $transfers,
            ]
        ));
    }

    public function edit(int $id)
    {
        $dioceseId = $this->authorizedDiocese();
        if ($dioceseId <= 0) {
            return $this->denyOrRedirect();
        }

        $clergy = $this->clergyInScope($id, $dioceseId);
        if ($clergy === null) {
            return redirect()->to('/diocese/clergy')->with('error', lang('Clergy.notFound'));
        }

        return view('Diocese\Views\Clergy/edit', array_merge(
            $this->getCommonViewData(lang('Clergy.editTitle')),
            [
                'clergy' => $clergy,
                'canonical' => $this->canonicalSummary((int) ($clergy['person_id'] ?? 0), $dioceseId),
            ]
        ));
    }

    public function update(int $id)
    {
        $dioceseId = $this->authorizedDiocese();
        if ($dioceseId <= 0) {
            return $this->denyOrRedirect();
        }

        $clergy = $this->clergyInScope($id, $dioceseId);
        if ($clergy === null) {
            return redirect()->to('/diocese/clergy')->with('error', lang('Clergy.notFound'));
        }

        if ($guardCode = $this->guardTargetUserMutation($id)) {
            return redirect()->to('/diocese/clergy/' . $id)->with('error', $this->hierarchyGuardMessage($guardCode));
        }

        // Diocese-owned account admin edits only identity fields; canonical
        // fields (ordination, standing) stay on the diocesan review workflow.
        $rules = [
            'first_name' => 'required|min_length[2]|max_length[255]',
            'middle_name' => 'permit_empty|max_length[255]',
            'last_name' => 'required|min_length[2]|max_length[255]',
        ];
        if (! $this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        model('ProfileModel')->update((int) $clergy['profile_id'], [
            'first_name' => $this->request->getPost('first_name'),
            'middle_name' => $this->request->getPost('middle_name'),
            'last_name' => $this->request->getPost('last_name'),
        ]);

        (new \App\Services\PersonProfileSyncService())->syncFromProfile((int) $clergy['profile_id']);

        $this->audit()->log('clergy.account.update', [
            'diocese_id' => $dioceseId,
            'entity_type' => 'user',
            'entity_id' => $id,
        ]);

        return redirect()->to('/diocese/clergy/' . $id)->with('success', lang('App.successUpdated'));
    }

    /**
     * Disable portal access (users.active=0) — never a canonical suspension.
     * Canonical standing changes remain a separate diocesan review action.
     */
    public function deactivate(int $id)
    {
        $dioceseId = $this->authorizedDiocese();
        if ($dioceseId <= 0) {
            return $this->denyOrRedirect();
        }

        $clergy = $this->clergyInScope($id, $dioceseId);
        if ($clergy === null) {
            return redirect()->to('/diocese/clergy')->with('error', lang('Clergy.notFound'));
        }

        if ($guardCode = $this->guardTargetUserMutation($id, true)) {
            return redirect()->to('/diocese/clergy/' . $id)->with('error', $this->hierarchyGuardMessage($guardCode));
        }

        // Accounts holding an admin group are only mutated through the
        // dedicated admin flows (which carry primary-account protections) —
        // never through the clergy view, which would allow peer lockout.
        if ($this->getUserRolePriority($id) > 0) {
            return redirect()->to('/diocese/clergy/' . $id)->with('error', lang('Clergy.cannotDeactivateAdmin'));
        }

        db_connect()->table('users')->where('id', $id)->update([
            'active' => 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        // Defense in depth: a pending invitation / magic-link must not outlive
        // the disable action.
        $target = auth()->getProvider()->findById($id);
        if ($target !== null) {
            model(\CodeIgniter\Shield\Models\UserIdentityModel::class)
                ->deleteIdentitiesByType($target, \CodeIgniter\Shield\Authentication\Authenticators\Session::ID_TYPE_MAGIC_LINK);
        }

        $this->audit()->log('clergy.account.portal_disabled', [
            'diocese_id' => $dioceseId,
            'entity_type' => 'user',
            'entity_id' => $id,
        ]);

        return redirect()->to('/diocese/clergy/' . $id)->with('success', lang('Clergy.portalAccessDisabled'));
    }

    /**
     * Re-enable portal access (users.active=1) for a clergy account that was
     * disabled here. Grants are not re-issued: offices stay as recorded and
     * only work again while still approved, unrevoked and in date.
     */
    public function reactivate(int $id)
    {
        $dioceseId = $this->authorizedDiocese();
        if ($dioceseId <= 0) {
            return $this->denyOrRedirect();
        }

        $clergy = $this->clergyInScope($id, $dioceseId);
        if ($clergy === null) {
            return redirect()->to('/diocese/clergy')->with('error', lang('Clergy.notFound'));
        }

        if ($guardCode = $this->guardTargetUserMutation($id)) {
            return redirect()->to('/diocese/clergy/' . $id)->with('error', $this->hierarchyGuardMessage($guardCode));
        }

        if ($this->getUserRolePriority($id) > 0) {
            return redirect()->to('/diocese/clergy/' . $id)->with('error', lang('Clergy.cannotDeactivateAdmin'));
        }

        if ((int) ($clergy['active'] ?? 0) === 1) {
            return redirect()->to('/diocese/clergy/' . $id);
        }

        db_connect()->table('users')->where('id', $id)->update([
            'active' => 1,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->audit()->log('clergy.account.portal_enabled', [
            'diocese_id' => $dioceseId,
            'entity_type' => 'user',
            'entity_id' => $id,
        ]);

        return redirect()->to('/diocese/clergy/' . $id)->with('success', lang('Clergy.portalAccessEnabled'));
    }

    public function resendInvitation(int $id)
    {
        $dioceseId = $this->authorizedDiocese();
        if ($dioceseId <= 0) {
            return $this->denyOrRedirect();
        }

        $clergy = $this->clergyInScope($id, $dioceseId);
        if ($clergy === null) {
            return redirect()->to('/diocese/clergy')->with('error', lang('Clergy.notFound'));
        }

        if ($guardCode = $this->guardTargetUserMutation($id)) {
            return redirect()->to('/diocese/clergy/' . $id)->with('error', $this->hierarchyGuardMessage($guardCode));
        }

        if ((int) ($clergy['active'] ?? 0) !== 1) {
            return redirect()->to('/diocese/clergy/' . $id)->with('error', lang('Clergy.invitationSendFailed'));
        }

        $identity = db_connect()->table('auth_identities')
            ->where('user_id', $id)->where('type', 'email_password')->get()->getRowArray();
        $email = (string) ($identity['secret'] ?? '');

        // Cooldown: prevents using resend as an email-bombing vector.
        $lastSent = (string) ($identity['invitation_sent_at'] ?? '');
        if ($lastSent !== '' && strtotime($lastSent) !== false && strtotime($lastSent) > time() - 60) {
            return redirect()->to('/diocese/clergy/' . $id)->with('error', lang('Clergy.invitationResendCooldown'));
        }

        try {
            (new ClergyInvitationService())->send($id, $email);
        } catch (\Throwable $e) {
            return redirect()->to('/diocese/clergy/' . $id)->with('error', lang('Clergy.invitationSendFailed'));
        }

        $this->audit()->log('clergy.account.invitation_resent', [
            'diocese_id' => $dioceseId,
            'entity_type' => 'user',
            'entity_id' => $id,
        ]);

        return redirect()->to('/diocese/clergy/' . $id)->with('success', lang('Clergy.invitationSent'));
    }

    /**
     * A person is linkable only when they hold canonical records in THIS
     * diocese (ordination evidence recorded here, or canonical standing here)
     * and have no linked user account.
     */
    private function linkablePerson(int $personId, int $dioceseId): bool
    {
        $db = db_connect();

        if ($db->tableExists('user_person')
            && $db->table('user_person')->where('person_id', $personId)->countAllResults() > 0) {
            return false;
        }

        return self::personInRegistry($personId, $dioceseId);
    }

    /**
     * A person belongs to this diocese's canonical registry when they hold a
     * canonical-status row here, or hold ordination evidence with no standing
     * recorded in any other diocese (newly registered, not yet resident).
     */
    private static function personInRegistry(int $personId, int $dioceseId): bool
    {
        $db = db_connect();

        if ($db->table('clergy_canonical_status')
            ->where('person_id', $personId)->where('diocese_id', $dioceseId)->countAllResults() > 0) {
            return true;
        }

        if ($db->table('clergy_ordination')->where('person_id', $personId)->countAllResults() === 0) {
            return false;
        }

        return $db->table('clergy_canonical_status')
            ->where('person_id', $personId)->where('diocese_id !=', $dioceseId)->countAllResults() === 0;
    }

    /**
     * Read-only canonical dossier for the detail view: ordination,
     * standing, office history, licensed appointments and access grants,
     * all restricted to the admin's diocese.
     *
     * @return array{ordinations: array, standings: array, offices: array, appointments: array, grants: array}
     */
    private function canonicalSummary(int $personId, int $dioceseId, int $userId = 0): array
    {
        if ($personId <= 0 && $userId <= 0) {
            return ['ordinations' => [], 'standings' => [], 'offices' => [], 'appointments' => [], 'grants' => []];
        }

        $db = db_connect();

        $ordinations = $personId > 0 ? $db->table('clergy_ordination')
            ->where('person_id', $personId)
            ->orderBy('ordained_on', 'ASC')->get()->getResultArray() : [];

        $standings = $personId > 0 ? $db->table('clergy_canonical_status')
            ->where('person_id', $personId)->where('diocese_id', $dioceseId)
            ->orderBy('effective_from', 'DESC')->get()->getResultArray() : [];

        // Full office history for the account, restricted to offices inside
        // this diocese (same scope predicate as the roster).
        $offices = $userId > 0 ? $db->table('leadership_position lp')
            ->select('lp.*, c.name AS parish_name, dn.name AS deanery_name')
            ->join('parish c', 'c.id = lp.parish_id', 'left')
            ->join('deanery dn', 'dn.id = lp.deanery_id', 'left')
            ->where('lp.user_id', $userId)
            ->groupStart()
                ->groupStart()->where('lp.scope_type', 'diocese')->where('lp.diocese_id', $dioceseId)->groupEnd()
                ->orGroupStart()->where('lp.scope_type', 'parish')->where('c.diocese_id', $dioceseId)->groupEnd()
                ->orGroupStart()->where('lp.scope_type', 'deanery')->where('dn.diocese_id', $dioceseId)->groupEnd()
            ->groupEnd()
            ->orderBy('lp.started_at', 'DESC')
            ->get()->getResultArray() : [];

        $appointments = $personId > 0 && $db->tableExists('clergy_appointment')
            ? $db->table('clergy_appointment ca')
                ->select('ca.*, c.name AS parish_name')
                ->join('parish c', 'c.id = ca.parish_id', 'inner')
                ->where('c.diocese_id', $dioceseId)
                ->where('ca.person_id', $personId)
                ->where('ca.licensed_on IS NOT NULL', null, false)
                ->orderBy('ca.started_on', 'DESC')
                ->get()->getResultArray() : [];

        $parishTable = $db->prefixTable('parish');
        $grants = $userId > 0 && $db->tableExists('clergy_access_grant')
            ? $db->table('clergy_access_grant g')
                ->select('g.*, gpr.first_name AS grantor_first_name, gpr.last_name AS grantor_last_name')
                ->join('profile gpr', 'gpr.user_id = g.granted_by_user_id', 'left')
                ->where('g.user_id', $userId)
                ->groupStart()
                    ->groupStart()->where('g.scope_type', 'diocese')->where('g.scope_id', $dioceseId)->groupEnd()
                    ->orGroupStart()->where('g.scope_type', 'parish')
                        ->where('g.scope_id IN (SELECT id FROM ' . $parishTable . ' WHERE diocese_id = ' . (int) $dioceseId . ')', null, false)
                    ->groupEnd()
                ->groupEnd()
                ->orderBy('g.created_at', 'DESC')
                ->get()->getResultArray() : [];

        $authz = new ClergyAuthorizationService();
        $actorId = (int) auth()->id();
        $hasVerifiedOrdination = false;
        $preferredOrdinationOrder = null;
        $preferredRank = 0;
        $orderRanks = ['deacon' => 1, 'priest' => 2, 'bishop' => 3];
        foreach ($ordinations as $ord) {
            if (($ord['verification_status'] ?? '') === 'verified') {
                $hasVerifiedOrdination = true;
                continue;
            }
            $rank = $orderRanks[(string) ($ord['order_code'] ?? '')] ?? 0;
            if ($rank > $preferredRank) {
                $preferredRank = $rank;
                $preferredOrdinationOrder = (string) $ord['order_code'];
            }
        }

        return [
            'ordinary_installed'      => $authz->hasInstalledOrdinary($dioceseId),
            'ordinations'             => $ordinations,
            'standings'               => $standings,
            'offices'                 => $offices,
            'appointments'            => $appointments,
            'grants'                  => $grants,
            'has_verified_ordination' => $hasVerifiedOrdination,
            'preferred_ordination_order' => $preferredOrdinationOrder,
            'positive_standing_count' => $personId > 0
                ? (new ClergyReviewService())->activePositiveStandingCount($personId, $dioceseId) : 0,
            'can_lift'                => auth()->user()->can('clergy.ordination.verify')
                && $authz->allows($actorId, 'clergy.ordination.verify', 'diocese', $dioceseId),
            'can_verify_ordination'   => auth()->user()->can('clergy.ordination.verify')
                && $authz->allows($actorId, 'clergy.ordination.verify', 'diocese', $dioceseId),
            'can_manage_appointments' => auth()->user()->can('clergy.appointment.manage')
                && $authz->allows($actorId, 'clergy.appointment.manage', 'diocese', $dioceseId),
        ];
    }
}
