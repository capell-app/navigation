<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Items of a menu were stored under random keys. MySQL sorts the keys of a JSON object, so nobody could change the order
 * of a menu there. This turns each menu into a list, children included, in the order the database returns it now, which
 * is the order visitors see. The old key moves into the item. Menus in the bin and copies in a workspace are included.
 *
 * A menu that is a list already, with a key in every item, is left alone, so running this twice changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = TableName::resolve('navigations');

        if (! Schema::hasTable($table)) {
            return;
        }

        DB::table($table)->select('id')->orderBy('id')->chunkById(200, function (Collection $rows) use ($table): void {
            foreach ($rows->pluck('id') as $id) {
                DB::transaction(function () use ($id, $table): void {
                    // Read under a lock, so a menu saved while this runs is not put back to its older items.
                    $stored = DB::table($table)->where('id', $id)->lockForUpdate()->value('items');
                    $items = is_string($stored) ? json_decode($stored) : null;

                    if (! is_array($items) && ! is_object($items)) {
                        return;
                    }

                    $taken = [];
                    $flags = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;
                    $list = json_encode($this->listed($items, $taken), $flags);

                    if ($list !== json_encode($items, $flags)) {
                        DB::table($table)->where('id', $id)->update(['items' => $list]);
                    }
                });
            }
        });
    }

    public function down(): void
    {
        // Every version of the package reads a list. The old form would lose the order again.
    }

    /**
     * Items are read as objects, so an empty object among their settings stays one.
     *
     * @param  array<array-key, mixed>|object  $items
     * @param  array<string, true>  $taken
     * @return list<mixed>
     */
    private function listed(array|object $items, array &$taken): array
    {
        $list = [];

        foreach (is_object($items) ? get_object_vars($items) : $items as $outerKey => $item) {
            if (! is_object($item)) {
                $list[] = $item;

                continue;
            }

            $fields = get_object_vars($item);
            $key = (string) Str::uuid();

            foreach ([$fields['key'] ?? null, $outerKey] as $wanted) {
                if (is_string($wanted) && trim($wanted) !== '' && ! isset($taken[$wanted])) {
                    $key = $wanted;

                    break;
                }
            }

            $taken[$key] = true;
            $fields['key'] = $key;

            if (is_array($fields['children'] ?? null) || is_object($fields['children'] ?? null)) {
                $fields['children'] = $this->listed($fields['children'], $taken);
            }

            $list[] = (object) $fields;
        }

        return $list;
    }
};
