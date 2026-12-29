<?php

namespace App\Libraries;

use Dompdf\Dompdf;

/**
 * Loads HTML into Dompdf using PHP 8.5's native HTML5 parser (\Dom\HTMLDocument)
 * and a bounded iterative \DOMDocument tree build, completely bypassing
 * Masterminds\HTML5 while preserving UTF-8 and HTML5 character references.
 */
final class SafeDompdfLoader
{
    public const DEFAULT_MAX_DEPTH = 128;

    /**
     * Parse $html safely, enforce $maxDepth, and pass the resulting \DOMDocument
     * to Dompdf::loadDOM().
     */
    public static function loadHtml(
        Dompdf $dompdf,
        string $html,
        int $maxDepth = self::DEFAULT_MAX_DEPTH,
        ?string $encoding = null
    ): void {
        if ($maxDepth < 1) {
            throw new \InvalidArgumentException('HTML maxDepth must be at least 1.');
        }

        $normalized = self::normalizeToUtf8Html($html, $encoding);

        // Fast C-level depth gate before full HTML5 tree construction (~0.1ms on 30k-level bombs).
        self::assertLibxmlDepthSafe($normalized);

        $html5Doc = \Dom\HTMLDocument::createFromString(
            $normalized,
            LIBXML_NOERROR | \Dom\HTML_NO_DEFAULT_NS,
            'UTF-8'
        );

        $root = $html5Doc->documentElement;
        if (! $root instanceof \Dom\Element) {
            throw new \InvalidArgumentException('HTML document could not be parsed safely.');
        }

        $doc = self::buildBoundedDomDocument($root, $maxDepth);

        $dompdf->loadDOM($doc, false);
    }

    private static function assertLibxmlDepthSafe(string $normalizedHtml): void
    {
        $probe = new \DOMDocument('1.0', 'UTF-8');

        $previousUseInternalErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $probe->loadHTML($normalizedHtml, LIBXML_NONET);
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
    }

    private static function buildBoundedDomDocument(\Dom\Element $root, int $maxDepth): \DOMDocument
    {
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->preserveWhiteSpace = true;

        $rootEl = self::createLegacyElement($doc, $root);
        if ($rootEl === null) {
            throw new \InvalidArgumentException('HTML root element could not be constructed.');
        }
        $doc->appendChild($rootEl);

        /** @var list<array{0: \Dom\Element, 1: \DOMElement, 2: int}> $stack */
        $stack = [[$root, $rootEl, 1]];

        while ($stack !== []) {
            [$src, $dst, $depth] = array_pop($stack);

            if ($depth > $maxDepth) {
                throw new \InvalidArgumentException(
                    sprintf('HTML nesting depth exceeds maximum allowed depth of %d.', $maxDepth)
                );
            }

            $childrenToPush = [];
            for ($child = $src->firstChild; $child !== null; $child = $child->nextSibling) {
                if ($child instanceof \Dom\Element) {
                    $nextDepth = $depth + 1;
                    if ($nextDepth > $maxDepth) {
                        throw new \InvalidArgumentException(
                            sprintf('HTML nesting depth exceeds maximum allowed depth of %d.', $maxDepth)
                        );
                    }

                    $el = self::createLegacyElement($doc, $child);
                    if ($el !== null) {
                        $dst->appendChild($el);
                        $childrenToPush[] = [$child, $el, $nextDepth];
                    }
                } elseif ($child instanceof \Dom\Text) {
                    $dst->appendChild($doc->createTextNode($child->data));
                } elseif ($child instanceof \Dom\CharacterData && $child->nodeType === XML_CDATA_SECTION_NODE) {
                    $dst->appendChild($doc->createCDATASection($child->data));
                }
            }

            for ($i = count($childrenToPush) - 1; $i >= 0; $i--) {
                $stack[] = $childrenToPush[$i];
            }
        }

        return $doc;
    }

    private static function createLegacyElement(\DOMDocument $doc, \Dom\Element $src): ?\DOMElement
    {
        try {
            $el = $doc->createElement($src->localName);
        } catch (\DOMException) {
            return null;
        }

        foreach ($src->attributes as $attr) {
            try {
                $el->setAttribute($attr->name, $attr->value);
            } catch (\DOMException) {
                // Skip attributes with names rejected by XML 1.0 (e.g. @click).
            }
        }

        return $el;
    }

