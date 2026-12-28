<?php

declare(strict_types=1);

namespace Capell\Navigation\Console\Commands;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Install\ConsoleProgressReporter;
use Capell\Navigation\Actions\SetupNavigationPackageAction;
use Capell\Navigation\Providers\NavigationServiceProvider;
use Illuminate\Console\Command;
use Throwable;

class SetupCommand extends Command
{
    protected $signature = 'capell:navigation-setup {--sites=}';

    protected $description = 'Create initial navigation structure for sites.';

    public function handle(): int
    {
        try {
            SetupNavigationPackageAction::run(
                CapellCore::getPackage(NavigationServiceProvider::$packageName),
                ['sites' => $this->option('sites')],
                new ConsoleProgressReporter($this),
            );
        } catch (Throwable $throwable) {
            $this->error('Navigation setup command failed: ' . $throwable->getMessage());
            throw_if(app()->environment('testing'), $throwable);

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
