<?php
/**
 * Coupon codes (owner, 8 Dec 2026): ONE set of rules for the website checkout, the cart drawer, Create order and the app / HRMS API
 * (POST /api/v1/coupons/check, /orders/preview, /orders). The codes live in the table `discounts` (the old columns stay as they were);
 * `max_discount`, `per_customer`, `pay_on` and `note` were added, and `applies_to_json` now holds {"collections":[ids],"products":[ids]}.
 *
 * - every amount here is in PAISE; the callers that work in rupees convert
 * - a code is checked again by the server every time; an amount sent by a client is never believed for a code
 * - a use is counted when an order is really placed (coupon_uses: one row per order) and given back when the order is cancelled or deleted
 * - bundle deals / free gifts: a coupon does NOT stack on a bundle price unless the owner switched that on in Discounts > Bundle deals
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class Coupons
{
    private const SCHEMA = '1';
    private static bool $ready = false;

    public static function ensure(): bool
    {
        if (self::$ready) {
            return true;
        }
        // the table changes are made once and remembered, so this is only a quick read afterwards (a table change inside a payment transaction would end it early)
        Orders::ensure();
        if (Orders::get('coupons.schema', '') === self::SCHEMA) {
            self::$ready = true;
            return true;
        }
        if (Database::pdo()->inTransaction()) {        // never change tables in the middle of a payment: the next normal page does it
            return false;
        }
        // plain MySQL has no "ADD COLUMN IF NOT EXISTS": look first (the same way Orders::addColumn does)
        foreach (['max_discount' => 'DECIMAL(10,2) NULL', 'per_customer' => 'INT UNSIGNED NULL', 'pay_on' => "VARCHAR(10) NOT NULL DEFAULT 'both'", 'note' => 'VARCHAR(200) NULL'] as $col => $def) {
            if ((int) Database::value('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', ['discounts', $col]) === 0) {
                Database::execute("ALTER TABLE discounts ADD COLUMN `$col` $def");
            }
        }
        $t = (string) Database::value("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'discounts' AND COLUMN_NAME = 'type'");
        if ($t !== '' && !str_contains($t, "'final'")) {
            Database::execute("ALTER TABLE discounts MODIFY type ENUM('percent','fixed','free_shipping','bxgy','final') NOT NULL DEFAULT 'percent'");
        }
        Database::execute("CREATE TABLE IF NOT EXISTS coupon_uses (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            code VARCHAR(100) NOT NULL,
            order_id BIGINT UNSIGNED NOT NULL,
            phone VARCHAR(20) NULL,
            amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_coupon_order (order_id),
            KEY idx_coupon_phone (code, phone)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        Orders::set('coupons.schema', self::SCHEMA);
        self::$ready = true;
        return true;
    }

    /** @return array{collections:int[],products:int[],bad:bool} what the code is limited to (both empty = the whole order) */
    public static function scope(?string $json): array
    {
        $j = trim((string) $json);
        $out = ['collections' => [], 'products' => [], 'bad' => false];
        if ($j === '' || $j === '[]' || $j === '{}') {
            return $out;
        }
        $a = json_decode($j, true);
        if (!is_array($a) || (!isset($a['collections']) && !isset($a['products']))) {
            $out['bad'] = true;                      // an older, unknown format: not applied at checkout (as before)
            return $out;
        }
        $out['collections'] = array_values(array_unique(array_filter(array_map('intval', (array) ($a['collections'] ?? [])))));
        $out['products'] = array_values(array_unique(array_filter(array_map('intval', (array) ($a['products'] ?? [])))));
        return $out;
    }

    /**
     * Is the code good for this cart, and what does it take off?
     * @param array<int,array{product_id:?int,amount:int}> $lines  amount = what the line costs now (paise)
     * @param array{phone?:string,pay?:string,order_id?:int} $ctx   pay = 'online' | 'cod' | '' (unknown: not checked); phone = 10 digits ('' = not checked)
     * @return array{ok:bool,code:string,amount:int,free_ship:bool,message:string}
     */
    public static function evaluate(string $code, array $lines, array $ctx = []): array
    {
        self::ensure();
        $code = strtoupper(trim($code));
        $no = static fn(string $m): array => ['ok' => false, 'code' => $code, 'amount' => 0, 'free_ship' => false, 'message' => $m];
        $d = Database::one('SELECT * FROM discounts WHERE UPPER(code) = ? LIMIT 1', [$code]);
        if (!$d || (int) $d['is_active'] !== 1) {
            return $no('This code is not valid.');
        }
        $now = time();
        if ($d['starts_at'] && strtotime((string) $d['starts_at']) > $now) {
            return $no('This code is not active yet. It starts on ' . date('j M Y', (int) strtotime((string) $d['starts_at'])) . '.');
        }
        if ($d['ends_at'] && strtotime((string) $d['ends_at']) < $now) {
            return $no('This code has ended.');
        }
        if ($d['max_uses'] !== null && (int) $d['used_count'] >= (int) $d['max_uses']) {
            return $no('This code has been used up.');
        }
        $goods = 0;
        foreach ($lines as $l) {
            $goods += max(0, (int) $l['amount']);
        }
        $min = $d['min_subtotal'] === null ? 0 : (int) round((float) $d['min_subtotal'] * 100);
        if ($goods < $min) {
            return $no('Add ' . Bundles::rupees($min - $goods) . ' more to use this code.');
        }
        $payOn = (string) ($d['pay_on'] ?? 'both');
        $pay = (string) ($ctx['pay'] ?? '');
        if ($pay !== '' && $payOn === 'online' && $pay !== 'online') {
            return $no('This code works only with online payment (not Cash on Delivery).');
        }
        if ($pay !== '' && $payOn === 'cod' && $pay !== 'cod') {
            return $no('This code works only with Cash on Delivery.');
        }
        $phone = (string) ($ctx['phone'] ?? '');
        if ($phone !== '' && $d['per_customer'] !== null) {
            $used = (int) Database::value('SELECT COUNT(*) FROM coupon_uses WHERE code = ? AND phone = ? AND order_id <> ?', [(string) $d['code'], $phone, (int) ($ctx['order_id'] ?? 0)]);
            if ($used >= (int) $d['per_customer']) {
                return $no((int) $d['per_customer'] === 1 ? 'You have already used this code.' : 'You have already used this code ' . (int) $d['per_customer'] . ' times.');
            }
        }
        if ($d['type'] === 'bxgy') {
            return $no('This code cannot be used at checkout yet. Please WhatsApp us.');
        }
        $sc = self::scope((string) ($d['applies_to_json'] ?? ''));
        if ($sc['bad']) {
            return $no('This code cannot be used at checkout yet. Please WhatsApp us.');
        }
        if ($d['type'] === 'free_shipping') {
            return ['ok' => true, 'code' => $code, 'amount' => 0, 'free_ship' => true, 'message' => 'Free shipping applied.'];
        }
        // the part of the cart the code is for
        $eligible = $goods;
        if ($sc['collections'] || $sc['products']) {
            $ids = array_values(array_unique(array_filter(array_map(static fn($l) => (int) ($l['product_id'] ?? 0), $lines))));
            $okIds = array_intersect($ids, $sc['products']);
            if ($sc['collections'] && $ids) {
                $in = implode(',', array_fill(0, count($ids), '?'));
                $cin = implode(',', array_fill(0, count($sc['collections']), '?'));
                foreach (Database::all("SELECT DISTINCT product_id FROM collection_products WHERE product_id IN ($in) AND collection_id IN ($cin)", array_merge($ids, $sc['collections'])) as $r) {
                    $okIds[] = (int) $r['product_id'];
                }
            }
            $eligible = 0;
            foreach ($lines as $l) {
                if (in_array((int) ($l['product_id'] ?? 0), $okIds, true)) {
                    $eligible += max(0, (int) $l['amount']);
                }
            }
            if ($eligible <= 0) {
                return $no('This code works only on selected perfumes. Add one of them to your cart.');
            }
        }
        if ($d['type'] === 'final') {                 // "the perfumes cost exactly this": the whole cart, not a part of it
            $final = (int) round((float) $d['value'] * 100);
            if ($goods <= $final) {
                return $no('Your cart is already ' . Bundles::rupees($final) . ' or less, so this code is not needed.');
            }
            return ['ok' => true, 'code' => $code, 'amount' => $goods - $final, 'free_ship' => false, 'message' => 'Your special price is applied.'];
        }
        if ($d['type'] === 'percent') {
            $amt = (int) round($eligible * (float) $d['value'] / 100);
            if ($d['max_discount'] !== null) {
                $amt = min($amt, (int) round((float) $d['max_discount'] * 100));
            }
        } else {
            $amt = (int) round((float) $d['value'] * 100);
        }
        $amt = max(0, min($eligible, $amt));
        if ($amt <= 0) {
            return $no('This code does not give a discount on these items.');
        }
        return ['ok' => true, 'code' => $code, 'amount' => $amt, 'free_ship' => false, 'message' => 'Coupon applied. You save ' . Bundles::rupees($amt) . '.'];
    }

    // ---------------------------------------------------------------- uses

    /** An order was really placed with this code: count it once (a second call for the same order does nothing). */
    public static function markUsed(int $orderId, string $code, string $phone, float $amountRs): void
    {
        $code = trim($code);
        if ($orderId <= 0 || $code === '') {
            return;
        }
        if (!self::ensure()) {                          // tables not upgraded yet: count the use the old way
            Database::execute('UPDATE discounts SET used_count = used_count + 1 WHERE UPPER(code) = ?', [strtoupper($code)]);
            return;
        }
        $real = (string) Database::value('SELECT code FROM discounts WHERE UPPER(code) = ?', [strtoupper($code)]);
        if ($real === '') {
            return;
        }
        $n = Database::execute('INSERT IGNORE INTO coupon_uses (code, order_id, phone, amount) VALUES (?, ?, ?, ?)', [$real, $orderId, $phone !== '' ? $phone : null, $amountRs]);
        if ($n > 0) {
            Database::execute('UPDATE discounts SET used_count = used_count + 1 WHERE code = ?', [$real]);
        }
    }

    /** The order was cancelled or deleted: the use is given back. */
    public static function giveBack(int $orderId): void
    {
        if (!self::ensure()) {
            return;
        }
        $u = Database::one('SELECT code FROM coupon_uses WHERE order_id = ?', [$orderId]);
        if (!$u) {
            return;
        }
        Database::execute('DELETE FROM coupon_uses WHERE order_id = ?', [$orderId]);
        Database::execute('UPDATE discounts SET used_count = GREATEST(0, used_count - 1) WHERE code = ?', [(string) $u['code']]);
    }

    // ---------------------------------------------------------------- admin

    /** @return array<int,array<string,mixed>> */
    public static function all(): array
    {
        self::ensure();
        $rows = Database::all("SELECT d.*, (SELECT COALESCE(SUM(u.amount),0) FROM coupon_uses u WHERE u.code = d.code) AS saved
            FROM discounts d WHERE d.code NOT REGEXP '^WA[0-9A-F]{8}$' ORDER BY d.id DESC LIMIT 500");
        return array_map([self::class, 'out'], $rows);
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    private static function out(array $r): array
    {
        $sc = self::scope((string) ($r['applies_to_json'] ?? ''));
        return [
            'id' => (int) $r['id'], 'code' => (string) $r['code'], 'type' => (string) $r['type'], 'value' => (float) $r['value'],
            'max_discount' => $r['max_discount'] === null ? null : (float) $r['max_discount'],
            'min_subtotal' => $r['min_subtotal'] === null ? null : (float) $r['min_subtotal'],
            'starts' => $r['starts_at'] === null ? '' : substr((string) $r['starts_at'], 0, 10),
            'ends' => $r['ends_at'] === null ? '' : substr((string) $r['ends_at'], 0, 10),
            'max_uses' => $r['max_uses'] === null ? null : (int) $r['max_uses'], 'per_customer' => $r['per_customer'] === null ? null : (int) $r['per_customer'],
            'pay_on' => (string) ($r['pay_on'] ?? 'both'), 'collections' => $sc['collections'], 'products' => $sc['products'],
            'used' => (int) $r['used_count'], 'saved' => (float) ($r['saved'] ?? 0), 'active' => (int) $r['is_active'] === 1,
            'expired' => $r['ends_at'] !== null && strtotime((string) $r['ends_at']) < time(), 'note' => (string) ($r['note'] ?? ''),
        ];
    }

    /** @param array<string,mixed> $in @return array<string,mixed> */
    public static function save(array $in): array
    {
        self::ensure();
        $id = (int) ($in['id'] ?? 0);
        $old = $id > 0 ? Database::one('SELECT * FROM discounts WHERE id = ?', [$id]) : null;
        if ($id > 0 && !$old) {
            throw new ApiException('Code not found.', 404);
        }
        $code = strtoupper(trim((string) ($in['code'] ?? '')));
        if ($code === '' && !$old) {
            for ($i = 0; $i < 8; $i++) {
                $code = 'TM' . strtoupper(substr(bin2hex(random_bytes(5)), 0, 6));
                if (!self::taken($code, 0)) {
                    break;
                }
            }
        }
        if ($old && $code === '') {
            $code = (string) $old['code'];
        }
        if (!preg_match('/^[A-Z0-9_-]{3,30}$/', $code)) {
            throw new ApiException('The code can have only letters, numbers, - and _ (3 to 30 characters).', 422);
        }
        if (self::taken($code, $id)) {
            throw new ApiException('The code "' . $code . '" already exists. Choose another one.', 409);
        }
        $type = (string) ($in['type'] ?? 'percent');
        if (!in_array($type, ['percent', 'fixed', 'final', 'free_shipping'], true)) {
            throw new ApiException('Choose the type: percentage, fixed amount, final amount or free shipping.', 422);
        }
        $value = round((float) ($in['value'] ?? 0), 2);
        if ($type === 'percent' && ($value <= 0 || $value > 100)) {
            throw new ApiException('A percentage must be between 1 and 100.', 422);
        }
        if (in_array($type, ['fixed', 'final'], true) && ($value <= 0 || $value > 1000000)) {
            throw new ApiException($type === 'final' ? 'Type the final amount the customer will pay (in rupees).' : 'Type the discount amount in rupees.', 422);
        }
        if ($type === 'free_shipping') {
            $value = 0;
        }
        $opt = static function ($v, bool $money = false) {
            $v = trim((string) $v);
            if ($v === '') {
                return null;
            }
            return $money ? round(max(0, (float) $v), 2) : max(0, (int) $v);
        };
        $maxDisc = $type === 'percent' ? $opt($in['max_discount'] ?? '', true) : null;
        $min = $opt($in['min_subtotal'] ?? '', true);
        $uses = $opt($in['max_uses'] ?? '');
        $per = $opt($in['per_customer'] ?? '');
        $uses = $uses === 0 ? null : $uses;
        $per = $per === 0 ? null : $per;
        $payOn = in_array($in['pay_on'] ?? 'both', ['both', 'online', 'cod'], true) ? (string) ($in['pay_on'] ?? 'both') : 'both';
        $date = static function ($v, string $end): ?string {
            $v = trim((string) $v);
            if ($v === '') {
                return null;
            }
            $t = strtotime($v . ($end ? ' 23:59:59' : ' 00:00:00'));
            if ($t === false) {
                throw new ApiException('A date is not valid.', 422);
            }
            return date('Y-m-d H:i:s', $t);
        };
        $starts = $date($in['starts'] ?? '', '');
        $ends = $date($in['ends'] ?? '', 'end');
        if ($starts !== null && $ends !== null && strtotime($ends) < strtotime($starts)) {
            throw new ApiException('The end date is before the start date.', 422);
        }
        $cols = array_values(array_unique(array_filter(array_map('intval', (array) ($in['collections'] ?? [])))));
        $prods = array_values(array_unique(array_filter(array_map('intval', (array) ($in['products'] ?? [])))));
        if ($type === 'free_shipping' || $type === 'final') {
            $cols = $prods = [];                      // these work on the whole order
        }
        $applies = ($cols || $prods) ? json_encode(['collections' => $cols, 'products' => $prods]) : null;
        $note = mb_substr(trim((string) ($in['note'] ?? '')), 0, 200);
        $row = ['code' => $code, 'type' => $type, 'value' => $value, 'max_discount' => $maxDisc, 'min_subtotal' => $min, 'max_uses' => $uses,
            'per_customer' => $per, 'pay_on' => $payOn, 'applies_to_json' => $applies, 'starts_at' => $starts, 'ends_at' => $ends,
            'is_active' => array_key_exists('active', $in) ? (empty($in['active']) ? 0 : 1) : ($old ? (int) $old['is_active'] : 1), 'note' => $note !== '' ? $note : null];
        if ($old) {
            $set = implode(', ', array_map(static fn($k) => "`$k` = ?", array_keys($row)));
            Database::execute("UPDATE discounts SET $set WHERE id = ?", array_merge(array_values($row), [$id]));
        } else {
            $id = Database::insert('discounts', $row);
        }
        $r = Database::one('SELECT d.*, 0 AS saved FROM discounts d WHERE d.id = ?', [$id]);
        return self::out($r ?: []);
    }

    public static function setActive(int $id, bool $on): void
    {
        self::ensure();
        Database::execute('UPDATE discounts SET is_active = ? WHERE id = ?', [$on ? 1 : 0, $id]);
    }

    public static function delete(int $id): void
    {
        self::ensure();
        $code = (string) Database::value('SELECT code FROM discounts WHERE id = ?', [$id]);
        if ($code === '') {
            return;
        }
        Database::execute('DELETE FROM discounts WHERE id = ?', [$id]);   // the order history keeps its own copy of the code text
    }

    private static function taken(string $code, int $exceptId): bool
    {
        return (bool) Database::value('SELECT COUNT(*) FROM discounts WHERE UPPER(code) = ? AND id <> ?', [$code, $exceptId])
            || Bundles::byCode($code) !== null;
    }
}
