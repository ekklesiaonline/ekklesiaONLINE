<?php

namespace MemberPortal\Controllers;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;

class PublicSitemap extends Controller
{
    protected $helpers = ['url'];

    private const PUBLIC_PATHS = [
        '',
        'login',
        'register',
        'privacy-policy',
        'terms-of-service',
    ];

    public function index(): ResponseInterface
    {
        return $this->response
            ->setStatusCode(200)
            ->setHeader('Content-Type', 'application/xml; charset=UTF-8')
            ->setBody($this->buildXml());
    }

    private function buildXml(): string
    {
        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
        ];

        foreach (self::PUBLIC_PATHS as $path) {
            $lines[] = '  <url>';
            $lines[] = '    <loc>' . $this->escapeXml($this->canonicalUrl($path)) . '</loc>';
            $lines[] = '  </url>';
        }

        $lines[] = '</urlset>';

        return implode("\n", $lines) . "\n";
    }

    private function canonicalUrl(string $path): string
    {
        if ($path === '') {
            return rtrim((string) base_url(), '/') . '/';
        }

        return (string) base_url($path);
    }

    private function escapeXml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
