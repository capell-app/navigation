<?php

declare(strict_types=1);

namespace Capell\Navigation\Filament\Configurators\Navigations;

use BackedEnum;
use Capell\Admin\Contracts\ConfiguratorInterface;
use Capell\Admin\Contracts\ConfiguratorTypeEnumInterface;
use Capell\Admin\Enums\SchemaExtenderEnum;
use Capell\Admin\Filament\Components\Forms\FixedWidthSidebar;
use Capell\Admin\Filament\Components\Forms\IconPicker;
use Capell\Admin\Filament\Components\Forms\LanguageSelect;
use Capell\Admin\Filament\Components\Forms\NameInput;
use Capell\Admin\Filament\Components\Forms\PublishSchema;
use Capell\Admin\Filament\Components\Forms\SiteSelect;
use Capell\Admin\Filament\Concerns\HasConfigurator;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\PageVariationEnum;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\CapellCoreHelper;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Slug\SlugGenerator;
use Capell\Core\Support\TableName;
use Capell\Navigation\Actions\BuildNavigationStarterItemsAction;
use Capell\Navigation\Actions\CheckSavedNavigationItemsAction;
use Capell\Navigation\Data\NavigationItemData;
use Capell\Navigation\Data\NavigationStarterRequestData;
use Capell\Navigation\Enums\NavigationConfiguratorTypeEnum;
use Capell\Navigation\Enums\NavigationDropdownLayout;
use Capell\Navigation\Enums\NavigationHandle;
use Capell\Navigation\Enums\NavigationItemActiveMode;
use Capell\Navigation\Enums\NavigationItemTarget;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Enums\NavigationItemVisibility;
use Capell\Navigation\Enums\NavigationPurpose;
use Capell\Navigation\Filament\Components\Forms\Navigation\MenuItemList;
use Capell\Navigation\Filament\Components\Forms\Navigation\PageItemTypes;
use Capell\Navigation\Filament\Components\Forms\Navigation\TypeSelect;
use Capell\Navigation\Filament\Resources\Navigations\NavigationResource;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\PageInLanguage;
use Capell\Navigation\Support\Registry\NavigationHandleRegistry;
use Capell\Navigation\Support\SafeUrl;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema as DatabaseSchema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Unique;
use Livewire\Component as LivewireComponent;
use Saade\FilamentAdjacencyList\Forms\Components\AdjacencyList;

class DefaultNavigationConfigurator implements ConfiguratorInterface
{
    use HasConfigurator;

    protected static ConfiguratorTypeEnumInterface $configuratorType = NavigationConfiguratorTypeEnum::Navigation;

    /**
     * @return iterable<int, mixed>
     */
    public static function getExtenders(): iterable
    {
        return app()->tagged(SchemaExtenderEnum::Navigation->value);
    }

    /**
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    public function make(Schema $configurator): array
    {
        return match ($configurator->getOperation()) {
            'createOption' => $this->getNewMenuFormSchema($configurator),
            'replicate' => $this->getCreateOptionFormSchema($configurator),
            'editOption' => $this->getEditOptionFormSchema($configurator),
            default => $this->getFormSchema($configurator),
        };
    }

    /**
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    protected function getFormSchema(Schema $configurator): array
    {
        return [
            FixedWidthSidebar::make()
                ->mainSchema($this->getMainFormSchema())
                ->sidebarSchema(
                    [
                        ...$this->publishPanel($configurator),
                        ...$this->getSettingsFormSchema($configurator),
                    ],
                    contained: true,
                ),
        ];
    }

    /**
     * The WordPress-style publish panel, pinned to the top of the navigation
     * editor sidebar. Edit only — on create there is no record to act on yet, so
     * the slim inline publish-date field in the settings schema covers that case.
     *
     * @return array<int, Livewire>
     */
    protected function publishPanel(Schema $configurator): array
    {
        $record = $configurator->getRecord();

        if ($configurator->getOperation() !== 'edit' || ! $record instanceof Navigation) {
            return [];
        }

        $key = $record->getKey();

        return [
            Livewire::make(PublishStatusPanel::class, [
                'recordClass' => Navigation::class,
                'recordId' => is_scalar($key) ? (int) $key : 0,
            ]),
        ];
    }

    /**
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    protected function getMainFormSchema(): array
    {
        /** @var view-string $impactPreviewView */
        $impactPreviewView = 'capell-navigation::filament.forms.navigation-impact-preview';

