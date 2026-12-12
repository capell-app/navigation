<?php

declare(strict_types=1);

use Capell\Admin\Support\Blueprints\BlueprintSubjectOptions;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\BlueprintSubjectRegistry;
use Capell\Navigation\Models\Navigation;

it('registers the navigation model with Capell core', function (): void {
    expect(CapellCore::getModels())->toContain(Navigation::class);
});

it('names navigation blueprints in the Blueprints list instead of calling them unavailable', function (): void {
    expect(resolve(BlueprintSubjectRegistry::class)->descriptorOrNull('navigation')?->modelClass)->toBe(Navigation::class)
        ->and(BlueprintSubjectOptions::label('navigation'))->toBe('Navigation');
});
