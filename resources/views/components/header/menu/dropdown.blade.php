@props([
    'id' => null,
    'itemClass',
    'dropdownItemClass' => 'capell-product-dropdown-item disabled:cursor-not-allowed disabled:opacity-50',
    'dropdownName' => 'header-menu',
    'navigation',
    'item',
    'breakpoint' => \Capell\Navigation\Enums\HeaderNavigationBreakpoint::Lg,
    'nested' => false,
])
@php
    use Capell\Frontend\Facades\Frontend;
    use Capell\Navigation\Data\NavigationItemData;
    use Capell\Navigation\Enums\NavigationDropdownLayout;
    use Capell\Navigation\Support\OptionalBladeComponent;
    use Capell\Navigation\Support\SafeIcon;
    use Capell\Navigation\Support\SafeUrl;
    use Illuminate\Support\HtmlString;

    /** @var NavigationItemData $item */
    $currentDropdownName = $dropdownName . '-' . ($id !== null ? (string) $id : hash('sha256', $item->label));
    $runtimeManifest = Frontend::getFrontendData('runtimeManifest');
    $usesAlpine = $runtimeManifest?->usesAlpine ?? false;
    $usesWireNavigate = $runtimeManifest?->usesWireNavigate ?? false;
    // Theme Foundation provides the interactive dropdown; without it the menu renders as a plain nested list.
    $usesDropdownComponent = $usesAlpine && app(OptionalBladeComponent::class)->resolves('capell::dropdown');
    $dropdownLayout = ($item->data['dropdown_layout'] ?? NavigationDropdownLayout::Dropdown->value) === NavigationDropdownLayout::Mega->value
        ? NavigationDropdownLayout::Mega
        : NavigationDropdownLayout::Dropdown;
    $megaColumns = max(1, min(4, is_numeric($item->data['mega_columns'] ?? null) ? (int) $item->data['mega_columns'] : 3));
    $megaColumnClass = $breakpoint->megaColumnClass($megaColumns);
    $hasMegaPanel = $dropdownLayout === NavigationDropdownLayout::Mega
        && (! empty($item->data['mega_panel_heading']) || ! empty($item->data['mega_panel_description']));
    // The name opens its own page and the arrow beside it the list. Without a page the name is part of the button.
    $ownUrl = SafeUrl::sanitise(is_string($item->data['url'] ?? null) ? $item->data['url'] : null);
    $ownUrl = $ownUrl === '#' ? null : $ownUrl;
    $isExternalUrl = $ownUrl !== null && preg_match('/^[a-z][a-z0-9+.-]*:/i', $ownUrl) === 1;
    $isCurrent = $item->active && ! collect($item->children)->contains(static fn (mixed $child): bool => $child->active);
    $rel = is_string($item->data['rel'] ?? null) && trim($item->data['rel']) !== ''
        ? trim($item->data['rel'])
        : (($item->data['target'] ?? null) === '_blank' && $isExternalUrl ? 'noopener noreferrer' : null);
    $itemClasses = [
        $itemClass,
        'hover:text-primary focus:text-primary' => ! $item->active,
        'active text-primary' => $item->active,
        $item->data['class'] ?? '',
    ];
    // A list inside a list opens in place. It stays open when something beside it is chosen: closing it would move
    // that away from under the pointer before the click counts.
    $isInside = $nested === true;
    // HtmlString, because a dynamic component escapes plain text twice, and Alpine then cannot read its quotes.
    $toggleRef = "\$refs['{$currentDropdownName}_toggle']";
    $panelRef = "\$refs['{$currentDropdownName}_dropdown']";
    $onOpen = new HtmlString("isOpen && \$nextTick(() => window.capellKeepMenuPanelInView?.({$panelRef}))");
    $onEscape = new HtmlString("if (isOpen) { \$event.preventDefault(); \$event.stopPropagation(); close({$toggleRef}) }");
    $onFocusElsewhere = $isInside ? null : new HtmlString("! {$panelRef}.contains(\$event.target) && close()");
    $onClickOutside = $isInside ? '' : "window.matchMedia('{$breakpoint->desktopMediaQuery()}').matches ? close({$toggleRef}) : null";
@endphp

