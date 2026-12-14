<?php

namespace Tests\Unit;

use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Services;

/**
 * Verifies Config\App::$proxyIPs trusts Cloudflare IPv4/IPv6 ranges with
 * CF-Connecting-IP and ignores spoofed headers from non-Cloudflare peers.
 */
final class ProxyIPsConfigTest extends CIUnitTestCase
{
    public function testProxyIPsMapsAllCloudflareCidrsToCfConnectingIp(): void
    {
        $config = new App();

        $this->assertNotEmpty($config->proxyIPs);
        $this->assertCount(22, $config->proxyIPs);

        foreach ($config->proxyIPs as $cidr => $header) {
            $this->assertIsString($cidr);
            $this->assertStringContainsString('/', $cidr);
            $this->assertSame('CF-Connecting-IP', $header);
        }
    }

    public function testCloudflareIpv4ProxyResolvesRealClientIp(): void
    {
        $request = $this->makeRequestWithRemoteAddr('104.16.10.5', '198.51.100.42');

        $this->assertSame('198.51.100.42', $request->getIPAddress());
    }

    public function testCloudflareIpv6ProxyResolvesRealClientIp(): void
    {
        $request = $this->makeRequestWithRemoteAddr('2606:4700::1', '203.0.113.7');

        $this->assertSame('203.0.113.7', $request->getIPAddress());
    }

    public function testNonCloudflarePeerIgnoresSpoofedCfConnectingIpHeader(): void
    {
        $request = $this->makeRequestWithRemoteAddr('148.101.140.38', '1.2.3.4');

        $this->assertSame('148.101.140.38', $request->getIPAddress());
    }

    private function makeRequestWithRemoteAddr(string $remoteAddr, string $cfConnectingIp): IncomingRequest
    {
        $config  = new App();
        $uri     = Services::uri('https://ekklessia.online/login', false);
        $request = new IncomingRequest($config, $uri, null, new UserAgent());
        $request->setGlobal('server', ['REMOTE_ADDR' => $remoteAddr]);
        $request->setHeader('CF-Connecting-IP', $cfConnectingIp);

        return $request;
    }
}
