<?php

namespace App\Filament\Concerns;

use App\Domain\Financial\Actions\SetManualDueDateAction;
use App\Domain\Financial\Models\PaymentScheduleItem;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;

/** Definir o vencimento à mão (trava) e devolver ao cálculo automático. */
trait HasDueDateActions
{
    protected function setDueDateAction(): Action
    {
        return Action::make('setDueDate')
            ->label(__('forms.labels.set_due_date'))
            ->icon('heroicon-o-calendar')
            ->color('info')
            ->fillForm(fn (PaymentScheduleItem $record) => ['due_date' => $record->due_date?->toDateString()])
            ->form([
                DatePicker::make('due_date')
                    ->label(__('forms.labels.due_date'))
                    ->helperText(__('due_dates.lock_helper'))
                    ->required(),
            ])
            ->visible(fn (PaymentScheduleItem $record) => ! $record->status->isResolved()
                && auth()->user()?->can('edit-payments'))
            ->action(function (PaymentScheduleItem $record, array $data) {
                app(SetManualDueDateAction::class)->lock($record, $data['due_date'], auth()->id());

                Notification::make()->title(__('due_dates.locked'))->success()->send();
            });
    }

    protected function unlockDueDateAction(): Action
    {
        return Action::make('unlockDueDate')
            ->label(__('due_dates.unlock'))
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(__('due_dates.unlock_confirm'))
            ->visible(fn (PaymentScheduleItem $record) => $record->isDueDateLocked()
                && ! $record->status->isResolved()
                && auth()->user()?->can('edit-payments'))
            ->action(function (PaymentScheduleItem $record) {
                app(SetManualDueDateAction::class)->unlock($record);

                Notification::make()->title(__('due_dates.unlocked'))->success()->send();
            });
    }
}
