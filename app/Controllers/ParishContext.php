<?php

namespace App\Controllers;

/**
 * ParishContext
 *
 * Deliberate operational-parish selection for parish-level users authorized
 * in more than one parish (typically multi-cure clergy-in-charge). The posted
 * parish id is never trusted: it is validated against
 * BaseController::authorizedOperationalParishes(), which re-verifies live
 * office grants and home-parish affiliation on every request.
 */
class ParishContext extends BaseController
{
    public function setOperationalParish()
    {
        if (! auth()->loggedIn()) {
            return redirect()->to('/login');
        }

        $parishId = (int) ($this->request->getPost('parish_id') ?? 0);
        $authorized = $this->authorizedOperationalParishes();
        $previousParishId = (int) ($this->getOperationalParishId() ?? 0);

        if ($parishId > 0 && isset($authorized[$parishId])) {
            session()->set('operational_parish_id', $parishId);

            if ($previousParishId !== $parishId) {
                service('audit')->log('parish.operational_context.changed', [
                    'parish_id' => $parishId,
                    'entity_type' => 'parish',
                    'entity_id' => $parishId,
                    'old_values' => ['operational_parish_id' => $previousParishId],
                    'new_values' => ['operational_parish_id' => $parishId],
                ]);
            }
        } else {
            session()->remove('operational_parish_id');

            if ($parishId > 0) {
                service('audit')->logAuthorizationDenial(
                    'parish.operational_context.denied',
                    'PARISH_OPERATIONAL_CONTEXT_DENIED',
                    ['parish_id' => $parishId]
                );
            }
        }

        $returnTo = trim((string) ($this->request->getPost('return_to') ?? ''));
        if ($returnTo !== '' && str_starts_with($returnTo, '/') && ! str_starts_with($returnTo, '//')) {
            return redirect()->to($returnTo);
        }

        return redirect()->back();
    }
}
