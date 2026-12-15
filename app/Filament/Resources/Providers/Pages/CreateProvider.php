<?php

namespace App\Filament\Resources\Providers\Pages;

use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Filament\Resources\Providers\ProviderResource;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\OtpService;
use App\Services\ProviderService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * The admin signs a NEW provider up on their behalf: the owner's account and the provider are made together,
 * as on the sign-up page, and the account starts as a draft. The admin vouches for the e-mail and the mobile
 * (no code is sent) and types a first password for the owner. The rest is filled in the provider's dashboard,
 * by the owner or by the admin (ViewProvider "enter").
 */
class CreateProvider extends CreateRecord
{
    protected static string $resource = ProviderResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $account = Arr::only($data, ['owner_name', 'owner_email', 'owner_phone', 'owner_password']);
        $data = Arr::except($data, array_keys($account));

        // Either both are made or neither: a provider that fails to save leaves no orphan account behind.
        return DB::transaction(function () use ($account, $data) {
            $owner = User::create([
                'name' => trim($account['owner_name']),
                'email' => strtolower(trim($account['owner_email'])),
                'phone' => OtpService::normalize($account['owner_phone']),
                'password' => $account['owner_password'],
                'type' => UserType::Customer, // ProviderService::register turns it into a provider account
                'status' => UserStatus::Active,
                'locale' => 'ar',
            ]);
            $owner->forceFill(['email_verified_at' => now(), 'phone_verified_at' => now()])->save();

            // The business is reached on the owner's own contacts unless others were typed.
            $data['email'] = filled($data['email'] ?? null) ? $data['email'] : $owner->email;
            $data['phone'] = filled($data['phone'] ?? null) ? $data['phone'] : $owner->phone;

            // A draft, as after a sign-up: the steps are completed in the dashboard and the request is sent from there.
            $provider = app(ProviderService::class)->register($owner, array_filter($data, fn ($v) => $v !== null && $v !== ''), submit: false);
            AuditLog::record('provider.created_by_admin', $provider, [], ['owner' => $owner->email]);

            return $provider;
        });
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
