<?php

declare(strict_types=1);

use Capell\Navigation\Actions\SeedNavigationScreenshotFixtureAction;
use Capell\Notes\Enums\NoteStatus;
use Capell\Notes\Enums\NoteVisibility;
use Capell\Notes\Models\Note;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

Route::middleware(['web', 'auth'])->get('/screenshot-fixtures/navigation/{screen}', static function (string $screen): RedirectResponse {
    abort_unless(in_array($screen, ['page', 'site', 'landing-page'], true), 404);
    $page = resolve(SeedNavigationScreenshotFixtureAction::class)->handle(landingPage: $screen === 'landing-page');
    $routeKey = $page->getRouteKey();
    throw_unless(is_int($routeKey) || is_string($routeKey), RuntimeException::class, 'The Navigation screenshot page route key must be scalar.');

    if (in_array($screen, ['page', 'landing-page'], true)) {
        $author = auth()->user();

        // The page form also shows the notes of the page. With one there, the picture has no empty table in it.
        if (class_exists(Note::class) && Schema::hasTable('notes') && $author instanceof Model) {
            Note::query()->firstOrCreate(
                ['subject_type' => $page->getMorphClass(), 'subject_id' => $page->getKey()],
                [
                    'author_type' => $author->getMorphClass(),
                    'author_id' => $author->getKey(),
                    'body' => $screen === 'page' ? 'The bus stop moves in January. Check the directions then.' : 'Change the first picture in March, when the garden is out.',
                    'status' => NoteStatus::Open,
                    'visibility' => NoteVisibility::RecordEditors,
                ],
            );
        }

        return redirect('/admin/pages/' . $routeKey . '/edit');
    }

    $siteId = $page->site_id;
    throw_unless(is_int($siteId) || is_string($siteId), RuntimeException::class, 'The Navigation screenshot site route key must be scalar.');

    return redirect('/admin/sites/' . $siteId . '/edit');
});
