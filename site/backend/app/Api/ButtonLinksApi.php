<?php
/** Admin > Online Store > Facts & numbers > Community link (owner). */

declare(strict_types=1);

namespace App\Api;

use App\Services\ButtonLinks;

final class ButtonLinksApi
{
    public function get(array $in): array
    {
        return ['links' => ButtonLinks::get()];
    }

    /** Params: community (a full https:// link; empty = the page's own link) */
    public function save(array $in): array
    {
        $out = ButtonLinks::save($in);
        app_log('button links saved by ' . (\App\Core\Auth::user()['email'] ?? '?') . ': ' . json_encode($out));
        return ['links' => $out];
    }
}