        return [
            Tabs::make()
                ->tabs([
                    Tab::make(__('capell-admin::form.items'))
                        ->icon(Heroicon::Bars3)
                        ->schema([
                            $this->getStarterSection(),
                            $this->getNavigationItemsField(),
                            SchemaActions::make([
                                Action::make('check_saved_items')
                                    ->label(__('capell-navigation::generic.saved_items_check'))
                                    ->color('gray')
                                    ->modalHeading(__('capell-navigation::generic.saved_items_check'))
                                    ->modalDescription(__('capell-navigation::generic.saved_items_scope'))
                                    ->authorize('update')
                                    ->modalSubmitAction(false)
                                    ->modalContent(fn (Navigation $record): ViewContract => view('capell-navigation::filament.forms.saved-items-check', [
                                        'rows' => CheckSavedNavigationItemsAction::run($record),
                                    ])),
                            ])->key('savedItemActions')->hiddenOn(['create', 'createOption', 'replicate']),
                        ]),
                    Tab::make(__('capell-admin::form.settings'))
                        ->icon(Heroicon::OutlinedCog6Tooth)
                        ->statePath('meta')
                        ->schema([
                            Section::make(__('capell-navigation::generic.component_overrides'))
                                ->description(__('capell-navigation::generic.component_overrides_info'))
                                ->columns()
                                ->columnSpanFull()
                                ->collapsible()
                                ->collapsed(fn (Get $get): bool => blank($get('component')) && blank($get('component_item')))
                                ->schema([
                                    TextInput::make('component')
                                        ->label(__('capell-admin::form.component'))
                                        ->helperText(__('capell-admin::generic.menu_component_info'))
                                        ->placeholder('capell::list'),
                                    TextInput::make('component_item')
                                        ->label(__('capell-admin::form.component_item'))
                                        ->helperText(__('capell-admin::generic.menu_component_item_info'))
                                        ->placeholder('capell::list.item'),
                                ]),
                        ]),
                ]),
            Section::make()
                ->compact()
                ->columnSpanFull()
                ->hiddenOn(['create', 'createOption', 'replicate'])
                ->schema([
                    View::make($impactPreviewView)
                        ->viewData(fn (Get $get): array => [
                            'siteId' => $this->stateId($get('site_id')),
                            'languageId' => $this->stateId($get('language_id')),
                        ])
                        ->columnSpanFull(),
                ]),
        ];
    }

    /**
     * The empty-item state.
     *
     * Three starting points, none of which produces a special menu type: each
     * one leaves ordinary items the editor can rename, reorder, nest, or
     * delete. Disappears as soon as the menu has an item.
     */
    protected function getStarterSection(): Section
    {
        return Section::make(__('capell-navigation::generic.starter_empty_heading'))
            ->description(__('capell-navigation::generic.starter_empty_description'))
            ->columnSpanFull()
            ->visible(fn (Get $get): bool => $this->itemsAreEmpty($get('items')))
            ->schema([
                SchemaActions::make([
                    Action::make('start_with_page')
                        ->label(__('capell-navigation::generic.starter_with_page'))
                        ->icon(Heroicon::OutlinedDocumentText)
                        // The same window as "Add menu item": a row without a page helps nobody.
                        ->action(function (Action $action, LivewireComponent $livewire): void {
                            $list = $this->menuItemListBeside($action);

                            if ($list instanceof MenuItemList && method_exists($livewire, 'replaceMountedAction')) {
                                $livewire->replaceMountedAction('add', ['statePath' => $list->getStatePath()], ['schemaComponent' => $list->getKey()]);
                            }
                        }),

                    Action::make('start_with_link')
                        ->label(__('capell-navigation::generic.starter_with_link'))
                        ->icon(Heroicon::OutlinedLink)
                        ->color('gray')
                        ->action(fn (Set $set): null => $this->applyBlankLinkStarter($set)),

                    Action::make('start_from_published_pages')
                        ->label(__('capell-navigation::generic.starter_from_pages'))
                        ->icon(Heroicon::OutlinedSquares2x2)
                        ->color('gray')
                        ->tooltip(__('capell-navigation::generic.starter_from_pages_info'))
                        ->action(fn (Get $get, Set $set): null => $this->applyPublishedPagesStarter($get, $set)),
                ])->key('starterActions'),
            ]);
    }

    protected function applyBlankLinkStarter(Set $set): null
    {
        $set('items', $this->blankLinkItems());

        return null;
    }

    /**
     * Fill the item list from the site's published top-level pages.
     */
    protected function applyPublishedPagesStarter(Get $get, Set $set): null
    {
        $siteId = $this->stateId($get('site_id'));

        if ($siteId === null) {
            Notification::make()
                ->warning()
                ->title(__('capell-navigation::generic.starter_from_pages_site_required'))
                ->send();

            return null;
        }

        $starter = BuildNavigationStarterItemsAction::run(
            NavigationStarterRequestData::fromState($siteId, $get('language_id')),
        );

        if ($starter->isEmpty()) {
            Notification::make()
                ->warning()
                ->title(__('capell-navigation::generic.starter_from_pages_none'))
                ->send();

            return null;
        }

        $set('items', $starter->items);

        Notification::make()
            ->success()
            ->title(__('capell-navigation::generic.starter_from_pages_added', ['count' => $starter->pageCount]))
            ->send();

        return null;
    }

    /**
     * The navigation settings sidebar.
     *
     * Purpose leads: an editor picks Main, Footer, Sub-footer, or Custom and
     * the built-in key, suggested name, and current site/language follow from
     * that choice. The key control only surfaces when the editor actually has
     * a decision to make - a custom key, or a derived key that already exists
     * for this site and language and would otherwise fail validation silently.
     * Blueprint and scheduling sit under Advanced until their state needs
     * attention.
     *
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    protected function getSettingsFormSchema(Schema $configurator): array
    {
        $isCreating = $this->isCreateOperation($configurator);
        $purpose = $isCreating ? $this->startingPurpose($configurator) : null;

        return [
            ...$this->getPurposeField($purpose, $configurator),

            NameInput::make('name')
                ->required()
                ->default($purpose?->defaultName())
                ->afterStateUpdatedJs(function (string $operation): string {
                    if (! in_array($operation, ['create', 'createOption', 'replicate'], true)) {
                        return '';
                    }

                    $slugify = SlugGenerator::slugifyState("\$state ?? ''", 'key');
                    $customPurpose = NavigationPurpose::Custom->value;

                    // Only a custom menu derives its key from the name; the
                    // built-in purposes own their key.
                    return <<<JS
                        if (\$get('purpose') === '{$customPurpose}') {
                            {$slugify}
                        }
                    JS;
                }),

            $this->getKeyField($configurator, $purpose),

            SiteSelect::make('site_id')
                ->default(fn (LivewireComponent $livewire): ?int => $this->creationSiteId($livewire))
                ->required()
                ->reactive()
                ->afterStateUpdated(function (mixed $state, Set $set) use ($isCreating): void {
                    if (! $isCreating) {
                        return;
                    }

                    $set('language_id', $this->defaultLanguageId($this->stateId($state)));
                }),

            LanguageSelect::make('language_id')
                ->reactive()
                ->withRelationship()
                ->default(fn (Get $get): ?int => $isCreating
                    ? $this->defaultLanguageId($this->stateId($get('site_id')))
                    : null)
                ->modifyRelationQueryUsing(
                    fn (Builder $query, Get $get): Builder => $query->when(
                        $get('site_id'),
                        fn (BuilderContract $query, int $siteId): Builder => $query->whereHas(
                            'sites',
                            fn (BuilderContract $query): BuilderContract => $query->where(TableName::resolve('sites') . '.id', $siteId),
                        ),
                    ),
                ),

            Section::make(__('capell-navigation::generic.advanced'))
                ->description(__('capell-navigation::generic.advanced_info'))
                ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                ->collapsible()
                ->collapsed(fn (Get $get): bool => ! $this->advancedRequiresAttention($get, $configurator))
                ->schema([
                    TypeSelect::make('blueprint_id')
                        ->live()
                        ->withRelation()
                        ->when(
                            $configurator->isCreating(),
                            fn (TypeSelect $component): TypeSelect => $component->withCreateForm(),
                            fn (TypeSelect $component): TypeSelect => $component->withEditForm(),
                        ),

                    PublishSchema::make($configurator),
                ]),
        ];
    }

    /**
     * The purpose selector. Creation only - an existing navigation's key is
     * already rendered by a theme, so its purpose is not a free choice.
     *
     * @return array<int, ToggleButtons>
     */
    protected function getPurposeField(?NavigationPurpose $purpose, Schema $configurator): array
    {
        if (! $purpose instanceof NavigationPurpose) {
            return [];
        }

        return [
            ToggleButtons::make('purpose')
                ->label(__('capell-navigation::generic.purpose'))
                ->helperText(__('capell-navigation::generic.purpose_info'))
                ->options(NavigationPurpose::class)
                ->inline()
                ->columnSpanFull()
                ->default($purpose->value)
                ->dehydrated(false)
                ->disabled($configurator->getOperation() === 'replicate')
                ->live()
                ->afterStateHydrated(fn (Set $set): mixed => $set('purpose', $purpose->value))
                ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                    $purpose = $this->purposeFromState($state);

                    if (! $purpose instanceof NavigationPurpose) {
                        return;
                    }

                    $handle = $purpose->handle();

                    $nameIsDerived = $this->nameIsDerived($get('name'));

                    if (! $handle instanceof NavigationHandle) {
                        $set('key', null);

                        if ($nameIsDerived) {
                            $set('name', null);
                        }

                        return;
                    }

                    $set('key', $handle->value);

                    if ($nameIsDerived) {
                        $set('name', $purpose->defaultName());
                    }
                }),
        ];
    }

    /**
     * The navigation key.
     *
     * Hidden while a built-in purpose derives it, but still dehydrated and
     * validated so the unique-per-site-and-language rule keeps working. It
     * reappears the moment the derived key would collide, so the editor sees
     * the conflict rather than an error attached to an invisible field.
     */
    protected function getKeyField(Schema $configurator, ?NavigationPurpose $purpose): Select
    {
        $isCreating = $purpose instanceof NavigationPurpose;

        return Select::make('key')
            ->required()
            ->default($purpose?->handle()?->value)
            ->hidden(fn (Get $get): bool => $isCreating && $this->keyIsDerived($get))
            ->dehydratedWhenHidden()
            ->options(fn (Get $get, ?Model $record): array => $this->navigationKeyOptions($record, $get('key')))
            ->searchable()
            ->getSearchResultsUsing(fn (string $search, Get $get, ?Model $record): array => $this->navigationKeySearchResults($search, $record, $get('key')))
            ->allowHtml(false)
            ->unique(
                column: 'key',
                ignoreRecord: $configurator->getOperation() !== 'replicate',
                modifyRuleUsing: function (Unique $rule, Get $get): Unique {
                    $languageId = $this->uniqueRuleValue($get('language_id'));

                    return $rule
                        ->withoutTrashed()
                        ->where('site_id', $this->uniqueRuleValue($get('site_id')))
                        ->when(
                            $languageId !== null,
                            fn (Unique $query): Unique => $query->where('language_id', $languageId),
                            fn (Unique $query): Unique => $query->whereNull('language_id'),
                        );
                },
            )
            // The message holds a link. Everything else in it is escaped.
            ->allowHtmlValidationMessages()
            ->validationMessages(['unique' => fn (Get $get): string => $this->keyTakenMessage($get)])
            ->label(__('capell-admin::table.key'))
            ->helperText(__('capell-navigation::generic.key_info'));
    }

    protected function getNavigationItemsField(string $navigationFieldsKey = 'navigationTypeFields'): MenuItemList
    {
        return MenuItemList::make('items')
            ->label(__('capell-admin::form.navigation_items'))
            ->hiddenLabel()
            ->labelKey('label')
            ->columnSpanFull()
            ->childrenKey('children')
            ->rulers()
            ->collapsible()
            ->itemLabel($this->getItemRowLabel(...))
            ->itemAddress($this->getItemRowAddress(...))
            // A click on the name opens the item. A link there left the editor, and with it anything not yet saved.
            ->itemAction('edit')
            ->addAction(
                fn (Action $action): Action => $this->itemModal($action)
                    ->label(__('capell-navigation::generic.item_add'))
                    ->modalHeading(__('capell-navigation::generic.item_add'))
                    ->modalSubmitActionLabel(__('capell-navigation::generic.item_add_submit'))
                    ->icon('heroicon-o-plus')
                    ->color('gray'),
            )
            ->addChildAction(
                fn (Action $action): Action => $this->itemModal($action)
                    ->modalSubmitActionLabel(__('capell-navigation::generic.item_add_submit')),
            )
            ->editAction(
                fn (Action $action): Action => $this->itemModal($action)
                    ->mutateDataUsing(function (array $data, AdjacencyList $component, array $arguments): array {
                        $statePath = $arguments['statePath'] ?? null;
                        $saved = is_string($statePath)
                            ? data_get($component->getState(), $component->getRelativeStatePath($statePath))
                            : null;

                        return is_array($saved) ? $this->withUnseenItemSettings($data, $saved) : $data;
                    }),
            )
            // Read here, at the menu form's level: inside the item modal the menu's site is out of reach.
            ->schema(fn (Get $get): array => $this->getItemFormSchema(
                $navigationFieldsKey,
                $this->stateId($get('site_id')),
                $this->stateId($get('language_id')),
            ));
    }

    /**
     * One menu item: the page (or address) and its name. Everything else waits behind one closed
     * "More options", which opens by itself when something in it has been set.
     *
     * @return array<int, Component>
     */
    protected function getItemFormSchema(string $navigationFieldsKey, ?int $menuSiteId, ?int $menuLanguageId): array
    {
        $pages = new PageItemTypes($menuSiteId, $menuLanguageId);

        return [
            Grid::make(1)
                ->key($navigationFieldsKey)
                ->schema([
                    Grid::make(1)
                        ->statePath('data')
                        ->schema([
                            $this->getItemSiteField($menuSiteId),
                            $this->getItemPageField($pages),
                            $this->getItemAddressField(),
                        ]),
                ]),
            $this->getLabelField($pages),
            Section::make(__('capell-navigation::generic.item_more_options'))
                ->key('itemMoreOptions')
                ->compact()
                ->collapsible()
                ->collapsed(fn (Get $get): bool => ! $this->itemHasOptionsSet($get('is_visible'), $get('data')))
                ->schema([
                    ToggleButtons::make('type')
                        ->label(__('capell-admin::form.type'))
                        ->required()
                        ->live()
                        ->inline()
                        ->options(NavigationItemType::class)
                        ->default(NavigationItemType::Page->value),
                    Checkbox::make('is_visible')
                        ->label(__('capell-admin::form.visible'))
                        ->default(true)
                        // An item without this setting is shown, so an untouched box must not hide it.
                        ->afterStateHydrated(function (Checkbox $component, mixed $state): void {
                            if ($state === null) {
                                $component->state(true);
                            }
                        }),
                    Grid::make(['default' => 1, 'sm' => 2])
                        ->statePath('data')
                        ->schema($this->getItemOptionFields()),
                ]),
        ];
    }

    /**
     * The "New menu" box asks what the menu is for, its name, its site and its language.
     * Its items are added on the menu's own screen, which opens next.
     *
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    protected function getNewMenuFormSchema(Schema $configurator): array
    {
        return [
            Grid::make()
                ->gridContainer()
                ->columns(['default' => 1, '@lg' => 2])
                ->schema($this->getSettingsFormSchema($configurator)),
        ];
    }

    /**
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    protected function getCreateOptionFormSchema(Schema $configurator): array
    {
        return [
            Grid::make()
                ->gridContainer()
                ->columns(['default' => 1, '@lg' => 2])
                ->schema($this->getSettingsFormSchema($configurator)),
            ...$this->getMainFormSchema(),
        ];
    }

    /**
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    protected function getEditOptionFormSchema(Schema $configurator): array
    {
        return [
            Grid::make()
                ->gridContainer()
                ->columns(['default' => 1, '@lg' => 2])
                ->schema($this->getSettingsFormSchema($configurator)),
            ...$this->getSettingsFormSchema($configurator),
        ];
    }

    /**
     * The menu's own site always wins: an item copied with its menu still carries the old site.
     */
    protected function getItemSiteField(?int $menuSiteId): Hidden
    {
        return Hidden::make('site_id')
            ->default($menuSiteId)
            ->dehydrated(fn (Get $get): bool => $this->itemType($get('../type')) === NavigationItemType::Page && filled($get('site_id')))
            ->dehydrateStateUsing(fn (mixed $state): ?int => $this->stateId($state))
            ->afterStateHydrated(function (Hidden $component) use ($menuSiteId): void {
                if ($menuSiteId !== null) {
                    $component->state($menuSiteId);
                }
            });
    }

    protected function getItemPageField(PageItemTypes $pages): Select
    {
        return Select::make('pageable_id')
            ->label(fn (Get $get): string => PageItemTypes::kinds()[$this->itemKind($get('pageable_type'))] ?? __('capell-admin::form.page'))
            ->visible(fn (Get $get): bool => $this->itemType($get('../type')) === NavigationItemType::Page)
            ->required()
            ->native(false)
            ->searchable()
            ->allowHtml(false)
            ->live()
            ->options(fn (Select $component, Get $get): array => $pages->options($this->itemKind($get('pageable_type')), $component->getOptionsLimit()))
            ->getSearchResultsUsing(fn (Select $component, Get $get, string $search): array => $pages->search(
                $this->itemKind($get('pageable_type')),
                $component->getOptionsLimit(),
                $search,
            ))
            ->getOptionLabelUsing(fn (Get $get, mixed $value): ?string => $pages->label($this->itemKind($get('pageable_type')), $value))
            ->afterStateUpdated(function (mixed $state, mixed $old, Get $get, Set $set) use ($pages): void {
                $kind = $this->itemKind($get('pageable_type'));
                $found = PageItemTypes::foundInOtherKind($state);

                // The search also finds articles and the like. The item then becomes one of those.
                if ($found !== null) {
                    [$otherKind, $state] = $found;
                    $set('pageable_type', $otherKind);
                    $set('pageable_id', $state);
                }

                $label = $get('../label');

                // A name that only repeats the page before is not one somebody typed.
                if (is_string($label) && $pages->namesPage($label, $kind, $old)) {
                    $set('../label', null);
                }

                $set('site_id', $this->stateId($pages->find($found[0] ?? $kind, $state)?->getAttribute('site_id')) ?? $get('site_id'));
            })
            ->hintAction(
                Action::make('typeAddress')
                    ->label(__('capell-navigation::generic.item_type_address'))
                    ->action(fn (Set $set): mixed => $set('../type', NavigationItemType::Link->value)),
            );
    }

    protected function getItemAddressField(): TextInput
    {
        return TextInput::make('url')
            ->label(__('capell-navigation::generic.item_address'))
            ->validationAttribute(__('capell-navigation::generic.item_address'))
            ->placeholder('/contact')
            ->visible(fn (Get $get): bool => in_array(
                $this->itemType($get('../type')),
                [NavigationItemType::Link, NavigationItemType::ExternalLink],
                true,
            ))
            ->required()
            ->rules([
                fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || ! $this->isSafeNavigationUrl(SafeUrl::complete($value))) {
                        $fail(__('validation.url'));
                    }
                },
            ])
            ->dehydrateStateUsing(fn (mixed $state): mixed => is_string($state) ? SafeUrl::complete($state) : $state)
            ->hintAction(
                Action::make('choosePage')
                    ->label(__('capell-navigation::generic.item_choose_page'))
                    ->action(fn (Set $set): mixed => $set('../type', NavigationItemType::Page->value)),
            )
            ->suffixAction(
                fn (?string $state): ?Action => filled($state) && $this->isSafeNavigationUrl($state)
                    ? Action::make('open_url')
                        ->icon(Heroicon::ArrowTopRightOnSquare)
                        ->url($state, true)
                    : null,
            );
    }

    /**
     * @return array<int, Component>
     */
    protected function getItemOptionFields(): array
    {
        return [
            ToggleButtons::make('pageable_type')
                ->label(__('capell-navigation::generic.item_page_kind'))
                ->columnSpanFull()
                ->inline()
                ->live()
                ->options(PageItemTypes::kinds(...))
                ->default(PageVariationEnum::Page->value)
                ->afterStateHydrated(function (ToggleButtons $component, mixed $state): void {
                    $component->state($this->itemKind($state));
                })
                ->visible(fn (Get $get): bool => $this->itemType($get('../type')) === NavigationItemType::Page && count(PageItemTypes::kinds()) > 1)
                ->dehydrated(fn (Get $get): bool => $this->itemType($get('../type')) === NavigationItemType::Page)
                ->dehydratedWhenHidden()
                ->afterStateUpdated(fn (Set $set): mixed => $set('pageable_id', null)),
            Checkbox::make('auto_children')
                ->label(__('capell-admin::form.auto_children'))
                ->helperText(__('capell-admin::generic.auto_children_info'))
                ->columnSpanFull()
                ->visible(fn (Get $get): bool => $this->itemType($get('../type')) === NavigationItemType::Page
                    && $this->itemKind($get('pageable_type')) === PageVariationEnum::Page->value),
            Select::make('target')
                ->visible(fn (Get $get): bool => $this->itemType($get('../type')) !== NavigationItemType::Heading)
                ->label(__('capell-admin::form.url_target'))
                ->options(NavigationItemTarget::class),
            Select::make('active_mode')
                ->visible(fn (Get $get): bool => $this->itemType($get('../type')) !== NavigationItemType::Heading)
                ->label(__('capell-navigation::generic.active_mode'))
                ->options(NavigationItemActiveMode::class)
                ->default(NavigationItemActiveMode::Exact->value),
            Select::make('visibility')
                ->label(__('capell-navigation::generic.visibility'))
                ->options(NavigationItemVisibility::class)
                ->default(NavigationItemVisibility::Everyone->value)
                // The choice takes the link out of the menu; the page itself is not locked by it.
                ->helperText(function (Get $get): ?string {
                    $info = __('capell-navigation::generic.visibility_info');
                    $visibility = $get('visibility');

                    return is_string($info) && filled($visibility) && ! $this->isSetting($visibility, NavigationItemVisibility::Everyone)
                        ? $info
                        : null;
                })
                ->live(),
            // Without a name the item is shown to nobody, so the box asks for it.
            TextInput::make('ability')
                ->label(__('capell-navigation::generic.visibility_ability_name'))
                ->required()
                ->visible(fn (Get $get): bool => $this->isSetting($get('visibility'), NavigationItemVisibility::Ability)),
            TextInput::make('role')
                ->label(__('capell-navigation::generic.visibility_role_name'))
                ->required()
                ->visible(fn (Get $get): bool => $this->isSetting($get('visibility'), NavigationItemVisibility::Role)),
            TextInput::make('rel')
                ->visible(fn (Get $get): bool => $this->itemType($get('../type')) !== NavigationItemType::Heading)
                ->label(__('capell-navigation::generic.rel_attribute'))
                ->helperText(__('capell-navigation::generic.rel_attribute_info'))
                ->placeholder('noopener noreferrer'),
            Select::make('dropdown_layout')
                ->label(__('capell-navigation::generic.dropdown_layout'))
                ->helperText(__('capell-navigation::generic.dropdown_layout_info'))
                ->options(NavigationDropdownLayout::class)
                ->default(NavigationDropdownLayout::Dropdown->value)
                ->live(),
            TextInput::make('mega_columns')
                ->label(__('capell-navigation::generic.mega_columns'))
                ->helperText(__('capell-navigation::generic.mega_columns_info'))
                ->numeric()
                ->minValue(1)
                ->maxValue(4)
                ->default(3)
                ->visible(fn (Get $get): bool => $this->isSetting($get('dropdown_layout'), NavigationDropdownLayout::Mega)),
            TextInput::make('mega_panel_heading')
                ->label(__('capell-navigation::generic.mega_panel_heading'))
                ->visible(fn (Get $get): bool => $this->isSetting($get('dropdown_layout'), NavigationDropdownLayout::Mega)),
            TextInput::make('mega_panel_description')
                ->label(__('capell-navigation::generic.mega_panel_description'))
                ->visible(fn (Get $get): bool => $this->isSetting($get('dropdown_layout'), NavigationDropdownLayout::Mega)),
            TextInput::make('mega_panel_url')
                ->label(__('capell-navigation::generic.mega_panel_url'))
                ->visible(fn (Get $get): bool => $this->isSetting($get('dropdown_layout'), NavigationDropdownLayout::Mega))
                ->rules([
                    fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if ($value !== null && $value !== '' && (! is_string($value) || ! $this->isSafeNavigationUrl(SafeUrl::complete($value)))) {
                            $fail(__('validation.url'));
                        }
                    },
                ])
                ->dehydrateStateUsing(fn (mixed $state): mixed => is_string($state) ? SafeUrl::complete($state) : $state),
            Group::make()
                ->dense()
                ->schema([
                    IconPicker::make('icon')
                        ->label(__('capell-admin::form.icon'))
                        ->nullable()
                        ->live(),
                    Checkbox::make('hide_label')
                        ->label(__('capell-admin::form.hide_label'))
                        ->hint(__('capell-admin::generic.hide_label_info'))
                        ->whenTruthy('icon'),
                ]),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $item
     * @param  array<array-key, mixed>  $pageCache
     */
    protected function getItemLabel(array $item, array &$pageCache = [], ?int $siteId = null): ?string
    {
        $navigationItem = NavigationItemData::from($item);

        if (filled($navigationItem->label)) {
            return $navigationItem->label;
        }

        if ($navigationItem->type === NavigationItemType::Page) {
            $page = $this->getCachedPageItem($navigationItem->data, $pageCache, siteId: $siteId);

            if (! $page instanceof Pageable) {
                return null;
            }

            return $page->name;
        }

        return null;
    }

    /**
     * One editor row: the item's label and where it leads.
     *
     * @param  array<array-key, mixed>  $item
     * @param  array<array-key, mixed>  $pageCache
     */
    protected function getItemRowLabel(array $item, Get $get, array &$pageCache = []): string
    {
        $siteId = $get('../../site_id') ?? $get('site_id');

        return $this->getItemLabel($item, $pageCache, is_numeric($siteId) ? (int) $siteId : null)
            ?? __('capell-admin::generic.unknown');
    }

    /**
     * @param  array<array-key, mixed>  $item
     */
    protected function getItemRowAddress(array $item, Get $get): ?string
    {
        $pageCache = [];

        return $this->getItemTargetPreview($item, $get, $pageCache);
    }

    /**
     * Where an item leads, for the editor row: "Page: /about", "Link: /contact", "Heading".
     *
     * @param  array<array-key, mixed>  $item
     * @param  array<string, Pageable|null>  $pageCache
     */
    protected function getItemTargetPreview(array $item, Get $get, array &$pageCache = []): ?string
    {
        $navigationItem = NavigationItemData::from($item);
        $typeLabel = $navigationItem->type->getLabel();

        if ($navigationItem->type === NavigationItemType::Heading) {
            return $typeLabel;
        }

        $url = $this->getItemUrl($item, $get, $pageCache);

        if ($navigationItem->type === NavigationItemType::Page) {
            $notShown = $this->whyVisitorsMissPage($navigationItem->data, $get, $pageCache);

            if ($notShown !== null) {
                return __('capell-navigation::navigation.item_target.' . $notShown, ['type' => $typeLabel]);
            }
        }

        if (! is_string($url) || $url === '') {
            return $navigationItem->type === NavigationItemType::Page
                ? __('capell-navigation::navigation.item_target.page_missing', ['type' => $typeLabel])
                : $typeLabel;
        }

        if ($navigationItem->type === NavigationItemType::Page) {
            $path = parse_url($url, PHP_URL_PATH);
            // The home page's address has no path of its own.
            $url = is_string($path) && $path !== '' ? $path : '/';
        }

        return __('capell-navigation::navigation.item_target.preview', ['type' => $typeLabel, 'target' => $url]);
    }

    /**
     * @param  array<array-key, mixed>  $item
     * @param  array<string, Pageable|null>  $pageCache
     */
    protected function getItemUrl(array $item, Get $get, array &$pageCache = []): ?string
    {
        $navigationItem = NavigationItemData::from($item);

        $url = null;

        switch ($navigationItem->type) {
            case NavigationItemType::Page:
                $languageId = $this->stateId($get('language_id'));
                $siteId = $get('../../site_id') ?? $get('site_id');

                if (! is_numeric($siteId)) {
                    return null;
                }

                $siteId = (int) $siteId;
                $language = $this->getLanguageById($languageId, $siteId);

                $page = $this->getCachedPageItem($navigationItem->data, $pageCache, true, $language?->id, $siteId);

                if (! $page instanceof Pageable) {
                    return null;
                }

                $url = $page->pageUrl?->full_url;
                break;
            case NavigationItemType::Link:
            case NavigationItemType::ExternalLink:
                $url = $navigationItem->data['url'];
                break;
            case NavigationItemType::Heading:
                $url = null;
                break;
        }

        return $url;
    }

    protected function getLanguageById(?int $languageId, int $siteId): ?Language
    {
        return CapellCoreHelper::getLanguageByIdOrSite($languageId, $siteId);
    }

    /**
     * The words for a page that is there but that visitors do not get from this menu, or null when they do.
     *
     * @param  array<array-key, mixed>  $data
     * @param  array<string, Pageable|null>  $pageCache
     */
    private function whyVisitorsMissPage(array $data, Get $get, array &$pageCache): ?string
    {
        $siteId = $this->stateId($get('../../site_id') ?? $get('site_id'));
        $menuLanguageId = $this->stateId($get('language_id'));
        $language = $siteId === null ? null : $this->getLanguageById($menuLanguageId, $siteId);
        $page = $this->getCachedPageItem($data, $pageCache, true, $language?->id, $siteId);

        return match (true) {
            ! $page instanceof Pageable => null,
            method_exists($page, 'trashed') && $page->trashed() => 'page_in_bin',
            $page instanceof Publishable && $page->publishVisibilityState() !== PublishVisibilityStateEnum::published => 'page_not_live',
            $menuLanguageId !== null && $page->translation === null => 'page_not_in_language',
            default => null,
        };
    }

    private function uniqueRuleValue(mixed $value): int|string|null
    {
        if (is_string($value)) {
            return $value !== '' ? $value : null;
        }

        return is_int($value) ? $value : null;
    }

    private function stateId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (! is_string($value) || $value === '') {
            return null;
        }

        $integer = filter_var($value, FILTER_VALIDATE_INT);

        return is_int($integer) ? $integer : null;
    }

    /**
     * @return array<string, string>
     */
    private function navigationKeyOptions(?Model $record, mixed $currentKey): array
    {
        $options = NavigationHandleRegistry::options();

        if ($record instanceof Navigation) {
            $this->addNavigationKeyOption($options, $record->key);
        }

        $this->addNavigationKeyOption($options, is_string($currentKey) ? $currentKey : null);

        return $options;
    }

    /**
     * The known keys that match, then the typed words as a key of their own: a theme may ask for a menu by any key.
     *
     * @return array<string, string>
     */
    private function navigationKeySearchResults(string $search, ?Model $record, mixed $currentKey): array
    {
        $results = array_filter(
            $this->navigationKeyOptions($record, $currentKey),
            static fn (string $label, string $key): bool => Str::contains($label . ' ' . $key, trim($search), ignoreCase: true),
            ARRAY_FILTER_USE_BOTH,
        );

        $this->addNavigationKeyOption($results, Str::slug($search));

        return $results;
    }

    /**
     * @param  array<string, string>  $options
     */
    private function addNavigationKeyOption(array &$options, ?string $key): void
    {
        $normalizedKey = $key === null ? '' : trim($key);

        if ($normalizedKey === '' || array_key_exists($normalizedKey, $options)) {
            return;
        }

        $options[$normalizedKey] = NavigationHandleRegistry::label($normalizedKey);
    }

    /**
     * Get a Page model from cache, loading if necessary.
     *
     * @param  array<string, Pageable|null>  $pageCache
     * @param  array<array-key, mixed>  $data
     */
    private function getCachedPageItem(array $data, array &$pageCache, bool $withUrl = false, ?int $languageId = null, ?int $siteId = null): ?Pageable
    {
        $pageId = $data['pageable_id'] ?? null;
        $pageType = $data['pageable_type'] ?? null;

        if ($pageId === null || ! is_string($pageType)) {
            return null;
        }

        $cacheKey = implode(':', [
            $pageType,
            (string) $pageId,
            $siteId === null ? 'any-site' : (string) $siteId,
            $withUrl ? (string) ($languageId ?? 'any-language') : 'no-url',
        ]);

        if (array_key_exists($cacheKey, $pageCache)) {
            return $pageCache[$cacheKey];
        }

        /** @var class-string<Pageable&Model> $model */
        $model = Relation::getMorphedModel($pageType) ?? Page::class;

        $query = $model::query();

        if ($siteId !== null && DatabaseSchema::hasColumn((new $model)->getTable(), 'site_id')) {
            $query->where('site_id', $siteId);
        }

        // A page in the bin keeps its name in the list, so that you can tell which one it was.
        if (in_array(SoftDeletes::class, class_uses_recursive($model), true)) {
            $query->withoutGlobalScope(SoftDeletingScope::class);
        }

        $page = $query->find($pageId);
        $language = $withUrl && $languageId !== null ? Language::query()->find($languageId) : null;

        if ($page instanceof Pageable && $language instanceof Language) {
            PageInLanguage::apply($page->load(['translations', 'pageUrls.siteDomain']), $language);
        }

        if (! $page instanceof Pageable) {
            $pageCache[$cacheKey] = null;

            return null;
        }

        $pageCache[$cacheKey] = $page;

        return $page;
    }

    private function isCreateOperation(Schema $configurator): bool
    {
        return in_array($configurator->getOperation(), ['create', 'createOption', 'replicate'], true);
    }

    private function purposeFromState(mixed $state): ?NavigationPurpose
    {
        if ($state instanceof NavigationPurpose) {
            return $state;
        }

        return is_string($state) ? NavigationPurpose::tryFrom($state) : null;
    }

    /**
     * True when the name is still one of the suggested purpose names, so
     * switching purpose may safely replace it.
     */
    private function nameIsDerived(mixed $name): bool
    {
        if (! is_string($name) || trim($name) === '') {
            return true;
        }

        $name = trim($name);

        return array_any(
            NavigationPurpose::cases(),
            fn (NavigationPurpose $purpose): bool => $purpose->defaultName() === $name,
        );
    }

    /**
     * True when the purpose derives the key and that key is still free for the
     * selected site and language.
     */
    private function keyIsDerived(Get $get): bool
    {
        $purpose = $this->purposeFromState($get('purpose'));

        if (! $purpose instanceof NavigationPurpose || ! $purpose->handle() instanceof NavigationHandle) {
            return false;
        }

        return ! $this->keyConflictExists($get);
    }

    private function keyConflictExists(Get $get): bool
    {
        return $this->menuWithKey($get) instanceof Navigation;
    }

    /** Which menu is there already, in words, with a link for those who may change it. */
    private function keyTakenMessage(Get $get): string
    {
        $menu = $this->menuWithKey($get);

        if (! $menu instanceof Navigation) {
            return e(__('validation.unique', ['attribute' => __('capell-admin::table.key')]));
        }

        $message = e(__('capell-navigation::generic.' . ($menu->key === NavigationHandle::Main->value ? 'key_taken_main' : 'key_taken'), [
            'key' => $menu->key,
            'language' => $menu->language->name ?? __('capell-navigation::generic.key_taken_all_languages'),
        ]));

        return Gate::allows('update', $menu)
            ? sprintf('%s <a href="%s" class="underline">%s</a>', $message, e(NavigationResource::getUrl('edit', ['record' => $menu])), e(__('capell-navigation::generic.key_taken_open')))
            : $message;
    }

    private function menuWithKey(Get $get): ?Navigation
    {
        $key = $get('key');

        if (! is_string($key) || trim($key) === '') {
            return null;
        }

        $siteId = $this->stateId($get('site_id'));
        $languageId = $this->stateId($get('language_id'));

        return Navigation::query()
            ->where('key', trim($key))
            ->where('site_id', $siteId)
            ->when(
                $languageId !== null,
                fn (Builder $query): Builder => $query->where('language_id', $languageId),
                fn (Builder $query): Builder => $query->whereNull('language_id'),
            )
            ->first();
    }

    /**
     * What a new menu is most likely for: the first built-in menu the site does not have yet,
     * or a custom one when it has them all.
     */
    private function startingPurpose(Schema $configurator): NavigationPurpose
    {
        // A copy gets a key of its own, such as "main-2", which only a custom menu has.
        if ($configurator->getOperation() === 'replicate') {
            return NavigationPurpose::Custom;
        }

        $siteId = $this->creationSiteId($configurator->getLivewire());
        $languageId = $this->defaultLanguageId($siteId);
        $taken = Navigation::query()
            ->where('site_id', $siteId)
            ->where('language_id', $languageId)
            ->pluck('key')
            ->all();

        foreach (NavigationPurpose::cases() as $purpose) {
            if (! in_array($purpose->handle()?->value, $taken, true)) {
                return $purpose;
            }
        }

        return NavigationPurpose::Custom;
    }

    private function creationSiteId(LivewireComponent $livewire): ?int
    {
        $siteId = null;

        if ($livewire instanceof RelationManager && $livewire->getOwnerRecord() instanceof Site) {
            $siteId = $livewire->getOwnerRecord()->getKey();
        } elseif ($livewire instanceof EditRecord) {
            $siteId = $livewire->getRecord()->getAttribute('site_id');
        } elseif ($livewire instanceof ListRecords) {
            $siteId = is_numeric($livewire->activeTab)
                ? $livewire->activeTab
                : ($livewire->getTableFilterState('filter')['site_id'] ?? null);
        }

        $siteId ??= request()->integer('site_id') ?: request()->integer('site')
            ?: session()->get('capell.current_site_id');

        $access = SiteAccess::current();
        $site = $access->site(is_numeric($siteId) ? (int) $siteId : null)
            ?? $access->query(Site::class)->first();

        return $site?->id;
    }

    /**
     * The language a new navigation should default to: the selected site's own
     * language, falling back to the installation default.
     */
    private function defaultLanguageId(?int $siteId): ?int
    {
        if ($siteId === null) {
            return null;
        }

        $site = Site::query()->find($siteId);

        if (! $site instanceof Site) {
            return null;
        }

        // Only a language the site actually offers is a valid default; anything
        // else would be rejected by the language select's own options.
        $languageId = Language::query()
            ->whereHas('sites', fn (Builder $query): Builder => $query->where(TableName::resolve('sites') . '.id', $siteId))
            ->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [$site->getAttribute('language_id')])
            ->orderByDesc('default')
            ->orderBy('id')
            ->value('id');

        return is_numeric($languageId) ? (int) $languageId : null;
    }

    /**
     * Advanced settings stay collapsed unless something in them already needs
     * a decision: a custom key, a schedule, or a non-default blueprint.
     */
    private function advancedRequiresAttention(Get $get, Schema $configurator): bool
    {
        if (in_array($configurator->getOperation(), ['create', 'replicate'], true)
            && $this->purposeFromState($get('purpose')) === NavigationPurpose::Custom) {
            return true;
        }

        if (filled($get('visible_from')) || filled($get('visible_until'))) {
            return true;
        }

        $blueprintId = $this->stateId($get('blueprint_id'));

        if ($blueprintId === null) {
            return false;
        }

        $defaultBlueprintId = Blueprint::query()
            ->where('type', 'navigation')
            ->orderBy('id')
            ->value('id');

        return is_numeric($defaultBlueprintId) && (int) $defaultBlueprintId !== $blueprintId;
    }

    private function itemsAreEmpty(mixed $items): bool
    {
        if ($items instanceof Arrayable) {
            $items = $items->toArray();
        }

        return ! is_array($items) || $items === [];
    }

    /**
     * One ordinary, empty navigation item of the requested type, ready to be
     * edited in the item list.
     *
     * @return array<string, array<string, mixed>>
     */
    private function blankLinkItems(): array
    {
        return [
            (string) Str::uuid() => [
                'label' => null,
                'type' => NavigationItemType::Link->value,
                'data' => ['url' => null],
                'children' => [],
                'is_visible' => true,
            ],
        ];
    }

    private function menuItemListBeside(Action $action): ?MenuItemList
    {
        $starter = $action->getSchemaComponent()?->getKey();
        $list = is_string($starter)
            ? $action->getSchemaComponent()?->getRootContainer()->getComponent(Str::beforeLast($starter, 'starterActions') . 'items', isAbsoluteKey: true)
            : null;

        return $list instanceof MenuItemList ? $list : null;
    }

    private function isSafeNavigationUrl(string $url): bool
    {
        return SafeUrl::isSafe($url);
    }

    private function getLabelField(PageItemTypes $pages): TextInput
    {
        return TextInput::make('label')
            ->label(__('capell-navigation::generic.item_name'))
            ->required(fn (Get $get): bool => $this->itemType($get('type')) !== NavigationItemType::Page)
            ->placeholder(fn (Get $get): ?string => $this->itemType($get('type')) === NavigationItemType::Page
                ? $pages->menuName($this->itemKind($get('data.pageable_type')), $get('data.pageable_id'))
                : null)
            ->helperText(function (Get $get): ?string {
                $info = __('capell-navigation::generic.item_name_info');

                return is_string($info) && $this->itemType($get('type')) === NavigationItemType::Page ? $info : null;
            });
    }

    private function itemModal(Action $action): Action
    {
        return $action->modalWidth(Width::ExtraLarge);
    }

    private function itemType(mixed $type): NavigationItemType
    {
        if ($type instanceof NavigationItemType) {
            return $type;
        }

        return (is_string($type) ? NavigationItemType::tryFrom($type) : null) ?? NavigationItemType::Page;
    }

    /** A choice arrives as its case or as the stored text. */
    private function isSetting(mixed $value, BackedEnum $case): bool
    {
        return $value === $case || $value === $case->value;
    }

    private function itemKind(mixed $kind): string
    {
        return is_string($kind) && $kind !== '' ? $kind : PageVariationEnum::Page->value;
    }

    /**
     * True when an item differs from a new one in anything "More options" holds. The type is left
     * out: the open part already shows whether the item is a page, an address or a heading.
     */
    private function itemHasOptionsSet(mixed $isVisible, mixed $data): bool
    {
        $data = is_array($data) ? $data : [];
        $usual = [
            'pageable_type' => PageVariationEnum::Page->value,
            'target' => NavigationItemTarget::Self->value,
            'active_mode' => NavigationItemActiveMode::Exact->value,
            'visibility' => NavigationItemVisibility::Everyone->value,
            'dropdown_layout' => NavigationDropdownLayout::Dropdown->value,
            'auto_children' => false,
            'rel' => null,
            'icon' => null,
        ];

        return $isVisible === false || array_any($usual, function (mixed $usualValue, string $key) use ($data): bool {
            $value = $data[$key] ?? null;
            $value = $value instanceof BackedEnum ? $value->value : $value;

            return filled($value) && $value !== $usualValue;
        });
    }

    /**
     * Keep what the item had and the form did not show, such as a class set by a site import or the
     * audience of a heading. What belongs to another type of item goes when the type changes.
     *
     * @param  array<array-key, mixed>  $item
     * @param  array<array-key, mixed>  $saved
     * @return array<array-key, mixed>
     */
    private function withUnseenItemSettings(array $item, array $saved): array
    {
        $data = is_array($item['data'] ?? null) ? $item['data'] : [];
        $unseen = is_array($saved['data'] ?? null) ? $saved['data'] : [];

        unset($unseen['url'], $unseen['pageable_id'], $unseen['pageable_type'], $unseen['site_id'], $unseen['auto_children'], $unseen['hide_label']);

        return [...$item, 'data' => [...$unseen, ...$data]];
    }
}
