<?php

namespace App\Services;

use Carbon\Carbon;

class RecordedGpsRoute
{
    private const MAX_GAP_SECONDS = 120;

    public function build(iterable $locations, int $vehicleId, int $leg, string $reference): array
    {
        $points = [];
        $segments = [];
        $interruptions = [];
        $previous = null;
        $lastLive = null;
        $interruption = null;
        $segment = null;

        foreach ($locations as $location) {
            $delivery = $location->original_delivery ?? match ($location->upload_source) {
                'live_lte' => 'live',
                'recovered_lte', 'recovered_lora' => 'deferred',
                default => 'unknown',
            };
            $color = match ($delivery) {
                'live' => '#16A34A',
                'deferred' => '#C0C0C0',
                default => null,
            };
            $captured = $location->recorded_at->toISOString();
            $gap = $previous !== null && Carbon::parse($previous['captured_at'])
                ->diffInSeconds($location->recorded_at) > self::MAX_GAP_SECONDS;
            if ($gap || $delivery === 'unknown') {
                $segment = null;
                $lastLive = null;
                $interruption = null;
            }
            $point = [
                'id' => $location->id,
                'latitude' => $location->latitude,
                'longitude' => $location->longitude,
                'recorded_at' => $captured,
                'captured_at' => $captured,
                'received_at' => $location->received_at?->toISOString(),
                'original_cellular_connectivity' => $location->original_cellular_connectivity ?? 'unknown',
                'original_delivery' => $delivery,
                'upload_source' => $location->upload_source,
                'color' => $color,
                'gap_before' => $gap,
                'interruption_id' => null,
            ];

            if ($delivery === 'deferred') {
                if ($interruption === null) {
                    $interruption = count($interruptions);
                    $interruptions[] = [
                        'id' => "{$reference}:{$leg}:{$location->id}",
                        'reference' => $reference,
                        'vehicle_id' => $vehicleId,
                        'movement_no' => $leg,
                        'last_live' => $lastLive,
                        'first_deferred' => $point,
                        'last_deferred' => null,
                        'first_subsequent_live' => null,
                        'estimated_start_at' => $captured,
                        'delivery_restored_at' => null,
                        'duration_seconds' => null,
                        'recovered_records' => 0,
                        'recovery_methods' => [],
                        'reason' => 'unknown',
                        'delivery_restoration_observed' => false,
                    ];
                }
                $entry = &$interruptions[$interruption];
                $point['interruption_id'] = $entry['id'];
                $entry['last_deferred'] = $point;
                $entry['recovered_records']++;
                if ($location->upload_source !== null && !in_array($location->upload_source, $entry['recovery_methods'], true)) {
                    $entry['recovery_methods'][] = $location->upload_source;
                }
                if ($point['original_cellular_connectivity'] === 'disconnected') {
                    $entry['reason'] = 'cellular_disconnected_observed';
                }
                unset($entry);
            } elseif ($delivery === 'live') {
                if ($interruption !== null) {
                    $entry = &$interruptions[$interruption];
                    $entry['first_subsequent_live'] = $point;
                    $entry['delivery_restored_at'] = $captured;
                    $entry['duration_seconds'] = (int) Carbon::parse($entry['estimated_start_at'])->diffInSeconds($location->recorded_at);
                    $entry['delivery_restoration_observed'] = true;
                    unset($entry);
                    $interruption = null;
                }
                $lastLive = $point;
            }

            $points[] = $point;
            if ($color !== null) {
                if ($segment === null || $segments[$segment]['color'] !== $color) {
                    $segment = count($segments);
                    $segments[] = ['color' => $color, 'delivery' => $delivery, 'movement_no' => $leg, 'points' => []];
                }
                $segments[$segment]['points'][] = $point;
            }
            $previous = $point;
        }

        return ['movement_no' => $leg, 'points' => $points, 'segments' => $segments, 'interruptions' => $interruptions];
    }
}
