<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Auth\RegisterController;
use CodeIgniter\Test\CIUnitTestCase;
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
                'diocese_id'    => '15',
                'diocese_name'  => 'Virgin Islands',
                'province_name' => 'Province II',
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
                'diocese_id'    => 15,
                'diocese_name'  => 'Virgin Islands',
                'province_name' => 'Province II',
                'location'      => 'Tortola',
                'address_line'  => 'Tortola',
                'label'         => "St Paul's Episcopal Church — Tortola (Virgin Islands)",
            ],
        ], $items);
    }

    public function testRegistrationViewContainsNoDatabaseQuery(): void
    {
        $view = file_get_contents(APPPATH . 'Views/auth/register.php');

        $this->assertIsString($view);
        $this->assertStringNotContainsString('db_connect(', $view);
        $this->assertStringNotContainsString('<datalist', $view);
        $this->assertStringContainsString('$selectedParish', $view);
        $this->assertStringContainsString('$parishSearchUrl', $view);
        $this->assertStringContainsString('role="combobox"', $view);
    }

    public function testRegisterGetRouteUsesApplicationController(): void
    {
        $routes = file_get_contents(APPPATH . 'Config/Routes.php');

        $this->assertIsString($routes);
        $this->assertStringContainsString("App\\\\Controllers\\\\Auth\\\\RegisterController::registerView", $routes);
        $this->assertStringContainsString("App\\\\Controllers\\\\Auth\\\\RegisterController::searchParishes", $routes);
    }

    public function testChangeButtonIsExcludedFromOutsideClickDropdownClose(): void
    {
        $view = file_get_contents(APPPATH . 'Views/auth/register.php');

        $this->assertIsString($view);
        $this->assertMatchesRegularExpression(
            "/document\\.addEventListener\\('click',\\s*function\\s*\\(event\\)\\s*\\{\\s*if\\s*\\(changeParishBtn\\s*&&\\s*changeParishBtn\\.contains\\(event\\.target\\)\\s*\\)\\s*\\{\\s*return;\\s*\\}\\s*if\\s*\\(!parishSearchArea\\.contains\\(event\\.target\\)\\s*\\)\\s*\\{\\s*closeListbox\\(\\);\\s*\\}/s",
            $view
        );
    }

    public function testPreloadedParishFilterKeepsShortPrefixesAndScopesStateCodes(): void
    {
        if (! function_exists('shell_exec')) {
            $this->markTestSkipped('shell_exec is required to exercise the preloaded JavaScript filter.');
        }

        $node = trim((string) @shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('node is required to exercise the preloaded JavaScript filter.');
        }

        $view = file_get_contents(APPPATH . 'Views/auth/register.php');
        $this->assertIsString($view);

        $blocks = [];
        foreach ([
            'stateMap'      => 'const US_STATE_TO_CODE =',
            'normalizeText' => 'function normalizeText(text)',
            'normalizeDigits' => 'function normalizeDigits(text)',
            'matchesToken'  => 'function matchesToken(token, haystack, words)',
            'filter'        => 'function filterInitialParishes(query, dioceseId)',
        ] as $key => $needle) {
            $blocks[$key] = $this->extractJavaScriptBlock($view, $needle);
            $this->assertNotSame('', $blocks[$key], "Unable to extract {$needle}");
        }

        $items = [
            [
                'id'            => 1,
                'name'          => 'St Johns Episcopal Church',
                'parish_ueid'   => '4004-4174',
                'street'        => '260 Gorham St',
                'city'          => 'Lowell',
                'state'         => 'Massachusetts',
                'county'        => 'Middlesex',
                'zip'           => '01852',
                'diocese_id'    => 10,
                'diocese_name'  => 'Massachusetts',
                'province_name' => 'Province I',
            ],
            [
                'id'            => 2,
                'name'          => 'St Johns Episcopal Church',
                'parish_ueid'   => '3050-0001',
                'street'        => '',
                'city'          => 'Montgomery',
                'state'         => 'Alabama',
                'county'        => '',
                'zip'           => '',
                'diocese_id'    => 11,
                'diocese_name'  => 'Alabama',
                'province_name' => 'Province IV',
            ],
        ];

        $script = implode("\n", [
            $blocks['stateMap'],
            'const US_STATE_CODES = new Set(Object.values(US_STATE_TO_CODE));',
            $blocks['normalizeText'],
            $blocks['normalizeDigits'],
            $blocks['matchesToken'],
            'const initialParishes = ' . json_encode($items) . ';',
            'let rendered = null;',
            'function renderResults(parishes, totalMatches, truncated) { rendered = { parishes, totalMatches, truncated }; }',
            $blocks['filter'],
            'filterInitialParishes("St Jo Lowell", "");',
            'const prefixIds = rendered.parishes.map((item) => item.id);',
            'filterInitialParishes("MA", "");',
            'const maIds = rendered.parishes.map((item) => item.id);',
            'console.log(JSON.stringify({ prefixIds, maIds }));',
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
        $this->assertSame([1], $result['prefixIds']);
        $this->assertSame([1], $result['maIds']);
    }

    public function testRegisterParishLocalizationKeysExistInAllSupportedLocales(): void
    {
        $keys = [
            'parishSearchPlaceholder',
            'parishSearchHelp',
            'parishFilterDiocese',
            'parishAllDioceses',
            'parishDiocesePrefix',
            'parishProvincePrefix',
            'parishChange',
            'parishSelectedLabel',
            'parishSearching',
            'parishNoResults',
            'parishTypeMore',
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
}
