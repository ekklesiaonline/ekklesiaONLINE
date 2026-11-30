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
            'parishTypeMoreNumeric',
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
}
