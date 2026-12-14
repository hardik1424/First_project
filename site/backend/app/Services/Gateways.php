<?php
/**
 * Gateways: the payment gateway behind the checkout. ONE small class per gateway, the checkout never knows which.
 *
 * To add another gateway (Razorpay, Cashfree ...): write a class that implements PaymentGateway and add one line to
 * Gateways::all(). Nothing else changes. (Easebuzz is in Services/Easebuzz.php, PhonePe in Services/PhonePe.php.)
 *
 * "test" is a pretend gateway for trying the checkout without money. It is OFF unless you switch it on in
 * Settings > Payments & checkout, and the checkout shows a red "TEST PAYMENTS" bar while it is on.
 */

declare(strict_types=1);

namespace App\Services;

interface PaymentGateway
{
    public function id(): string;

    public function label(): string;

    /**
     * Starts a payment.
     * @param array<string,mixed> $attempt the checkout_attempts row (token, phone ...)
     * @param array<string,mixed> $opts    method (upi|card|netbanking), app (phonepe|gpay|paytm|other)
     * @return array{type:string,url:string,ref:string} type "redirect": send the customer to url
     */
    public function start(array $attempt, int $amountPaise, array $opts): array;
}

final class TestGateway implements PaymentGateway
{
    public function id(): string
    {
        return 'test';
    }

    public function label(): string
    {
        return 'Test mode (no real money)';
    }

    public function start(array $attempt, int $amountPaise, array $opts): array
    {
        return ['type' => 'redirect', 'url' => '/tm-checkout/test-pay?t=' . rawurlencode((string) $attempt['token']), 'ref' => 'TEST-' . strtoupper(bin2hex(random_bytes(4)))];
    }
}

final class Gateways
{
    /**
     * Which set of gateway keys is in use: 'web' (the website's own, the default) or 'app' (the separate "App orders gateway",
     * owner 8 Dec 2026). A gateway class reads its keys through ns(), so the SAME code runs with either set. The set is chosen
     * when a payment starts for an app order and written into the checkout attempt (snapshot "pf"); every later step (return page,
     * webhook, status check) picks it again from the attempt, so a payment is always checked with the keys it was made with.
     */
    private static string $pf = 'web';

    public static function profile(): string
    {
        return self::$pf;
    }

    public static function setProfile(string $pf): void
    {
        self::$pf = $pf === 'app' ? 'app' : 'web';
    }

    /** Prefix of the saved setting names: '' for the website's keys, 'app.' for the app orders' keys. */
    public static function ns(): string
    {
        return self::$pf === 'app' ? 'app.' : '';
    }

    /** Added to the webhook address, so the server knows which keys to check the message with ('' for the website). */
    public static function hookQuery(): string
    {
        return self::$pf === 'app' ? '?pf=app' : '';
    }

    /** Picks the key set a checkout attempt was started with (snapshot "pf"); no marker = the website's own. */
    public static function useAttempt(?array $a): void
    {
        $snap = $a ? json_decode((string) ($a['snapshot'] ?? ''), true) : null;
        self::setProfile(is_array($snap) && ($snap['pf'] ?? '') === 'app' ? 'app' : 'web');
    }

    /** Picks the key set from the ?pf=app of a webhook / return address. */
    public static function useQuery(): void
    {
        self::setProfile(($_GET['pf'] ?? '') === 'app' ? 'app' : 'web');
    }

    /** An app order = an API order whose "reference" starts with APP- (api_order_refs). */
    public static function isAppOrder(int $orderId): bool
    {
        if ($orderId <= 0 || Orders::get('apirefs.schema', '') !== '1') {
            return false;
        }
        try {
            return (bool) \App\Core\Database::value("SELECT 1 FROM api_order_refs WHERE order_id = ? AND BINARY LEFT(ref, 4) = 'APP-' LIMIT 1", [$orderId]);
        } catch (\Throwable) {
            return false;
        }
    }

    /** 'same' (default: app orders pay through the website's gateway) or 'separate'. Setting "app.gateway.mode". */
    public static function appMode(): string
    {
        return Orders::get('app.gateway.mode', 'same') === 'separate' ? 'separate' : 'same';
    }

    /** The gateway chosen for app orders (test | cashfree | easebuzz | phonepe | none). Setting "app.gateway.id". */
    public static function appChoice(): string
    {
        $id = Orders::get('app.gateway.id', 'none');
        return in_array($id, ['cashfree', 'easebuzz', 'phonepe'], true) && isset(self::all()[$id]) ? $id : 'none';
    }

    /**
     * The gateway a payment link of this order must open, with the key set switched to match.
     * Website orders, and app orders while the mode is "same as website": exactly Gateways::active(), nothing changes.
     * App orders in "separate" mode: the chosen app gateway with ITS keys, or null when it is not set up yet (the link then
     * says online payment is not on, it never falls back to the website's gateway: the money must go to the right account).
     */
    public static function forOrder(int $orderId): ?PaymentGateway
    {
        self::setProfile('web');
        if (self::appMode() === 'separate' && self::isAppOrder($orderId)) {
            self::setProfile('app');
            $g = self::ready(self::appChoice());
            if ($g === null) {
                self::setProfile('web');
            }
            return $g;
        }
        return self::active();
    }

    /** @return array<string,PaymentGateway> */
    public static function all(): array
    {
        return ['test' => new TestGateway(), 'phonepe' => new PhonePe(), 'cashfree' => new Cashfree(), 'easebuzz' => new Easebuzz()];
    }

    /** The gateway chosen in Checkout settings, or null when online payment is not switched on (or the gateway has no key yet). */
    public static function active(): ?PaymentGateway
    {
        // sales team phones (staff link) can use another gateway, e.g. Easebuzz in test mode, while customers keep the real one
        $staff = Orders::get('checkout.staff_gateway', 'none');
        if ($staff !== 'none' && StaffView::isStaff() && ($sg = self::ready($staff)) !== null) {
            return $sg;
        }
        return self::ready(Orders::get('checkout.gateway', 'none'));
    }

    /** The gateway with this id, or null when it is unknown or has no key yet. */
    public static function ready(string $id): ?PaymentGateway
    {
        $g = self::all()[$id] ?? null;
        if (($g instanceof Easebuzz && !Easebuzz::configured()) || ($g instanceof PhonePe && !PhonePe::configured()) || ($g instanceof Cashfree && !Cashfree::configured())) {
            return null;
        }
        return $g;
    }

    /** True when payments through this gateway are not real money (the pretend gateway, or a gateway set to test). */
    public static function testMode(string $id): bool
    {
        return $id === 'test' || ($id === 'easebuzz' && Easebuzz::env() === 'test') || ($id === 'phonepe' && PhonePe::env() === 'test') || ($id === 'cashfree' && Cashfree::env() === 'test');
    }

    /** True while payments are not real: the pretend gateway, or Easebuzz / PhonePe in test mode. The pages then show a red "TEST PAYMENTS" bar. */
    public static function isTest(): bool
    {
        $g = self::active();
        return $g !== null && self::testMode($g->id());
    }

    /** id => label, for the settings screen */
    public static function choices(): array
    {
        $o = ['none' => 'Not switched on yet'];
        foreach (self::all() as $id => $g) {
            $o[$id] = $g->label();
        }
        return $o;
    }
}