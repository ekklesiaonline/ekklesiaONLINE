<?php

declare(strict_types=1);

namespace App\Controllers\Auth;

use App\Services\RegistrationParishLookupService;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Authentication\Authenticators\Session;
use CodeIgniter\Shield\Controllers\RegisterController as ShieldRegisterController;

class RegisterController extends ShieldRegisterController
{
    private const SEARCH_DEFAULT_MAX_ATTEMPTS = 60;
    private const SEARCH_DEFAULT_WINDOW_SECONDS = 60;

    public function registerView(): RedirectResponse|string
    {
        if (auth()->loggedIn()) {
            return redirect()->to(config('Auth')->registerRedirect());
        }

        if (! setting('Auth.allowRegistration')) {
            return redirect()->back()->withInput()
                ->with('error', lang('Auth.registerDisabled'));
        }

        /** @var Session $authenticator */
        $authenticator = auth('session')->getAuthenticator();

        if ($authenticator->hasAction()) {
            return redirect()->route('auth-action-show');
        }

        $lookup = $this->parishLookup();
        $selectedParish = null;
        $rawOldParishId = old('parish_id');

        if ($rawOldParishId !== null) {
            $oldParishId = (int) $rawOldParishId;
            if ($oldParishId > 0) {
                $selectedParish = $lookup->findValidById($oldParishId);
            }
        } else {
            $parishToken = trim((string) ($this->request->getGet('parish') ?? ''));
            if ($parishToken !== '') {
                $selectedParish = $lookup->findValidByPublicToken($parishToken);
            }
        }

        try {
            $parishSearchUrl = url_to('register-parishes');
        } catch (\Throwable) {
            $parishSearchUrl = site_url('register/parishes');
        }

        return $this->view(setting('Auth.views')['register'], [
            'selectedParish'   => $selectedParish,
            'initialParishes'  => $lookup->getInitialParishesForView(),
            'dioceses'         => $lookup->getDioceseOptions(),
            'parishSearchUrl'  => $parishSearchUrl,
            'minQueryChars'    => RegistrationParishLookupService::MIN_QUERY_CHARS,
            'minNumericDigits' => RegistrationParishLookupService::MIN_NUMERIC_DIGITS,
        ]);
    }

