<?php

declare(strict_types=1);

namespace Capell\Navigation\Filament\Components\Page;

use Capell\Core\Contracts\Pageable;
use Capell\Navigation\Actions\AddPageToNavigationAction;
use Capell\Navigation\Actions\BuildPageMenuChoicesAction;
use Capell\Navigation\Actions\BuildPageNavigationReferencesAction;
use Capell\Navigation\Filament\Resources\Navigations\NavigationResource;
use Capell\Navigation\Models\Navigation;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Text;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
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
            $action = Action::make('capellNavigationOpenMenu' . $menu->id)
                ->label(self::menuLabel($menu))
                ->link();

            $url = NavigationResource::canEdit($menu) ? self::menuEditorUrl('edit', ['record' => $menu]) : null;

            return $url !== null ? $action->url($url) : $action->color('gray')->disabled();
        })->all();
        $addToMenu = self::addToMenuAction($record);

        return [
            Text::make(__('capell-navigation::generic.in_menus'))
                ->weight(FontWeight::Medium),
            ...($menus->isEmpty() ? [
                Text::make(__('capell-navigation::generic.in_menus_none'))
                    ->color('gray'),
            ] : []),
            Actions::make([
                ...$links,
                ...($addToMenu instanceof Action ? [$addToMenu] : []),
            ]),
        ];
    }

    /**
     * Adds the page to a menu straight away, asking which only when there is more than one.
     * A site with no menu yet gets a link to the menus list instead.
     */
    private static function addToMenuAction(Pageable $record): ?Action
    {
        $choices = BuildPageMenuChoicesAction::run($record, auth()->user());
        $url = null;

        if ($choices->isEmpty()) {
            $url = NavigationResource::canViewAny() && ! Navigation::query()->where('site_id', $record->site_id)->exists()
                ? self::menuEditorUrl('index')
                : null;

            if ($url === null) {
                return null;
            }
        }

        $action = Action::make('capellNavigationAddToMenu')
            ->label(__('capell-navigation::generic.add_to_menu'))
            ->icon(Heroicon::Plus)
            ->link();

        if ($url !== null) {
            return $action->url($url);
        }

        if ($choices->count() > 1) {
            $action->schema([
                Select::make('menu')
                    ->label(__('capell-navigation::generic.add_to_menu_field'))
                    ->options($choices->map(static fn (Collection $copies): string => self::menuLabel($copies->firstOrFail()))->all())
                    ->required()
                    ->validationMessages(['in' => __('capell-navigation::generic.add_to_menu_missing')]),
            ]);
        }

        return $action->action(static function (Action $action) use ($record): void {
            $actor = auth()->user();
            $choices = BuildPageMenuChoicesAction::run($record, $actor);
            // The raw data: with one menu left the field is gone, but what was asked for still counts.
            $asked = $action->getRawData()['menu'] ?? null;
            $copies = match (true) {
                filled($asked) => is_string($asked) || is_int($asked) ? $choices->get($asked) : null,
                $choices->count() === 1 => $choices->first(),
                default => null,
            };

            if (! $actor instanceof Authenticatable || ! $copies instanceof Collection) {
                Notification::make()
                    ->danger()
                    ->title(__('capell-navigation::generic.add_to_menu_missing'))
                    ->send();

                return;
            }

            $copies->each(static fn (Navigation $menu) => AddPageToNavigationAction::run($record, $menu, actor: $actor));

            Notification::make()
                ->success()
                ->title(__('capell-navigation::generic.added_to_menu', ['menu' => self::menuLabel($copies->firstOrFail())]))
                ->send();
        });
    }

    private static function menuLabel(Navigation $menu): string
    {
        return filled($menu->name) ? (string) $menu->name : (string) $menu->key;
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
