<?php

declare(strict_types=1);

namespace Capell\Navigation\Filament\Extenders;

use Capell\Admin\Contracts\Extenders\PageSchemaExtender;
use Capell\Admin\Enums\PageTranslationSchemaHookEnum;
use Capell\Core\Models\Page;
use Capell\Navigation\Filament\Components\Page\PageMenusSummary;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Override;

class NavigationPageSchemaExtender implements PageSchemaExtender
{
    /**
     * The key the page editor keeps as a tab of its own, DefaultPageConfigurator::MENUS_TAB_KEY. Written out
     * because an earlier Admin has no such constant; there the menus are a section of Advanced.
     */
    private const string MENUS_TAB_KEY = 'page-menus';

    #[Override]
    public function extendTabs(Schema $configurator, array $tabs): array
    {
        $model = $configurator->getModel();

        if ($model === null || ! is_a($model, Page::class, true)) {
            return $tabs;
        }

        return [
            ...$tabs,
            Tab::make(__('capell-navigation::generic.menus'))
                ->key(self::MENUS_TAB_KEY, isInheritable: false)
                ->visible(static fn (?Model $record): bool => PageMenusSummary::isVisibleFor($record))
                ->schema([PageMenusSummary::make()]),
        ];
    }

    #[Override]
    public function extendRelationManagers(Model $record, array $relationManagers): array
    {
        return $relationManagers;
    }

    #[Override]
    public function extendTranslationComponentsForHook(Schema $configurator, PageTranslationSchemaHookEnum $hook): array
    {
        return [];
    }

    #[Override]
    public function extendSidebarComponents(Schema $schema): array
    {
        return [];
    }
}