    public function searchParishes(): ResponseInterface
    {
        if (! setting('Auth.allowRegistration')) {
            $message = (string) lang('Auth.registerDisabled');

            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'status'  => 'error',
                'message' => $message,
                'error'   => [
                    'code'    => 'REGISTRATION_DISABLED',
                    'message' => $message,
                    'details' => [],
                ],
                'errors'  => [],
                'meta'    => [
                    'http_status' => 403,
                    'ts'          => date('c'),
                ],
            ]);
        }

        $rateLimitResponse = $this->enforceSearchRateLimit();
        if ($rateLimitResponse !== null) {
            return $rateLimitResponse;
        }

        $q = (string) ($this->request->getGet('q') ?? '');
        $rawDioceseId = $this->request->getGet('diocese_id');
        $dioceseId = (is_numeric($rawDioceseId) && (int) $rawDioceseId > 0) ? (int) $rawDioceseId : null;
        $limit = (int) ($this->request->getGet('limit') ?? RegistrationParishLookupService::DEFAULT_SEARCH_LIMIT);

        $result = $this->parishLookup()->search($q, $dioceseId, $limit);

        return $this->response
            ->setStatusCode(200)
            ->setHeader('Cache-Control', 'private, max-age=60')
            ->setJSON([
                'success'            => true,
                'status'             => 'success',
                'message'            => 'Parishes loaded.',
                'parishes'           => $result['parishes'],
                'total_matches'      => $result['total_matches'],
                'truncated'          => $result['truncated'],
                'min_chars'          => $result['min_chars'],
                'min_numeric_digits' => $result['min_numeric_digits'],
                'meta'               => [
                    'http_status' => 200,
                    'ts'          => date('c'),
                ],
            ]);
    }

    public function registerAction(): RedirectResponse
    {
        $parishId = (int) ($this->request->getPost('parish_id') ?? 0);

        if ($parishId <= 0 || ! $this->parishHierarchyValid($parishId)) {
            return redirect()->back()->withInput()->with('errors', [
                'parish_id' => lang('Auth.parishSelectionRequired'),
            ]);
        }

        return parent::registerAction();
    }

    protected function getValidationRules(): array
    {
        $rules = parent::getValidationRules();
        $message = 'Auth.registrationEmailUnavailable';

        foreach (['required', 'max_length', 'valid_email', 'is_unique'] as $rule) {
            $rules['email']['errors'][$rule] = $message;
        }

        return $rules;
    }

    private function parishLookup(): RegistrationParishLookupService
    {
        return new RegistrationParishLookupService();
    }

    private function buildParishLookupItems(array $parishes): array
    {
        return $this->parishLookup()->formatItems($parishes);
    }

    private function parishHierarchyValid(int $parishId): bool
    {
        return $this->parishLookup()->isValidForRegistration($parishId);
    }

    private function enforceSearchRateLimit(): ?ResponseInterface
    {
        $maxAttempts = (int) (env('security.registerParishSearchRateLimitPerWindow') ?: self::SEARCH_DEFAULT_MAX_ATTEMPTS);
        $windowSeconds = (int) (env('security.registerParishSearchRateLimitWindowSeconds') ?: self::SEARCH_DEFAULT_WINDOW_SECONDS);
        if ($maxAttempts <= 0) {
            $maxAttempts = self::SEARCH_DEFAULT_MAX_ATTEMPTS;
        }
        if ($windowSeconds <= 0) {
            $windowSeconds = self::SEARCH_DEFAULT_WINDOW_SECONDS;
        }

        $cache = \Config\Services::cache();
        $ip = (string) $this->request->getIPAddress();
        $key = 'reg_parish_search_rl_' . md5($ip);
        $now = time();
        $entry = $cache->get($key);

        if (is_array($entry)) {
            $attempts = (int) ($entry['count'] ?? 0);
            $expiresAt = (int) ($entry['expires_at'] ?? ($now + $windowSeconds));
            if ($expiresAt <= $now) {
                $attempts = 0;
                $expiresAt = $now + $windowSeconds;
            }
        } elseif (is_numeric($entry)) {
            $attempts = (int) $entry;
            $metaExpire = $cache->getMetaData($key)['expire'] ?? null;
            $expiresAt = (is_numeric($metaExpire) && (int) $metaExpire > $now) ? (int) $metaExpire : ($now + $windowSeconds);
        } else {
            $attempts = 0;
            $expiresAt = $now + $windowSeconds;
        }

        if ($attempts >= $maxAttempts) {
            $this->logSearchRateLimitExceeded($maxAttempts, $windowSeconds);

            $message = (string) lang('Auth.parishRateLimited');

            return $this->response
                ->setStatusCode(429)
                ->setHeader('Retry-After', (string) max(1, $expiresAt - $now))
                ->setHeader('X-RateLimit-Limit', (string) $maxAttempts)
                ->setJSON([
                    'success' => false,
                    'status'  => 'error',
                    'message' => $message,
                    'error'   => [
                        'code'    => 'RATE_LIMITED',
                        'message' => $message,
                        'details' => [],
                    ],
                    'errors'  => [],
                    'meta'    => [
                        'http_status' => 429,
                        'retry_after' => max(1, $expiresAt - $now),
                        'ts'          => date('c'),
                    ],
                ]);
        }

        $ttl = max(1, $expiresAt - $now);
        $cache->save($key, [
            'count'      => $attempts + 1,
            'expires_at' => $expiresAt,
        ], $ttl);

        return null;
    }

    private function logSearchRateLimitExceeded(int $maxAttempts, int $windowSeconds): void
    {
        try {
            service('monitoring')->log('rate_limit.exceeded', [
                'path'           => '/register/parishes',
                'method'         => strtoupper((string) $this->request->getMethod()),
                'ip'             => (string) $this->request->getIPAddress(),
                'user_id'        => null,
                'limit'          => $maxAttempts,
                'window_seconds' => $windowSeconds,
            ], 'warning');
        } catch (\Throwable) {
            return;
        }
    }
}
