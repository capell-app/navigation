<?php

declare(strict_types=1);

namespace Capell\Navigation\Actions;

use Capell\Core\Actions\Translations\ConstrainToServedTranslationAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Language;
use Capell\Navigation\Support\PageInLanguage;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The pages a menu can show, with their name and address in the menu's language.
 *
 * It follows the lists of pages in Core: a page that the language does not have is left out, unless the owner gave the
 * language another one to fall back to. Then the page comes with the name and the address of that one.
 *
 * @method static Collection<int, Model&Pageable<Model>> run(class-string<Model&Pageable<Model>> $modelClass, list<int> $ids, int $siteId, ?Language $language = null)
 */
final class ResolvePublicNavigationPagesAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  class-string<Model&Pageable<Model>>  $modelClass
     * @param  list<int>  $ids
     * @param  Language|null  $language  null asks only whether visitors can open the page in any language
     * @return Collection<int, Model&Pageable<Model>>
     */
    public function handle(string $modelClass, array $ids, int $siteId, ?Language $language = null): Collection
    {
        $model = new $modelClass;

        $pages = $modelClass::query()
            ->with($language instanceof Language ? ['translations', 'pageUrls'] : ['translation', 'pageUrl'])
            ->whereIn($model->getKeyName(), $ids)
            ->where('site_id', $siteId)
            ->publishedDate()
            ->whereHas('blueprint', fn (BuilderContract $query): BuilderContract => $query->enabled()->accessible())
            ->when(
                $language instanceof Language,
                function (Builder $query) use ($language): void {
                    if (! $language instanceof Language) {
                        return;
                    }

                    ConstrainToServedTranslationAction::run(
                        $query,
                        $language,
                        fn (BuilderContract $url, array $languageIds): BuilderContract => $url->whereNull('type')->enabled()->whereIn('language_id', $languageIds),
                    );
                },
                fn (Builder $query): Builder => $query->whereHas('pageUrl', fn (BuilderContract $url): BuilderContract => $url->enabled()),
            )
            ->orderBy($model->getKeyName())
            ->get();

        return $language instanceof Language
            ? $pages->each(fn (Model&Pageable $page): Model&Pageable => PageInLanguage::apply($page, $language))
            : $pages;
    }
}
