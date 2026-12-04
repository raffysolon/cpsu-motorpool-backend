<?php

namespace App\Services;

use Carbon\Carbon;

class TrackerAvailability
{
    public function status(
        ?string $senderTimestamp,
        ?string $receivedTimestamp = null
    ): string {
        $senderAt = $this->parseSender($senderTimestamp, $receivedTimestamp);
        $receivedAt = $receivedTimestamp === null ? $senderAt : $this->parseUtc($receivedTimestamp);
        if (!$senderAt || !$receivedAt || ($receivedTimestamp !== null && $receivedAt->gt(now('UTC')))) {
            return 'unreachable';
        }
        $freshnessAt = $senderAt->lessThan($receivedAt)
            ? $senderAt
            : $receivedAt;
        $ageSeconds = max(
            0,
            now('UTC')->getTimestamp() - $freshnessAt->getTimestamp()
        );

        if ($ageSeconds <= (int) config('tracking.online_threshold_seconds')) {
            return 'online';
        }

        if ($ageSeconds <= (int) config('tracking.unreachable_threshold_seconds')) {
            return 'unstable';
        }

        return 'unreachable';
    }
    public function parseUtc(?string $timestamp): ?Carbon
    {
        if ($timestamp === null || !preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/D', $timestamp)) {
            return null;
        }
        try {
            return Carbon::parse($timestamp, 'UTC')->utc();
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    public function parseSender(?string $sent, ?string $received): ?Carbon
    {
        $sender = $this->parseUtc($sent);
        $receipt = $this->parseUtc($received);
        $now = now('UTC');
        $reference = $receipt && $receipt->lt($now) ? $receipt : $now;
        return $sender && $sender->lte($reference->copy()->addSeconds(config('tracking.heartbeat_future_tolerance_seconds')))
            ? $sender : null;
    }

}
