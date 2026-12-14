<?php

use App\Filters\AppSecureHeaders;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Filters;

/**
 * @internal
 */
final class AppSecureHeadersTest extends CIUnitTestCase
{
    public function testSecureHeadersAliasPointsToAppSecureHeadersAndIsGlobalAfterFilter(): void
    {
        $props = (new ReflectionClass(Filters::class))->getDefaultProperties();

        $this->assertSame(
            AppSecureHeaders::class,
            $props['aliases']['secureheaders'] ?? null,
            'secureheaders alias must resolve to AppSecureHeaders.'
        );
        $this->assertContains(
            'secureheaders',
            $props['globals']['after'] ?? [],
            'secureheaders must remain registered in global after filters.'
        );
    }

    public function testAppSecureHeadersEmitsExpectedBaselineAndHardeningHeaders(): void
    {
        $filter   = new AppSecureHeaders();
        $request  = service('incomingrequest');
        $response = service('response');

        $result = $filter->after($request, $response);

        $this->assertSame('SAMEORIGIN', $result->getHeaderLine('X-Frame-Options'));
        $this->assertSame('nosniff', $result->getHeaderLine('X-Content-Type-Options'));
        $this->assertSame('noopen', $result->getHeaderLine('X-Download-Options'));
        $this->assertSame('none', $result->getHeaderLine('X-Permitted-Cross-Domain-Policies'));
        $this->assertSame('same-origin', $result->getHeaderLine('Referrer-Policy'));
        $this->assertSame(
            'camera=(), microphone=(), geolocation=(), payment=()',
            $result->getHeaderLine('Permissions-Policy')
        );
        $this->assertSame('same-origin', $result->getHeaderLine('Cross-Origin-Opener-Policy'));
    }
}
