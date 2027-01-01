<?php

declare(strict_types=1);

namespace Capell\Navigation\Filament\Components\Page;

use Capell\Admin\Actions\Publishing\NamePagePublishersAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Navigation\Actions\AddPageToNavigationAction;
use Capell\Navigation\Actions\BuildPageMenuChoicesAction;
use Capell\Navigation\Actions\BuildPageNavigationReferencesAction;
use Capell\Navigation\Actions\MovePageInNavigationAction;
use Capell\Navigation\Actions\RemovePageFromNavigationAction;
use Capell\Navigation\Actions\ResolveNavigationItemNamesAction;
use Capell\Navigation\Filament\Resources\Navigations\NavigationResource;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\NavigationPlaces;
use Capell\Navigation\Support\PageMenuAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Spatie\LaravelData\DataCollection;

/**
 * What the page editor's Menus tab holds: a line for each menu that links to the page, saying where in the menu
 * it stands and opening the menu editor, and the windows that add the page to a menu, move it there or take it out.
 * Each window saves the menu at once, so nothing here is part of the page form state.
 */
final class PageMenusSummary
{
    /** Stands for the page while the window shows where it would go. */
    private const string THIS_PAGE = 'capell-this-page';

    public static function make(): Group
    {
        return Group::make(static fn (?Model $record): array => $record instanceof Pageable ? self::components($record) : [])
            ->key('capell-navigation-page-menus')
            ->dense()
            ->extraAttributes(['class' => 'capell-page-in-menus'])
            ->visible(static fn (?Model $record): bool => self::isVisibleFor($record));
    }

    /**
     * For everybody who may see menus, or change this page on a site that has one. A new page, or a replica before it is saved, is in no menu yet.
     */
    public static function isVisibleFor(?Model $record): bool
    {
        return $record instanceof Pageable && $record->exists && (NavigationResource::canViewAny()
                || (Gate::allows('update', $record) && Navigation::query()->where('site_id', $record->site_id)->exists()));
    }

    /**
     * "Where", filled from the menu, and a line that shows the result. Neither shows for a menu with no other item.
     * The page is null while it is being created. A window that moves the page opens on the place it has now.
     *
     * @param  Closure(Get): ?Navigation  $menu
     * @return array<int, Component>
     */
    public static function placeFields(?Pageable $record, Closure $menu, string $name = 'place', bool $moves = false): array
    {
        $chosen = static function (Get $get) use ($menu, $record): ?Navigation {
            $navigation = $menu($get);

            return $navigation instanceof Navigation && self::itemsWithout($navigation, $record) !== [] ? $navigation : null;
        };

        return [
            Select::make($name)
                ->label(__('capell-navigation::generic.place'))
                ->options(static function (Get $get) use ($chosen, $record, $moves): array {
                    $navigation = $chosen($get);

                    return $navigation instanceof Navigation ? [
                        ...($moves ? [NavigationPlaces::CURRENT => (string) __('capell-navigation::generic.place_current')] : []),
                        ...NavigationPlaces::options(self::itemsWithout($navigation, $record), ResolveNavigationItemNamesAction::run($navigation)),
                    ] : [];
                })
                ->default($moves ? NavigationPlaces::CURRENT : NavigationPlaces::END)
                ->selectablePlaceholder(false)
                ->searchable()
                ->optionsLimit(1000)
                ->live()
                // An item somebody removed meanwhile is no mistake: the page goes to the end of that level.
                ->in(static fn (mixed $state): ?array => is_string($state) ? [$state] : null)
                ->visible(static fn (Get $get): bool => $chosen($get) instanceof Navigation),
            Text::make(static function (Get $get) use ($chosen, $record, $name): ?string {
                $navigation = $chosen($get);
                $place = $get($name);

                return $navigation instanceof Navigation
                    ? self::result($navigation, $record, is_string($place) ? $place : NavigationPlaces::END)
                    : null;
            })
                ->color('gray')
                ->visible(static fn (Get $get): bool => $chosen($get) instanceof Navigation),
        ];
    }

    private static function canPlace(Navigation $menu, Pageable $record): bool
    {
        return PageMenuAccess::allows(auth()->user(), $menu, $record);
    }

    /**
     * Whom to ask, for a person who may put the page into none of the site's menus.
     */
    private static function whomToAsk(Pageable $record): ?string
    {
        $menus = Navigation::query()->where('site_id', $record->site_id)->get();

        if ($menus->isEmpty() || $menus->contains(static fn (Navigation $menu): bool => self::canPlace($menu, $record))) {
            return null;
        }

        $people = $record instanceof Model ? NamePagePublishersAction::run($record) : null;

        return $people === null
            ? __('capell-navigation::generic.ask_for_menu_nobody')
            : __('capell-navigation::generic.ask_for_menu', ['people' => $people]);
    }

