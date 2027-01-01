@props([
    'usesAlpine' => true,
])

{{-- The switch between light and dark. The header around it has `isDarkMode` and `toggleDarkMode()`. --}}
<button
    type="button"
    class="capell-header-scheme hover:text-primary focus:text-primary relative z-50 order-last flex h-11 w-11 shrink-0 cursor-pointer items-center justify-center rounded-full border border-gray-100 dark:border-gray-600"
    aria-label="{{ __('capell-frontend::generic.dark_mode') }}"
    @if ($usesAlpine)
        x-on:click="toggleDarkMode"
        x-bind:aria-label="
            isDarkMode
                ? @js(__('capell-frontend::generic.light_mode'))
                : @js(__('capell-frontend::generic.dark_mode'))
        "
        x-bind:title="
            isDarkMode
                ? @js(__('capell-frontend::generic.light_mode'))
                : @js(__('capell-frontend::generic.dark_mode'))
        "
    @endif
>
    @svg('heroicon-o-sun', 'hidden h-5 w-5 dark:block')
    @svg('heroicon-o-moon', 'h-5 w-5 stroke-current dark:hidden')
</button>
