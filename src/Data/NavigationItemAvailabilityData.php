<?php

declare(strict_types=1);

namespace Capell\Navigation\Data;

use Spatie\LaravelData\Data;

final class NavigationItemAvailabilityData extends Data
{
    public function __construct(
        public string $position,
        public string $status,
        /** The item's own label, or the name of the page it links to when the reader may see that page. */
        public ?string $label = null,
    ) {}
}
