<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Auth\RegisterController;
use App\Services\RegistrationParishLookupService;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;
use ReflectionMethod;

final class RegistrationParishViewTest extends CIUnitTestCase
{
    public function testControllerBuildsParishLookupLabels(): void
    {
        $method = new ReflectionMethod(RegisterController::class, 'buildParishLookupItems');
        $items = $method->invoke(new RegisterController(), [
            [
                'id'            => '42',
                'name'          => 'Saint Mark',
                'parish_ueid'   => '7808-7863',
                'street'        => '100 Main St',
                'city'          => 'Lowell',
                'state'         => 'Massachusetts',
                'county'        => 'Middlesex',
                'zip'           => '01852',
                'country'       => 'United States',
                'diocese_id'    => '10',
                'diocese_name'  => 'Massachusetts',
                'province_name' => 'Province I',
            ],
            [
                'id'            => '43',
                'name'          => 'Iglesia Episcopal La Transfiguración',
                'parish_ueid'   => '5511-2233',
                'street'        => '',
                'city'          => 'Baní',
                'state'         => '',
                'county'        => 'Peravia',
                'zip'           => '',
                'country'       => 'Dominican Republic',
                'diocese_id'    => '12',
                'diocese_name'  => 'Dominican Republic',
                'province_name' => 'Province IX',
            ],
            [
                'id'            => '44',
                'name'          => "St Paul's Episcopal Church",
                'parish_ueid'   => '8969-3071',
                'street'        => '',
                'city'          => '',
                'state'         => '',
                'county'        => 'Tortola',
                'zip'           => '',
                'country'       => '',
                'diocese_id'    => '15',
                'diocese_name'  => 'Virgin Islands',
                'province_name' => 'Province II',
            ],
            [
                'id'             => '45',
                'name'           => 'Cathedral of the Holy Trinity',
                'parish_ueid'    => '7762-9483',
                'street'         => '',
                'city'           => '',
                'state'          => '',
                'county'         => '',
                'zip'            => '',
                'mailing_street' => '23 Avenue George V',
                'mailing_city'   => 'Paris',
                'mailing_state'  => '',
                'mailing_county' => '',
                'mailing_zip'    => '75008',
                'country'        => 'France',
                'diocese_id'     => '16',
                'diocese_name'   => 'Convocation of Episcopal Churches in Europe',
                'province_name'  => 'Province II',
            ],
        ]);

        $this->assertSame([
            [
                'id'            => 42,
                'name'          => 'Saint Mark',
                'parish_ueid'   => '7808-7863',
                'street'        => '100 Main St',
                'city'          => 'Lowell',
                'state'         => 'Massachusetts',
                'county'        => 'Middlesex',
                'zip'           => '01852',
                'country'       => 'United States',
                'diocese_id'    => 10,
                'diocese_name'  => 'Massachusetts',
                'province_name' => 'Province I',
                'location'      => 'Lowell, Massachusetts',
                'address_line'  => '100 Main St, Lowell, Massachusetts 01852',
                'label'         => 'Saint Mark — Lowell, Massachusetts (Massachusetts)',
            ],
            [
                'id'            => 43,
                'name'          => 'Iglesia Episcopal La Transfiguración',
                'parish_ueid'   => '5511-2233',
                'street'        => '',
                'city'          => 'Baní',
                'state'         => '',
                'county'        => 'Peravia',
                'zip'           => '',
                'country'       => 'Dominican Republic',
                'diocese_id'    => 12,
                'diocese_name'  => 'Dominican Republic',
                'province_name' => 'Province IX',
                'location'      => 'Baní, Peravia',
                'address_line'  => 'Baní, Peravia',
                'label'         => 'Iglesia Episcopal La Transfiguración — Baní, Peravia (Dominican Republic)',
            ],
            [
                'id'            => 44,
                'name'          => "St Paul's Episcopal Church",
                'parish_ueid'   => '8969-3071',
                'street'        => '',
                'city'          => '',
                'state'         => '',
                'county'        => 'Tortola',
                'zip'           => '',
                'country'       => '',
                'diocese_id'    => 15,
                'diocese_name'  => 'Virgin Islands',
                'province_name' => 'Province II',
                'location'      => 'Tortola',
                'address_line'  => 'Tortola',
                'label'         => "St Paul's Episcopal Church — Tortola (Virgin Islands)",
            ],
            [
                'id'            => 45,
                'name'          => 'Cathedral of the Holy Trinity',
                'parish_ueid'   => '7762-9483',
                'street'        => '23 Avenue George V',
                'city'          => 'Paris',
                'state'         => '',
                'county'        => '',
                'zip'           => '75008',
                'country'       => 'France',
                'diocese_id'    => 16,
                'diocese_name'  => 'Convocation of Episcopal Churches in Europe',
                'province_name' => 'Province II',
                'location'      => 'Paris, France',
                'address_line'  => '23 Avenue George V, Paris, France 75008',
                'label'         => 'Cathedral of the Holy Trinity — Paris, France (Convocation of Episcopal Churches in Europe)',
            ],
        ], $items);
    }