    /**
     * @return array<int, Component>
     */
    private static function components(Pageable $record): array
    {
        $whomToAsk = self::whomToAsk($record);

        // The names of the menus are for people who may see menus or put the page into them.
        if ($whomToAsk !== null && ! NavigationResource::canViewAny()) {
            return [Text::make($whomToAsk)->color('gray')];
        }

        $lines = self::menus($record)
            ->map(static fn (Collection $copies): Actions => self::menuLine($record, $copies))
            ->all();
        $addToMenu = self::addToMenuAction($record);

        return [
            ...($lines !== [] ? $lines : [
                Text::make(__('capell-navigation::generic.in_menus_none'))
                    ->color('gray'),
            ]),
            ...($addToMenu instanceof Action ? [Actions::make([$addToMenu])] : []),
            ...($whomToAsk !== null ? [Text::make($whomToAsk)->color('gray')] : []),
        ];
    }

    /**
     * The menu's name and the page's place in it, such as "Main menu, under Services", Move and Remove.
     *
     * @param  Collection<int, Navigation>  $copies
     */
    private static function menuLine(Pageable $record, Collection $copies): Actions
    {
        $menu = self::copyToOpen($copies);
        $items = self::items($menu);
        $path = NavigationPlaces::pathTo($items, self::keyOfPage($items, $record) ?? '') ?? [];
        $above = $path[count($path) - 2] ?? null;
        $label = $above === null
            ? __('capell-navigation::generic.in_menu_top_level', ['menu' => self::menuLabel($menu)])
            : __('capell-navigation::generic.in_menu_under', [
                'menu' => self::menuLabel($menu),
                'item' => ResolveNavigationItemNamesAction::run($menu)[$above] ?? __('capell-navigation::navigation.reorder.untitled'),
            ]);

        $open = Action::make('capellNavigationOpenMenu' . $menu->id)
            ->label($label)
            ->link();
        $url = NavigationResource::canEdit($menu) ? self::menuEditorUrl('edit', ['record' => $menu]) : null;
        $url !== null ? $open->url($url) : $open->color('gray')->disabled();

        return Actions::make(array_values(array_filter([
            $open,
            self::moveAction($record, $menu),
            self::removeAction($record, $menu),
        ])));
    }

    /**
     * Moves the page within a menu it is in. A menu that holds nothing else has no other place.
     */
    private static function moveAction(Pageable $record, Navigation $menu): ?Action
    {
        if (! self::canPlace($menu, $record) || self::itemsWithout($menu, $record) === []) {
            return null;
        }

        return Action::make('capellNavigationMoveInMenu' . $menu->id)
            ->label(__('capell-navigation::generic.move_in_menu'))
            ->icon(Heroicon::ArrowsUpDown)
            ->link()
            ->extraAttributes(['style' => 'margin-inline-start: 0.75rem'])
            ->modalHeading(__('capell-navigation::generic.move_in_menu_heading', ['menu' => self::menuLabel($menu)]))
            ->modalSubmitActionLabel(__('capell-navigation::generic.move_in_menu'))
            ->modalWidth(Width::Large)
            ->schema(self::placeFields($record, static fn (): Navigation => $menu, moves: true))
            ->action(static function (Action $action) use ($record, $menu): void {
                $place = $action->getRawData()['place'] ?? NavigationPlaces::CURRENT;

                if ($place === NavigationPlaces::CURRENT) {
                    return;
                }

                $actor = auth()->user();
                $copies = self::copiesToChange($record, $menu);

                if (! $actor instanceof Authenticatable || $copies->isEmpty()) {
                    self::reportMissingMenu();

                    return;
                }

                self::report(
                    __('capell-navigation::generic.moved_in_menu', ['menu' => self::menuLabel($copies->firstOrFail())]),
                    self::inEachCopy($copies, $record, $place, static fn (Navigation $copy, string $place): bool => MovePageInNavigationAction::run($record, $copy, $place, $actor)),
                );
            });
    }

