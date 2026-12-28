<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\SafeDompdfLoader;
use CodeIgniter\Test\CIUnitTestCase;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * Security regression tests for Masterminds\HTML5 bypass (PKSA-7dv8-vm1j-5q8t,
 * PKSA-bhsb-cczp-5nys, PKSA-6wck-thwd-6py1).
 *
 * @internal
 */
final class SafeDompdfLoaderSecurityTest extends CIUnitTestCase
{
    public function testLoadsValidUtf8DocumentAndFragmentWithoutHtml5Parser(): void
    {
        $options = new Options();
        $options->set('isHtml5ParserEnabled', false);
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        // Full HTML document with Spanish/French diacritics
        $fullHtml = '<!DOCTYPE html><html><head><style>body{font-family:DejaVu Sans,sans-serif;}</style></head>'
            . '<body><h1>Iglesia Episcopal La Transfiguración — Église</h1><p>$150.00</p></body></html>';

        $dompdf = new Dompdf($options);
        SafeDompdfLoader::loadHtml($dompdf, $fullHtml);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        $this->assertStringStartsWith('%PDF-', (string) $dompdf->output());

        // Headless fragment (e.g., followup letter body_html)
        $fragmentHtml = '<p>Hola José María — Bienvenue à l’Église!</p>';
        $dompdfFrag   = new Dompdf($options);
        SafeDompdfLoader::loadHtml($dompdfFrag, $fragmentHtml);
        $dompdfFrag->setPaper('letter', 'portrait');
        $dompdfFrag->render();
        $this->assertStringStartsWith('%PDF-', (string) $dompdfFrag->output());
    }

    public function testRejectsExcessiveNestingDepthAbove128Levels(): void
    {
        $deepHtml = str_repeat('<div>', 140) . 'nested' . str_repeat('</div>', 140);
        $dompdf   = new Dompdf();

        $this->expectException(\InvalidArgumentException::class);
        SafeDompdfLoader::loadHtml($dompdf, $deepHtml);
    }

    public function testRejects320KbQuadraticNestingDosPayloadQuickly(): void
    {
        // Regression for PKSA-7dv8-vm1j-5q8t / PKSA-bhsb-cczp-5nys (330KB nested <div>)
        $dosHtml = str_repeat('<div>', 30000) . 'x' . str_repeat('</div>', 30000);
        $dompdf  = new Dompdf();

        $start = microtime(true);
        $threw = false;

        try {
            SafeDompdfLoader::loadHtml($dompdf, $dosHtml);
        } catch (\InvalidArgumentException $e) {
            $threw = true;
        }

        $elapsedMs = (microtime(true) - $start) * 1000;

        $this->assertTrue($threw, 'Expected InvalidArgumentException on 30,000-level nested HTML.');
        $this->assertLessThan(500.0, $elapsedMs, 'Deeply nested HTML rejection should complete in under 500ms.');
    }

    public function testNoApplicationOrModuleCodeCallsDompdfLoadHtmlOrMastermindsHtml5(): void
    {
        $rootDirs = [
            APPPATH,
            ROOTPATH . 'Province',
            ROOTPATH . 'Diocese',
            ROOTPATH . 'Clergy',
            ROOTPATH . 'Parish',
            ROOTPATH . 'Worship',
            ROOTPATH . 'Finance',
            ROOTPATH . 'Volunteer',
            ROOTPATH . 'MemberPortal',
        ];

        $forbiddenPatterns = [
            '/->\s*loadHtml\s*\(/i',
            '/->\s*load_html\s*\(/i',
            '/->\s*loadHtmlFile\s*\(/i',
            '/->\s*load_html_file\s*\(/i',
            '/Masterminds\\\\HTML5/i',
        ];

        $allowedSuffix = DIRECTORY_SEPARATOR . 'Libraries' . DIRECTORY_SEPARATOR . 'SafeDompdfLoader.php';

        foreach ($rootDirs as $dir) {
            if (! is_dir($dir)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                /** @var \SplFileInfo $file */
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $path = $file->getPathname();
                if (str_ends_with($path, $allowedSuffix)) {
                    continue;
                }

                $contents = (string) file_get_contents($path);
                foreach ($forbiddenPatterns as $pattern) {
                    $this->assertSame(
                        0,
                        preg_match($pattern, $contents),
                        sprintf('Forbidden Dompdf HTML5 call (%s) found in %s', $pattern, $path)
                    );
                }
            }
        }
    }
}
