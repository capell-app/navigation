<?php

declare(strict_types=1);

namespace Capell\Navigation\Filament\Resources\Navigations;

use BackedEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Filament\Concerns\HasConfiguredForm;
use Capell\Admin\Filament\Concerns\HasConfiguredTable;
use Capell\Admin\Filament\Concerns\HasNavigationBadge;
use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\ListKitChart;
use Capell\Admin\Filament\ListKit\ListKitTile;
use Capell\Admin\Support\SiteScope;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Navigation\Filament\Resources\Navigations\Pages\CreateNavigation;
use Capell\Navigation\Filament\Resources\Navigations\Pages\EditNavigation;
use Capell\Navigation\Filament\Resources\Navigations\Pages\ListNavigations;
use Capell\Navigation\Filament\Resources\Navigations\Schemas\NavigationForm;
use Capell\Navigation\Filament\Resources\Navigations\Tables\NavigationsTable;
use Capell\Navigation\Models\Navigation;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Override;

class NavigationResource extends Resource implements DeclaresListKit
{
    use HasConfiguredForm;
    use HasConfiguredTable;
    use HasNavigationBadge;

    protected static ?string $slug = 'navigation/navigations';

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = true;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBars3;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Bars3;

    protected static string $formConfigurator = NavigationForm::class;

    protected static string $tableConfigurator = NavigationsTable::class;

    protected static ?int $navigationSort = 6;

    #[Override]
    public static function form(Schema $configurator): Schema
    {
        return static::getFormConfigurator()::configure($configurator);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return static::getTableConfigurator()::configure($table);
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return __('capell-navigation::generic.menus');
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return __('capell-navigation::generic.menu');
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) (__('capell-navigation::generic.menus'));
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Website;
    }

    #[Override]
    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return config('capell-admin.resources.navigation.icon', static::$navigationIcon);
    }

    #[Override]
    public static function getActiveNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return config('capell-admin.resources.navigation.active_icon', static::$activeNavigationIcon);
    }

    /**
     * @return class-string<Navigation>
     */
    #[Override]
    public static function getModel(): string
    {
        return Navigation::class;
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return self::applySiteScope(parent::getEloquentQuery())
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }

    /**
     * The menus the list shows the actor: their sites only, without deleted menus (the
     * table hides them until the deleted filter is used) and without menus of a deleted site.
     *
     * @return Builder<Model>
     */
    #[Override]
    public static function listKitQuery(): Builder
    {
        return static::getEloquentQuery()
            ->setEagerLoads([])
            ->whereNull((new Navigation)->qualifyColumn('deleted_at'))
            ->where(
                fn (Builder $query): Builder => $query->whereNull('site_id')->orWhereHas('site'),
            );
    }

    #[Override]
    public static function listKitTiles(): array
    {
        return [
            ListKitTile::make('total')
                ->label(__('capell-navigation::navigation.list_kit.total'))
                ->icon('heroicon-o-bars-3'),
            ListKitTile::make('live')
                ->label(__('capell-navigation::navigation.list_kit.live'))
                ->icon('heroicon-o-signal')
                ->color('success')
                ->query(fn (Builder $query): Builder => static::whereLive($query))
                ->filters(['publish_state' => ['value' => 'live']]),
            ListKitTile::make('not_live')
                ->label(__('capell-navigation::navigation.list_kit.not_live'))
                ->icon('heroicon-o-eye-slash')
                ->color('warning')
                ->query(fn (Builder $query): Builder => static::whereNotLive($query))
                ->filters(['publish_state' => ['value' => 'not_live']]),
            ListKitTile::make('empty')
                ->label(__('capell-navigation::navigation.list_kit.empty'))
                ->icon('heroicon-o-inbox')
                ->color('gray')
                ->query(fn (Builder $query): Builder => static::whereEmpty($query))
                ->filters(['empty' => ['isActive' => true]]),
        ];
    }

    #[Override]
    public static function listKitChart(): ?ListKitChart
    {
        return null;
    }

    /**
     * Menus visitors can see now: published and not yet expired.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function whereLive(Builder $query): Builder
    {
        return $query->where(fn (Builder $query): Builder => $query->publishedDate());
    }

    /**
     * Menus visitors cannot see: drafts, scheduled menus and expired menus.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function whereNotLive(Builder $query): Builder
    {
        return $query->whereNot(fn (Builder $query): Builder => $query->publishedDate());
    }

    /**
     * Menus with no items yet.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function whereEmpty(Builder $query): Builder
    {
        $column = (new Navigation)->qualifyColumn('items');

        // Items are saved as a list or an object keyed by item. JSON length differs between
        // databases for an object, and PostgreSQL refuses it, so match the empty forms.
        return $query->where(
            fn (Builder $query): Builder => $query->whereNull($column)
                ->orWhereLike($column, '[]')
                ->orWhereLike($column, '{}'),
        );
    }

    #[Override]
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'key'];
    }

    #[Override]
    public static function getGlobalSearchResultTitle(Model $record): string|Htmlable
    {
        /** @var Navigation $record */
        return (string) $record->name;
    }

    #[Override]
    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return self::applySiteScope(parent::getGlobalSearchEloquentQuery())
            ->with([
                'site' => fn (BuilderContract $query): BuilderContract => $query->select(['id', 'name']),
            ])
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }

    /** @return array<string, string> */
    #[Override]
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof Navigation) {
            return [];
        }

        $details = [];

        if ($record->site !== null) {
            $details[__('capell-admin::generic.site')] = $record->site->name;
        }

        return $details;
    }

    #[Override]
    public static function getPages(): array
    {
        $pages = parent::getPages();

        $pages['index'] = ListNavigations::route('/');
        $pages['create'] = CreateNavigation::route('/create');
        $pages['edit'] = EditNavigation::route('/{record}/edit');

        return $pages;
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    private static function applySiteScope(Builder $query): Builder
    {
        $actor = auth()->user();

        if (! $actor instanceof Authenticatable || SiteScope::isGlobalActor($actor)) {
            return $query;
        }

        $assignedSiteIds = resolve(UserAccess::class)->assignedSiteIds($actor);

        return $query->where(function (Builder $query) use ($assignedSiteIds): void {
            $query->whereNull('site_id');

            if ($assignedSiteIds->isNotEmpty()) {
                $query->orWhereIn('site_id', $assignedSiteIds);
            }
        });
    }
}
