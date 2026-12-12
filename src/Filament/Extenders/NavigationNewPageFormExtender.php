<?php

declare(strict_types=1);

namespace Capell\Navigation\Filament\Extenders;

use Capell\Admin\Contracts\Extenders\NewPageFormExtender;
use Capell\Core\Models\Page;
use Capell\Navigation\Actions\AddPageToNavigationAction;
use Capell\Navigation\Models\Navigation;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Override;

/**
 * "Show in menu" on the New page form: an optional menu of the chosen site that the person
 * may update, and the new page is added to the end of it. Hidden when there is none.
 */
final class NavigationNewPageFormExtender implements NewPageFormExtender
{
    public const string FIELD = 'navigation_menu_id';

    #[Override]
    public function fields(): array
    {
        return [
            Select::make(self::FIELD)
                ->label(__('capell-navigation::generic.show_in_menu'))
                ->placeholder(__('capell-navigation::generic.show_in_menu_none'))
                ->options(fn (Get $get): array => $this->menuOptions($get('site_id'), $get('language_id')))
                ->visible(fn (Get $get): bool => $this->menuOptions($get('site_id'), $get('language_id')) !== [])
                ->native(false),
        ];
    }

    #[Override]
    public function created(Page $page, array $data): void
    {
        $menuId = filter_var($data[self::FIELD] ?? null, FILTER_VALIDATE_INT);

        if ($menuId === false) {
            return;
        }

        // Only a menu this form offered for the page's site may be used.
        $menu = array_key_exists($menuId, $this->menuOptions($page->site_id, $data['language_id'] ?? null))
            ? Navigation::query()->find($menuId)
            : null;

        throw_unless($menu instanceof Navigation, ValidationException::withMessages([
            self::FIELD => __('capell-navigation::generic.show_in_menu_missing'),
        ]));

        $actor = auth()->user();

        AddPageToNavigationAction::run($page, $menu, actor: $actor instanceof Authenticatable ? $actor : null);
    }

    /**
     * Menus of the site, in the chosen language or shared by every language, that the
     * signed-in person may update.
     *
     * @return array<int, string>
     */
    private function menuOptions(mixed $siteId, mixed $languageId): array
    {
        $siteId = filter_var($siteId, FILTER_VALIDATE_INT);

        if ($siteId === false) {
            return [];
        }

        $languageId = filter_var($languageId, FILTER_VALIDATE_INT);

        return Navigation::query()
            ->where('site_id', $siteId)
            ->when($languageId !== false, fn ($query) => $query->where(fn ($query) => $query->where('language_id', $languageId)->orWhereNull('language_id')))
            ->orderBy('name')
            ->get()
            ->filter(fn (Navigation $menu): bool => Gate::allows('update', $menu))
            ->mapWithKeys(fn (Navigation $menu): array => [$menu->id => (string) ($menu->name ?: $menu->key)])
            ->all();
    }
}
