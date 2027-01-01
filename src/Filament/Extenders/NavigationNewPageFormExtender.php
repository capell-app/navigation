<?php

declare(strict_types=1);

namespace Capell\Navigation\Filament\Extenders;

use Capell\Admin\Contracts\Extenders\NewPageFormExtender;
use Capell\Core\Models\Page;
use Capell\Navigation\Actions\AddPageToNavigationAction;
use Capell\Navigation\Filament\Components\Page\PageMenusSummary;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\NavigationPlaces;
use Capell\Navigation\Support\PageMenuAccess;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Override;

/**
 * "Show in menu" on the New page form: an optional menu of the chosen site that the person
 * may put pages into, and where in it the new page goes. Hidden when there is none; a person who may not
 * put pages into the site's menus reads whom to ask.
 */
final class NavigationNewPageFormExtender implements NewPageFormExtender
{
    public const string FIELD = 'navigation_menu_id';

    public const string PLACE_FIELD = 'navigation_menu_place';

    #[Override]
    public function fields(): array
    {
        return [
            Select::make(self::FIELD)
                ->label(__('capell-navigation::generic.show_in_menu'))
                ->placeholder(__('capell-navigation::generic.show_in_menu_none'))
                ->options(fn (Get $get): array => $this->menuOptions($get('site_id'), $get('language_id')))
                ->visible(fn (Get $get): bool => $this->menuOptions($get('site_id'), $get('language_id')) !== [])
                ->live()
                // A place belongs to the menu it was chosen in.
                ->afterStateUpdated(static fn (Set $set): mixed => $set(self::PLACE_FIELD, NavigationPlaces::END))
                ->native(false),
            Text::make(__('capell-navigation::generic.ask_for_menu_new_page'))
                ->color('gray')
                ->visible(fn (Get $get): bool => $this->mustAsk($get('site_id'), $get('language_id'))),
            ...PageMenusSummary::placeFields(null, fn (Get $get): ?Navigation => $this->menu($get(self::FIELD), $get('site_id'), $get('language_id')), self::PLACE_FIELD),
        ];
    }

    #[Override]
    public function created(Page $page, array $data): void
    {
        if (filter_var($data[self::FIELD] ?? null, FILTER_VALIDATE_INT) === false) {
            return;
        }

        $menu = $this->menu($data[self::FIELD], $page->site_id, $data['language_id'] ?? null);

        throw_unless($menu instanceof Navigation, ValidationException::withMessages([
            self::FIELD => __('capell-navigation::generic.show_in_menu_missing'),
        ]));

        $actor = auth()->user();

        $place = $data[self::PLACE_FIELD] ?? null;

        if (! AddPageToNavigationAction::run($page, $menu, actor: $actor instanceof Authenticatable ? $actor : null, place: is_string($place) ? $place : NavigationPlaces::END)) {
            Notification::make()->warning()->title(__('capell-navigation::generic.place_gone'))->send();
        }
    }

    /**
     * Only a menu this form offers for the site may be used.
     */
    private function menu(mixed $menuId, mixed $siteId, mixed $languageId): ?Navigation
    {
        $menuId = filter_var($menuId, FILTER_VALIDATE_INT);

        return $menuId !== false && array_key_exists($menuId, $this->menuOptions($siteId, $languageId))
            ? Navigation::query()->find($menuId)
            : null;
    }

    /**
     * Menus of the site, in the chosen language or shared by every language, that the
     * signed-in person may put a new page into.
     *
     * @return array<int, string>
     */
    private function menuOptions(mixed $siteId, mixed $languageId): array
    {
        $siteId = filter_var($siteId, FILTER_VALIDATE_INT);

        if ($siteId === false) {
            return [];
        }

        return $this->menusOf($siteId, $languageId)
            ->filter(fn (Navigation $menu): bool => PageMenuAccess::allowsNewPage(auth()->user(), $menu))
            ->mapWithKeys(fn (Navigation $menu): array => [$menu->id => (string) ($menu->name ?: $menu->key)])
            ->all();
    }

    /** The site has menus, and the person may put a page into none of them. */
    private function mustAsk(mixed $siteId, mixed $languageId): bool
    {
        $siteId = filter_var($siteId, FILTER_VALIDATE_INT);

        return $siteId !== false && $this->menuOptions($siteId, $languageId) === [] && $this->menusOf($siteId, $languageId)->isNotEmpty();
    }

    /** @return Collection<int, Navigation> */
    private function menusOf(int $siteId, mixed $languageId): Collection
    {
        $languageId = filter_var($languageId, FILTER_VALIDATE_INT);

        return Navigation::query()
            ->where('site_id', $siteId)
            ->when($languageId !== false, fn ($query) => $query->where(fn ($query) => $query->where('language_id', $languageId)->orWhereNull('language_id')))
            ->orderBy('name')
            ->get();
    }
}
