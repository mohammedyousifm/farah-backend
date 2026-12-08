<?php

namespace App\Filament\Resources\Users\Pages;

use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\Wallet\WalletTransactionResource;
use App\Filament\Support\Act;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\SystemNotification;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Str;

class ViewUser extends ViewRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            WalletTransactionResource::grantAction(user: function (): User {
                /** @var User $user */
                $user = $this->getRecord();

                return $user;
            }),
            Action::make('notify')->label(__('admin.actions.notify_user'))->icon('heroicon-o-bell-alert')->color('gray')
                ->visible(fn (User $record) => (Act::can('notifications.manage') || Act::can('users.manage')) && $record->type === UserType::Customer && $record->status === UserStatus::Active)
                ->modalDescription(__('admin.users.notify_hint'))
                ->schema([
                    TextInput::make('title')->label(__('admin.fields.title'))->required()->maxLength(120),
                    Textarea::make('body')->label(__('admin.fields.message'))->required()->rows(4)->maxLength(500),
                ])
                ->action(fn (User $record, array $data) => Act::run(function () use ($record, $data) {
                    SystemNotification::send($record, 'campaign', ['title' => $data['title'], 'body' => $data['body']]);
                    AuditLog::record('user.notified', $record, [], ['title' => $data['title'], 'message' => Str::limit($data['body'], 200)]);
                }, __('admin.users.notify_sent'))),
            ...UserResource::statusActions(),
        ];
    }
}
