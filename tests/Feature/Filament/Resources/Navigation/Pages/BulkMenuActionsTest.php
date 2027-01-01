<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Navigation\Filament\Resources\Navigations\Pages\ListNavigations;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;

use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)
    ->group('navigation');

beforeEach(function (): void {
    Language::factory()->default()->create();

    $this->site = Site::factory()->create();
    $this->ownMenu = Navigation::factory()->site($this->site)->create();
    // Every site shows this menu, so only somebody who looks after all of them may change it.
    $this->sharedMenu = Navigation::factory()->create(['site_id' => null]);

    $user = test()->createUser();
    assert($user instanceof User);
    config()->set('permission.teams', true);
    resolve(PermissionRegistrar::class)->teams = true;
    $role = Role::query()->firstOrCreate(['name' => 'menu-bulk-editor', 'guard_name' => 'web']);

    foreach (['ViewAny', 'View', 'Delete', 'DeleteAny', 'Restore', 'RestoreAny', 'ForceDelete', 'ForceDeleteAny'] as $grant) {
        $role->givePermissionTo(Permission::findOrCreate($grant . ':Navigation', 'web'));
    }

    $user->assignRoleForSite($this->site, $role);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($this->site);
    test()->actingAs($user);
});

it('deletes only the menus of their own site for somebody who selects a shared one as well', function (): void {
    livewire(ListNavigations::class)
        ->assertCanSeeTableRecords([$this->ownMenu, $this->sharedMenu])
        ->selectTableRecords([$this->ownMenu, $this->sharedMenu])
        ->callAction(TestAction::make('delete')->table()->bulk());

    expect(Navigation::query()->whereKey($this->ownMenu->getKey())->exists())->toBeFalse()
        ->and(Navigation::query()->whereKey($this->sharedMenu->getKey())->exists())->toBeTrue();
});

it('restores and deletes for good only the menus of their own site', function (string $action, int $left): void {
    $this->ownMenu->delete();
    $this->sharedMenu->delete();

    livewire(ListNavigations::class)
        ->filterTable('trashed', false)
        ->selectTableRecords([$this->ownMenu, $this->sharedMenu])
        ->callAction(TestAction::make($action)->table()->bulk());

    expect(Navigation::onlyTrashed()->whereKey($this->ownMenu->getKey())->exists())->toBeFalse()
        ->and(Navigation::withTrashed()->whereKey($this->ownMenu->getKey())->count())->toBe($left)
        ->and(Navigation::onlyTrashed()->whereKey($this->sharedMenu->getKey())->exists())->toBeTrue();
})->with(['restore' => ['restore', 1], 'delete for good' => ['forceDelete', 0]]);
