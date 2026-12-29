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

    public function testEmbeddedDataUriCharsetDoesNotGarbleUtf8FragmentText(): void
    {
        $options = new Options();
        $options->set('isHtml5ParserEnabled', false);
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $fragmentWithSvgLogo = '<img src="data:image/svg+xml;charset=utf-8,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%2F%3E">'
            . '<p>Hola José María — Bienvenue à l’Église!</p>';

        $dompdf = new Dompdf($options);
        SafeDompdfLoader::loadHtml($dompdf, $fragmentWithSvgLogo);

        $domText = (string) $dompdf->getDom()->textContent;
        $this->assertStringContainsString('Hola José María — Bienvenue à l’Église!', $domText);
        $this->assertStringNotContainsString('JosÃ©', $domText);

        $dompdf->setPaper('letter', 'portrait');
        $dompdf->render();
        $this->assertStringStartsWith('%PDF-', (string) $dompdf->output());
    }

    public function testHtml5NamedEntitiesDecodeWhileEscapedMarkupStaysText(): void
    {
        $options = new Options();
        $options->set('isHtml5ParserEnabled', false);
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $html = '<p>Dinner is &dollar;15 &amp; literal &lt;script&gt;alert(1)&lt;/script&gt;.</p>';

        $dompdf = new Dompdf($options);
        SafeDompdfLoader::loadHtml($dompdf, $html);

        $dom     = $dompdf->getDom();
        $domText = (string) $dom->textContent;
        $this->assertStringContainsString('Dinner is $15 & literal <script>alert(1)</script>.', $domText);
        $this->assertStringNotContainsString('&dollar;15', $domText);
        $this->assertSame(0, $dom->getElementsByTagName('script')->length);

        $dompdf->setPaper('letter', 'portrait');
        $dompdf->render();
        $this->assertStringStartsWith('%PDF-', (string) $dompdf->output());
    }

    public function testIso88591MetaDocumentConvertsToUtf8Cleanly(): void
    {
        $options = new Options();
        $options->set('isHtml5ParserEnabled', false);
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $latin1Greeting = mb_convert_encoding('Hola José', 'ISO-8859-1', 'UTF-8');
        $html           = '<!DOCTYPE html><html><head><meta charset="ISO-8859-1"></head><body><p>'
            . $latin1Greeting
            . '</p></body></html>';

        $dompdf = new Dompdf($options);
        SafeDompdfLoader::loadHtml($dompdf, $html);

        $this->assertStringContainsString('Hola José', (string) $dompdf->getDom()->textContent);
    }

    public function testUtf8TemplateWithBomlessUtf16MetaDeclarationPreservesText(): void
    {
        $options = new Options();
        $options->set('isHtml5ParserEnabled', false);
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $pastedUtf8Html = '<meta charset="UTF-16"><p>Welcome, José.</p>';

        // Default encoding (auto-sniffed per HTML5 rules)
        $dompdfAuto = new Dompdf($options);
        SafeDompdfLoader::loadHtml($dompdfAuto, $pastedUtf8Html);
        $this->assertStringContainsString('Welcome, José.', (string) $dompdfAuto->getDom()->textContent);
        $dompdfAuto->setPaper('letter', 'portrait');
        $dompdfAuto->render();
        $this->assertStringStartsWith('%PDF-', (string) $dompdfAuto->output());

        // Explicit UTF-8 encoding (as passed by FollowupDispatchService::dispatchMail)
        $dompdfExplicit = new Dompdf($options);
        SafeDompdfLoader::loadHtml($dompdfExplicit, $pastedUtf8Html, SafeDompdfLoader::DEFAULT_MAX_DEPTH, 'UTF-8');
        $this->assertStringContainsString('Welcome, José.', (string) $dompdfExplicit->getDom()->textContent);
        $dompdfExplicit->setPaper('letter', 'portrait');
        $dompdfExplicit->render();
        $this->assertStringStartsWith('%PDF-', (string) $dompdfExplicit->output());
    }

    public function testActualUtf16BomDocumentsConvertCleanlyToUtf8(): void
    {
        $options = new Options();
        $options->set('isHtml5ParserEnabled', false);
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $utf8Source = '<!DOCTYPE html><html><head><meta charset="UTF-16"></head><body><p>Welcome, José.</p></body></html>';

        $utf16Be  = "\xFE\xFF" . mb_convert_encoding($utf8Source, 'UTF-16BE', 'UTF-8');
        $dompdfBe = new Dompdf($options);
        SafeDompdfLoader::loadHtml($dompdfBe, $utf16Be);
        $this->assertStringContainsString('Welcome, José.', (string) $dompdfBe->getDom()->textContent);
        $dompdfBe->setPaper('letter', 'portrait');
        $dompdfBe->render();
        $this->assertStringStartsWith('%PDF-', (string) $dompdfBe->output());

        $utf16Le  = "\xFF\xFE" . mb_convert_encoding($utf8Source, 'UTF-16LE', 'UTF-8');
        $dompdfLe = new Dompdf($options);
        SafeDompdfLoader::loadHtml($dompdfLe, $utf16Le);
        $this->assertStringContainsString('Welcome, José.', (string) $dompdfLe->getDom()->textContent);
        $dompdfLe->setPaper('letter', 'portrait');
        $dompdfLe->render();
        $this->assertStringStartsWith('%PDF-', (string) $dompdfLe->output());
    }

    public function testUtf8TemplateWithPastedWindows1252MetaDoesNotDoubleEncodeUtf8(): void
    {
        $options = new Options();
        $options->set('isHtml5ParserEnabled', false);
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $pastedUtf8Html = '<meta charset="windows-1252"><p>Welcome, José.</p>';

        $dompdf = new Dompdf($options);
        SafeDompdfLoader::loadHtml($dompdf, $pastedUtf8Html);

        $domText = (string) $dompdf->getDom()->textContent;
        $this->assertStringContainsString('Welcome, José.', $domText);
        $this->assertStringNotContainsString('JosÃ©', $domText);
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
