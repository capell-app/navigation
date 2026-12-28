<?php

declare(strict_types=1);

namespace Capell\Navigation\Filament\Resources\Navigations\Pages;

use Capell\Navigation\Filament\Resources\Navigations\NavigationResource;
use Capell\Navigation\Models\Navigation;
use Filament\Resources\Pages\CreateRecord;
use Override;

/**
 * @property-read Navigation $record
 */
class CreateNavigation extends CreateRecord
{
    /** The menu, its page references and its key are saved together, or not at all. */
    protected ?bool $hasDatabaseTransactions = true;

    /** @return class-string<NavigationResource> */
    #[Override]
    public static function getResource(): string
    {
        return NavigationResource::class;
    }

    #[Override]
    protected function getFormActions(): array
    {
        return [];
    }
}
