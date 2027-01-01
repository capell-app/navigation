<?php

declare(strict_types=1);

namespace Capell\Navigation\Filament\Components\Forms\Navigation;

use Closure;
use Filament\Actions\Action as FilamentAction;
use Illuminate\Support\HtmlString;
use Override;
use Saade\FilamentAdjacencyList\Forms\Components\Actions\Action;
use Saade\FilamentAdjacencyList\Forms\Components\AdjacencyList;

/**
 * The list of a menu's items: a name with its address under it, an Edit button and a menu of what else can be done.
 *
 * The package's own view shows the buttons only on hover, with a utility class the finished admin stylesheet does
 * not hold, so nobody ever saw them. This view uses its own classes, styled by resources/css/menu-items.css, which
 * `filament:assets` publishes: a running site needs no stylesheet build.
 */
class MenuItemList extends AdjacencyList
{
    protected string $view = 'capell-navigation::filament.forms.menu-item-list';

    protected ?Closure $itemAddress = null;

    /** Where an item leads, shown small under its name. */
    public function itemAddress(?Closure $address): static
    {
        $this->itemAddress = $address;

        return $this;
    }

    /** @param  array<array-key, mixed>  $item */
    public function getItemAddress(array $item): ?string
    {
        $address = $this->evaluate($this->itemAddress, ['item' => $item]);

        return is_string($address) && $address !== '' ? $address : null;
    }

    #[Override]
    public function getEditAction(): Action
    {
        // As in the other lists: the icon with its word.
        return $this->named(parent::getEditAction(), 'item_edit_button')
            ->link()
            ->color('primary')
            ->modalHeading(fn (): string => (string) __('capell-navigation::generic.item_edit'))
            ->modalSubmitActionLabel(fn (): string => (string) __('capell-navigation::generic.item_edit_submit'));
    }

    #[Override]
    public function getAddChildAction(): Action
    {
        return $this->named(parent::getAddChildAction(), 'item_add_inside')
            ->modalHeading(fn (): string => (string) __('capell-navigation::generic.item_add_inside'));
    }

    #[Override]
    public function getMoveUpAction(): Action
    {
        return $this->named(parent::getMoveUpAction(), 'item_move_up');
    }

    #[Override]
    public function getMoveDownAction(): Action
    {
        return $this->named(parent::getMoveDownAction(), 'item_move_down');
    }

    #[Override]
    public function getIndentAction(): Action
    {
        return $this->named(parent::getIndentAction(), 'item_move_in');
    }

    #[Override]
    public function getDedentAction(): Action
    {
        return $this->named(parent::getDedentAction(), 'item_move_out');
    }

    #[Override]
    public function getDeleteAction(): Action
    {
        return $this->named(parent::getDeleteAction(), 'item_remove')
            ->color('danger')
            ->modalHeading(fn (): string => (string) __('capell-navigation::generic.item_remove_heading'))
            ->modalDescription(fn (): string => (string) __('capell-navigation::generic.item_remove_info'))
            ->modalSubmitActionLabel(fn (): string => (string) __('capell-navigation::generic.item_remove_heading'))
            ->modalSubmitAction(fn (FilamentAction $action): FilamentAction => $action->color('danger'));
    }

    /** Dragging needs a pointer, and the move buttons do the same by keyboard, so the handle is not a Tab stop. */
    #[Override]
    public function getReorderAction(): Action
    {
        return $this->named(parent::getReorderAction(), 'item_drag')
            // Six dots, the usual sign for something to drag. Two arrows looked like sorting.
            ->icon(new HtmlString(
                '<svg class="fi-icon fi-size-sm" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">'
                . '<circle cx="7" cy="5" r="1.5"/><circle cx="13" cy="5" r="1.5"/><circle cx="7" cy="10" r="1.5"/>'
                . '<circle cx="13" cy="10" r="1.5"/><circle cx="7" cy="15" r="1.5"/><circle cx="13" cy="15" r="1.5"/></svg>',
            ))
            ->extraAttributes(['tabindex' => '-1'], merge: true);
    }

    private function named(Action $action, string $key): Action
    {
        return $action->label(fn (): string => (string) __('capell-navigation::generic.' . $key));
    }
}
