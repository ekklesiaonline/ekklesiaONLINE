<?php

namespace App\Libraries;

use Dompdf\Dompdf;

/**
 * Loads HTML into Dompdf using C-backed libxml2 DOMDocument with a strict
 * nesting-depth cap, completely bypassing Masterminds\HTML5.
 */
final class SafeDompdfLoader
{
    public const DEFAULT_MAX_DEPTH = 128;

    /**
     * Parse $html with DOMDocument (LIBXML_NONET), enforce $maxDepth, and pass
     * the resulting DOMDocument to Dompdf::loadDOM().
     */
    public static function loadHtml(Dompdf $dompdf, string $html, int $maxDepth = self::DEFAULT_MAX_DEPTH): void
    {
        if ($maxDepth < 1) {
            throw new \InvalidArgumentException('HTML maxDepth must be at least 1.');
        }

        $normalized = self::normalizeToUtf8Html($html);

        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->preserveWhiteSpace = true;

        $previousUseInternalErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $doc->loadHTML($normalized, LIBXML_NONET);
            $errors = libxml_get_errors();
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previousUseInternalErrors);
        }

        foreach ($errors as $error) {
            if (stripos($error->message, 'Excessive depth') !== false) {
                throw new \InvalidArgumentException('HTML nesting depth exceeds safe limit.');
            }
        }

        if ($doc->documentElement === null) {
            throw new \InvalidArgumentException('HTML document could not be parsed safely.');
        }

        self::assertMaxElementDepth($doc->documentElement, $maxDepth);

        $dompdf->loadDOM($doc, false);
    }

    private static function normalizeToUtf8Html(string $html): string
    {
        if (strncmp($html, "\xFE\xFF", 2) === 0) {
            $converted = mb_convert_encoding(substr($html, 2), 'UTF-8', 'UTF-16BE');
            $html      = $converted !== false ? $converted : substr($html, 2);
        } elseif (strncmp($html, "\xFF\xFE", 2) === 0) {
            $converted = mb_convert_encoding(substr($html, 2), 'UTF-8', 'UTF-16LE');
            $html      = $converted !== false ? $converted : substr($html, 2);
        } elseif (strncmp($html, "\xEF\xBB\xBF", 3) === 0) {
            $html = substr($html, 3);
        }

        if (stripos($html, 'charset=') === false) {
            $metaTag = '<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">';
            if (preg_match('/<head\b[^>]*>/i', $html, $matches, PREG_OFFSET_CAPTURE) === 1) {
                $insertPos = $matches[0][1] + strlen($matches[0][0]);
                $html      = substr($html, 0, $insertPos) . $metaTag . substr($html, $insertPos);
            } else {
                $html = $metaTag . $html;
            }
        }

        return $html;
    }

    private static function assertMaxElementDepth(\DOMElement $root, int $maxDepth): void
    {
        /** @var list<array{0: \DOMElement, 1: int}> $stack */
        $stack = [[$root, 1]];

        while ($stack !== []) {
            [$node, $depth] = array_pop($stack);

            if ($depth > $maxDepth) {
                throw new \InvalidArgumentException(
                    sprintf('HTML nesting depth exceeds maximum allowed depth of %d.', $maxDepth)
                );
            }

            foreach ($node->childNodes as $child) {
                if ($child instanceof \DOMElement) {
                    $stack[] = [$child, $depth + 1];
                }
            }
        }
    }
}
