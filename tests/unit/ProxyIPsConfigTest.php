<?php

namespace Tests\Unit;

use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Services;

/**
 * Verifies Config\App::$proxyIPs fails closed on unproxied origins and only
 * trusts Cloudflare IPv4/IPv6 ranges when both app.trustCloudflareProxy and a
 * matching zone-level X-Origin-Verify secret are present.
 */
final class ProxyIPsConfigTest extends CIUnitTestCase
{
    public function testCloudflareProxyIpsConstantContainsAllValidCidrs(): void
    {
        $this->assertCount(22, App::CLOUDFLARE_PROXY_IPS);

        foreach (App::CLOUDFLARE_PROXY_IPS as $cidr => $header) {
            $this->assertIsString($cidr);
            $this->assertStringContainsString('/', $cidr);
            $this->assertSame('CF-Connecting-IP', $header);
        }
    }

    public function testUnproxiedOriginByDefaultFailsClosedEvenFromCloudflareIp(): void
    {
        $this->withProxyEnv(null, null, null, function (): void {
            $config  = new App();
            $request = $this->makeRequest($config, '104.16.10.5', '198.51.100.42');

            $this->assertSame([], $config->proxyIPs);
            $this->assertSame('104.16.10.5', $request->getIPAddress());
        });
    }

    public function testOptInWithoutValidOriginSecretFailsClosed(): void
    {
        foreach (['', 'CHANGE_ME'] as $secret) {
            $this->withProxyEnv('true', $secret, 'CHANGE_ME', function () use ($secret): void {
                $config  = new App($secret === '' ? 'some-header' : $secret);
                $request = $this->makeRequest($config, '104.16.10.5', '198.51.100.42');

                $this->assertSame([], $config->proxyIPs);
                $this->assertSame('104.16.10.5', $request->getIPAddress());
            });
        }
    }

    public function testOptInWithMissingOrWrongOriginVerifyHeaderFailsClosed(): void
    {
        $this->withProxyEnv('true', 'zone-secret-123456', null, function (): void {
            $missingHeaderConfig = new App();
            $missingReq          = $this->makeRequest($missingHeaderConfig, '104.16.10.5', '198.51.100.42');

            $this->assertSame([], $missingHeaderConfig->proxyIPs);
            $this->assertSame('104.16.10.5', $missingReq->getIPAddress());

            $wrongHeaderConfig = new App('wrong-worker-secret');
            $wrongReq          = $this->makeRequest($wrongHeaderConfig, '104.16.10.5', '198.51.100.42');

            $this->assertSame([], $wrongHeaderConfig->proxyIPs);
            $this->assertSame('104.16.10.5', $wrongReq->getIPAddress());
        });
    }

    public function testOptInWithMatchingOriginVerifyHeaderResolvesCloudflareIpv4AndIpv6(): void
    {
        $secret = 'zone-secret-abcdef0123456789';

        $this->withProxyEnv('true', $secret, $secret, function (): void {
            // Reads HTTP_X_ORIGIN_VERIFY from $_SERVER when constructor arg is omitted
            $config = new App();
            $this->assertSame(App::CLOUDFLARE_PROXY_IPS, $config->proxyIPs);

            $ipv4Req = $this->makeRequest($config, '104.16.10.5', '198.51.100.42');
            $this->assertSame('198.51.100.42', $ipv4Req->getIPAddress());

            $ipv6Req = $this->makeRequest($config, '2606:4700::1', '203.0.113.7');
            $this->assertSame('203.0.113.7', $ipv6Req->getIPAddress());
        });
    }

    public function testNonCloudflarePeerStillIgnoresSpoofedCfConnectingIpEvenWithSecret(): void
    {
        $secret = 'zone-secret-abcdef0123456789';

        $this->withProxyEnv('true', $secret, $secret, function (): void {
            $config  = new App();
            $request = $this->makeRequest($config, '148.101.140.38', '1.2.3.4');

            $this->assertSame('148.101.140.38', $request->getIPAddress());
        });
    }

    private function makeRequest(App $config, string $remoteAddr, string $cfConnectingIp): IncomingRequest
    {
        $uri     = Services::uri('https://ekklessia.online/login', false);
        $request = new IncomingRequest($config, $uri, null, new UserAgent());
        $request->setGlobal('server', ['REMOTE_ADDR' => $remoteAddr]);
        $request->setHeader('CF-Connecting-IP', $cfConnectingIp);

        return $request;
    }

    private function withProxyEnv(?string $trust, ?string $secret, ?string $serverHeader, callable $callback): void
    {
        $envKeys = ['app.trustCloudflareProxy', 'security.cloudflareOriginSecret'];
        $prevEnv = [];
        foreach ($envKeys as $k) {
            $prevEnv[$k] = [
                'getenv' => getenv($k),
                'env'    => $_ENV[$k] ?? null,
                'hasEnv' => array_key_exists($k, $_ENV),
                'srv'    => $_SERVER[$k] ?? null,
                'hasSrv' => array_key_exists($k, $_SERVER),
            ];
        }
        $hadHeader  = array_key_exists('HTTP_X_ORIGIN_VERIFY', $_SERVER);
        $prevHeader = $_SERVER['HTTP_X_ORIGIN_VERIFY'] ?? null;

        try {
            $this->setEnvVar('app.trustCloudflareProxy', $trust);
            $this->setEnvVar('security.cloudflareOriginSecret', $secret);

            if ($serverHeader === null) {
                unset($_SERVER['HTTP_X_ORIGIN_VERIFY']);
            } else {
                $_SERVER['HTTP_X_ORIGIN_VERIFY'] = $serverHeader;
            }

            $callback();
        } finally {
            foreach ($envKeys as $k) {
                if ($prevEnv[$k]['getenv'] === false) {
                    putenv($k);
                } else {
                    putenv($k . '=' . $prevEnv[$k]['getenv']);
                }

                if ($prevEnv[$k]['hasEnv']) {
                    $_ENV[$k] = $prevEnv[$k]['env'];
                } else {
                    unset($_ENV[$k]);
                }

                if ($prevEnv[$k]['hasSrv']) {
                    $_SERVER[$k] = $prevEnv[$k]['srv'];
                } else {
                    unset($_SERVER[$k]);
                }
            }

            if ($hadHeader) {
                $_SERVER['HTTP_X_ORIGIN_VERIFY'] = $prevHeader;
            } else {
                unset($_SERVER['HTTP_X_ORIGIN_VERIFY']);
            }
        }
    }

    private function setEnvVar(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
            return;
        }

        putenv($key . '=' . $value);
        $_ENV[$key]    = $value;
        $_SERVER[$key] = $value;
    }
}
