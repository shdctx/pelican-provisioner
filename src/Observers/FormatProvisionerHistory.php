<?php

declare(strict_types=1);

namespace PelicanProvisioner\Observers;

use App\Models\ActivityLog;
use Illuminate\Support\Collection;
use PelicanProvisioner\Domain\QuotaHistory;
use PelicanProvisioner\Domain\ServerHistory;
use PelicanProvisioner\Services\MemoryUnit;

/**
 * Adds the units to the sizes in a server entry, and gives a quota entry from an older version the sentence for an account without a quota. The panel picks the sentence by the event and only fills in stored values, so this happens when the entry is loaded. The stored row does not change.
 */
class FormatProvisionerHistory
{
    public function retrieved(ActivityLog $entry): void
    {
        $event = $entry->getAttributes()['event'] ?? null;
        $server = in_array($event, ServerHistory::SIZE_EVENTS, true);

        if (!$server && !in_array($event, [QuotaHistory::EVENT, QuotaHistory::REMOVED_EVENT], true)) {
            return;
        }

        // The client API reads the same entry, and a script there expects the plain number and the stored event.
        if (request()->is('api/*')) {
            return;
        }

        $properties = $entry->properties;

        if (!$properties instanceof Collection) {
            return;
        }

        if (!$server) {
            $entry->event = QuotaHistory::readableEvent($event, $properties->all());
            $entry->syncOriginalAttribute('event');

            return;
        }

        $entry->properties = collect(ServerHistory::readable(
            $properties->all(),
            trans('pelican-provisioner::strings.history_unlimited'),
            ' '.MemoryUnit::name(),
        ));
        $entry->syncOriginalAttribute('properties');
    }
}
