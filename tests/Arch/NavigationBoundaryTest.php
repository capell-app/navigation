<?php

declare(strict_types=1);

use Capell\Tests\Support\PackageSourcePrefilter;
use Symfony\Component\Finder\Finder;

/*
 * Pest's not->toUse() parses every file of every package it is told to look for and holds them all at once. For the
 * packages below that took 700 MB, and in a full run more than one test file may need. What Navigation uses is written
 * in its own source, so only that is read.
 */
it('does not import packages that depend on it', function (): void {
    $using = [];

    foreach (Finder::create()->files()->name('*.php')->in(dirname(__DIR__, 2) . '/src') as $file) {
        if (navigationSourceUsesADependant($file->getContents())) {
            $using[] = $file->getRelativePathname();
        }
    }

    expect($using)->toBe([]);
});

it('sees each way a source file can name such a package', function (string $source, bool $uses): void {
    expect(navigationSourceUsesADependant('<?php ' . $source))->toBe($uses);
})->with([
    'an import' => ['use Capell\Blog\Models\Article;', true],
    'a full name' => ['return \Capell\Tags\Models\Tag::query();', true],
    'a name in a string' => ["return class_exists('Capell\\\\SeoSuite\\\\Actions\\\\Audit');", true],
    'a group import' => ['use Capell\{LayoutBuilder\Models\Widget};', true],
    'a comment' => ['// Capell\Blog adds its own items.', false],
    'a package whose name only starts the same' => ['use Capell\MediaLibrary\Models\Item;', false],
    'Navigation and Core' => ['use Capell\Core\Models\Page; use Capell\Navigation\Models\Navigation;', false],
]);

arch()
    ->expect('Capell\Navigation')
    ->classes()
    ->toUseStrictEquality();

function navigationSourceUsesADependant(string $source): bool
{
    $code = implode('', array_map(
        static fn (array|string $token): string => is_string($token) ? $token : (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]),
        token_get_all($source),
    ));

    return PackageSourcePrefilter::mentionsAnyNamespace($code, [
        'Capell\Address',
        'Capell\Blog',
        'Capell\FormBuilder',
        'Capell\Media',
        'Capell\LayoutBuilder',
        'Capell\Marketplace',
        'Capell\SeoSuite',
        'Capell\Tags',
        'Capell\Themes',
        'Capell\PublishingStudio',
    ]);
}
