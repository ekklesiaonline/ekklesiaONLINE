<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\AuthGroups;

/**
 * Enforces parish scope for parish-level workflows.
 *
 * Province and diocesan admins are excluded because their workflows can be
 * valid without a selected parish context.
 */
class ParishScopeFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $incoming = service('request');
        // Optional first filter argument overrides the denied-user landing path.
        $redirectPath = '/dashboard';

        if (is_array($arguments) && isset($arguments[0])) {
            $candidate = '/' . ltrim(trim((string) $arguments[0]), '/');
            if (preg_match('#^/[A-Za-z0-9][A-Za-z0-9/_-]*$#', $candidate) === 1) {
                $redirectPath = $candidate;
            }
        }

        if (!auth()->loggedIn()) {
            return null;
        }

        $user = auth()->user();
        if (!$user) {
            return null;
        }

        if ($user->inGroup(AuthGroups::PROVINCE_ADMIN) || $user->inGroup(AuthGroups::DIOCESE_ADMIN)) {
            return null;
        }

        $userId = (int) auth()->id();
        $liveHomeParishId = model(\App\Models\MemberParishAffiliationModel::class)->liveHomeParishIdForUser($userId);

        if ($user->inGroup(AuthGroups::CLERGY)) {
            $authz = new \App\Services\ClergyAuthorizationService();
            $grantedParishes = $authz->authorizedParishIds($userId);

            $operationalParishId = (int) (session()->get('operational_parish_id') ?? 0);
            if ($operationalParishId > 0 && in_array($operationalParishId, $grantedParishes, true)
                && model('ParishModel')->find($operationalParishId)) {
                return null;
            }

            $appointedParishId = $authz->resolveAppointedParishId($userId);
            if ($appointedParishId !== null && $appointedParishId > 0 && model('ParishModel')->find($appointedParishId)) {
                return null;
            }

            if ($grantedParishes !== [] && model('ParishModel')->find((int) $grantedParishes[0])) {
                return null;
            }

            $hasLayOperatorGroup = $user->inGroup(
                AuthGroups::PARISH_ADMIN,
                AuthGroups::FINANCE,
                AuthGroups::VESTRY_SECRETARY,
                AuthGroups::WARDEN,
                AuthGroups::VESTRY_MEMBER,
                AuthGroups::VOLUNTEER_COORDINATOR,
                AuthGroups::FOLLOWUP_COORDINATOR,
                AuthGroups::WORSHIP_COORDINATOR
            );
            $profile = model('ProfileModel')->where('user_id', $userId)->first();
            $parishId = (int) ($profile['parish_id'] ?? 0);

            if (! $hasLayOperatorGroup && $parishId <= 0) {
                session()->remove('selected_parish_id');
                service('audit')->logAuthorizationDenial(
                    'scope.denied',
                    'PARISH_SCOPE_REQUIRED',
                    ['filter' => self::class, 'scope' => 'parish']
                );

                if ($incoming->isAJAX() || str_contains((string) $incoming->getHeaderLine('Accept'), 'application/json')) {
                    return service('response')
                        ->setStatusCode(403)
                        ->setJSON([
                            'success' => false,
                            'status'  => 'error',
                            'message' => 'No parish scope is assigned to your account.',
                            'error'   => [
                                'code'    => 'PARISH_SCOPE_REQUIRED',
                                'message' => 'No parish scope is assigned to your account.',
                            ],
                            'meta'    => [
                                'http_status' => 403,
                                'ts'          => date('c'),
                            ],
                        ]);
                }

                return redirect()->to($redirectPath)->with('error', 'No parish scope is assigned to your account.');
            }
        }

        $selectedParishId = (int) (session()->get('selected_parish_id') ?? 0);
        if ($selectedParishId > 0 && model('ParishModel')->find($selectedParishId)) {
            return null;
        }

        session()->remove('selected_parish_id');

        $profile = model('ProfileModel')->where('user_id', $userId)->first();
        $parishId = (int) ($profile['parish_id'] ?? 0);
        if ($parishId <= 0) {
            $parishId = $liveHomeParishId;
        }

        if ($parishId > 0) {
            session()->set('selected_parish_id', $parishId);

            return null;
        }

        service('audit')->logAuthorizationDenial(
            'scope.denied',
            'PARISH_SCOPE_REQUIRED',
            ['filter' => self::class, 'scope' => 'parish']
        );

        if ($incoming->isAJAX() || str_contains((string) $incoming->getHeaderLine('Accept'), 'application/json')) {
            return service('response')
                ->setStatusCode(403)
                ->setJSON([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'No parish scope is assigned to your account.',
                    'error' => [
                        'code' => 'PARISH_SCOPE_REQUIRED',
                        'message' => 'No parish scope is assigned to your account.',
                    ],
                    'meta' => [
                        'http_status' => 403,
                        'ts' => date('c'),
                    ],
                ]);
        }

        return redirect()->to($redirectPath)->with('error', 'No parish scope is assigned to your account.');
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
