<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Filament\Resources\Navigations\Pages\EditNavigation;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Dom\Element;
use Dom\HTMLDocument;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Str;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)->group('navigation');

it('renders and performs the documented default navigation nesting actions', function (): void {
    Language::factory()->default()->create();
    test()->actingAsAdmin();
    $first = (string) Str::uuid();
    $second = (string) Str::uuid();
    $child = (string) Str::uuid();
    $item = fn (string $label): array => [
        'type' => NavigationItemType::Link,
        'label' => $label,
        'data' => ['url' => 'https://example.com'],
    ];
    $navigation = Navigation::factory()->items([
        $first => [...$item('First'), 'children' => [$child => $item('Child')]],
        $second => $item('Second'),
    ])->create();

    $component = livewire(EditNavigation::class, ['record' => $navigation->getRouteKey()])->assertSuccessful();
    $dom = HTMLDocument::createFromString($component->html(), LIBXML_NOERROR, 'UTF-8');
    $assertActionButton = function (HTMLDocument $document, string $label, string $action, string $key): void {
        $matchingButtons = [];
        foreach ($document->querySelectorAll('.capell-menu-more button') as $button) {
            if (trim((string) $button->textContent) === $label && str_contains($button->getAttribute('wire:click') ?? '', $key)) {
                $matchingButtons[] = $button;
            }
        }

        expect($matchingButtons)->toHaveCount(1);
        expect($matchingButtons[0]->getAttribute('wire:click'))->toContain("mountAction('" . $action . "'");
    };
    $assertActionButton($dom, 'Make it a sub-item', 'indent', $second);
    // With two top-level items the first has no Move up and the last has no Move down.
    foreach (['Move up', 'Move down'] as $label) {
        $buttons = array_filter(
            iterator_to_array($dom->querySelectorAll('.capell-menu-more button')),
            fn (Element $button): bool => trim((string) $button->textContent) === $label,
        );
        expect(count($buttons))->toBe(1, $label . ' must render once for two top-level navigation items');
    }

    $component->callAction(TestAction::make('indent')->schemaComponent('items', schema: 'form')
        ->arguments(['cachedRecordKey' => $second, 'statePath' => 'data.items.' . $second]))
        ->assertHasNoFormErrors();
    expect($component->get('data.items.' . $first . '.children'))->toHaveKey($second);
    $component->call('save')->assertHasNoFormErrors();
    expect($navigation->refresh()->items[$first]->children->toCollection()->has($second))->toBeTrue();

    $component = livewire(EditNavigation::class, ['record' => $navigation->getRouteKey()])->assertSuccessful();
    $dom = HTMLDocument::createFromString($component->html(), LIBXML_NOERROR, 'UTF-8');
    $assertActionButton($dom, 'Move out one level', 'dedent', $second);
    $component->callAction(TestAction::make('dedent')->schemaComponent('items', schema: 'form')
        ->arguments(['cachedRecordKey' => $second, 'statePath' => 'data.items.' . $first . '.children.' . $second]))
        ->assertHasNoFormErrors()
        ->call('save')
        ->assertHasNoFormErrors();
    expect($navigation->refresh()->items)->toHaveKey($second);
});