    private static function normalizeToUtf8Html(string $html, ?string $encoding = null): string
    {
        $alreadyUtf8 = false;
        if (strncmp($html, "\xFE\xFF", 2) === 0) {
            $converted   = mb_convert_encoding(substr($html, 2), 'UTF-8', 'UTF-16BE');
            $html        = $converted !== false ? $converted : substr($html, 2);
            $alreadyUtf8 = true;
        } elseif (strncmp($html, "\xFF\xFE", 2) === 0) {
            $converted   = mb_convert_encoding(substr($html, 2), 'UTF-8', 'UTF-16LE');
            $html        = $converted !== false ? $converted : substr($html, 2);
            $alreadyUtf8 = true;
        } elseif (strncmp($html, "\xEF\xBB\xBF", 3) === 0) {
            $html        = substr($html, 3);
            $alreadyUtf8 = true;
        }

        if (! $alreadyUtf8 && $encoding !== null && trim($encoding) !== '') {
            $normalizedEncoding = strtoupper(trim($encoding));
            if (! in_array($normalizedEncoding, ['UTF-8', 'UTF8'], true)) {
                $converted = @mb_convert_encoding($html, 'UTF-8', $encoding);
                if ($converted !== false) {
                    $html = $converted;
                }
            }
            $alreadyUtf8 = true;
        }

        // Detect declared encoding only inside actual <meta> elements (never inside
        // data:image/svg+xml;charset=utf-8,... URLs or HTML comments).
        $scanHtml = preg_replace_callback('/<!--.*?-->/s', static fn (array $m): string => str_repeat(' ', strlen($m[0])), $html) ?? $html;

        $charset      = '(?<charset>[a-z0-9\-_]+)';
        $contentType  = 'http-equiv\s*=\s*(["\']?)\s*Content-Type';
        $contentStart = 'content\s*=\s*(["\']?)\s*[\w\/]+\s*;\s*charset\s*=\s*';
        $metaPatterns = [
            "/<meta\\s[^>]*{$contentType}\\s*\\g1\\s*{$contentStart}{$charset}\\s*\\g2[^>]*>/isx",
            "/<meta\\s[^>]*{$contentStart}{$charset}\\s*\\g1\\s*{$contentType}\\s*\\g3[^>]*>/isx",
            "/<meta\\s[^>]*\\bcharset\\s*=\\s*([\"']?)\\s*{$charset}\\s*\\g1[^>]*>/isx",
        ];

        $documentEncoding = null;
        $charsetOffset    = null;
        foreach ($metaPatterns as $pattern) {
            if (preg_match($pattern, $scanHtml, $matches, PREG_OFFSET_CAPTURE) === 1) {
                [$documentEncoding, $charsetOffset] = $matches['charset'];
                break;
            }
        }

        if ($documentEncoding !== null && $charsetOffset !== null) {
            if (! in_array(strtoupper($documentEncoding), ['UTF-8', 'UTF8'], true)) {
                $html = substr($html, 0, $charsetOffset)
                    . 'UTF-8'
                    . substr($html, $charsetOffset + strlen($documentEncoding));

                // Per WHATWG HTML5 encoding sniffing, BOM-less UTF-16/UTF-32 <meta>
                // declarations map to UTF-8 without re-decoding bytes; only convert
                // genuine non-UTF-8 byte streams when caller encoding wasn't already UTF-8.
                $isBomlessMultiByte = preg_match('/^UTF-(?:16|32)(?:BE|LE)?$/i', $documentEncoding) === 1;
                if (! $alreadyUtf8 && ! $isBomlessMultiByte && ! mb_check_encoding($html, 'UTF-8')) {
                    $converted = @mb_convert_encoding($html, 'UTF-8', $documentEncoding);
                    if ($converted !== false) {
                        $html = $converted;
                    }
                }
            }
        } else {
            $metaTag = '<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">';
            if (preg_match('/<head\b[^>]*>/i', $html, $headMatch, PREG_OFFSET_CAPTURE) === 1) {
                $insertPos = $headMatch[0][1] + strlen($headMatch[0][0]);
                $html      = substr($html, 0, $insertPos) . $metaTag . substr($html, $insertPos);
            } else {
                $html = $metaTag . $html;
            }
        }

        return $html;
    }
}
