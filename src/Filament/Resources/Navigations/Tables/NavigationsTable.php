<?php

declare(strict_types=1);

namespace Capell\Navigation\Filament\Resources\Navigations\Tables;

use Capell\Admin\Filament\Components\Tables\Actions\EditAction;
use Capell\Admin\Filament\Components\Tables\Actions\ReplicateAction;
use Capell\Admin\Filament\Components\Tables\Columns\DateColumn;
use Capell\Admin\Filament\Components\Tables\Columns\IdentifierColumn;
use Capell\Admin\Filament\Components\Tables\Columns\LanguageColumn;
use Capell\Admin\Filament\Components\Tables\Columns\NameColumn;
use Capell\Admin\Filament\Components\Tables\Columns\SiteColumn;
use Capell\Admin\Filament\Contracts\TableConfigurator;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Capell\Navigation\Actions\BuildNavigationCopyDataAction;
use Capell\Navigation\Actions\ReorderNavigationItemsAction;
use Capell\Navigation\Filament\Components\Forms\Navigation\MenuItemList;
use Capell\Navigation\Filament\Components\Tables\Columns\Navigation\NavigationItemsColumn;
use Capell\Navigation\Filament\Resources\Navigations\NavigationResource;
use Capell\Navigation\Filament\Resources\Navigations\Pages\ListNavigations;
use Capell\Navigation\Models\Navigation;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Override;

class NavigationsTable implements TableConfigurator
{
    #[Override]
    public static function configure(Table $table): Table
    {
        return ListKit::collapsibleFilters($table)
            ->emptyStateHeading(__('capell-navigation::generic.navigations_empty'))
            ->modifyQueryUsing(
                fn (Builder $query): Builder => $query->with([
                    'creator',
                    'editor',
                    'language',
                    'site',
                    'type',
                ])
                    ->where(
                        fn (BuilderContract $query): BuilderContract => $query->whereNull('site_id')
                            ->orWhereHas('site'),
                    )
                    ->withoutGlobalScopes([
                        SoftDeletingScope::class,
                    ]),
            )
            ->defaultSort('name')
            ->columns(static::getTableColumns())
            ->filters(static::getTableFilters())
            ->recordActions([
                static::reorderAction(),
                EditAction::make('edit'),
                ActionGroup::make([
                    ReplicateAction::make('replicate')
                        ->mutateRecordDataUsing(fn (Navigation $record, array $data): array => BuildNavigationCopyDataAction::run($record, $data)),
                    DeleteAction::make('delete')
                        ->modalHeading(__('capell-navigation::navigation.delete_modal.heading'))
                        ->modalDescription(__('capell-navigation::navigation.delete_modal.description')),
                ])
                    ->color('gray'),
            ])
            ->toolbarActions([
                DeleteBulkAction::make('delete')
                    ->authorizeIndividualRecords('delete')
                    ->modalHeading(__('capell-navigation::navigation.delete_bulk_modal.heading'))
                    ->modalDescription(__('capell-navigation::navigation.delete_bulk_modal.description')),
                ForceDeleteBulkAction::make('forceDelete')
                    ->authorizeIndividualRecords('forceDelete')
                    ->modalHeading(__('capell-navigation::navigation.force_delete_bulk_modal.heading'))
                    ->modalDescription(__('capell-navigation::navigation.force_delete_bulk_modal.description')),
                RestoreBulkAction::make('restore')
                    ->authorizeIndividualRecords('restore'),
            ]);
    }

