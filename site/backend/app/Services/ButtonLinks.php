<?php
/**
 * The "Want secret offers? Join our community" button on the home and product pages. The owner sets its link in
 * Admin > Online Store > Facts & numbers > Community link (owner, 5 Dec 2026). Empty = the link the page already has.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;

final class ButtonLinks
{
    private const KEY = 'store.button_links';
    /** The link written in the pages (store/index.html and store/product.html). */
    public const PAGE = [
        'community' => 'https://chat.whatsapp.com/IMrksR6vDCjLroOR5K26p9',
    ];
    /** Used until the owner saves something else. */
    public const DEFAULT = [
        'community' => 'https://chat.whatsapp.com/DBuMJfRePDZAkRx73HM7VG',
    ];

    /** @return array{community:string} what is shown in the admin (saved, else the defaults) */
    public static function get(): array
    {
        $raw = json_decode(Orders::get(self::KEY, ''), true);
        $out = self::DEFAULT;
        if (is_array($raw)) {
            foreach (array_keys($out) as $k) {
                if (isset($raw[$k]) && is_string($raw[$k])) {
                    $out[$k] = $raw[$k];
                }
            }
        }
        return $out;
    }

    public static function save(array $in): array
    {
        $out = [];
        foreach (array_keys(self::PAGE) as $k) {
            $v = trim((string) ($in[$k] ?? ''));
            if ($v !== '' && (!preg_match('#^https://[^\s"\'<>]+$#i', $v) || strlen($v) > 600)) {
                throw new ApiException('Use a full link that starts with https:// (no spaces).', 422);
            }
            $out[$k] = $v;
        }
        Orders::set(self::KEY, json_encode($out));
        \App\Core\Cache::flush('pages');
        Varnish::purge();
        return self::get();
    }

    /** Puts the chosen links into a store page about to be sent. */
    public static function apply(string $html): string
    {
        try {
            $links = self::get();
        } catch (\Throwable) {
            return $html;
        }
        foreach (self::PAGE as $k => $old) {
            if ($links[$k] !== '') {
                $html = str_replace($old, htmlspecialchars($links[$k], ENT_QUOTES), $html);
            }
        }
        return $html;
    }
}