@if (! $usesDropdownComponent)
    <li class="{{ $breakpoint->dropdownWithoutAlpineClasses() }}">
        <a
            href="{{ SafeUrl::sanitise($item->data['url'] ?? null) ?? '#' }}"
            @class([
                $itemClass,
                'hover:text-primary focus:text-primary' => ! $item->active,
                'active text-primary' => $item->active,
                $item->data['class'] ?? '',
            ])
            @if (! empty($item->data['target'])) target="{{ $item->data['target'] }}" @endif
        >
            <span>{{ $item->label }}</span>
        </a>

        <ul class="{{ $breakpoint->dropdownChildrenClasses() }}">
            @foreach ($item->children as $id => $child)
                @if ($child->children->count() > 0)
                    @include('capell-navigation::components.header.menu.dropdown', [
                        'id' => $id,
                        'dropdownName' => $currentDropdownName,
                        'item' => $child,
                        'navigation' => $navigation,
                        'index' => $loop->index,
                        'itemClass' => $itemClass,
                        'breakpoint' => $breakpoint,
                    ])
                @else
                    <x-capell-navigation::header.menu.item
                        :id="$id"
                        :item="$child"
                        :navigation="$navigation"
                        :index="$loop->index"
                        :item-class="$itemClass"
                        :breakpoint="$breakpoint"
                    />
                @endif
            @endforeach
        </ul>
    </li>
