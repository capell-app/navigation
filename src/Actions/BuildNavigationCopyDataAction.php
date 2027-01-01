<?php

declare(strict_types=1);

namespace Capell\Navigation\Actions;

use Capell\Core\Actions\IncrementNameAction;
use Capell\Navigation\Models\Navigation;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * What the copy window starts with: the menu as it is, under a name and a key that no menu of its site holds, so
 * that it can be saved as offered. A theme asks for a menu by key, so the copy never takes the original's place.
 *
 * @method static array<string, mixed> run(Navigation $menu, array<string, mixed> $data)
 */
final class BuildNavigationCopyDataAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function handle(Navigation $menu, array $data): array
    {
        $name = resolve(IncrementNameAction::class)->handle((string) $menu->name);

        while ($this->isTaken($menu, 'name', $name)) {
            $name = resolve(IncrementNameAction::class)->handle($name);
        }

        $base = preg_replace('/-\d{1,9}$/', '', $menu->key) ?? $menu->key;
        $number = 2;

        while ($this->isTaken($menu, 'key', $base . '-' . $number)) {
            $number++;
        }

        return [...$data, 'name' => $name, 'key' => $base . '-' . $number];
    }

    /** A deleted menu still holds its name and key, and may be restored. */
    private function isTaken(Navigation $menu, string $column, string $value): bool
    {
        return Navigation::withTrashed()
            ->where('site_id', $menu->site_id)
            ->where($column, $value)
            ->exists();
    }
}
