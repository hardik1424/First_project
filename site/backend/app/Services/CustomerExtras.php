<?php
/**
 * My account extras, kept by the customer's phone number:
 *   wishlist     perfumes the customer saved with the heart (by product address "handle"), max 100
 *   addresses    saved delivery / pickup addresses, max 10, one of them is the default
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class CustomerExtras
{
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        Database::execute("CREATE TABLE IF NOT EXISTS customer_wishlist (
            phone VARCHAR(20) NOT NULL,
            handle VARCHAR(200) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (phone, handle)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        Database::execute("CREATE TABLE IF NOT EXISTS account_addresses (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            phone VARCHAR(20) NOT NULL,
            label VARCHAR(30) NOT NULL DEFAULT 'Home',
            name VARCHAR(100) NOT NULL,
            contact VARCHAR(10) NOT NULL,
            line1 VARCHAR(200) NOT NULL,
            city VARCHAR(80) NOT NULL,
            state VARCHAR(80) NOT NULL,
            pin VARCHAR(6) NOT NULL,
            is_default TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_aa_phone (phone)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::$ready = true;
    }

    // ------------------------------------------------------------------ wishlist

    /** [{handle, title, url, img, price}] newest first (products that are gone or hidden are left out). */
    public static function wishlist(string $phone): array
    {
        self::ensure();
        $out = [];
        $rows = Database::all("SELECT w.handle, p.title, p.featured_image, (SELECT MIN(v.price) FROM product_variants v WHERE v.product_id = p.id) AS price
            FROM customer_wishlist w JOIN products p ON p.handle = w.handle WHERE w.phone = ? AND p.status = 'active' ORDER BY w.created_at DESC LIMIT 100", [$phone]);
        foreach ($rows as $r) {
            $img = (string) ($r['featured_image'] ?? '');
            $out[] = [
                'handle' => (string) $r['handle'],
                'title' => trim((string) preg_replace('/\s*\|\s*TMPerfumehouse\s*$/i', '', (string) $r['title'])),
                'url' => '/products/' . $r['handle'],
                'img' => str_starts_with($img, '/uploads/') ? '/cdn/img/' . substr($img, 9) . '?width=320' : (preg_match('~^https://~', $img) ? $img : ''),
                'price' => round((float) ($r['price'] ?? 0), 2),
            ];
        }
        return $out;
    }

    /** Heart tapped: adds the product, or takes it off when it is already saved. Returns ['on' => bool]. */
    public static function toggleWish(string $phone, string $handle): array
    {
        self::ensure();
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,198}$/', $handle) || !Database::value("SELECT COUNT(*) FROM products WHERE handle = ? AND status = 'active'", [$handle])) {
            throw new ApiException('This product was not found.', 404);
        }
        if (Database::value('SELECT COUNT(*) FROM customer_wishlist WHERE phone = ? AND handle = ?', [$phone, $handle])) {
            Database::execute('DELETE FROM customer_wishlist WHERE phone = ? AND handle = ?', [$phone, $handle]);
            return ['on' => false];
        }
        if ((int) Database::value('SELECT COUNT(*) FROM customer_wishlist WHERE phone = ?', [$phone]) >= 100) {
            throw new ApiException('Your wishlist is full (100 perfumes). Please remove one first.', 409);
        }
        Database::execute('INSERT IGNORE INTO customer_wishlist (phone, handle) VALUES (?, ?)', [$phone, $handle]);
        return ['on' => true];
    }

    // ------------------------------------------------------------------ saved addresses

    public static function addresses(string $phone): array
    {
        self::ensure();
        return array_map(static fn(array $a): array => [
            'id' => (int) $a['id'], 'label' => (string) $a['label'], 'name' => (string) $a['name'], 'phone' => (string) $a['contact'], 'line1' => (string) $a['line1'],
            'city' => (string) $a['city'], 'state' => (string) $a['state'], 'pin' => (string) $a['pin'], 'is_default' => (bool) $a['is_default'],
        ], Database::all('SELECT * FROM account_addresses WHERE phone = ? ORDER BY is_default DESC, id DESC LIMIT 10', [$phone]));
    }

    /** Add (no id) or change (id) an address. $in: id, label, name, phone, line1, city, state, pin, is_default. */
    public static function saveAddress(string $phone, array $in): array
    {
        self::ensure();
        $a = Returns::cleanAddress($in);
        if ($a === null) {
            throw new ApiException('Please fill the address.', 422);
        }
        $label = mb_substr(trim((string) preg_replace('/[\x00-\x1f\x7f<>]+/u', ' ', (string) ($in['label'] ?? 'Home'))), 0, 30) ?: 'Home';
        $id = (int) ($in['id'] ?? 0);
        $count = (int) Database::value('SELECT COUNT(*) FROM account_addresses WHERE phone = ?', [$phone]);
        $row = ['label' => $label, 'name' => $a['name'], 'contact' => $a['phone'], 'line1' => $a['line1'], 'city' => $a['city'], 'state' => $a['state'], 'pin' => $a['pin']];
        if ($id > 0) {
            if (!Database::value('SELECT COUNT(*) FROM account_addresses WHERE id = ? AND phone = ?', [$id, $phone])) {
                throw new ApiException('Address not found.', 404);
            }
            Database::execute('UPDATE account_addresses SET label = ?, name = ?, contact = ?, line1 = ?, city = ?, state = ?, pin = ? WHERE id = ? AND phone = ?',
                [$row['label'], $row['name'], $row['contact'], $row['line1'], $row['city'], $row['state'], $row['pin'], $id, $phone]);
        } else {
            if ($count >= 10) {
                throw new ApiException('You can save up to 10 addresses. Please remove one first.', 409);
            }
            $id = Database::insert('account_addresses', $row + ['phone' => $phone, 'is_default' => $count === 0 ? 1 : 0]);
        }
        if (filter_var($in['is_default'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            Database::execute('UPDATE account_addresses SET is_default = (id = ?) WHERE phone = ?', [$id, $phone]);
        }
        return self::addresses($phone);
    }

    public static function deleteAddress(string $phone, int $id): array
    {
        self::ensure();
        Database::execute('DELETE FROM account_addresses WHERE id = ? AND phone = ?', [$id, $phone]);
        if (!Database::value('SELECT COUNT(*) FROM account_addresses WHERE phone = ? AND is_default = 1', [$phone])) {
            Database::execute('UPDATE account_addresses SET is_default = 1 WHERE phone = ? ORDER BY id DESC LIMIT 1', [$phone]);
        }
        return self::addresses($phone);
    }
}
