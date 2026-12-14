<?php
/** Orders > Returns: customer return requests, approve / reject, reverse pickup by Shiprocket (owner, or a team member with Orders rights). */

declare(strict_types=1);

namespace App\Api;

use App\Core\Auth;
use App\Services\Returns;

final class ReturnsApi
{
    private static function by(): array
    {
        $u = Auth::user() ?? [];
        return ['name' => (string) ($u['name'] ?? 'Staff')];
    }

    private static function id(array $in): int
    {
        $id = (int) ($in['id'] ?? 0);
        if ($id <= 0) {
            throw new ApiException('Return request not found.', 404);
        }
        return $id;
    }

    public function list(array $in): array
    {
        return Returns::all((string) ($in['status'] ?? 'open'));
    }

    public function settings(array $in): array
    {
        $s = Returns::saveSettings($in);
        app_log('returns settings: on=' . ($s['on'] ? '1' : '0') . ' days=' . $s['days']);
        return $s;
    }

    public function approve(array $in): array
    {
        return ['item' => Returns::approve(self::id($in), self::by(), (string) ($in['reply'] ?? ''))];
    }

    public function reject(array $in): array
    {
        return ['item' => Returns::reject(self::id($in), (string) ($in['reason'] ?? ''), self::by())];
    }

    /** "Try again" after a Shiprocket error. */
    public function retry(array $in): array
    {
        return ['item' => Returns::book(self::id($in), self::by())];
    }

    public function refresh(array $in): array
    {
        return ['item' => Returns::refresh(self::id($in), self::by())];
    }

    /** Move the request to Pickup booked / On the way / Received by hand. */
    public function setstatus(array $in): array
    {
        return ['item' => Returns::setStatus(self::id($in), (string) ($in['to'] ?? ''), self::by())];
    }

    public function complete(array $in): array
    {
        return ['item' => Returns::complete(self::id($in), (string) ($in['admin_note'] ?? ''), (string) ($in['reply'] ?? ''), self::by())];
    }

    public function cancel(array $in): array
    {
        return ['item' => Returns::cancel(self::id($in), (string) ($in['reply'] ?? ''), self::by())];
    }
}
