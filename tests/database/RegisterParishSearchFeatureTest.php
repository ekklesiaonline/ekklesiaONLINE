<?php

use App\Services\RegistrationParishLookupService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;
use Tests\Support\Database\CanonicalTestSchema;

/**
 * End-to-end HTTP feature tests for GET /register/parishes.
 *
 * @internal
 */
final class RegisterParishSearchFeatureTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    protected function setUp(): void
    {
        parent::setUp();
        helper(['auth', 'url']);
        Services::reset(true);
        Services::cache()->clean();
        CanonicalTestSchema::ensure($this->db);
        foreach (['parish', 'diocese', 'province'] as $table) {
            CanonicalTestSchema::reset($this->db, $table);
        }
        $this->seedSampleHierarchy();
    }

    protected function tearDown(): void
    {
        setting('Auth.allowRegistration', true);
        Services::cache()->clean();
        Services::reset(true);
        parent::tearDown();
    }

    public function testGetRegisterParishesRouteReturnsJsonContractAndCacheHeader(): void
    {
        $result = $this->get('register/parishes?q=Saint+Johns+MA');

        $result->assertStatus(200);
        $result->assertHeader('Cache-Control');
        $this->assertStringContainsString('max-age=60', $result->response()->getHeaderLine('Cache-Control'));

        $body = json_decode($result->getJSON(), true);
        $this->assertTrue($body['success']);
        $this->assertSame('success', $body['status']);
        $this->assertSame(200, $body['meta']['http_status']);
        $this->assertCount(1, $body['parishes']);
        $this->assertSame('St Johns Episcopal Church', $body['parishes'][0]['name']);
        $this->assertSame('Lowell, Massachusetts', $body['parishes'][0]['location']);
        $this->assertArrayNotHasKey('tax_id', $body['parishes'][0]);
        $this->assertArrayNotHasKey('public_token', $body['parishes'][0]);
    }

    public function testRegisterViewPreloadsSearchGroupsFromLookupService(): void
    {
        $result = $this->get('register');

        $result->assertStatus(200);
        $html = (string) $result->getBody();

        $matched = preg_match(
            '/const initialParishes = (\[.*?\]);\s*const initialSelectedParish/s',
            $html,
            $matches
        );
        $this->assertSame(1, $matched, 'Unable to extract the preloaded parish JSON from the registration page.');

        $items = json_decode($matches[1], true);
        $this->assertIsArray($items);
        $this->assertCount(3, $items);

        $itemsById = array_column($items, null, 'id');
        $this->assertArrayHasKey(9803, $itemsById);
        $this->assertSame(
            ['big spring texas tx'],
            $itemsById[9803]['search_groups'] ?? null,
            'The registration page must preload the same address search groups used by the lookup service.'
        );
    }

    public function testStateCodeTokenDoesNotMatchInsideUnrelatedStateName(): void
    {
        $result = $this->get('register/parishes?q=St+Johns+MA');

        $result->assertStatus(200);
        $body = json_decode($result->getJSON(), true);
        $this->assertTrue($body['success']);
        $this->assertSame([9801], array_column($body['parishes'], 'id'));
    }

    public function testStateCodeLikeTokenCanMatchParishNamePrefixWithGeoContext(): void
    {
        $result = $this->get('register/parishes?q=St+Ma+Big+Spring');

        $result->assertStatus(200);
        $body = json_decode($result->getJSON(), true);
        $this->assertTrue($body['success']);
        $this->assertSame([9803], array_column($body['parishes'], 'id'));
        $this->assertSame('St Mary the Virgin Episcopal Church', $body['parishes'][0]['name']);
        $this->assertSame('Big Spring, Texas', $body['parishes'][0]['location']);
    }

    public function testGetRegisterParishesExposesNumericDigitThreshold(): void
    {
        $unfiltered = $this->get('register/parishes?q=10');
        $unfiltered->assertStatus(200);
        $unfilteredBody = json_decode($unfiltered->getJSON(), true);

        $this->assertSame([], $unfilteredBody['parishes']);
        $this->assertSame(2, $unfilteredBody['min_chars']);
        $this->assertSame(RegistrationParishLookupService::MIN_NUMERIC_DIGITS, $unfilteredBody['min_numeric_digits']);

        $scoped = $this->get('register/parishes?q=10&diocese_id=9802');
        $scoped->assertStatus(200);
        $scopedBody = json_decode($scoped->getJSON(), true);

        $this->assertSame(2, $scopedBody['min_numeric_digits']);
        $this->assertSame([9802], array_column($scopedBody['parishes'], 'id'));
    }

    public function testGetRegisterParishesRouteReturns429WhenRateLimited(): void
    {
        $ip = (string) service('request')->getIPAddress();
        Services::cache()->save('reg_parish_search_rl_' . md5($ip), [
            'count'      => 60,
            'expires_at' => time() + 60,
        ], 60);

        $result = $this->get('register/parishes?q=Lowell');

        $result->assertStatus(429);
        $this->assertNotEmpty($result->response()->getHeaderLine('Retry-After'));

        $body = json_decode($result->getJSON(), true);
        $this->assertFalse($body['success']);
        $this->assertSame('RATE_LIMITED', $body['error']['code']);
    }

    public function testGetRegisterParishesRouteReturns403WhenRegistrationDisabled(): void
    {
        setting('Auth.allowRegistration', false);

        $result = $this->get('register/parishes?q=Lowell');

        $result->assertStatus(403);
        $body = json_decode($result->getJSON(), true);
        $this->assertFalse($body['success']);
        $this->assertSame('REGISTRATION_DISABLED', $body['error']['code']);
    }

    private function seedSampleHierarchy(): void
    {
        $now = date('Y-m-d H:i:s');

        $this->db->table('parish')->whereIn('id', [9801, 9802, 9803])->delete();
        $this->db->table('diocese')->whereIn('id', [9801, 9802, 9803])->delete();
        $this->db->table('province')->where('id', 9801)->delete();

        $this->db->table('province')->insert([
            'id'         => 9801,
            'name'       => 'Province I',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->db->table('diocese')->insertBatch([
            [
                'id'          => 9801,
                'province_id' => 9801,
                'name'        => 'Massachusetts',
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
            [
                'id'          => 9802,
                'province_id' => 9801,
                'name'        => 'Alabama',
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
            [
                'id'          => 9803,
                'province_id' => 9801,
                'name'        => 'Texas',
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
        ]);
        $this->db->table('parish')->insertBatch([
            [
                'id'          => 9801,
                'diocese_id'  => 9801,
                'name'        => 'St Johns Episcopal Church',
                'parish_ueid' => '4004-4174',
                'city'        => 'Lowell',
                'state'       => 'Massachusetts',
                'is_active'   => 1,
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
            [
                'id'          => 9802,
                'diocese_id'  => 9802,
                'name'        => 'St Johns Episcopal Church',
                'parish_ueid' => '1001-2002',
                'city'        => 'Montgomery',
                'state'       => 'Alabama',
                'is_active'   => 1,
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
            [
                'id'          => 9803,
                'diocese_id'  => 9803,
                'name'        => 'St Mary the Virgin Episcopal Church',
                'parish_ueid' => '7725-1100',
                'city'        => 'Big Spring',
                'state'       => 'Texas',
                'is_active'   => 1,
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
        ]);
    }
}
