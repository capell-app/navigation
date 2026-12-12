<?php

declare(strict_types=1);

namespace Capell\Navigation\Filament\Components\Page;

use Capell\Core\Contracts\Pageable;
use Capell\Navigation\Actions\BuildPageNavigationReferencesAction;
use Capell\Navigation\Filament\Resources\Navigations\NavigationResource;
use Capell\Navigation\Models\Navigation;
use Filament\Actions\Action;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Text;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;

/**
 * The page editor's line naming the menus that link to the page, with a link to the menu
 * editor. Menus are edited there, so nothing here is part of the page form state.
 */
final class PageMenusSummary
{
    public static function make(): Group
    {
        return Group::make(static fn (?Model $record): array => $record instanceof Pageable ? self::components($record) : [])
            ->key('capell-navigation-page-menus')
            ->extraAttributes(['class' => 'capell-page-in-menus'])
            // A new page, or a replica before it is saved, is in no menu yet.
            ->visible(static fn (?Model $record): bool => $record instanceof Pageable && $record->exists);
    }

    /**
     * @return array<int, Component>
     */
    private static function components(Pageable $record): array
    {
        $menus = self::menus($record);
        $links = $menus->map(static function (Navigation $menu): Action {
            $label = filled($menu->name) ? (string) $menu->name : (string) $menu->key;
            $action = Action::make('capellNavigationOpenMenu' . $menu->id)
                ->label($label)
                ->link();

            $url = NavigationResource::canEdit($menu) ? self::menuEditorUrl('edit', ['record' => $menu]) : null;

            return $url !== null ? $action->url($url) : $action->color('gray')->disabled();
        })->all();
        $addToMenuUrl = NavigationResource::canViewAny() ? self::menuEditorUrl('index') : null;

        return [
            Text::make(__('capell-navigation::generic.in_menus'))
                ->weight(FontWeight::Medium),
            ...($menus->isEmpty() ? [
                Text::make(__('capell-navigation::generic.in_menus_none'))
                    ->color('gray'),
            ] : []),
            Actions::make([
                ...$links,
                Action::make('capellNavigationAddToMenu')
                    ->label(__('capell-navigation::generic.add_to_menu'))
                    ->icon(Heroicon::Plus)
                    ->link()
                    ->url($addToMenuUrl)
                    ->visible($addToMenuUrl !== null),
            ]),
        ];
    }

    /**
     * The menu editor's URL, or null when the current panel does not register the menu
     * editor (an application can run the page editor in a panel without it).
     *
     * @param  array<string, mixed>  $parameters
     */
    private static function menuEditorUrl(string $page, array $parameters = []): ?string
    {
        if (! Route::has(NavigationResource::getRouteBaseName() . '.' . $page)) {
            return null;
        }

        return NavigationResource::getUrl($page, $parameters);
    }

    /**
     * One entry per menu. A menu kept in several languages is one menu here, so copies that
     * share a site and key collapse to the first one the editor may edit.
     *
     * @return Collection<int, Navigation>
     */
    private static function menus(Pageable $record): Collection
    {
        return BuildPageNavigationReferencesAction::run($record)
            ->groupBy(static fn (Navigation $menu): string => ($menu->site_id ?? 'global') . '|' . $menu->key)
            ->map(static fn (Collection $copies): ?Navigation => $copies->first(static fn (Navigation $menu): bool => NavigationResource::canEdit($menu)) ?? $copies->first())
            ->filter()
            ->values()
            ->toBase();
    }
}
