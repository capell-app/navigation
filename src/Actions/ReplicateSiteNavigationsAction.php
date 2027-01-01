<?php

declare(strict_types=1);

namespace Capell\Navigation\Actions;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Site;
use Capell\Navigation\Enums\NavigationItemType;
use Capell\Navigation\Models\Navigation;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static void run(Site $source, Site $replica, array<int|string, Pageable> $replacementPages = [])
 */
class ReplicateSiteNavigationsAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<int|string, Pageable>  $replacementPages
     */
    public function handle(Site $source, Site $replica, array $replacementPages = []): void
    {
        $sourceNavigations = Navigation::query()
            ->where('site_id', $source->getKey())
            ->get();

        $languageIds = $replica->translations()->pluck('language_id');

        foreach ($sourceNavigations->groupBy('key') as $copies) {
            // A site can be copied to start one in another language. Its menus would then be kept for a language the
            // copy does not have and show nowhere, so the first of each takes the language of the copy.
            $needsLanguage = ! $copies->contains(
                static fn (Navigation $navigation): bool => $navigation->language_id === null || $languageIds->contains($navigation->language_id),
            );

            foreach ($copies as $navigation) {
                $clone = $navigation->replicate();
                $clone->site()->associate($replica);
                $clone->items = $this->mapItems($navigation->getRawOriginal('items'), $replacementPages);

                if ($needsLanguage && $replica->language_id !== null) {
                    $clone->language_id = $replica->language_id;
                    $needsLanguage = false;
                }

                $clone->save();
            }
        }
    }

    /**
     * @param  array<int|string, Pageable>  $replacementPages
     * @return array<array-key, mixed>
     */
    private function mapItems(?string $rawItems, array $replacementPages): array
    {
        if ($rawItems === null || $rawItems === '') {
            return [];
        }

        $decoded = json_decode($rawItems, true);

        if (! is_array($decoded)) {
            return [];
        }

        return $this->remapItemList($decoded, $replacementPages);
    }

    /**
     * @param  array<int|string, mixed>  $items
     * @param  array<int|string, Pageable>  $replacementPages
     * @return array<int|string, mixed>
     */
    private function remapItemList(array $items, array $replacementPages): array
    {
        $result = [];

        foreach ($items as $key => $item) {
            if (! is_array($item)) {
                continue;
            }

            if (($item['type'] ?? null) === NavigationItemType::Page->value) {
                $sourcePageId = $item['data']['pageable_id'] ?? null;

                if ($sourcePageId !== null && isset($replacementPages[$sourcePageId])) {
                    $replacement = $replacementPages[$sourcePageId];
                    $item['data'] = [
                        ...(is_array($item['data']) ? $item['data'] : []),
                        'pageable_id' => $replacement->getKey(),
                        'pageable_type' => $replacement->getMorphClass(),
                        'site_id' => $replacement->site_id,
                    ];
                }
            }

            if (isset($item['children']) && is_array($item['children']) && $item['children'] !== []) {
                $item['children'] = $this->remapItemList($item['children'], $replacementPages);
            }

            $result[$key] = $item;
        }

        return $result;
    }
}
