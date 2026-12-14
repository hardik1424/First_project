<?php
/**
 * Store credit: a money balance per customer (by mobile number). The owner adds it in Admin > Orders > Store credit
 * (for example after a return). The customer sees the balance and the list in My account.
 * At checkout the customer can use it (Checkout::quote / place / confirm): it is taken off in confirm(), inside the order transaction.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class StoreCredit
{
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        Database::execute("CREATE TABLE IF NOT EXISTS store_credit (
            phone VARCHAR(10) NOT NULL,
            balance DECIMAL(10,2) NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (phone)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        Database::execute("CREATE TABLE IF NOT EXISTS store_credit_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            phone VARCHAR(10) NOT NULL,
            amount DECIMAL(10,2) NOT NULL,
            balance_after DECIMAL(10,2) NOT NULL,
            note VARCHAR(200) NOT NULL,
            by_name VARCHAR(100) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_scl_phone (phone, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::$ready = true;
    }

    public static function phone(string $p): string
    {
        $d = preg_replace('/\D+/', '', $p) ?? '';
        $d = substr($d, -10);
        if (!preg_match('/^[6-9]\d{9}$/', $d)) {
            throw new ApiException('Enter the 10 digit mobile number of the customer.', 422);
        }
        return $d;
    }

    public static function balance(string $phone): float
    {
        self::ensure();
        return round((float) Database::value('SELECT balance FROM store_credit WHERE phone = ?', [$phone]), 2);
    }

    /** What My account shows: the balance and the last entries. */
    public static function forCustomer(string $phone): array
    {
        self::ensure();
        return [
            'balance' => self::balance($phone),
            'history' => array_map(static fn($r) => ['amount' => round((float) $r['amount'], 2), 'note' => (string) $r['note'], 'date' => (string) $r['created_at']],
                Database::all('SELECT amount, note, created_at FROM store_credit_log WHERE phone = ? ORDER BY id DESC LIMIT 20', [$phone])),
        ];
    }

    /** Add (positive) or take away (negative) credit. The balance never goes below 0. */
    public static function adjust(string $phone, float $amount, string $note, string $by): array
    {
        self::ensure();
        $phone = self::phone($phone);
        $amount = round($amount, 2);
        $note = mb_substr(trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $note)), 0, 200);
        if ($amount === 0.0 || abs($amount) > 100000) {
            throw new ApiException('Enter an amount between 1 and 1,00,000 (use a minus sign to take credit away).', 422);
        }
        if ($note === '') {
            throw new ApiException('Write a short reason, the customer will see it (for example "Refund for order TM10010").', 422);
        }
        return Database::transaction(static function () use ($phone, $amount, $note, $by): array {
            Database::execute('INSERT IGNORE INTO store_credit (phone, balance) VALUES (?, 0)', [$phone]);
            $cur = (float) Database::value('SELECT balance FROM store_credit WHERE phone = ? FOR UPDATE', [$phone]);
            $new = round($cur + $amount, 2);
            if ($new < 0) {
                throw new ApiException('The customer only has Rs ' . number_format($cur, 2) . ' of credit.', 422);
            }
            Database::execute('UPDATE store_credit SET balance = ? WHERE phone = ?', [$new, $phone]);
            Database::insert('store_credit_log', ['phone' => $phone, 'amount' => $amount, 'balance_after' => $new, 'note' => $note, 'by_name' => mb_substr($by, 0, 100)]);
            return ['phone' => $phone, 'balance' => $new];
        });
    }

    /**
     * Takes credit for an order. Call it INSIDE the order transaction (the row is locked, so two orders at the same moment cannot both
     * spend the same money). Takes at most what is left: returns the amount really taken (can be less than asked, never below 0 balance).
     */
    public static function spendInTx(string $phone, float $amount, string $note): float
    {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            return 0.0;
        }
        $cur = Database::one('SELECT balance FROM store_credit WHERE phone = ? FOR UPDATE', [$phone]);
        if (!$cur) {
            return 0.0;
        }
        $take = round(min($amount, (float) $cur['balance']), 2);
        if ($take <= 0) {
            return 0.0;
        }
        $new = round((float) $cur['balance'] - $take, 2);
        Database::execute('UPDATE store_credit SET balance = ? WHERE phone = ?', [$new, $phone]);
        Database::insert('store_credit_log', ['phone' => $phone, 'amount' => -$take, 'balance_after' => $new, 'note' => mb_substr($note, 0, 200), 'by_name' => 'Checkout']);
        return $take;
    }

    /** For the admin page: customers with credit, and the latest entries. */
    public static function overview(): array
    {
        self::ensure();
        return [
            'people' => array_map(static fn($r) => ['phone' => (string) $r['phone'], 'balance' => round((float) $r['balance'], 2), 'updated' => (string) $r['updated_at']],
                Database::all('SELECT phone, balance, updated_at FROM store_credit WHERE balance > 0 ORDER BY updated_at DESC LIMIT 200')),
            'recent' => array_map(static fn($r) => ['phone' => (string) $r['phone'], 'amount' => round((float) $r['amount'], 2), 'after' => round((float) $r['balance_after'], 2), 'note' => (string) $r['note'], 'by' => (string) $r['by_name'], 'date' => (string) $r['created_at']],
                Database::all('SELECT phone, amount, balance_after, note, by_name, created_at FROM store_credit_log ORDER BY id DESC LIMIT 50')),
            'total' => round((float) Database::value('SELECT COALESCE(SUM(balance),0) FROM store_credit'), 2),
        ];
    }
}
