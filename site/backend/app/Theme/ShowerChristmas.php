<?php
/**
 * Christmas look for the Shower Gel shop page (/pages/originals and /collections/tm-shower-gel_new): cream and blush sections, Christmas red highlights,
 * gold buttons, a green marquee and footer, and gently falling snow (css/xmas-shower.css, js/xmas-shower.js).
 * MODE 'demo': only on the sales team phones (html.tm-staff) or when the link has ?xmas=1. 'all': everyone. 'off': nothing is added.
 */

declare(strict_types=1);

namespace App\Theme;

final class ShowerChristmas
{
    public const MODE = 'all';
    private const V = '20261406';
    /** The Shower Gel shop page and the Shower Gel collection. */
    private const PAGES = ['/pages/originals', '/collections/tm-shower-gel_new'];

    public static function inject(string $html, string $path): string
    {
        $shower = in_array(rtrim($path, '/'), self::PAGES, true)
            || (str_starts_with($path, '/products/') && str_contains($html, 'orig-pdp__'));   // every Shower Gel product page
        if (self::MODE === 'off' || !$shower) {
            return $html;
        }
        $p = strripos($html, '</head>');
        if ($p === false) {
            return $html;
        }
        return substr($html, 0, $p)
            . '<link rel="stylesheet" href="/store/css/xmas-shower.css?v=' . self::V . '">'
            . '<script src="/store/js/xmas-shower.js?v=' . self::V . '" data-mode="' . self::MODE . '" defer></script>'
            . substr($html, $p);
    }
}
