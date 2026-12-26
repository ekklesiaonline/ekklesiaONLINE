<?php

namespace App\Filters;

use App\Services\ClergyAuthorizationService;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Adds the scoped ecclesial check on top of the coarse Shield
 * `permission:` gate for parish-scoped clergy actions.
 *
 * Usage: 'filter' => 'clergyScope:<permission>,<targetType>'
 * e.g.   'clergyScope:pastoral.parish.manage,parish'
 *
 * The target id is always resolved server-side from the user's
 * authoritative scope (same pattern as
 * \Diocese\Controllers\ClergyAccounts::adminDioceseId and
 * BaseController::getOperationalParishId); request input is never
 * consulted for scope.
 */
class ClergyScopeFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $incoming = service('request');

        if (!auth()->loggedIn()) {
            return null;
        }

        $user = auth()->user();
        if (!$user) {
            return null;
        }

        $permission = is_array($arguments) ? (string) ($arguments[0] ?? '') : '';
        $targetType = is_array($arguments) ? (string) ($arguments[1] ?? 'parish') : 'parish';

        $userId   = (int) $user->id;
        $targetId = $this->resolveTargetId($userId, $targetType);

        if (
            $permission !== ''
            && $targetId > 0
            && (new ClergyAuthorizationService())->allows($userId, $permission, $targetType, $targetId)
        ) {
            return null;
        }

        $context = [
            'filter'     => self::class,
            'permission' => $permission,
            'scope'      => $targetType,
            'target_id'  => $targetId,
        ];
        if ($targetType === 'parish' && $targetId > 0) {
            $context['parish_id'] = $targetId;
        }

        service('audit')->logAuthorizationDenial('clergy.scope.denied', 'CLERGY_SCOPE_DENIED', $context);

        if ($incoming->isAJAX() || str_contains((string) $incoming->getHeaderLine('Accept'), 'application/json')) {
            return service('response')
                ->setStatusCode(403)
                ->setJSON([
                    'success' => false,
                    'status'  => 'error',
                    'message' => 'This action requires a current ecclesial office or delegation for the parish.',
                    'error'   => [
                        'code'    => 'CLERGY_SCOPE_DENIED',
                        'message' => 'This action requires a current ecclesial office or delegation for the parish.',
                        'details' => [],
                    ],
                    'errors' => [],
                    'meta' => [
                        'http_status' => 403,
                        'ts'          => date('c'),
                    ],
                ]);
        }

        return redirect()->to('/dashboard')
            ->with('error', 'This action requires a current ecclesial office or delegation for the parish.');
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }

    /**
     * Resolve the scope target server-side. Returns 0 when no authoritative
     * scope exists, which fails closed.
     */
    private function resolveTargetId(int $userId, string $targetType): int
    {
        return match ($targetType) {
            'parish'  => $this->resolveParishId($userId),
            'diocese' => $this->resolveDioceseId($userId),
            default   => 0,
        };
    }

    /**
     * Same server-side parish resolution as
     * BaseController::getOperationalParishId: province/diocesan admins use
     * selected_parish_id (with diocesan default fallback); non-elevated users
     * honor a validated operational_parish_id (multi-parish clergy switcher)
     * before falling back to their home or appointed parish.
     */
    private function resolveParishId(int $userId): int
    {
        $user = auth()->user();
        $isDioceseAdmin = $user !== null && $user->inGroup('dioceseadmin');
        $isSystemAdmin = $user !== null && $user->inGroup('systemadmin');
        $isElevated = $isDioceseAdmin || ($user !== null && $user->inGroup('provinceadmin'));

        if ($isElevated) {
            $selectedParishId = (int) (session()->get('selected_parish_id') ?? 0);
            if ($selectedParishId > 0 && model('ParishModel')->find($selectedParishId)) {
                return $selectedParishId;
            }
        }

        $homeParishId = $this->resolveHomeParishId($userId);
        if (! $isElevated) {
            $selectedOperationalParishId = (int) (session()->get('operational_parish_id') ?? 0);
            if (! $isSystemAdmin && $selectedOperationalParishId > 0) {
                if ($this->isAuthorizedOperationalParish($userId, $selectedOperationalParishId, $homeParishId, $user)) {
                    return $selectedOperationalParishId;
                }

                session()->remove('operational_parish_id');
            }

            if ($user !== null && $user->inGroup('clergy')) {
                $authz = new ClergyAuthorizationService();
                $appointedParishId = $authz->resolveAppointedParishId($userId);
                if ($appointedParishId !== null && $appointedParishId > 0 && model('ParishModel')->find($appointedParishId)) {
                    return $appointedParishId;
                }

                $grantedParishes = $authz->authorizedParishIds($userId);
                if ($grantedParishes !== [] && model('ParishModel')->find((int) $grantedParishes[0])) {
                    return (int) $grantedParishes[0];
                }

                if ($this->isCanonicalClergyOnlyAccount($userId, $user)) {
                    return 0;
                }
            }

            return $homeParishId;
        }
        if ($homeParishId > 0) {
            return $homeParishId;
        }

        // Diocesan admins without a selected or home parish default to the
        // first parish of their assigned diocese, matching the controller.
        if (! $isDioceseAdmin) {
            return 0;
        }

        $dioceseId = $this->resolveDioceseId($userId);
        if ($dioceseId <= 0) {
            return 0;
        }

        // Honor a previously inferred default before recomputing, mirroring
        // BaseController::getOperationalParishId. The default lives in its
        // own session key so it is never treated as a deliberate selection.
        $storedDefaultParishId = (int) (session()->get('default_parish_id') ?? 0);
        if ($storedDefaultParishId > 0) {
            $storedDefault = model('ParishModel')->find($storedDefaultParishId);
            if ($storedDefault !== null && (int) ($storedDefault['diocese_id'] ?? 0) === $dioceseId) {
                return $storedDefaultParishId;
            }

            session()->remove('default_parish_id');
        }

        try {
            $fallback = db_connect()->table('parish')
                ->select('id')
                ->where('diocese_id', $dioceseId)
                ->where('deleted_at', null)
                ->orderBy('id', 'ASC')
                ->get()
                ->getRowArray();
            $parishId = (int) ($fallback['id'] ?? 0);
            if ($parishId > 0) {
                session()->set('default_parish_id', $parishId);
            } else {
                session()->remove('default_parish_id');
            }

            return $parishId;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function isCanonicalClergyOnlyAccount(int $userId, $user): bool
    {
        if ($user === null || ! $user->inGroup('clergy')) {
            return false;
        }

        if ($user->inGroup(
            'parishadmin',
            'finance',
            'vestry_secretary',
            'warden',
            'vestry_member',
            'volunteer_coordinator',
            'followup_coordinator',
            'worship_coordinator'
        )) {
            return false;
        }

        $profile = model('ProfileModel')->where('user_id', $userId)->first();

        return (int) ($profile['parish_id'] ?? 0) <= 0;
    }

    private function isAuthorizedOperationalParish(int $userId, int $parishId, int $homeParishId, $user): bool
    {
        if ($parishId <= 0 || ! model('ParishModel')->find($parishId)) {
            return false;
        }

        if ($homeParishId > 0 && $parishId === $homeParishId && ! $this->isCanonicalClergyOnlyAccount($userId, $user)) {
            return true;
        }

        if ($user !== null && $user->inGroup('clergy')) {
            try {
                return in_array(
                    $parishId,
                    (new ClergyAuthorizationService())->authorizedParishIds($userId),
                    true
                );
            } catch (\Throwable $e) {
                return false;
            }
        }

        return false;
    }

    /**
     * Home parish: primary parish affiliation, then profile parish —
     * same as BaseController::getHomeparishId.
     */
    private function resolveHomeParishId(int $userId): int
    {
        try {
            $db = db_connect();
            if ($db->tableExists('parish_affiliation')) {
                $today = date('Y-m-d');
                $builder = $db->table('parish_affiliation')
                    ->select('parish_id')
                    ->where('linked_user_id', $userId)
                    ->where('deleted_at IS NULL', null, false);

                if ($db->fieldExists('end_date', 'parish_affiliation')) {
                    $builder->groupStart()
                        ->where('end_date IS NULL', null, false)
                        ->orWhere('end_date >', $today)
                        ->groupEnd();
                }

                if ($db->fieldExists('is_member', 'parish_affiliation')) {
                    $builder->groupStart()
                        ->where('is_primary', 1)
                        ->orWhere('is_member', 1)
                        ->groupEnd();
                } elseif ($db->fieldExists('membership_status', 'parish_affiliation')) {
                    $builder->groupStart()
                        ->where('is_primary', 1)
                        ->orWhereIn('membership_status', ['member', 'inactive'])
                        ->groupEnd();
                } else {
                    $builder->where('is_primary', 1);
                }

                $affiliation = $builder
                    ->orderBy('is_primary', 'DESC')
                    ->orderBy('updated_at', 'DESC')
                    ->get()
                    ->getRowArray();
                $parishId = (int) ($affiliation['parish_id'] ?? 0);
                if ($parishId > 0) {
                    return $parishId;
                }
            }
        } catch (\Throwable $e) {
            // Fall through to profile home parish.
        }

        $profile = model('ProfileModel')->where('user_id', $userId)->first();

        return (int) ($profile['parish_id'] ?? 0);
    }

    /**
     * Same server-side diocese resolution as
     * \Diocese\Controllers\ClergyAccounts::adminDioceseId.
     */
    private function resolveDioceseId(int $userId): int
    {
        try {
            $row        = model('DioceseAdminPrimaryModel')->getByUser($userId);
            $dioceseId  = (int) ($row['diocese_id'] ?? 0);
            if ($dioceseId <= 0) {
                $profile   = model('ProfileModel')->where('user_id', $userId)->first();
                $dioceseId = (int) ($profile['diocese_id'] ?? 0);
            }
        } catch (\Throwable $e) {
            $dioceseId = 0;
        }

        return $dioceseId;
    }
}