    public function testRegistrationViewContainsNoDatabaseQueryAndUsesAccessibleCombobox(): void
    {
        $view = file_get_contents(APPPATH . 'Views/auth/register.php');

        $this->assertIsString($view);
        $this->assertStringNotContainsString('db_connect(', $view);
        $this->assertStringNotContainsString('<datalist', $view);
        $this->assertStringContainsString('$selectedParish', $view);
        $this->assertStringContainsString('$parishSearchUrl', $view);
        $this->assertStringContainsString('role="combobox"', $view);
        $this->assertStringContainsString('role="status"', $view);
        $this->assertStringContainsString('aria-live="polite"', $view);
        $this->assertStringContainsString('.list-group-item.active .text-body-secondary', $view);
        $this->assertStringContainsString('formatProvince', $view);
        $this->assertStringContainsString('cancelPendingSearch', $view);
        $this->assertStringContainsString('i18n.typeMoreDigits', $view);
        $this->assertStringContainsString('item.search_groups', $view);
        $this->assertStringContainsString('function stateCodeFor', $view);
        $this->assertStringContainsString('registerDioceseLookup', $view);
        $this->assertStringContainsString('selectedDioceseCard', $view);
        $this->assertStringContainsString('changeDioceseBtn', $view);
        $this->assertStringContainsString('filterDioceseOptions', $view);
        $this->assertStringContainsString('clearDioceseSelection', $view);
        $this->assertStringNotContainsString('registerDioceseFilter', $view);
    }

    public function testRegisterGetRouteUsesApplicationController(): void
    {
        $routes = file_get_contents(APPPATH . 'Config/Routes.php');

        $this->assertIsString($routes);
        $this->assertStringContainsString("App\\\\Controllers\\\\Auth\\\\RegisterController::registerView", $routes);
        $this->assertStringContainsString("App\\\\Controllers\\\\Auth\\\\RegisterController::searchParishes", $routes);
    }

    public function testPreloadedParishFilterHandlesStateCodeLikeNamePrefixes(): void
    {
        if (! function_exists('shell_exec') || ! function_exists('exec')) {
            $this->markTestSkipped('shell_exec and exec are required to exercise the preloaded JavaScript filter.');
        }

        $node = trim((string) @shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('node is required to exercise the preloaded JavaScript filter.');
        }

        $view = file_get_contents(APPPATH . 'Views/auth/register.php');
        $this->assertIsString($view);

        $blocks = [];
        foreach ([
            'normalizeText'   => 'function normalizeText(text)',
            'stateCodeFor'    => 'function stateCodeFor(normalizedState)',
            'normalizeDigits' => 'function normalizeDigits(text)',
            'filter'          => 'function filterInitialParishes(query, dioceseId)',
        ] as $key => $needle) {
            $blocks[$key] = $this->extractJavaScriptBlock($view, $needle);
            $this->assertNotSame('', $blocks[$key], "Unable to extract {$needle}");
        }

        $items = [
            [
                'id'            => 1,
                'name'          => 'St Johns Episcopal Church',
                'parish_ueid'   => '4004-4174',
                'city'          => 'Lowell',
                'state'         => 'Massachusetts',
                'diocese_id'    => 10,
                'diocese_name'  => 'Massachusetts',
                'province_name' => 'Province I',
                'search_groups' => $this->addressGroupTerms(['city' => 'Lowell', 'state' => 'Massachusetts']),
            ],
            [
                'id'            => 2,
                'name'          => 'St Johns Episcopal Church',
                'parish_ueid'   => '3050-0001',
                'city'          => 'Montgomery',
                'state'         => 'Alabama',
                'diocese_id'    => 11,
                'diocese_name'  => 'Alabama',
                'province_name' => 'Province IV',
                'search_groups' => $this->addressGroupTerms(['city' => 'Montgomery', 'state' => 'Alabama']),
            ],
            [
                'id'            => 3,
                'name'          => 'St Mary the Virgin Episcopal Church',
                'parish_ueid'   => '7725-1100',
                'city'          => 'Big Spring',
                'state'         => 'Texas',
                'diocese_id'    => 12,
                'diocese_name'  => 'Texas',
                'province_name' => 'Province VII',
                'search_groups' => $this->addressGroupTerms(['city' => 'Big Spring', 'state' => 'Texas']),
            ],
        ];

        $script = implode("\n", [
            'const usStateCodes = ' . json_encode(RegistrationParishLookupService::stateCodes()) . ';',
            'const usStateCodeSet = new Set(Object.values(usStateCodes));',
            $blocks['normalizeText'],
            $blocks['stateCodeFor'],
            $blocks['normalizeDigits'],
            'const initialParishes = ' . json_encode($items) . ';',
            'let rendered = null;',
            'function renderResults(parishes, totalMatches, truncated) { rendered = { parishes, totalMatches, truncated }; }',
            $blocks['filter'],
            'filterInitialParishes("St Johns MA", "");',
            'const stateIds = rendered.parishes.map((item) => item.id);',
            'filterInitialParishes("St Ma Big Spring", "");',
            'const maryPrefixIds = rendered.parishes.map((item) => item.id);',
            'console.log(JSON.stringify({ stateIds, maryPrefixIds }));',
        ]);

        $scriptPath = tempnam(sys_get_temp_dir(), 'register-filter-');
        $this->assertIsString($scriptPath);
        file_put_contents($scriptPath, $script);

        try {
            $output = [];
            $exitCode = 1;
            exec(escapeshellarg($node) . ' ' . escapeshellarg($scriptPath) . ' 2>&1', $output, $exitCode);
        } finally {
            @unlink($scriptPath);
        }

        $this->assertSame(0, $exitCode, implode("\n", $output));
        $result = json_decode((string) end($output), true);
        $this->assertIsArray($result);
        $this->assertSame([1], $result['stateIds']);
        $this->assertSame([3], $result['maryPrefixIds']);
    }

