<?php

use App\Controllers\BaseController;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class FinanceAuditParishContextContractTest extends CIUnitTestCase
{
    public function testBaseControllerDefinesAttributionPolicyConstants(): void
    {
        $this->assertSame('operational_default', BaseController::ATTRIBUTION_POLICY_OPERATIONAL_DEFAULT);
        $this->assertSame('home_default', BaseController::ATTRIBUTION_POLICY_HOME_DEFAULT);
    }

    public function testBuildParishContextMetaShapeIsStable(): void
    {
        $controller = new class extends BaseController {
            protected function getHomeparishId(): ?int
            {
                return 42;
            }

            protected function getOperationalParishId(): ?int
            {
                return 42;
            }
        };

        $reflection = new ReflectionClass($controller);
        $buildMetaMethod = $reflection->getMethod('buildParishContextMeta');
        $meta = $buildMetaMethod->invoke($controller, 99, BaseController::ATTRIBUTION_POLICY_OPERATIONAL_DEFAULT);

        $this->assertArrayHasKey('parish_context', $meta);
        $this->assertSame(42, $meta['parish_context']['home_parish_id']);
        $this->assertSame(42, $meta['parish_context']['operational_parish_id']);
        $this->assertSame(99, $meta['parish_context']['attribution_parish_id']);
        $this->assertSame(BaseController::ATTRIBUTION_POLICY_OPERATIONAL_DEFAULT, $meta['parish_context']['attribution_policy']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('financeAuditEventContractProvider')]
    public function testFinanceAuditEventsIncludeParishContextMeta(
        string $filePath,
        string $eventName,
        string $expectedPolicy = BaseController::ATTRIBUTION_POLICY_OPERATIONAL_DEFAULT
    ): void {
        $fullPath = ROOTPATH . $filePath;
        $contents = file_get_contents($fullPath);

        $this->assertNotFalse($contents, 'Failed to read file: ' . $filePath);

        $policyPattern = $expectedPolicy === BaseController::ATTRIBUTION_POLICY_HOME_DEFAULT
            ? 'ATTRIBUTION_POLICY_HOME_DEFAULT'
            : '(ATTRIBUTION_POLICY_OPERATIONAL_DEFAULT|\$attributionPolicy)';
        $pattern = '/audit\(\)->log\(\'' . preg_quote($eventName, '/') . '\',[\s\S]*?buildParishContextMeta\([\s\S]*?' . $policyPattern . '[\s\S]*?\)/';
        $matched = preg_match($pattern, (string) $contents);

        $this->assertSame(
            1,
            $matched,
            sprintf('Expected %s in %s to include buildParishContextMeta() with %s', $eventName, $filePath, $expectedPolicy)
        );
    }

    public static function financeAuditEventContractProvider(): array
    {
        return [
            ['Finance/Controllers/Donations.php', 'donation.create'],
            ['Finance/Controllers/Donations.php', 'donation.update'],
            ['Finance/Controllers/Donations.php', 'donation.delete'],
            ['Finance/Controllers/DonationExports.php', 'donation.export_csv'],
            ['Finance/Controllers/DonationExports.php', 'donation.export_pdf'],
            ['Finance/Controllers/DonationStatements.php', 'donation.statement_pdf'],
            ['Finance/Controllers/FundExports.php', 'fund.export_csv'],
            ['Finance/Controllers/Expenses.php', 'expense.create'],
            ['Finance/Controllers/Expenses.php', 'expense.update'],
            ['Finance/Controllers/Expenses.php', 'expense.delete'],
            ['Finance/Controllers/ExpenseExports.php', 'expense.export_csv'],
            ['Finance/Controllers/ExpenseExports.php', 'expense.export_pdf'],
            ['MemberPortal/Controllers/AnnualPledges.php', 'annual_pledge.create'],
            ['MemberPortal/Controllers/AnnualPledges.php', 'annual_pledge.update'],
            ['MemberPortal/Controllers/AnnualPledges.php', 'annual_pledge.delete'],
            ['MemberPortal/Controllers/MyDashboard.php', 'donation.statement_pdf', BaseController::ATTRIBUTION_POLICY_HOME_DEFAULT],
            ['MemberPortal/Controllers/MyDashboard.php', 'donation.view_receipt', BaseController::ATTRIBUTION_POLICY_HOME_DEFAULT],
            ['MemberPortal/Controllers/MyDashboard.php', 'annual_pledge.member_update', BaseController::ATTRIBUTION_POLICY_HOME_DEFAULT],
            ['MemberPortal/Controllers/MyDashboard.php', 'annual_pledge.member_submit', BaseController::ATTRIBUTION_POLICY_HOME_DEFAULT],
        ];
    }
}
