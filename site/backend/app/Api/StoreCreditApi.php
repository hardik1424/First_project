<?php
/** Orders > Store credit: add or take away a customer's store credit (owner, or a team member with Orders rights). */

declare(strict_types=1);

namespace App\Api;

use App\Core\Auth;
use App\Services\StoreCredit;

final class StoreCreditApi
{
    public function list(array $in): array
    {
        return StoreCredit::overview();
    }

    public function add(array $in): array
    {
        $u = Auth::user() ?? [];
        $r = StoreCredit::adjust((string) ($in['phone'] ?? ''), (float) ($in['amount'] ?? 0), (string) ($in['note'] ?? ''), (string) ($u['name'] ?? 'Staff'));
        app_log('store credit: ' . $r['phone'] . ' ' . (float) ($in['amount'] ?? 0) . ' -> ' . $r['balance']);
        return $r + StoreCredit::overview();
    }
}