@else
    {{-- Theme Foundation requires Navigation, so its dropdown resolves at render time rather than when Navigation's views compile. --}}
    <x-dynamic-component
        component="capell::dropdown"
        :name="$currentDropdownName"
        background="bg-white"
        @class([
            $breakpoint->dropdownPanelClasses(),
            $breakpoint->dropdownWidthClasses() => $dropdownLayout === NavigationDropdownLayout::Dropdown,
            $breakpoint->megaDropdownClasses() => $dropdownLayout === NavigationDropdownLayout::Mega,
        ])
        container-tag="li"
        :container-class="$breakpoint->dropdownContainerClasses() . ' capell-menu-parent' . ($isInside ? ' capell-menu-parent-inside' : '')"
        panel-tag="div"
        :panel-click-outside="$onClickOutside"
        panel-hidden-class="pointer-events-none invisible opacity-0"
        panel-visible-class="visible opacity-100"
        :stop-trigger-click-propagation="true"
        trigger-click="toggle()"
        trigger-type="button"
        :use-float="false"
        :x-effect="$onOpen"
        :x-on:focusin.window="$onFocusElsewhere"
        :x-on:keydown.escape="$onEscape"
    >
        @if ($ownUrl !== null)
            <x-slot:beside>
                <a
                    href="{{ $ownUrl }}"
                    @if ($isCurrent) aria-current="page" @endif
                    @if (! empty($item->data['target'])) target="{{ $item->data['target'] }}" @endif
                    @if ($rel !== null) rel="{{ $rel }}" @endif
                    @if ($usesWireNavigate && ! $isExternalUrl) wire:navigate @endif
                    @class([...$itemClasses, 'capell-menu-name'])
                >
                    @if (SafeIcon::resolve($item->data['icon'] ?? null) !== null)
                        <x-dynamic-component
                            class="nav-item-icon h-6 w-6"
                            :component="SafeIcon::resolve($item->data['icon'])"
                        />
                    @endif

                    <span
                        @class([
                            $breakpoint->hiddenLabelClasses() => ! empty($item->data['hide_label']),
                        ])
                    >
                        {{ $item->label }}
                    </span>
                </a>
            </x-slot:beside>
        @endif

        <x-slot:trigger
            :aria-label="$ownUrl !== null ? __('capell-navigation::public.more_under', ['name' => $item->label]) : null"
            @class([...$itemClasses, 'capell-menu-arrow' => $ownUrl !== null])
        >
            @if ($ownUrl === null)
                @if (SafeIcon::resolve($item->data['icon'] ?? null) !== null)
                    <x-dynamic-component
                        class="nav-item-icon h-6 w-6"
                        :component="SafeIcon::resolve($item->data['icon'])"
                    />
                @endif

                <span
                    @class([
                $breakpoint->hiddenLabelClasses() => ! empty($item->data['hide_label']),
            ])
                >
                    {{ $item->label }}
                </span>
            @endif

            @svg('heroicon-o-chevron-right', $breakpoint->chevronClasses())
        </x-slot:trigger>

        <ul class="flex flex-col gap-1">
            <li
                class="nav-item-dropdown-header border-b border-gray-200 pb-1 {{ $breakpoint->mobileOnlyClass() }} dark:border-gray-700"
            >
                <button
                    type="button"
                    @class([
                        $dropdownItemClass,
                        'hover:text-primary focus:text-primary font-semibold',
                    ])
                    x-on:click="close($refs['{{ $currentDropdownName }}_toggle'])"
                >
                    @svg('heroicon-o-arrow-left', 'me-1 h-5 w-5 stroke-current rtl:rotate-180')
                    <span> {{ $item->label }} </span>
                </button>
            </li>
        </ul>

        <div
            @class([
                'flex flex-col gap-1',
                $breakpoint->megaGridClasses() => $dropdownLayout === NavigationDropdownLayout::Mega,
                $megaColumnClass => $dropdownLayout === NavigationDropdownLayout::Mega && ! $hasMegaPanel,
                $breakpoint->megaPanelGridClasses() => $hasMegaPanel,
            ])
            @if ($dropdownLayout === NavigationDropdownLayout::Mega) data-capell-interaction-navigation-mega-menu @endif
        >
            @if ($hasMegaPanel)
                <div class="rounded-lg bg-slate-50 p-4 dark:bg-slate-900">
                    @if (! empty($item->data['mega_panel_heading']))
                        <p class="text-sm font-semibold text-slate-950 dark:text-white">
                            {{ $item->data['mega_panel_heading'] }}
                        </p>
                    @endif

                    @if (! empty($item->data['mega_panel_description']))
                        <p class="mt-2 text-sm leading-6 text-slate-600 dark:text-slate-300">
                            {{ $item->data['mega_panel_description'] }}
                        </p>
                    @endif

                    @if (! empty($item->data['mega_panel_url']))
                        <a
                            href="{{ SafeUrl::sanitise($item->data['mega_panel_url']) ?? '#' }}"
                            class="text-primary mt-3 inline-flex text-sm font-semibold hover:underline focus:underline"
                            @if ($usesWireNavigate) wire:navigate @endif
                        >
                            {{ $item->label }}
                        </a>
                    @endif
                </div>
            @endif

            <ul
                @class([
                'flex flex-col gap-1',
                $breakpoint->megaChildrenGridClasses() => $dropdownLayout === NavigationDropdownLayout::Mega,
                $megaColumnClass => $dropdownLayout === NavigationDropdownLayout::Mega && $hasMegaPanel,
            ])
            >
                @foreach ($item->children as $id => $child)
                    @if ($child->children->count() > 0)
                        @include('capell-navigation::components.header.menu.dropdown', [
                            'id' => $id,
                            'dropdownName' => $currentDropdownName,
                            'item' => $child,
                            'navigation' => $navigation,
                            'index' => $loop->index,
                            'breakpoint' => $breakpoint,
                            'nested' => true,
                        ])
                    @else
                        @php($childUrl = SafeUrl::sanitise($child->data['url'] ?? null))
                        <li class="nav-item">
                            {{-- No safe destination: show text, never an anchor with an empty href. --}}
                            <{{ $childUrl !== null ? 'a' : 'span' }}
                                @if ($childUrl !== null) href="{{ $childUrl }}" @endif
                                @if ($childUrl !== null && $child->active) aria-current="page" @endif
                                @if ($childUrl !== null && ! empty($child->data['target'])) target="{{ $child->data['target'] }}" @endif
                                @if ($childUrl !== null && $usesWireNavigate) wire:navigate @endif
                                @class([
                                    $dropdownItemClass,
                                    'hover:text-primary focus:text-primary' => ! $child->active,
                                    'active text-primary dark:text-primary' => $child->active,
                                    $child->data['class'] ?? '',
                                ])
                            >
                                <span> {{ $child->label }} </span>
                            </{{ $childUrl !== null ? 'a' : 'span' }}>
                        </li>
                    @endif
                @endforeach
            </ul>
        </div>
    </x-dynamic-component>
@endif
