{{--
    Follows saade/filament-adjacency-list's builder view, which its drag script depends on: the data-sortable
    attributes, the nested filamentAdjacencyList containers and the action arguments are the same.
    MenuItemListViewTest fails when the package changes its view, so the two are compared again.
--}}
<x-dynamic-component
    :component="$getFieldWrapperView()"
    :field="$field"
>
    @php
        $treeId = $getId();
        $key = $getKey();
        $childrenKey = $getChildrenKey();
        $statePath = $getStatePath();

        $hasRulers = $hasRulers();
        $isAddable = $isAddable();
        $isCollapsible = $isCollapsible();
        $isCollapsed = $isCollapsed();
        $isDeletable = $isDeletable();
        $isDisabled = $isDisabled();
        $isEditable = $isEditable();
        $isIndentable = $isIndentable();
        $isMoveable = $isMoveable();
        $isReorderable = $isReorderable();
        $maxDepth = $getMaxDepth();

        $addAction = $getAction('add');
        $addChildAction = $getAction('addChild');
        $deleteAction = $getAction('delete');
        $editAction = $getAction('edit');
        $reorderAction = $getAction('reorder');
        $indentAction = $getAction('indent');
        $dedentAction = $getAction('dedent');
        $moveUpAction = $getAction('moveUp');
        $moveDownAction = $getAction('moveDown');
    @endphp

    @capture($renderItem, $renderItem, $item, $uuid, $itemStatePath, $rootClass, $ascendable, $descendable, $indentable, $dedentable)
        @php
            $hasChildren = count($item[$childrenKey] ?? []) > 0;
            $hitDepthLimit = $maxDepth && substr_count($itemStatePath, $childrenKey) >= $maxDepth;

            $itemLabel = $getItemLabel($item);
            $itemAddress = $getItemAddress($item);
            $itemAction = $getItemAction($item);
            $mountArgs = ['statePath' => $itemStatePath, 'cachedRecordKey' => $uuid];
            $fullText = implode(', ', array_filter([$itemLabel, $itemAddress]));

            // Only what can be done with this row now, in the order of the menu.
            $moreActions = array_values(array_map(
                // The package draws each as an icon alone; in a menu it is its words.
                fn (array $entry) => $entry[1]($mountArgs)->grouped(),
                array_filter([
                    [$isAddable && ! $hitDepthLimit, $addChildAction],
                    [$isMoveable && $ascendable, $moveUpAction],
                    [$isMoveable && $descendable, $moveDownAction],
                    [$isIndentable && $indentable && ! $hitDepthLimit, $indentAction],
                    [$isIndentable && $dedentable, $dedentAction],
                    [$isDeletable, $deleteAction],
                ], fn (array $entry): bool => (bool) $entry[0]),
            ));
        @endphp

        <div
            wire:key="{{ $itemStatePath }}"
            data-item="{{ $uuid }}"
            data-id="{{ $itemStatePath }}"
            data-sortable-item
            x-data="{ isCollapsed: @js($isCollapsed) }"
            class="capell-menu-item {{ $rootClass }}"
        >
            <div class="capell-menu-row fi-adjacency-list-item">
                <div class="capell-menu-main">
                    @if ($isReorderable)
                        <div class="capell-menu-handle">
                            {{ $reorderAction($mountArgs) }}
                        </div>
                    @endif

                    @if ($isCollapsible && $hasChildren)
                        <button
                            type="button"
                            class="capell-menu-toggle"
                            title="{{ __('capell-navigation::generic.item_toggle') }}"
                            aria-label="{{ __('capell-navigation::generic.item_toggle') }}"
                            x-bind:aria-expanded="! isCollapsed"
                            x-on:click.stop="isCollapsed = ! isCollapsed"
                        >
                            @svg('heroicon-o-chevron-right', 'capell-menu-chevron', ['x-bind:class' => "{ 'capell-menu-chevron-open': ! isCollapsed }"])
                        </button>
                    @else
                        <span
                            class="capell-menu-toggle"
                            aria-hidden="true"
                        ></span>
                    @endif

                    @if ($itemAction && ! $isDisabled)
                        <button
                            type="button"
                            class="capell-menu-name"
                            title="{{ $fullText }}"
                            wire:click="mountAction(@js($itemAction), @js($mountArgs), { schemaComponent: @js($key) })"
                        >
                            <span
                                class="capell-menu-label"
                                >{{ $itemLabel }}</span
                            >
                            @if ($itemAddress)
                                <span
                                    class="capell-menu-address"
                                    >{{ $itemAddress }}</span
                                >
                            @endif
                        </button>
                    @else
                        <div
                            class="capell-menu-name"
                            title="{{ $fullText }}"
                        >
                            <span
                                class="capell-menu-label"
                                >{{ $itemLabel }}</span
                            >
                            @if ($itemAddress)
                                <span
                                    class="capell-menu-address"
                                    >{{ $itemAddress }}</span
                                >
                            @endif
                        </div>
                    @endif
                </div>

                <div class="capell-menu-actions">
                    @if ($isEditable)
                        {{ $editAction($mountArgs)->extraAttributes(['aria-label' => __('capell-navigation::generic.item_edit_named', ['name' => $itemLabel])], merge: true) }}
                    @endif

                    @if ($moreActions !== [])
                        <div class="capell-menu-more">
                            {{
                                \Filament\Actions\ActionGroup::make($moreActions)
                                    ->label(__('capell-navigation::generic.item_more_named', ['name' => $itemLabel]))
                                    ->icon('heroicon-m-ellipsis-vertical')
                                    ->iconButton()
                                    ->color('gray')
                                    ->dropdownPlacement('bottom-end')
                                    // Wide enough for the longest words, German among them.
                                    ->dropdownWidth(\Filament\Support\Enums\Width::ExtraSmall)
                            }}
                        </div>
                    @endif
                </div>
            </div>

            <div
                wire:key="{{ $itemStatePath }}.children"
                x-show="! isCollapsed"
                x-collapse
                @class([
                    'fi-adjacency-list-items capell-menu-children',
                    'capell-menu-ruled' => $hasRulers,
                ])
                x-data="filamentAdjacencyList({
                    treeId: @js($treeId),
                    key: @js($key),
                    statePath: @js($itemStatePath . ".$childrenKey"),
                    disabled: @js($isDisabled),
                    maxDepth: @js($maxDepth)
                })"
            >
                @foreach ($item[$childrenKey] ?? [] as $childUuid => $child)
                    {{ $renderItem(
                        $renderItem,
                        $child,
                        $childUuid,
                        $itemStatePath . '.' . $childrenKey . '.' . $childUuid,
                        empty($child[$childrenKey]) ? 'fi-adjacency-list-leaf' : 'fi-adjacency-list-branch',
                        $isMoveable && ! $loop->first,
                        $isMoveable && ! $loop->last,
                        $isIndentable && (! $loop->first && $loop->count > 1),
                        $isIndentable,
                    ) }}
                @endforeach
            </div>
        </div>
    @endcapture

    {{-- A move redraws the row, which would drop the keyboard's place at the top of the page. --}}
    <div
        x-data="{ moved: null }"
        x-on:click="
            const button = $event.target.closest('button')
            moved = $event.detail === 0 && /(moveUp|moveDown|indent|dedent)/.test(button?.getAttribute('wire:click') ?? '')
                ? button.closest('[data-item]').dataset.item
                : null
        "
        x-init="
            new MutationObserver(() => {
                const focused = document.activeElement
                if (! moved || (focused !== document.body && focused.checkVisibility())) return
                const row = $el.querySelector(`[data-item='${moved}'] > .capell-menu-row`)
                const target = row?.querySelector('.capell-menu-more button') ?? row?.querySelector('button.capell-menu-name')
                target?.focus()
            }).observe($el, { childList: true, subtree: true })
        "
    >
        {{--
        No x-ignore here, unlike the package's view: Livewire puts it back on every update, and Alpine then
        leaves each row drawn afterwards alone, so the buttons of an added or moved item did nothing.
    --}}
        <div
            class="fi-adjacency-list-tree"
            data-sortable-container
            x-load
            x-load-src="{{ \Filament\Support\Facades\FilamentAsset::getAlpineComponentSrc('filament-adjacency-list-alpine', 'saade/filament-adjacency-list') }}"
            x-data="filamentAdjacencyList({
            treeId: @js($treeId),
            key: @js($key),
            statePath: @js($statePath),
            disabled: @js($isDisabled),
            maxDepth: @js($maxDepth)
        })"
        >
            @forelse ($getState() as $uuid => $item)
                {{ $renderItem(
                $renderItem,
                $item,
                $uuid,
                $statePath . '.' . $uuid,
                'fi-adjacency-list-root',
                $isMoveable && ! $loop->first,
                $isMoveable && ! $loop->last,
                $isIndentable && (! $loop->first && $loop->count > 1),
                false,
            ) }}
            @empty
                <div class="capell-menu-empty">
                    {{ __('capell-navigation::generic.item_none') }}
                </div>
            @endforelse
        </div>
    </div>

    <div class="capell-menu-add">
        @if ($isAddable)
            {{ $addAction(['statePath' => $statePath]) }}
        @endif
    </div>
</x-dynamic-component>