    /**
     * The one place to change a menu's order: a slide-over with only the item
     * tree, so dragging is all it does. Items are added and edited on the menu.
     */
    public static function reorderAction(): Action
    {
        return Action::make('reorder')
            ->label(__('capell-navigation::navigation.reorder.action'))
            ->icon(Heroicon::OutlinedBars3)
            ->color('gray')
            ->slideOver()
            ->modalHeading(fn (Navigation $record): string => (string) __('capell-navigation::navigation.reorder.heading', ['name' => $record->name]))
            ->modalDescription(__('capell-navigation::navigation.reorder.description'))
            ->authorize('update')
            ->hidden(fn (Navigation $record): bool => $record->trashed())
            ->fillForm(fn (Navigation $record): array => ['items' => ReorderNavigationItemsAction::treeFor($record)])
            ->schema([
                MenuItemList::make('items')
                    ->hiddenLabel()
                    ->labelKey('label')
                    ->childrenKey('children')
                    ->rulers()
                    ->addable(false)
                    ->editable(false)
                    ->deletable(false)
                    ->reorderable()
                    ->indentable()
                    ->moveable(),
            ])
            ->action(function (Navigation $record, array $data): void {
                ReorderNavigationItemsAction::run($record, is_array($data['items'] ?? null) ? $data['items'] : []);

                Notification::make()
                    ->success()
                    ->title(__('capell-navigation::navigation.reorder.saved'))
                    ->send();
            });
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function getTableColumns(): array
    {
        return [
            IdentifierColumn::make('id'),
            NameColumn::make('name')
                ->searchable()
                ->sortable()
                ->description(fn (Navigation $record): string => $record->key),
            NavigationItemsColumn::make('items'),
            TextColumn::make('items_count')
                ->label(__('capell-admin::table.total_items'))
                ->getStateUsing(fn (Navigation $record): int => $record->items !== null ? count($record->items) : 0)
                ->alignCenter()
                ->numeric()
                ->toggleable(),
            SiteColumn::make('site.name')
                ->hidden(
                    fn (ListNavigations $livewire): bool => (bool) $livewire->activeTab,
                ),
            LanguageColumn::make('language')
                ->hidden(
                    fn (ListNavigations $livewire): bool => isset($livewire->getTableFilterState('filter')['language_id']) && $livewire->getTableFilterState('filter')['language_id'] !== '',
                )
                ->toggleable(),
            TextColumn::make('meta.component')
                ->label(__('capell-admin::table.component'))
                ->searchable()
                ->toggleable(isToggledHiddenByDefault: true),
            DateColumn::make('created_at'),
            DateColumn::make('updated_at'),
            DateColumn::make('deleted_at'),
        ];
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function getTableFilters(): array
    {
        return [
            Filter::make('filter')
                ->columns(['default' => 1, 'md' => 2, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Select::make('site_id')
                        ->label(__('capell-admin::form.site'))
                        ->reactive()
                        ->options(static fn (): array => SiteAccess::current()->query(Site::class)->excludingPreview()->ordered()->pluck('name', 'id')->all()),

                    Select::make('language_id')
                        ->label(__('capell-admin::table.language'))
                        ->options(function (Get $get): array {
                            /** @var class-string<Language> $model */
                            $model = Language::class;

                            return $model::query()
                                ->when(
                                    $get('data.site_id', true),
                                    fn (Builder $query, int $site_id): Builder => $query->whereHas(
                                        'sites',
                                        fn (BuilderContract $query): BuilderContract => $query->where(TableName::resolve('sites') . '.id', $site_id),
                                    ),
                                )
                                ->ordered()
                                ->pluck('name', 'id')
                                ->toArray();
                        }),

                    Select::make('key')
                        ->label(__('capell-admin::table.key'))
                        ->options(fn (Get $get): array => NavigationResource::listKitQuery()->select(['key'])
                            ->when(
                                $get('data.site_id', true),
                                fn (Builder $query, mixed $site_id): Builder => $query->where('site_id', $site_id),
                            )
                            ->when(
                                $get('data.language_id', true),
                                fn (Builder $query, mixed $language_id): Builder => $query->where('language_id', $language_id),
                            )
                            ->groupBy('key')
                            ->orderBy('key')
                            ->pluck('key', 'key')
                            ->toArray()),
                ])
                ->indicateUsing(function (array $data): array {
                    $indicators = [];

                    if (isset($data['site_id']) && $data['site_id'] !== '') {
                        $indicators['site_id'] = __(
                            'capell-admin::filter.site',
                            ['search' => SiteAccess::current()->query(Site::class)->find((int) $data['site_id'], ['name'])?->name],
                        );
                    }

                    if (isset($data['language_id']) && $data['language_id'] !== '') {
                        /** @var class-string<Language> $model */
                        $model = Language::class;

                        $indicators['language_id'] = __(
                            'capell-admin::filter.language',
                            ['search' => $model::query()->find((int) $data['language_id'], ['name'])?->name],
                        );
                    }

                    if (isset($data['key']) && $data['key'] !== '') {
                        $indicators['key'] = __(
                            'capell-admin::filter.key',
                            ['search' => $data['key']],
                        );
                    }

                    return $indicators;
                })
                ->query(function (Builder $query, array $data): void {
                    $query->when($data['language_id'], fn (Builder $query) => $query->where('language_id', $data['language_id']))
                        ->when($data['site_id'], fn (Builder $query) => $query->where('site_id', $data['site_id']))
                        ->when($data['key'], fn (Builder $query) => $query->where('key', $data['key']));
                }),

            SelectFilter::make('publish_state')
                ->label(__('capell-navigation::navigation.list_kit.publish_state'))
                ->options([
                    'live' => __('capell-navigation::navigation.list_kit.live'),
                    'not_live' => __('capell-navigation::navigation.list_kit.not_live'),
                ])
                ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                    'live' => NavigationResource::whereLive($query),
                    'not_live' => NavigationResource::whereNotLive($query),
                    default => $query,
                }),

            Filter::make('empty')
                ->label(__('capell-navigation::navigation.list_kit.empty_filter'))
                ->toggle()
                ->query(fn (Builder $query): Builder => NavigationResource::whereEmpty($query)),

            TrashedFilter::make(),
        ];
    }
}
