<?php

use CodeIgniter\Test\CIUnitTestCase;
use Masterminds\HTML5;

/**
 * @internal
 */
final class Html5ParserSecurityRegressionTest extends CIUnitTestCase
{
    public function testRawTextEndTagWithWhitespaceIsNotSwallowed(): void
    {
        $html5 = new HTML5();
        $input = '<html><body><style>p{color:blue}</style ><b data-marker="1">marker</b></style></body></html>';

        $first = $html5->loadHTML($input);
        $second = $html5->loadHTML($html5->saveHTML($first));

        $this->assertSame(1, $first->getElementsByTagName('b')->length);
        $this->assertSame(1, $second->getElementsByTagName('b')->length);
    }

    public function testUnclosedCdataDoesNotMutateOnRoundTrip(): void
    {
        $html5 = new HTML5();
        $input = '<html><body><div><![CDATA[x--><b data-marker="1">marker</b></div></body></html>';

        $first = $html5->loadHTML($input);
        $second = $html5->loadHTML($html5->saveHTML($first));

        $this->assertSame(1, $first->getElementsByTagName('b')->length);
        $this->assertSame(1, $second->getElementsByTagName('b')->length);
    }

    public function testEmptyCdataInSvgDoesNotSwallowFollowingMarkup(): void
    {
        $html5 = new HTML5();
        $input = '<html><body><svg><![CDATA[]]>--><b data-marker="1">marker</b></svg></body></html>';

        $first = $html5->loadHTML($input);
        $second = $html5->loadHTML($html5->saveHTML($first));

        $this->assertSame(1, $first->getElementsByTagName('b')->length);
        $this->assertSame(1, $second->getElementsByTagName('b')->length);
    }

    public function testDompdfRendersCompleteHtmlDocument(): void
    {
        $dompdf = new Dompdf\Dompdf();
        $dompdf->loadHtml('<!DOCTYPE html><html lang="en"><head><title>PDF smoke</title></head><body><h1>Smoke</h1><p>PDF parser check</p></body></html>');
        $dompdf->setPaper('letter', 'portrait');
        $dompdf->render();

        $output = (string) $dompdf->output();

        $this->assertStringStartsWith('%PDF', $output);
        $this->assertGreaterThan(500, strlen($output));
    }
}
