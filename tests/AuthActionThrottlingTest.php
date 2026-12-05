<?php

declare(strict_types=1);

namespace Tests;

use App\Filters\LoginRateLimitFilter;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\Shield\Filters\AuthRates;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\Mock\MockCache;
use CodeIgniter\Test\TestResponse;
use CodeIgniter\Throttle\Throttler;
use Config\Filters;
use Config\Services;

/**
 * Regression tests for Shield v1.5.0 authentication action route throttling.
 *
 * LoginRateLimitFilter intentionally skips GET requests except
 * `login/verify-magic-link`, so `GET auth/a/show` was previously unthrottled.
 * Shield v1.5.0 attaches its `auth-rates` route filter (10 requests/min per IP)
 * to `GET auth/a/show`, `POST auth/a/handle`, and `POST auth/a/verify`.
 *
 * These tests pin both the route/filter wiring and runtime HTTP 429 behavior.
 *
 * @internal
 */
final class AuthActionThrottlingTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private const AUTH_RATES_LIMIT = 10;

    protected function setUp(): void
    {
        parent::setUp();

        helper(['form', 'security']);

        Services::reset(true);
        $cache = new MockCache();
        Services::injectMock('cache', $cache);
        Services::injectMock('throttler', new Throttler($cache));
        $this->session = [];
        $this->headers = [];
    }

    protected function tearDown(): void
    {
        Services::reset(true);
        parent::tearDown();
    }

    public function testAuthActionRoutesCarryShieldAuthRatesFilter(): void
    {
        $filters = new Filters();
        $this->assertSame(
            AuthRates::class,
            $filters->aliases['auth-rates'] ?? null,
            'Shield Registrar must register the auth-rates filter alias.'
        );

        $routes = Services::routes();
        $routes->loadRoutes();

        $expected = [
            ['GET', 'auth/a/show'],
            ['POST', 'auth/a/handle'],
            ['POST', 'auth/a/verify'],
        ];

        foreach ($expected as [$verb, $uri]) {
            $filtersForRoute = $routes->getFiltersForRoute($uri, $verb);

            $this->assertContains(
                'auth-rates',
                $filtersForRoute,
                "{$verb} {$uri} must be protected by Shield's auth-rates route filter."
            );
        }
    }

    public function testLoginRateLimitFilterSkipsGetAuthActionShow(): void
    {
        $request = $this->createStub(IncomingRequest::class);
        $request->method('getMethod')->willReturn('GET');
        $request->method('getIPAddress')->willReturn('203.0.113.10');
        $request->method('getPath')->willReturn('auth/a/show');

        $filter = new LoginRateLimitFilter();
        for ($i = 0; $i < self::AUTH_RATES_LIMIT + 2; $i++) {
            $this->assertNull(
                $filter->before($request),
                'LoginRateLimitFilter skips GET auth/a/show, making Shield auth-rates required.'
            );
        }
    }

    public function testGetAuthActionShowThrottlesAfterTenRequests(): void
    {
        service('superglobals')->setServer('REMOTE_ADDR', '203.0.113.10');

        for ($i = 1; $i <= self::AUTH_RATES_LIMIT; $i++) {
            $response = $this->requestAuthActionShow();
            $this->assertNotSame(
                429,
                $response?->response()->getStatusCode(),
                "GET auth/a/show attempt #{$i} must not be throttled."
            );
        }

        $throttled = $this->requestAuthActionShow();
        $this->assertInstanceOf(
            TestResponse::class,
            $throttled,
            '11th GET auth/a/show must be intercepted by auth-rates before ActionController runs.'
        );
        $this->assertSame(
            429,
            $throttled->response()->getStatusCode(),
            '11th GET auth/a/show within a minute must be throttled with HTTP 429.'
        );
        $this->assertStringContainsString(
            'Too many requests',
            $throttled->response()->getReasonPhrase(),
            'Throttled 429 response must include Shield\'s Auth.throttled message.'
        );
    }

    public function testPostAuthActionHandleAndVerifyAreThrottledByAuthRates(): void
    {
        service('superglobals')->setServer('REMOTE_ADDR', '203.0.113.11');

        // Exhaust the auth-rates bucket using GET auth/a/show, which
        // LoginRateLimitFilter skips (leaving LoginRateLimitFilter at 0).
        for ($i = 0; $i < self::AUTH_RATES_LIMIT; $i++) {
            $response = $this->requestAuthActionShow();
            $this->assertNotSame(429, $response?->response()->getStatusCode());
        }

        foreach (['auth/a/handle', 'auth/a/verify'] as $uri) {
            Services::resetSingle('security');
            $response = $this->withHeaders([csrf_header() => csrf_hash()])
                ->withBodyFormat('form')
                ->post($uri, ['email' => 'member@example.test', 'token' => '000000']);

            $this->assertSame(
                429,
                $response->response()->getStatusCode(),
                "POST {$uri} must be throttled with HTTP 429 by auth-rates when the IP quota is exhausted."
            );
        }
    }

    public function testAuthActionThrottlingIsScopedPerIpAddress(): void
    {
        service('superglobals')->setServer('REMOTE_ADDR', '203.0.113.12');

        for ($i = 0; $i < self::AUTH_RATES_LIMIT; $i++) {
            $this->requestAuthActionShow();
        }

        $blocked = $this->requestAuthActionShow();
        $this->assertInstanceOf(TestResponse::class, $blocked);
        $this->assertSame(429, $blocked->response()->getStatusCode());

        // A different client IP must have its own independent bucket.
        service('superglobals')->setServer('REMOTE_ADDR', '198.51.100.25');

        $otherIp = $this->requestAuthActionShow();
        $this->assertNotSame(
            429,
            $otherIp?->response()->getStatusCode(),
            'Throttling one IP on auth/a/show must not block a different IP.'
        );
    }

    /**
     * Issues GET auth/a/show. Without a pending auth action in session,
     * ActionController::_remap() throws PageNotFoundException — which proves
     * the request passed the auth-rates filter unthrottled (returns null).
     * When auth-rates blocks the request, it short-circuits with HTTP 429.
     */
    private function requestAuthActionShow(): ?TestResponse
    {
        try {
            return $this->get('auth/a/show');
        } catch (PageNotFoundException) {
            return null;
        }
    }
}