    /**
     * Takes the page out of a menu it is in, after a question that says what happens to the items under it.
     */
    private static function removeAction(Pageable $record, Navigation $menu): ?Action
    {
        if (! self::canPlace($menu, $record)) {
            return null;
        }

        $under = NavigationPlaces::countUnder(self::items($menu), $record);

        return Action::make('capellNavigationRemoveFromMenu' . $menu->id)
            ->label(__('capell-navigation::generic.remove_from_menu'))
            ->icon(Heroicon::XMark)
            ->link()
            ->extraAttributes(['style' => 'margin-inline-start: 0.75rem'])
            ->requiresConfirmation()
            ->modalHeading(__('capell-navigation::generic.remove_from_menu_heading', ['menu' => self::menuLabel($menu)]))
            ->modalDescription(implode(' ', [
                __('capell-navigation::generic.remove_from_menu_description'),
                ...($under > 0 ? [trans_choice('capell-navigation::generic.remove_from_menu_under', $under)] : []),
            ]))
            ->modalSubmitActionLabel(__('capell-navigation::generic.remove_from_menu'))
            ->action(static function () use ($record, $menu): void {
                $actor = auth()->user();
                $copies = self::copiesToChange($record, $menu);

                if (! $actor instanceof Authenticatable || $copies->isEmpty()) {
                    self::reportMissingMenu();

                    return;
                }

                foreach ($copies as $copy) {
                    RemovePageFromNavigationAction::run($record, $copy, $actor);
                }

                self::report(__('capell-navigation::generic.removed_from_menu', ['menu' => self::menuLabel($copies->firstOrFail())]), null);
            });
    }

    /**
     * The menu in each language that has the page and that the person may edit, the given one first.
     *
     * @return Collection<int, Navigation>
     */
    private static function copiesToChange(Pageable $record, Navigation $menu): Collection
    {
        return (self::menus($record)->first(static fn (Collection $copies): bool => $copies->contains($menu)) ?? new Collection)
            ->filter(static fn (Navigation $copy): bool => self::canPlace($copy, $record))
            ->sortBy(static fn (Navigation $copy): bool => ! $copy->is($menu))
            ->values();
    }

    /**
     * Adds the page to a menu, asking which when there is more than one, and where unless the menu is empty.
     * A site with no menu yet gets a link to the menus list instead.
     */
    private static function addToMenuAction(Pageable $record): ?Action
    {
        $choices = self::choices($record, auth()->user());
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

        $asksMenu = $choices->count() > 1;
        $menu = static function (Get $get) use ($choices, $asksMenu): ?Navigation {
            $asked = $asksMenu ? $get('menu') : null;
            $copies = $asksMenu
                ? (is_string($asked) || is_int($asked) ? $choices->get($asked) : null)
                : $choices->first();

            return $copies?->first();
        };

        if ($asksMenu || self::items($choices->firstOrFail()->firstOrFail()) !== []) {
            $action
                ->modalWidth(Width::Large)
                ->modalSubmitActionLabel(__('capell-navigation::generic.add_to_menu'))
                ->schema([
                    ...($asksMenu ? [
                        Select::make('menu')
                            ->label(__('capell-navigation::generic.add_to_menu_field'))
                            ->options($choices->map(static fn (Collection $copies): string => self::menuLabel($copies->firstOrFail()))->all())
                            ->required()
                            ->live()
                            // A place belongs to the menu it was chosen in.
                            ->afterStateUpdated(static fn (Set $set): mixed => $set('place', NavigationPlaces::END))
                            ->validationMessages(['in' => __('capell-navigation::generic.add_to_menu_missing')]),
                    ] : []),
                    ...self::placeFields($record, $menu),
                ]);
        }

        return $action->action(static function (Action $action) use ($record): void {
            $actor = auth()->user();
            $choices = self::choices($record, $actor);
            // The raw data: with one menu left the field is gone, but what was asked for still counts.
            $asked = $action->getRawData()['menu'] ?? null;
            $copies = match (true) {
                filled($asked) => is_string($asked) || is_int($asked) ? $choices->get($asked) : null,
                $choices->count() === 1 => $choices->first(),
                default => null,
            };

            if (! $actor instanceof Authenticatable || ! $copies instanceof Collection) {
                self::reportMissingMenu();

                return;
            }

            self::report(
                __('capell-navigation::generic.added_to_menu', ['menu' => self::menuLabel($copies->firstOrFail())]),
                self::inEachCopy($copies, $record, $action->getRawData()['place'] ?? null, static fn (Navigation $copy, string $place): bool => AddPageToNavigationAction::run($record, $copy, actor: $actor, place: $place)),
            );
        });
    }

    /**
     * Where the page would stand, such as "Main menu › Services › this page, after Prices".
     */
    private static function result(Navigation $menu, ?Pageable $record, string $place): string
    {
        $items = self::items($menu);
        $key = $record instanceof Pageable && $place === NavigationPlaces::CURRENT ? self::keyOfPage($items, $record) : null;

        if ($key === null) {
            $key = self::THIS_PAGE;
            $items = NavigationPlaces::insert(self::itemsWithout($menu, $record), $place, $key, [])['items'];
        }

        $names = ResolveNavigationItemNamesAction::run($menu);
        $before = NavigationPlaces::keyBefore($items, $key);
        $above = array_slice(NavigationPlaces::pathTo($items, $key) ?? [], 0, -1);
        $path = implode(' › ', [self::menuLabel($menu), ...array_map(static fn (int|string $key): string => $names[$key] ?? '', $above)]);

        return $before === null
            ? __('capell-navigation::generic.place_result_first', ['path' => $path])
            : __('capell-navigation::generic.place_result_after', ['path' => $path, 'item' => $names[$before] ?? '']);
    }

