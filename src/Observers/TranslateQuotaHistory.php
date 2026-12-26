<?php

declare(strict_types=1);

namespace PelicanProvisioner\Observers;

use App\Models\ActivityLog;
use Illuminate\Support\Collection;
use PelicanProvisioner\Domain\ServerHistory;

/**
 * Adds the units to the sizes in a server entry. The panel only fills stored values into the translated sentence, so this happens when the entry is loaded. The stored row does not change.
 */
class TranslateQuotaHistory
{
    public function retrieved(ActivityLog $entry): void
    {
        // The client API reads the same properties, and a script there expects the plain number.
        if (!in_array($entry->getAttributes()['event'] ?? null, ServerHistory::SIZE_EVENTS, true) || request()->is('api/*')) {
            return;
        }

        $properties = $entry->properties;

        if (!$properties instanceof Collection) {
            return;
        }

        $entry->properties = collect(ServerHistory::readable(
            $properties->all(),
            trans('pelican-provisioner::strings.history_unlimited'),
            config('panel.use_binary_prefix') ? ' MiB' : ' MB',
        ));
        $entry->syncOriginalAttribute('properties');
    }
}