    public function testBlankFocusAndChangeRenderPreloadedParishes(): void
    {
        if (! function_exists('exec')) {
            $this->markTestSkipped('exec is required to exercise the registration UI JavaScript.');
        }

        $nodeVersionOutput = [];
        $nodeVersionExitCode = 1;
        exec('node --version 2>&1', $nodeVersionOutput, $nodeVersionExitCode);
        if ($nodeVersionExitCode !== 0) {
            $this->markTestSkipped('node is required to exercise the registration UI JavaScript.');
        }

        $lookup = new RegistrationParishLookupService();
        $items = [];
        for ($i = 1; $i <= 8; $i++) {
            $matchesBothTerms = $i <= 3;
            $isTexas = $matchesBothTerms || $i >= 7;
            $row = [
                'id'            => $i,
                'name'          => 'St Test ' . $i,
                'parish_ueid'   => '1000-000' . $i,
                'street'        => '',
                'city'          => $i <= 6 ? 'Austin' : 'Dallas',
                'state'         => $isTexas ? 'Texas' : 'Massachusetts',
                'county'        => '',
                'zip'           => '',
                'country'       => 'United States',
                'diocese_id'    => $isTexas ? 1 : 2,
                'diocese_name'  => $isTexas ? 'Texas' : 'Massachusetts',
                'province_name' => $isTexas ? 'Province VII' : 'Province I',
            ];
            $item = $lookup->formatItem($row);
            $item['search_groups'] = $this->addressGroupTerms($row);
            $items[] = $item;
        }

        $this->assertSame(['austin texas tx united states'], $items[0]['search_groups']);
        $this->assertSame(['austin massachusetts ma united states'], $items[3]['search_groups']);
        $this->assertSame(['dallas texas tx united states'], $items[7]['search_groups']);

        $routes = Services::routes();
        $routes->get('register', 'App\\Controllers\\Auth\\RegisterController::registerView', ['as' => 'register']);
        $routes->get('register/parishes', 'App\\Controllers\\Auth\\RegisterController::searchParishes', ['as' => 'register-parishes']);
        $routes->get('login', 'CodeIgniter\\Shield\\Controllers\\LoginController::loginView', ['as' => 'login']);

        $html = view(config('Auth')->views['register'], [
            'selectedParish'  => null,
            'initialParishes' => $items,
            'dioceses'        => [
                ['id' => 1, 'name' => 'Texas', 'province_name' => 'Province VII'],
                ['id' => 2, 'name' => 'Massachusetts', 'province_name' => 'Province I'],
            ],
            'parishSearchUrl' => 'http://example.com/register/parishes',
            'minQueryChars'   => 2,
        ]);

        $registrationScript = $this->extractInlineScriptContaining($html, 'function triggerSearch');
        $this->assertNotSame('', $registrationScript, 'Unable to extract the registration parish lookup script.');

        $harness = file_get_contents(ROOTPATH . 'tests/_support/JavaScript/register_parish_preloaded_ui_harness.js');
        $this->assertIsString($harness);
        $registrationScript = '(function () {' . $registrationScript . "\n})";
        $harness = str_replace('__REGISTRATION_SCRIPT__', $registrationScript, $harness);
        $this->assertStringNotContainsString('__REGISTRATION_SCRIPT__', $harness);

        $scriptPath = tempnam(sys_get_temp_dir(), 'register-parish-ui-');
        $this->assertIsString($scriptPath);
        file_put_contents($scriptPath, $harness);

        try {
            $output = [];
            $exitCode = 1;
            exec('node ' . escapeshellarg($scriptPath) . ' 2>&1', $output, $exitCode);
        } finally {
            @unlink($scriptPath);
        }

        $this->assertSame(0, $exitCode, implode("\n", $output));
        $lastLine = $output === [] ? '' : (string) end($output);
        $result = json_decode($lastLine, true);
        $this->assertIsArray($result);
        $this->assertSame(8, $result['focusOptions'] ?? null);
        $this->assertSame(8, $result['changeOptions'] ?? null);
        $this->assertSame(3, $result['postalAliasOptions'] ?? null);
        $this->assertSame(2, $result['dioceseFocusOptions'] ?? null);
        $this->assertSame(5, $result['filteredParishOptions'] ?? null);
        $this->assertSame(2, $result['changedDioceseOptions'] ?? null);
        $this->assertNotSame('', (string) ($result['numericStatus'] ?? ''));
    }