    /**
     * Does the same in each language of the menu, at the matching item. Says what to tell the person when an item
     * they chose was not there, and null when the page stands where they asked.
     *
     * @param  Collection<int, Navigation>  $copies
     * @param  Closure(Navigation, string): bool  $change
     */
    private static function inEachCopy(Collection $copies, Pageable $record, mixed $place, Closure $change): ?string
    {
        $place = is_string($place) ? $place : NavigationPlaces::END;
        $first = $copies->firstOrFail();
        $from = self::itemsWithout($first, $record);
        $missing = $copies->reject(static fn (Navigation $copy): bool => $change(
            $copy,
            $copy->is($first) ? $place : NavigationPlaces::translate($place, $from, self::itemsWithout($copy, $record)),
        ));

        return match (true) {
            $missing->isEmpty() => null,
            $missing->contains($first) => (string) __('capell-navigation::generic.place_gone'),
            default => (string) __('capell-navigation::generic.place_gone_in_language', [
                'languages' => Language::query()->whereKey($missing->pluck('language_id')->filter())->pluck('name')->implode(', '),
            ]),
        };
    }

    private static function report(string $title, ?string $problem): void
    {
        $notification = Notification::make()->title($title);

        ($problem === null ? $notification->success() : $notification->warning()->body($problem))->send();
    }

    private static function reportMissingMenu(): void
    {
        Notification::make()
            ->danger()
            ->title(__('capell-navigation::generic.add_to_menu_missing'))
            ->send();
    }

    /** @return array<array-key, mixed> */
    private static function items(Navigation $menu): array
    {
        return $menu->items instanceof DataCollection ? $menu->items->toArray() : (array) $menu->items;
    }

    /**
     * The menu's items without the page and what stands under it: the page cannot go beside or into itself.
     *
     * @return array<array-key, mixed>
     */
    private static function itemsWithout(Navigation $menu, ?Pageable $record): array
    {
        $items = self::items($menu);
        $key = $record instanceof Pageable ? self::keyOfPage($items, $record) : null;

        return $key === null ? $items : NavigationPlaces::take($items, $key)['items'];
    }

    /** @param  array<array-key, mixed>  $items */
    private static function keyOfPage(array $items, Pageable $record): int|string|null
    {
        return NavigationPlaces::keyOfPage($items, $record);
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
     * One entry per menu. A menu kept in several languages is one menu here, so copies that share a site and key
     * are one entry.
     *
     * @return Collection<int, Collection<int, Navigation>>
     */
    private static function menus(Pageable $record): Collection
    {
        return BuildPageNavigationReferencesAction::run($record)
            ->toBase()
            ->groupBy(static fn (Navigation $menu): string => ($menu->site_id ?? 'global') . '|' . $menu->key)
            ->map(static fn (Collection $copies): Collection => self::siteLanguageFirst($copies, $record))
            ->values();
    }

    /**
     * The menus the page can be added to, under their keys.
     *
     * @return Collection<array-key, Collection<int, Navigation>>
     */
    private static function choices(Pageable $record, ?Authenticatable $actor): Collection
    {
        return BuildPageMenuChoicesAction::run($record, $actor)
            ->map(static fn (Collection $copies): Collection => self::siteLanguageFirst($copies, $record));
    }

    /**
     * The first copy gives the window its names and places, so it is the one in the site's own language.
     *
     * @param  Collection<int, Navigation>  $copies
     * @return Collection<int, Navigation>
     */
    private static function siteLanguageFirst(Collection $copies, Pageable $record): Collection
    {
        $site = $record instanceof Model ? $record->loadMissing('site')->getRelation('site') : null;
        $languageId = $site instanceof Site ? $site->language_id : null;

        return $copies->sortBy(static fn (Navigation $menu): bool => $menu->language_id !== $languageId)->values();
    }

    /**
     * The first copy the person may edit, or the first when there is none.
     *
     * @param  Collection<int, Navigation>  $copies
     */
    private static function copyToOpen(Collection $copies): Navigation
    {
        return $copies->first(static fn (Navigation $menu): bool => NavigationResource::canEdit($menu)) ?? $copies->firstOrFail();
    }
}
