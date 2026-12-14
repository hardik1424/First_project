<?php
/** Discounts > Coupons: make, change, switch on/off and delete coupon codes (owner, or a team member the owner gave Offers & bundles). */

declare(strict_types=1);

namespace App\Api;

use App\Core\Database;
use App\Services\Coupons;

final class CouponsApi
{
    public function list(array $in): array
    {
        return ['items' => Coupons::all()];
    }

    /** The collections to choose from. */
    public function choices(array $in): array
    {
        $rows = Database::all('SELECT id, title FROM collections ORDER BY title LIMIT 500');
        return ['collections' => array_map(static fn($r) => ['id' => (int) $r['id'], 'title' => (string) $r['title']], $rows)];
    }

    /** Products by name, and the names of products already chosen (ids). */
    public function products(array $in): array
    {
        $ids = array_values(array_filter(array_map('intval', (array) ($in['ids'] ?? []))));
        if ($ids) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $rows = Database::all("SELECT id, title FROM products WHERE id IN ($ph) LIMIT 100", $ids);
        } else {
            $q = trim((string) ($in['q'] ?? ''));
            if (mb_strlen($q) < 2) {
                return ['products' => []];
            }
            $rows = Database::all('SELECT id, title FROM products WHERE title LIKE ? ORDER BY title LIMIT 20', ['%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%']);
        }
        return ['products' => array_map(static fn($r) => ['id' => (int) $r['id'], 'title' => (string) $r['title']], $rows)];
    }

    public function save(array $in): array
    {
        $c = Coupons::save($in);
        app_log('coupon saved: ' . $c['code']);
        return ['coupon' => $c];
    }

    public function toggle(array $in): array
    {
        Coupons::setActive((int) ($in['id'] ?? 0), !empty($in['on']));
        return ['ok' => true];
    }

    public function delete(array $in): array
    {
        Coupons::delete((int) ($in['id'] ?? 0));
        return ['deleted' => true];
    }
}
