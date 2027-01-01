<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Navigation\Filament\Resources\Navigations\Pages\EditNavigation;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)->group('navigation');

it('keeps what is stored with a menu and not shown in its form', function (): void {
    Language::factory()->default()->create();
    test()->actingAsAdmin();
    $navigation = Navigation::factory()->create(['name' => 'Before', 'meta' => ['component' => 'site.menu', 'kept_by' => 'an extension']]);

    livewire(EditNavigation::class, ['record' => $navigation->getRouteKey()])
        ->fillForm(['name' => 'After'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($navigation->refresh()->name)->toBe('After')
        ->and($navigation->meta)->toMatchArray(['component' => 'site.menu', 'kept_by' => 'an extension']);
});