    public function testRegisterParishLocalizationKeysExistInAllSupportedLocales(): void
    {
        $keys = [
            'parishSearchPlaceholder',
            'parishSearchHelp',
            'parishFilterDiocese',
            'parishAllDioceses',
            'dioceseSearchPlaceholder',
            'dioceseSelectedLabel',
            'dioceseNoResults',
            'parishDiocesePrefix',
            'parishProvincePrefix',
            'parishChange',
            'parishSelectedLabel',
            'parishSearching',
            'parishNoResults',
            'parishTypeMore',
            'parishTypeMoreDigits',
            'parishShowingTruncated',
            'parishSearchError',
            'parishRateLimited',
        ];

        $request = service('request');
        $originalLocale = $request->getLocale();

        try {
            foreach (['en', 'es', 'fr'] as $locale) {
                $request->setLocale($locale);
                foreach ($keys as $key) {
                    $fullKey = 'Auth.' . $key;
                    $value = lang($fullKey);
                    $this->assertNotSame($fullKey, $value, "Missing key {$fullKey} for locale {$locale}");
                    $this->assertNotSame('', trim((string) $value), "Empty key {$fullKey} for locale {$locale}");
                }
            }
        } finally {
            $request->setLocale($originalLocale);
        }
    }

    public function testFiltersExemptRegisterParishesEndpointFromAuthSessionGates(): void
    {
        $filtersSource = file_get_contents(APPPATH . 'Config/Filters.php');
        $this->assertIsString($filtersSource);

        foreach (['registrationGate', 'login2faSession', 'sessionTracking', 'forcePasswordReset'] as $filterName) {
            $pattern = "/'" . preg_quote($filterName, '/') . "'\s*=>\s*\[.*?'except'\s*=>\s*\[(.*?)\]/s";
            $this->assertMatchesRegularExpression($pattern, $filtersSource, "{$filterName} except block missing");
            preg_match($pattern, $filtersSource, $matches);
            $this->assertStringContainsString("'register/parishes'", $matches[1], "{$filterName} must exempt register/parishes");
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private function addressGroupTerms(array $row): array
    {
        $reflection = new \ReflectionClass(RegistrationParishLookupService::class);
        $service = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('addressGroupTerms');

        $groups = $method->invoke($service, $row);
        $this->assertIsArray($groups);

        return $groups;
    }

    private function extractJavaScriptBlock(string $source, string $needle): string
    {
        $start = strpos($source, $needle);
        if ($start === false) {
            return '';
        }

        $open = strpos($source, '{', $start);
        if ($open === false) {
            return '';
        }

        $depth = 0;
        $length = strlen($source);
        for ($i = $open; $i < $length; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($source, $start, $i - $start + 1);
                }
            }
        }

        return '';
    }

    private function extractInlineScriptContaining(string $html, string $needle): string
    {
        preg_match_all('/<script[^>]*>(.*?)<\/script>/s', $html, $matches);

        foreach ($matches[1] as $script) {
            if (str_contains($script, $needle)) {
                return $script;
            }
        }

        return '';
    }
}
