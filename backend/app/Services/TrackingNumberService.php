<?php
// [FEATURE: Shared/Utility] - provides shared application infrastructure and reusable interface behavior.

namespace App\Services;

use App\Models\Document;
use DateTimeInterface;
use OverflowException;

class TrackingNumberService
{
    // Coordinates for date within the shared application infrastructure and reusable interface behavior workflow.
    public function generateForDate(DateTimeInterface $date): string
    {
        $year = $date->format('Y');
        $prefix = 'TN-'.$year;
        $documents = Document::query();
        $connection = $documents->getConnection();

        // Serialize allocation through the caller's insert and commit, even for an empty year.
        if ($connection->getDriverName() === 'pgsql') {
            $connection->select('select pg_advisory_xact_lock(21582, ?)', [(int) $year], false);
        }

        $latest = $documents
            ->where('tracking_number', 'like', $prefix.'____')
            ->orderByDesc('tracking_number')
            ->lockForUpdate()
            ->value('tracking_number');

        $sequence = $latest
            ? ((int) substr($latest, -4)) + 1
            : 1;

        if ($sequence > 9999) {
            throw new OverflowException("Tracking number sequence exhausted for {$year}.");
        }

        return $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }
}
