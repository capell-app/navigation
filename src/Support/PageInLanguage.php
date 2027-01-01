<?php

declare(strict_types=1);

namespace Capell\Navigation\Support;

use Capell\Core\Actions\Translations\ResolveTranslationAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Illuminate\Database\Eloquent\Model;

/**
 * Gives a page the name and the address it has in one language, or in the language the owner chose to fall back to.
 *
 * Both are null when neither language has the page. An address that only forwards to the page never counts.
 */
final class PageInLanguage
{
    /**
     * @template TPage of Model&Pageable
     *
     * @param  TPage  $page
     * @return TPage
     */
    public static function apply(Model&Pageable $page, Language $language): Model&Pageable
    {
        $served = ResolveTranslationAction::run($page, $language);
        $addresses = $page->pageUrls->filter(static fn (PageUrl $url): bool => $url->type === null && $url->status);

        $page->setRelation('translation', $served?->translation);
        $page->setRelation('pageUrl', $served === null ? null : (
            $addresses->firstWhere('language_id', $served->servedLanguageId)
            ?? $addresses->firstWhere('language_id', $language->getKey())
        ));

        return $page;
    }
}
