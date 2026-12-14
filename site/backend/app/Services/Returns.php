<?php
/**
 * Returns (reverse pickup): the customer asks to send a delivered order back, the owner approves, Shiprocket's courier comes to the
 * customer's door and brings the parcel to our warehouse.
 *
 *   1. Customer (My account > an order > "Return / replace"): picks the items and a reason  -> status "requested"
 *   2. Admin > Orders > Returns: Approve (or Reject with a reason the customer sees)
 *   3. Approve makes the return order in Shiprocket, gets a courier + AWB and asks for the pickup -> "booked"
 *      (each step is saved, so if one fails the error is shown and "Try again" goes on from there)
 *   4. Tracking comes from Shiprocket (webhook, and a check every 30 minutes): "in_transit", then "received" (at our warehouse)
 *   5. Admin checks the parcel and presses Done (after refunding / sending a replacement by hand)  -> "completed"
 *
 * Switched OFF until the owner turns it on (Admin > Orders > Returns). The refund itself is NOT automatic (phase 1).
 * Money: Shiprocket charges the pickup to the wallet like any shipment. Nothing is charged before the owner presses Approve.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class Returns
{
    private const SCHEMA = '3';
    private const POLL_SECONDS = 1800;
    public const REASONS = [
        'wrong_item' => 'I got the wrong perfume',
        'damaged' => 'The bottle was damaged or broken',
        'leaking' => 'The bottle is leaking',
        'not_as_described' => 'The smell is not what I expected',
        'other' => 'Another reason',
    ];
    /** forward only (a later status never goes back to an earlier one) */
    /** Why a WHOLE order may come back / what a product exchange can be for. */
    public const RETURN_REASONS = ['wrong_item', 'damaged', 'leaking', 'other'];
    private const RANK = ['requested' => 0, 'approved' => 1, 'booked' => 2, 'in_transit' => 3, 'received' => 4, 'completed' => 5];
    private const OPEN = ['requested', 'approved', 'booked', 'in_transit', 'received'];
    private const LABEL = [
        'requested' => 'Waiting for approval', 'approved' => 'Approved, pickup not booked yet', 'booked' => 'Pickup booked',
        'in_transit' => 'On the way back', 'received' => 'Received at our warehouse', 'completed' => 'Done',
        'rejected' => 'Not approved', 'cancelled' => 'Cancelled',
    ];
    private const CUSTOMER_TEXT = [
        'requested' => 'We got your request. We will check it and reply within 24 hours.',
        'approved' => 'Approved. We are booking the pickup now.',
        'booked' => 'Pickup is booked. Please keep the parcel packed with the bill; the courier will call you.',
        'in_transit' => 'The courier has picked up your parcel. It is on the way back to us.',
        'received' => 'We received your parcel and are checking it. We will update you soon.',
        'completed' => 'Your return is complete.',
        'rejected' => 'We could not approve this request.',
        'cancelled' => 'This request was cancelled.',
    ];

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        Orders::ensure();
        if (Orders::get('returns.schema', '') !== self::SCHEMA) {
            Database::execute("CREATE TABLE IF NOT EXISTS return_requests (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                order_id BIGINT UNSIGNED NOT NULL,
                order_number VARCHAR(30) NOT NULL,
                phone VARCHAR(20) NULL,
                customer_name VARCHAR(255) NULL,
                reason VARCHAR(30) NOT NULL,
                note VARCHAR(600) NULL,
                video VARCHAR(255) NULL,
                items_json TEXT NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'requested',
                reply VARCHAR(500) NULL,
                admin_note VARCHAR(500) NULL,
                decided_by VARCHAR(100) NULL,
                decided_at DATETIME NULL,
                sr_order_id BIGINT UNSIGNED NULL,
                shipment_id BIGINT UNSIGNED NULL,
                awb VARCHAR(60) NULL,
                courier_name VARCHAR(150) NULL,
                pickup_at VARCHAR(40) NULL,
                sr_status VARCHAR(80) NULL,
                track_url VARCHAR(500) NULL,
                error VARCHAR(1000) NULL,
                tracked_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_rr_order (order_id),
                KEY idx_rr_status (status, updated_at),
                KEY idx_rr_phone (phone),
                KEY idx_rr_awb (awb)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            foreach (['video' => 'VARCHAR(255) NULL AFTER note', 'photo' => 'VARCHAR(255) NULL AFTER video', 'kind' => "VARCHAR(10) NOT NULL DEFAULT 'return' AFTER order_number",
                'want' => 'VARCHAR(300) NULL AFTER note', 'address_json' => 'TEXT NULL AFTER items_json'] as $col => $def) {
                if (!Database::value("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'return_requests' AND COLUMN_NAME = ?", [$col])) {
                    Database::execute('ALTER TABLE return_requests ADD COLUMN ' . $col . ' ' . $def);
                }
            }
            Orders::set('returns.schema', self::SCHEMA);
        }
        self::$ready = true;
    }

    // ------------------------------------------------------------------ settings

    public static function on(): bool
    {
        return Orders::get('returns.on', '0') === '1';
    }

    public static function days(): int
    {
        return max(1, min(365, (int) Orders::get('returns.days', '30')));
    }

    public static function settings(): array
    {
        return ['on' => self::on(), 'days' => self::days(), 'reasons' => self::REASONS];
    }

    public static function saveSettings(array $in): array
    {
        if (array_key_exists('on', $in)) {
            Orders::set('returns.on', filter_var($in['on'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0');
        }
        if (array_key_exists('days', $in)) {
            $d = (int) $in['days'];
            if ($d < 1 || $d > 365) {
                throw new ApiException('Return days must be between 1 and 365.', 422);
            }
            Orders::set('returns.days', (string) $d);
        }
        return self::settings();
    }

    // ------------------------------------------------------------------ the customer

    /** When the parcel was delivered (the Shiprocket / staff "delivered" note; else the order's last change). */
    public static function deliveredAt(array $o): string
    {
        $at = Database::value("SELECT MAX(created_at) FROM order_events WHERE order_id = ? AND detail LIKE '%Delivered%'", [(int) $o['id']]);
        return (string) ($at ?: ($o['updated_at'] ?? $o['placed_at']));
    }

    /** Items of the order that can still be sent back: [order_item_id => [title, variant, left, price]] */
    public static function itemsLeft(int $orderId): array
    {
        self::ensure();
        $used = [];
        foreach (Database::all("SELECT items_json FROM return_requests WHERE order_id = ? AND status NOT IN ('rejected','cancelled')", [$orderId]) as $r) {
            foreach ((array) json_decode((string) $r['items_json'], true) as $i) {
                $used[(int) ($i['id'] ?? 0)] = ($used[(int) ($i['id'] ?? 0)] ?? 0) + (int) ($i['qty'] ?? 0);
            }
        }
        $out = [];
        foreach (Database::all('SELECT id, title, variant_title, quantity, price FROM order_items WHERE order_id = ? ORDER BY id', [$orderId]) as $i) {
            $left = (int) $i['quantity'] - ($used[(int) $i['id']] ?? 0);
            if ($left > 0 && (float) $i['price'] > 0) {          // a free gift is not sent back on its own
                $out[(int) $i['id']] = ['id' => (int) $i['id'], 'title' => self::clean((string) $i['title']), 'variant' => (string) $i['variant_title'], 'left' => $left, 'price' => round((float) $i['price'], 2)];
            }
        }
        return $out;
    }

    private static function clean(string $t): string
    {
        return trim((string) preg_replace('/\s*\|\s*TMPerfumehouse\s*$/i', '', $t));
    }

    /** Can this order be returned now? [can, why, days_left] (why is for the customer; '' when the page should show nothing). */
    public static function eligibility(array $o): array
    {
        self::ensure();
        if (!self::on()) {
            return ['can' => false, 'why' => '', 'days_left' => 0];
        }
        if ((string) $o['fulfillment_status'] !== 'delivered') {
            return ['can' => false, 'why' => '', 'days_left' => 0];          // not delivered yet: no button
        }
        $days = self::days();
        $since = (time() - (strtotime(self::deliveredAt($o)) ?: time())) / 86400;
        $left = (int) ceil($days - $since);
        if ($left <= 0) {
            return ['can' => false, 'why' => 'The ' . $days . '-day return time for this order is over.', 'days_left' => 0];
        }
        if ((int) Database::value("SELECT COUNT(*) FROM return_requests WHERE order_id = ? AND status NOT IN ('rejected','cancelled')", [(int) $o['id']]) > 0) {   // one request per order
            return ['can' => false, 'why' => '', 'days_left' => $left];       // the open request is shown instead
        }
        if (!self::itemsLeft((int) $o['id'])) {
            return ['can' => false, 'why' => '', 'days_left' => $left];
        }
        return ['can' => true, 'why' => '', 'days_left' => $left];
    }

    /** What the customer's order card needs: the button state, the items to choose from, and the latest request. */
    public static function forCustomerOrder(array $o): array
    {
        self::ensure();
        $e = self::eligibility($o);
        $req = Database::one('SELECT * FROM return_requests WHERE order_id = ? ORDER BY id DESC LIMIT 1', [(int) $o['id']]);
        return [
            'can' => $e['can'], 'why' => $e['why'], 'days_left' => $e['days_left'],
            'items' => $e['can'] ? array_values(self::itemsLeft((int) $o['id'])) : [],
            'ship' => $e['can'] ? ['name' => (string) $o['ship_name'], 'phone' => Orders::phone10((string) $o['phone']), 'line1' => trim((string) $o['ship_address1'] . ' ' . (string) $o['ship_address2']),
                'city' => (string) $o['ship_city'], 'state' => (string) $o['ship_state'], 'pin' => trim((string) $o['ship_pincode'])] : null,
            'reasons' => ['return' => array_map(static fn($k) => ['key' => $k, 'text' => self::REASONS[$k]], self::RETURN_REASONS),
                'exchange' => array_map(static fn($k, $t) => ['key' => $k, 'text' => $t], array_keys(self::REASONS), array_values(self::REASONS))],
            'request' => $req ? self::customerCard($req) : null,
        ];
    }

    public static function customerCard(array $r): array
    {
        $st = (string) $r['status'];
        return [
            'id' => (int) $r['id'], 'kind' => (string) ($r['kind'] ?? 'return'), 'want' => (string) ($r['want'] ?? ''), 'status' => $st, 'label' => self::LABEL[$st] ?? $st, 'text' => self::CUSTOMER_TEXT[$st] ?? '',
            'reply' => (string) $r['reply'], 'reason' => self::REASONS[$r['reason']] ?? (string) $r['reason'],
            'items' => array_map(static fn($i) => ['title' => (string) ($i['title'] ?? ''), 'variant' => (string) ($i['variant'] ?? ''), 'qty' => (int) ($i['qty'] ?? 0)], (array) json_decode((string) $r['items_json'], true)),
            'courier' => (string) $r['courier_name'], 'awb' => (string) $r['awb'], 'pickup_at' => (string) $r['pickup_at'],
            'track_url' => $r['awb'] ? 'https://shiprocket.co/tracking/' . rawurlencode((string) $r['awb']) : '',
            'created' => (string) $r['created_at'], 'can_cancel' => $st === 'requested',
        ];
    }

    /** The unboxing video the customer sent (field "file"): kept under uploads/returns/ with a random name. Returns the public path. */
    private static function saveVideo(array $f): string
    {
        $err = (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new ApiException('This video is too big. Please send a video up to 50 MB (a shorter video is fine).', 413);
        }
        $tmp = (string) ($f['tmp_name'] ?? '');
        if ($err !== UPLOAD_ERR_OK || !(is_uploaded_file($tmp) || (PHP_SAPI === 'cli' && is_file($tmp)))) {   // (command line = the automatic tests)
            throw new ApiException('The video could not be received. Please try again.', 422);
        }
        if ((int) $f['size'] > 50 * 1024 * 1024) {
            throw new ApiException('This video is too big. Please send a video up to 50 MB (a shorter video is fine).', 413);
        }
        $ext = strtolower(pathinfo((string) ($f['name'] ?? ''), PATHINFO_EXTENSION));
        if (!in_array($ext, ['mp4', 'mov', 'webm'], true)) {
            throw new ApiException('Please send a video file (MP4, MOV or WEBM).', 422);
        }
        $raw = (string) file_get_contents((string) $f['tmp_name']);
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer(substr($raw, 0, 4096));
        if (!str_starts_with($mime, 'video/') && $mime !== 'application/octet-stream') {
            throw new ApiException('This file is not a video. Please send the video of opening the parcel.', 422);
        }
        $store = new \App\Services\ImageStore();
        $path = $store->saveRaw($raw, 'returns', 'ret-' . bin2hex(random_bytes(16)), $ext);
        if ($path === null) {
            app_log('returns video: ' . $store->lastError);
            throw new ApiException('The video could not be saved. Please try again.', 500);
        }
        return $path;
    }

    /** The pickup address the customer confirmed (or the order address). */
    public static function addressText(array $r): string
    {
        $a = json_decode((string) ($r['address_json'] ?? ''), true);
        return is_array($a) ? trim(implode(', ', array_filter([(string) $a['name'], (string) $a['line1'], (string) $a['city'], (string) $a['state'], (string) $a['pin'], 'Phone ' . (string) $a['phone']]))) : '';
    }

    /** The pickup address from the form: name, phone, line1, city, state, pin. Null = not sent (the order address is used). */
    public static function cleanAddress(mixed $a): ?array
    {
        if (!is_array($a) || !$a) {
            return null;
        }
        $t = static fn(string $k, int $n): string => mb_substr(trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', (string) ($a[$k] ?? ''))), 0, $n);
        $o = ['name' => $t('name', 100), 'phone' => Orders::phone10($t('phone', 20)), 'line1' => $t('line1', 200), 'city' => $t('city', 80), 'state' => $t('state', 80), 'pin' => $t('pin', 10)];
        if ($o['name'] === '' || mb_strlen($o['line1']) < 5 || $o['city'] === '' || $o['state'] === '' || !preg_match('/^\d{6}$/', $o['pin']) || !preg_match('/^\d{10}$/', $o['phone'])) {
            throw new ApiException('Please check the pickup address: name, 10 digit phone, address, city, state and 6 digit pincode.', 422);
        }
        return $o;
    }

    /** The photo of the parcel / product (field "photo"): a real image up to 10 MB. Returns the public path. */
    private static function savePhoto(array $f): string
    {
        $err = (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE);
        $tmp = (string) ($f['tmp_name'] ?? '');
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || (int) ($f['size'] ?? 0) > 10 * 1024 * 1024) {
            throw new ApiException('This photo is too big. Please send a photo up to 10 MB.', 413);
        }
        if ($err !== UPLOAD_ERR_OK || !(is_uploaded_file($tmp) || (PHP_SAPI === 'cli' && is_file($tmp)))) {
            throw new ApiException('The photo could not be received. Please try again.', 422);
        }
        $raw = (string) file_get_contents($tmp);
        $info = @getimagesizefromstring($raw);
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][is_array($info) ? (string) ($info['mime'] ?? '') : ''] ?? '';
        if ($ext === '') {
            throw new ApiException('Please send a photo (JPG, PNG or WEBP).', 422);
        }
        $store = new \App\Services\ImageStore();
        $path = $store->saveRaw($raw, 'returns', 'retp-' . bin2hex(random_bytes(16)), $ext);
        if ($path === null) {
            app_log('returns photo: ' . $store->lastError);
            throw new ApiException('The photo could not be saved. Please try again.', 500);
        }
        return $path;
    }

    /** The logged-in customer sends a request. $in: order (number), reason, note, items [{id, qty}]. */
    public static function create(array $me, array $in): array
    {
        self::ensure();
        if (!self::on()) {
            throw new ApiException('Returns are not open right now. Please message us on WhatsApp.', 409);
        }
        $num = trim((string) ($in['order'] ?? ''));
        $o = Database::one("SELECT * FROM orders WHERE is_draft = 0 AND order_number = ? AND (customer_id = ? OR RIGHT(REPLACE(REPLACE(phone, ' ', ''), '+', ''), 10) = ?) LIMIT 1", [$num, (int) $me['id'], (string) $me['phone']]);
        if (!$o) {
            throw new ApiException('Order not found.', 404);
        }
        if ((int) Database::value('SELECT COUNT(*) FROM return_requests WHERE phone = ? AND created_at > (NOW() - INTERVAL 1 DAY)', [(string) $me['phone']]) >= 5) {
            throw new ApiException('Too many requests today. Please try again tomorrow or message us on WhatsApp.', 429);
        }
        $e = self::eligibility($o);
        if (!$e['can']) {
            throw new ApiException($e['why'] !== '' ? $e['why'] : 'This order cannot be returned right now.', 409);
        }
        $kind = (string) ($in['kind'] ?? 'return') === 'exchange' ? 'exchange' : 'return';
        $reason = (string) ($in['reason'] ?? '');
        if (!isset(self::REASONS[$reason]) || ($kind === 'return' && !in_array($reason, self::RETURN_REASONS, true))) {
            throw new ApiException('Please choose a reason.', 422);
        }
        $note = trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', (string) ($in['note'] ?? '')));
        if (mb_strlen($note) > 500) {
            throw new ApiException('Please keep the note under 500 characters.', 422);
        }
        if ($reason === 'other' && $note === '') {
            throw new ApiException('Please write a few words about the reason.', 422);
        }
        $want = mb_substr(trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', (string) ($in['want'] ?? ''))), 0, 300);
        if ($kind === 'exchange' && $want === '') {
            throw new ApiException('Please write which perfume or size you want instead.', 422);
        }
        $addr = self::cleanAddress($in['addr'] ?? null);
        $f = $in['video_file'] ?? null;
        if (!is_array($f) || (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw new ApiException('Please add the video of opening the parcel. It is compulsory.', 422);
        }
        $ph = $in['photo_file'] ?? null;
        if (!is_array($ph) || (int) ($ph['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw new ApiException('Please add a clear photo of the product. It is compulsory.', 422);
        }
        $left = self::itemsLeft((int) $o['id']);
        $take = [];
        if ($kind === 'return') {                                   // a return is always the WHOLE order
            foreach ($left as $id => $i) {
                $take[$id] = ['id' => $id, 'title' => $i['title'], 'variant' => $i['variant'], 'qty' => $i['left'], 'price' => $i['price']];
            }
        } else {                                                     // an exchange is chosen product by product (1 or 2)
            foreach ((array) ($in['items'] ?? []) as $x) {
                $id = (int) ($x['id'] ?? 0);
                $q = (int) ($x['qty'] ?? 0);
                if ($q <= 0) {
                    continue;
                }
                if (!isset($left[$id]) || $q > $left[$id]['left']) {
                    throw new ApiException('Please check the items and quantities you chose.', 422);
                }
                $take[$id] = ['id' => $id, 'title' => $left[$id]['title'], 'variant' => $left[$id]['variant'], 'qty' => $q, 'price' => $left[$id]['price']];
            }
            if (count($take) > 2) {
                throw new ApiException('You can exchange up to 2 products in one request.', 422);
            }
        }
        if (!$take) {
            throw new ApiException($kind === 'return' ? 'Nothing left to send back on this order.' : 'Please choose the product you want to exchange.', 422);
        }
        $video = self::saveVideo($f);
        $photo = self::savePhoto($ph);
        $id = Database::insert('return_requests', [
            'order_id' => (int) $o['id'], 'order_number' => (string) $o['order_number'], 'kind' => $kind, 'phone' => (string) $me['phone'], 'video' => $video, 'photo' => $photo,
            'customer_name' => mb_substr((string) $o['ship_name'], 0, 255), 'reason' => $reason, 'note' => $note === '' ? null : $note, 'want' => $want === '' ? null : $want,
            'items_json' => json_encode(array_values($take), JSON_UNESCAPED_UNICODE), 'address_json' => $addr ? json_encode($addr, JSON_UNESCAPED_UNICODE) : null, 'status' => 'requested',
        ]);
        Orders::event((int) $o['id'], 'return', 'Customer asked to ' . $kind . ': ' . implode(', ', array_map(static fn($i) => $i['title'] . ' x ' . $i['qty'], $take)) . ' (' . self::REASONS[$reason] . ').', ['name' => 'Customer']);
        return self::customerCard(self::row($id) ?? []);
    }

    /** The customer takes the request back (only before the owner decided). */
    public static function customerCancel(array $me, int $id): array
    {
        self::ensure();
        $r = self::row($id);
        if (!$r || (string) $r['phone'] !== (string) $me['phone']) {
            throw new ApiException('Request not found.', 404);
        }
        if ($r['status'] !== 'requested') {
            throw new ApiException('This request is already being handled. Please message us on WhatsApp to change it.', 409);
        }
        Database::execute("UPDATE return_requests SET status = 'cancelled', reply = 'Cancelled by you.' WHERE id = ? AND status = 'requested'", [$id]);
        Orders::event((int) $r['order_id'], 'return', 'Customer cancelled the return request.', ['name' => 'Customer']);
        return self::customerCard(self::row($id) ?? []);
    }

    // ------------------------------------------------------------------ the owner (Admin > Orders > Returns)

    public static function row(int $id): ?array
    {
        self::ensure();
        return Database::one('SELECT * FROM return_requests WHERE id = ?', [$id]);
    }

    private static function need(int $id): array
    {
        $r = self::row($id);
        if (!$r) {
            throw new ApiException('Return request not found.', 404);
        }
        return $r;
    }

    public static function adminCard(array $r): array
    {
        $o = Database::one('SELECT id, order_number, total, payment_method, payment_status, ship_name, ship_address1, ship_city, ship_state, ship_pincode, courier, awb FROM orders WHERE id = ?', [(int) $r['order_id']]) ?? [];
        $c = self::customerCard($r);
        return $c + [
            'order_id' => (int) $r['order_id'], 'order_number' => (string) $r['order_number'], 'phone' => (string) $r['phone'], 'name' => (string) $r['customer_name'],
            'video' => (string) ($r['video'] ?? ''), 'photo' => (string) ($r['photo'] ?? ''), 'pickup_address' => self::addressText($r), 'reason_key' => (string) $r['reason'], 'note' => (string) $r['note'], 'admin_note' => (string) $r['admin_note'], 'error' => (string) $r['error'],
            'sr_status' => (string) $r['sr_status'], 'decided_by' => (string) $r['decided_by'], 'decided_at' => (string) $r['decided_at'],
            'order_total' => round((float) ($o['total'] ?? 0), 2), 'order_pay' => (string) ($o['payment_method'] ?? '') . ' / ' . (string) ($o['payment_status'] ?? ''),
            'address' => trim(implode(', ', array_filter([(string) ($o['ship_address1'] ?? ''), (string) ($o['ship_city'] ?? ''), (string) ($o['ship_state'] ?? ''), (string) ($o['ship_pincode'] ?? '')]))),
            'updated' => (string) $r['updated_at'],
        ];
    }

    /** The list for the admin page: newest first, optional status filter ('open' = everything still being handled). */
    public static function all(string $status = ''): array
    {
        self::ensure();
        $where = '1=1';
        $args = [];
        if ($status === 'open') {
            $where = "status IN ('requested','approved','booked','in_transit','received')";
        } elseif (isset(self::LABEL[$status])) {
            $where = 'status = ?';
            $args[] = $status;
        }
        $rows = Database::all("SELECT * FROM return_requests WHERE $where ORDER BY (status = 'requested') DESC, id DESC LIMIT 300", $args);
        $counts = ['open' => 0, 'requested' => 0, 'all' => 0];
        foreach (Database::all('SELECT status, COUNT(*) n FROM return_requests GROUP BY status') as $c) {
            $counts['all'] += (int) $c['n'];
            $counts[(string) $c['status']] = (int) $c['n'];
            if (in_array($c['status'], self::OPEN, true)) {
                $counts['open'] += (int) $c['n'];
            }
        }
        return ['items' => array_map([self::class, 'adminCard'], $rows), 'counts' => $counts, 'settings' => self::settings(), 'labels' => self::LABEL];
    }

    /** Approve: then book the pickup in Shiprocket. If booking fails the request stays "approved" with the error. */
    public static function approve(int $id, array $by, string $reply = ''): array
    {
        $r = self::need($id);
        if (!in_array($r['status'], ['requested', 'approved'], true)) {
            throw new ApiException('This request is already ' . strtolower(self::LABEL[$r['status']] ?? $r['status']) . '.', 409);
        }
        $reply = mb_substr(trim($reply), 0, 500);
        Database::execute("UPDATE return_requests SET status = 'approved', reply = ?, decided_by = ?, decided_at = NOW(), error = NULL WHERE id = ? AND status IN ('requested','approved')",
            [$reply === '' ? null : $reply, mb_substr((string) ($by['name'] ?? ''), 0, 100), $id]);
        Orders::event((int) $r['order_id'], 'return', 'Return request approved.', $by);
        return self::book($id, $by);
    }

    public static function reject(int $id, string $reason, array $by): array
    {
        $r = self::need($id);
        if ($r['status'] !== 'requested') {
            throw new ApiException('Only a request that is waiting can be rejected.', 409);
        }
        $reason = mb_substr(trim($reason), 0, 500);
        if ($reason === '') {
            throw new ApiException('Write the reason: the customer will see it.', 422);
        }
        Database::execute("UPDATE return_requests SET status = 'rejected', reply = ?, decided_by = ?, decided_at = NOW() WHERE id = ?", [$reason, mb_substr((string) ($by['name'] ?? ''), 0, 100), $id]);
        Orders::event((int) $r['order_id'], 'return', 'Return request rejected: ' . $reason, $by);
        return self::adminCard(self::need($id));
    }

    /** Return order -> courier + AWB -> pickup in Shiprocket. Every finished step is saved, so "Try again" continues where it stopped. */
    public static function book(int $id, array $by): array
    {
        $r = self::need($id);
        if (!in_array($r['status'], ['approved'], true)) {
            throw new ApiException('Approve the request first.', 409);
        }
        try {
            if (!Shiprocket::connected()) {
                throw new ApiException('Shiprocket is not connected. Open Settings > Integrations > Shiprocket.', 409);
            }
            if (!$r['shipment_id']) {
                $made = Shiprocket::returnCreate(self::shiprocketBody($r));
                Database::execute('UPDATE return_requests SET sr_order_id = ?, shipment_id = ?, sr_status = ? WHERE id = ?', [$made['sr_order_id'], $made['shipment_id'], 'RETURN ORDER CREATED', $id]);
                $r = self::need($id);
            }
            if (!$r['awb']) {
                $a = Shiprocket::returnAwb((int) $r['shipment_id']);
                Database::execute('UPDATE return_requests SET awb = ?, courier_name = ?, sr_status = ? WHERE id = ?', [$a['awb'], mb_substr($a['courier'], 0, 150) ?: null, 'AWB ASSIGNED', $id]);
                Orders::event((int) $r['order_id'], 'return', 'Return courier: ' . trim($a['courier'] . ' ' . $a['awb']) . '.', $by);
                $r = self::need($id);
            }
            $at = Shiprocket::returnPickup((int) $r['shipment_id']);
            Database::execute("UPDATE return_requests SET status = 'booked', pickup_at = ?, sr_status = 'PICKUP SCHEDULED', error = NULL WHERE id = ?", [mb_substr($at, 0, 40) ?: null, $id]);
            Orders::event((int) $r['order_id'], 'return', 'Return pickup booked' . ($at !== '' ? ' for ' . $at : '') . '.', $by);
        } catch (ApiException $e) {
            Database::execute('UPDATE return_requests SET error = ? WHERE id = ?', [mb_substr($e->getMessage(), 0, 1000), $id]);
            Orders::event((int) $r['order_id'], 'return', 'Return pickup not booked: ' . $e->getMessage(), $by);
        }
        return self::adminCard(self::need($id));
    }

    /** What Shiprocket needs: pickup = the customer's address, delivery = our warehouse. */
    private static function shiprocketBody(array $r): array
    {
        $o = Database::one('SELECT * FROM orders WHERE id = ?', [(int) $r['order_id']]);
        if (!$o) {
            throw new ApiException('Order not found.', 404);
        }
        $conf = json_decode((string) ($r['address_json'] ?? ''), true);           // the pickup address the customer confirmed
        if (is_array($conf) && !empty($conf['line1'])) {
            $o['ship_name'] = $conf['name'];
            $o['ship_address1'] = $conf['line1'];
            $o['ship_address2'] = '';
            $o['ship_city'] = $conf['city'];
            $o['ship_state'] = $conf['state'];
            $o['ship_pincode'] = $conf['pin'];
            $o['phone'] = $conf['phone'];
        }
        if (trim((string) $o['ship_address1']) === '' || !preg_match('/^\d{6}$/', trim((string) $o['ship_pincode'])) || trim((string) $o['ship_city']) === '') {
            throw new ApiException('The customer address is not complete (address, city, 6 digit pincode). Correct it on the order, then Try again.', 422);
        }
        $want = [];
        foreach ((array) json_decode((string) $r['items_json'], true) as $i) {
            $want[(int) $i['id']] = (int) $i['qty'];
        }
        $rows = $want ? Database::all('SELECT i.*, v.weight_grams, p.product_type FROM order_items i LEFT JOIN product_variants v ON v.id = i.variant_id LEFT JOIN products p ON p.id = i.product_id WHERE i.order_id = ? AND i.id IN (' . implode(',', array_map('intval', array_keys($want))) . ') ORDER BY i.id', [(int) $o['id']]) : [];
        if (!$rows) {
            throw new ApiException('The items of this request were not found on the order.', 422);
        }
        $s = Shiprocket::settings();
        $lines = [];
        $sub = 0.0;
        $units = 0;
        $grams = 0.0;
        foreach ($rows as $i) {
            $q = $want[(int) $i['id']];
            $price = round((float) $i['price'], 2);
            $sub += $price * $q;
            $units += $q;
            $grams += Shiprocket::gramsFor($i, (float) $s['weight']) * $q;
            $sku = trim((string) $i['sku']);
            $sku = $sku !== '' ? mb_substr($sku, 0, 90) : 'TM-' . ((int) $i['variant_id'] ?: (int) $i['product_id'] ?: (int) $i['id']);
            $lines[] = [
                'name' => mb_substr(self::clean((string) $i['title']) . ($i['variant_title'] ? ' - ' . $i['variant_title'] : ''), 0, 250),
                'sku' => $sku, 'units' => $q, 'selling_price' => $price, 'discount' => 0, 'hsn' => (string) ($i['hsn_code'] ?? ''),
            ];
        }
        $w = Shiprocket::warehouse();
        $name = trim((string) $o['ship_name']) ?: 'Customer';
        $sp = strpos($name, ' ');
        [$a1, $a2] = Shiprocket::address((string) $o['ship_address1'], (string) $o['ship_address2'], $o);
        $box = Shiprocket::boxFor($grams / 1000, $units);
        $email = trim((string) $o['email']) ?: (string) $s['fallback_email'];
        return [
            'order_id' => 'R' . (int) $r['id'] . '-' . (string) $o['order_number'],
            'order_date' => date('Y-m-d'),
            'pickup_customer_name' => mb_substr($sp === false ? $name : substr($name, 0, $sp), 0, 100),
            'pickup_last_name' => mb_substr($sp === false ? '' : trim(substr($name, $sp + 1)), 0, 100),
            'pickup_address' => $a1, 'pickup_address_2' => $a2,
            'pickup_city' => (string) $o['ship_city'], 'pickup_state' => (string) $o['ship_state'],
            'pickup_country' => (string) ($o['ship_country'] ?: 'India'), 'pickup_pincode' => trim((string) $o['ship_pincode']),
            'pickup_email' => $email, 'pickup_phone' => Orders::phone10((string) $o['phone']), 'pickup_isd_code' => '91',
            'shipping_customer_name' => $w['name'], 'shipping_last_name' => '',
            'shipping_address' => $w['address'], 'shipping_address_2' => $w['address_2'],
            'shipping_city' => $w['city'], 'shipping_state' => $w['state'], 'shipping_country' => $w['country'], 'shipping_pincode' => $w['pin'],
            'shipping_email' => $w['email'], 'shipping_phone' => $w['phone'], 'shipping_isd_code' => '91',
            'order_items' => $lines,
            'payment_method' => 'PREPAID',
            'total_discount' => '0', 'sub_total' => round($sub, 2),
            'length' => $box['l'], 'breadth' => $box['b'], 'height' => $box['h'],
            'weight' => round(max(0.05, $grams / 1000), 3),
        ];
    }

    /** Owner checked the parcel and refunded / replaced by hand: close it. $reply is shown to the customer. */
    public static function complete(int $id, string $adminNote, string $reply, array $by): array
    {
        $r = self::need($id);
        if (!in_array($r['status'], ['approved', 'booked', 'in_transit', 'received'], true)) {
            throw new ApiException('This request cannot be closed from here.', 409);
        }
        Database::execute("UPDATE return_requests SET status = 'completed', admin_note = ?, reply = ?, error = NULL WHERE id = ?",
            [mb_substr(trim($adminNote), 0, 500) ?: null, mb_substr(trim($reply), 0, 500) ?: null, $id]);
        Orders::event((int) $r['order_id'], 'return', 'Return completed' . (trim($adminNote) !== '' ? ': ' . trim($adminNote) : '.'), $by);
        return self::adminCard(self::need($id));
    }

    /** Owner moves the request to the next step by hand (the courier tracking may be late or missing). Customer messages follow the new status. */
    public static function setStatus(int $id, string $to, array $by): array
    {
        $r = self::need($id);
        if (!in_array($to, ['booked', 'in_transit', 'received'], true)) {
            throw new ApiException('Choose: Pickup booked, On the way or Received.', 422);
        }
        if (!in_array($r['status'], ['approved', 'booked', 'in_transit', 'received'], true)) {
            throw new ApiException('Approve the request first, or it is already closed.', 409);
        }
        $label = ['booked' => 'Pickup booked', 'in_transit' => 'On the way', 'received' => 'Received'][$to];
        Database::execute('UPDATE return_requests SET status = ?, error = NULL, tracked_at = NOW() WHERE id = ? AND status IN (\'approved\',\'booked\',\'in_transit\',\'received\')', [$to, $id]);
        Orders::event((int) $r['order_id'], 'return', 'Return status set by hand: ' . $label . '.', $by);
        return self::adminCard(self::need($id));
    }

    /** Owner stops it. If the pickup is booked but the courier has not come yet, it is cancelled in Shiprocket too. */
    public static function cancel(int $id, string $reply, array $by): array
    {
        $r = self::need($id);
        if (!in_array($r['status'], ['requested', 'approved', 'booked'], true)) {
            throw new ApiException('It is too late to cancel: the parcel is already on its way.', 409);
        }
        $err = '';
        if ($r['sr_order_id'] && Shiprocket::connected()) {
            try {
                Shiprocket::returnCancel((int) $r['sr_order_id']);
            } catch (ApiException $e) {
                $err = $e->getMessage();
            }
        }
        Database::execute("UPDATE return_requests SET status = 'cancelled', reply = ?, error = ? WHERE id = ?",
            [mb_substr(trim($reply), 0, 500) ?: null, $err !== '' ? mb_substr('Not cancelled in Shiprocket: ' . $err, 0, 1000) : null, $id]);
        Orders::event((int) $r['order_id'], 'return', 'Return request cancelled' . ($err !== '' ? ' (Shiprocket: ' . $err . ')' : '.'), $by);
        return self::adminCard(self::need($id));
    }

    // ------------------------------------------------------------------ tracking

    /** Courier words -> our status (forward only). */
    private static function applyStatus(array $r, string $sr, array $by): void
    {
        $sr = strtoupper(trim($sr));
        if ($sr === '') {
            return;
        }
        $to = null;
        if (str_contains($sr, 'CANCEL')) {
            $to = null;
        } elseif ($sr === 'DELIVERED' || str_contains($sr, 'RETURN RECEIVED')) {
            $to = 'received';
        } elseif (preg_match('/PICKED|TRANSIT|OUT FOR|SHIPPED|REACHED|IN FLIGHT|CUSTODY|DESTINATION/', $sr)) {
            $to = 'in_transit';
        }
        $set = ['sr_status = ?', 'tracked_at = NOW()'];
        $args = [mb_substr($sr, 0, 80)];
        if ($to !== null && (self::RANK[$to] ?? 0) > (self::RANK[(string) $r['status']] ?? 0) && in_array($r['status'], self::OPEN, true)) {
            $set[] = 'status = ?';
            $args[] = $to;
        }
        $args[] = (int) $r['id'];
        Database::execute('UPDATE return_requests SET ' . implode(', ', $set) . ' WHERE id = ?', $args);
        if ((string) $r['sr_status'] !== mb_substr($sr, 0, 80)) {
            Orders::event((int) $r['order_id'], 'return', 'Return parcel: ' . ucwords(strtolower($sr)) . '.', $by);
        }
    }

    /** Admin "Refresh": asks Shiprocket now. */
    public static function refresh(int $id, array $by): array
    {
        $r = self::need($id);
        if (!$r['awb']) {
            throw new ApiException('There is no courier / AWB yet.', 409);
        }
        $t = Shiprocket::returnTrack((string) $r['awb']);
        self::applyStatus($r, (string) $t['status'], $by);
        $card = self::adminCard(self::need($id));
        $card['scans'] = $t['scans'];
        return $card;
    }

    /** Shiprocket's webhook for an AWB / order that is not a normal order: it may be a return. */
    public static function webhook(string $awb, int $srOrderId, string $status, string $courier): void
    {
        self::ensure();
        $r = null;
        if ($awb !== '') {
            $r = Database::one('SELECT * FROM return_requests WHERE awb = ? LIMIT 1', [$awb]);
        }
        if (!$r && $srOrderId > 0) {
            $r = Database::one('SELECT * FROM return_requests WHERE sr_order_id = ? LIMIT 1', [$srOrderId]);
        }
        if ($r) {
            self::applyStatus($r, $status, ['name' => 'Shiprocket']);
        }
    }

    /** Called from the Shiprocket tick: checks a few open returns (not more often than every 30 minutes each). */
    public static function poll(): void
    {
        self::ensure();
        if (!Shiprocket::connected()) {
            return;
        }
        $rows = Database::all("SELECT * FROM return_requests WHERE status IN ('booked','in_transit') AND awb IS NOT NULL AND (tracked_at IS NULL OR tracked_at < (NOW() - INTERVAL " . self::POLL_SECONDS . " SECOND)) ORDER BY tracked_at LIMIT 5");
        foreach ($rows as $r) {
            try {
                $t = Shiprocket::returnTrack((string) $r['awb']);
                self::applyStatus($r, (string) $t['status'], ['name' => 'Shiprocket']);
            } catch (\Throwable $e) {
                Database::execute('UPDATE return_requests SET tracked_at = NOW() WHERE id = ?', [(int) $r['id']]);
            }
        }
    }
}
