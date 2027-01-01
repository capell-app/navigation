<?php

declare(strict_types=1);

namespace Capell\Navigation\Filament\Resources\Navigations\Pages;

use Capell\Admin\Filament\Actions\CreateAction;
use Capell\Admin\Filament\Actions\DeleteAction;
use Capell\Admin\Filament\Actions\ReplicateAction;
use Capell\Admin\Filament\Concerns\HasCreateActionOnEditPage;
use Capell\Admin\Filament\Concerns\HasExtensibleRecordHeading;
use Capell\Admin\Filament\Concerns\HasPrimaryHeaderAction;
use Capell\Navigation\Actions\BuildNavigationCopyDataAction;
use Capell\Navigation\Filament\Resources\Navigations\NavigationResource;
use Capell\Navigation\Models\Navigation;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Override;

/**
 * @property-read Navigation $record
 */
class EditNavigation extends EditRecord
{
    use HasCreateActionOnEditPage;
    use HasExtensibleRecordHeading;
    use HasPrimaryHeaderAction;

    /** The menu as it was stored when this editor read it, so a change made elsewhere since then is noticed. */
    #[Locked]
    public ?string $readVersion = null;

    /** The menu, its page references and its key are saved together, or not at all. */
    protected ?bool $hasDatabaseTransactions = true;

    /** @return class-string<NavigationResource> */
    #[Override]
    public static function getResource(): string
    {
        return NavigationResource::class;
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        return (string) __('capell-admin::heading.edit_navigation_record', [
            'name' => Str::limit((string) $this->record->name, 40),
            'site' => Str::limit((string) ($this->record->site->name ?? ''), 40),
        ]);
    }

    /**
     * Leaving with changes that are not saved asks first. A site with its own panel provider does not turn this on
     * for the panel, and a menu's added and moved items are only kept by Save.
     */
    #[Override]
    protected function hasUnsavedDataChangesAlert(): bool
    {
        return true;
    }

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            RestoreAction::make(),
            DeleteAction::make()
                ->modalHeading(__('capell-navigation::navigation.delete_modal.heading'))
                ->modalDescription(__('capell-navigation::navigation.delete_modal.description')),
            ForceDeleteAction::make()
                ->modalHeading(__('capell-navigation::navigation.force_delete_modal.heading'))
                ->modalDescription(__('capell-navigation::navigation.force_delete_modal.description')),
            ActionGroup::make([
                CreateAction::make()
                    ->groupedIcon('heroicon-o-plus-circle')
                    ->redirectAfterCreate(),
                ReplicateAction::make()
                    ->schema($this->replicateNavigationSchema(...))
                    ->mutateRecordDataUsing(fn (Navigation $record, array $data): array => BuildNavigationCopyDataAction::run($record, $data))
                    ->hidden($this->record->trashed()),
            ]),
        ];
    }

    protected function replicateNavigationSchema(Schema $schema): Schema
    {
        return NavigationResource::form($schema->operation('replicate')->model($this->record));
    }

    protected function afterFill(): void
    {
        $this->readVersion = $this->storedVersion();
    }

    /**
     * Saving writes every item of the form, so it would undo a page added or moved from its own editor meanwhile.
     * The person is told first; the form keeps their work, and saving again replaces the newer menu.
     */
    protected function beforeSave(): void
    {
        $stored = $this->storedVersion();

        if ($stored === $this->readVersion) {
            return;
        }

        $this->readVersion = $stored;

        Notification::make()
            ->warning()
            ->persistent()
            ->title(__('capell-navigation::navigation.changed_meanwhile.title'))
            ->body(__('capell-navigation::navigation.changed_meanwhile.body'))
            ->actions([
                Action::make('reload')
                    ->label(__('capell-navigation::navigation.changed_meanwhile.reload'))
                    ->button()
                    ->url(NavigationResource::getUrl('edit', ['record' => $this->getRecord()])),
            ])
            ->send();

        $this->halt(shouldRollbackDatabaseTransaction: true);
    }

    protected function afterSave(): void
    {
        $this->readVersion = $this->storedVersion();
        $this->notifyEditRecordHeadingSaved();
    }

    /** What the form can overwrite. Locked, so nothing changes between the look and the save. */
    private function storedVersion(): string
    {
        $menu = Navigation::withTrashed()->whereKey($this->record->getKey())->lockForUpdate()->firstOrFail();

        return hash('xxh128', serialize(Arr::only($menu->getAttributes(), $menu->getFillable())));
    }
}
