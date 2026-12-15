<?php

namespace Tests\Unit;

use App\Database\Seeds\CiDastFixtureSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use RuntimeException;

/**
 * Verifies the CI-only DAST fixture seeder fails closed outside CI=true and
 * that the DAST workflow and ZAP baseline policy files remain intact.
 */
final class CiDastFixtureSeederGuardTest extends CIUnitTestCase
{
    public function testSeederRefusesToRunOutsideCiEnvironment(): void
    {
        $prevCi = getenv('CI');
        putenv('CI=false');

        try {
            $seeder = new CiDastFixtureSeeder(new \Config\Database());
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('CI=true');
            $seeder->run();
        } finally {
            if ($prevCi === false) {
                putenv('CI');
            } else {
                putenv('CI=' . $prevCi);
            }
        }
    }

    public function testZapRulesAndDastWorkflowExistWithRequiredAssertions(): void
    {
        $rulesPath    = ROOTPATH . '.zap/rules.tsv';
        $workflowPath = ROOTPATH . '.github/workflows/dast-and-rate-limit.yml';

        $this->assertFileExists($rulesPath);
        $this->assertFileExists($workflowPath);

        $rules = (string) file_get_contents($rulesPath);
        foreach (['10038', '10021', '10020', '10010', '10054', '10023', '90022'] as $failRule) {
            $this->assertMatchesRegularExpression('/^' . $failRule . '\tFAIL\t/m', $rules);
        }

        $workflow = (string) file_get_contents($workflowPath);
        $this->assertStringContainsString('build/stress_rate_limit_test.sh', $workflow);
        $this->assertStringContainsString('zaproxy/action-baseline@v0.14.0', $workflow);
        $this->assertStringContainsString('ASSERTION_OK', $workflow);
    }
}
