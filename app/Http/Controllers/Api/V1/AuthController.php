<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BookingStatus;
use App\Enums\OrderStatus;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Auth\DeviceTokenRequest;
use App\Http\Requests\Api\Auth\RequestOtpRequest;
use App\Http\Requests\Api\Auth\UpdateProfileRequest;
use App\Http\Requests\Api\Auth\VerifyOtpRequest;
use App\Http\Resources\UserResource;
use App\Models\AppVersion;
use App\Models\DeviceToken;
use App\Models\Refund;
use App\Models\User;
use App\Services\OtpService;
use App\Support\Geo;
use App\Support\Wait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;

/**
 * Passwordless login: request an OTP for a phone/email, verify it, receive a
 * Sanctum token. The same flow registers new customers (is_new = true).
 */
class AuthController extends Controller
{
    public function __construct(private OtpService $otp) {}

    public function requestOtp(RequestOtpRequest $request): JsonResponse
    {
        $identifier = OtpService::normalize($request->identifier);
        $this->refuseUnverifiedEmail($identifier);
        $this->refuseStaff($identifier);

        // Codes really sent to this number / e-mail lately. Refused requests ("wait a minute", bad input) and
        // attempts to verify are not counted, so a customer who mistypes is never locked out of asking again.
        $budget = 'otp-send:'.$identifier;
        if (RateLimiter::tooManyAttempts($budget, (int) config('farah.otp.max_sends', 5))) {
            $seconds = RateLimiter::availableIn($budget);

            return response()->json([
                'message' => __('api.otp.send_limit', ['wait' => Wait::human($seconds)]),
                'code' => 'otp_send_limit',
                'retry_after' => $seconds,
            ], 429, ['Retry-After' => $seconds]);
        }

        $otp = $this->otp->send($identifier, 'login', $request->ip());
        RateLimiter::hit($budget, (int) config('farah.otp.sends_window_minutes', 15) * 60);

        return response()->json([
            'message' => __('api.otp.sent'),
            'data' => [
                'identifier' => $otp->identifier,
                'channel' => $otp->channel,
                'expires_in' => config('farah.otp.ttl_minutes') * 60,
                'resend_in' => config('farah.otp.resend_seconds'),
            ],
        ]);
    }

    /** The Farah team signs in to the admin panel (password + second step), never to the customer app. */
    private function refuseStaff(string $identifier): void
    {
        $column = str_contains($identifier, '@') ? 'email' : 'phone';

        if (User::where($column, $identifier)->where('type', UserType::Admin)->exists()) {
            throw new BusinessException(__('api.auth.staff_not_allowed'), 'staff_not_allowed', 403);
        }
    }

    public function verifyOtp(VerifyOtpRequest $request): JsonResponse
    {
        $identifier = OtpService::normalize($request->identifier);
        $this->refuseUnverifiedEmail($identifier);
        $this->refuseStaff($identifier);
        $this->otp->verify($identifier, $request->code);

        $isEmail = str_contains($identifier, '@');
        $column = $isEmail ? 'email' : 'phone';

        $user = User::withTrashed()->where($column, $identifier)->first();
        $isNew = ! $user || $user->trashed();

        if ($user?->trashed()) {
            // A deleted account frees the identifier: start a fresh profile.
            $user->forceFill([$column => null])->saveQuietly();
            $user = null;
        }

        $user ??= User::create([
            'name' => $isEmail ? strstr($identifier, '@', true) : '',
            $column => $identifier,
            'type' => UserType::Customer,
            'status' => UserStatus::Active,
            'locale' => $request->input('locale', app()->getLocale()),
        ]);

        if ($user->status === UserStatus::Suspended) {
            return response()->json(['message' => __('api.account_suspended'), 'code' => 'account_suspended'], 403);
        }

        $user->forceFill([
            $isEmail ? 'email_verified_at' : 'phone_verified_at' => now(),
            'last_login_at' => now(),
        ])->save();

        $token = $user->createToken(
            $request->input('device_name', 'mobile'),
            ['*'],
            now()->addDays((int) config('farah.api.token_ttl_days', 90)),
        )->plainTextToken;

        return response()->json([
            'data' => [
                'token' => $token,
                'token_type' => 'Bearer',
                'is_new' => $isNew || $user->name === '',
                'user' => new UserResource($user->load('city', 'providers')),
            ],
        ]);
    }

    /**
     * An e-mail typed into a profile proves nothing until its owner has confirmed it: it must not open the
     * account (a typo, or someone else's address, would hand the bookings and the wallet to a stranger).
     * Signing in by e-mail works only for an address the account has verified, or for a brand-new address.
     */
    private function refuseUnverifiedEmail(string $identifier): void
    {
        if (! str_contains($identifier, '@')) {
            return;
        }

        if (User::where('email', $identifier)->whereNull('email_verified_at')->exists()) {
            throw new BusinessException(__('api.otp.email_not_verified'), 'email_not_verified');
        }
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user()->load('city', 'providers'));
    }

    public function update(UpdateProfileRequest $request): UserResource
    {
        $user = $request->user();
        $data = $request->safe()->except('avatar');

        if ($request->hasFile('avatar')) {
            $data['avatar'] = $request->file('avatar')->store('avatars', 'public');
            if ($user->avatar) {
                Storage::disk('public')->delete($user->avatar);
            }
        }
        if (array_key_exists('email', $data) && $data['email'] !== $user->email) {
            // A new address is unverified: it cannot be used to sign in until its owner confirms it.
            $data['email_verified_at'] = null;
            // A deleted account no longer holds its address.
            if ($data['email'] !== null) {
                User::onlyTrashed()->where('email', $data['email'])->toBase()->update(['email' => null]);
            }
        }
        // The customer picked another city by hand: a saved GPS point somewhere else would keep overriding it
        // (home and search list "nearest first"), so the point is dropped. Sharing the location again sets both.
        if (! array_key_exists('lat', $data) && array_key_exists('city_id', $data) && $data['city_id'] !== null
            && (int) $data['city_id'] !== (int) $user->city_id && ($point = $user->location())
            && Geo::nearestCity($point['lat'], $point['lng'])?->id !== (int) $data['city_id']) {
            $data['lat'] = $data['lng'] = $data['location_updated_at'] = null;
        } elseif (array_key_exists('lat', $data)) {
            $data['location_updated_at'] = $data['lat'] === null ? null : now();
            $data['lng'] = $data['lat'] === null ? null : $data['lng'];
            // A new GPS point also sets the city it falls in, unless the same request picks one.
            if ($data['lat'] !== null && ! array_key_exists('city_id', $data)) {
                $data['city_id'] = Geo::nearestCity((float) $data['lat'], (float) $data['lng'])?->id ?? $user->city_id;
            }
        }

        $user->update($data);

        return new UserResource($user->fresh()->load('city', 'providers'));
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => __('api.auth.logged_out')]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $user = $request->user();

        // Deleting the account cuts the customer off from paid bookings (the entry code, the refund request)
        // and from the wallet money, so it waits until nothing of theirs is left hanging.
        $upcoming = $user->bookings()
            ->whereIn('status', [BookingStatus::Confirmed, BookingStatus::CheckedIn])
            ->where('ends_at', '>=', now())
            ->count();
        $refunds = Refund::whereIn('order_id', $user->orders()->select('id'))
            ->whereIn('status', Refund::PENDING_STATUSES)
            ->count();
        $wallet = round((float) User::whereKey($user->id)->value('wallet_balance'), 2);
        // An order still open for payment: its checkout page could take the money after the account is gone.
        $unpaid = $user->orders()->where('status', OrderStatus::PendingPayment)->get()->reject(fn ($order) => $order->holdExpired())->count();

        $lines = array_filter([
            'upcoming_bookings' => $upcoming > 0 ? trans_choice('api.auth.delete_blocked.upcoming_bookings', $upcoming, ['count' => $upcoming]) : null,
            'pending_refunds' => $refunds > 0 ? trans_choice('api.auth.delete_blocked.pending_refunds', $refunds, ['count' => $refunds]) : null,
            'pending_orders' => $unpaid > 0 ? __('api.auth.delete_blocked.pending_orders') : null,
            'wallet_balance' => $wallet > 0 ? __('api.auth.delete_blocked.wallet_balance', ['amount' => rtrim(rtrim(number_format($wallet, 2, '.', ''), '0'), '.')]) : null,
        ]);
        $reasons = array_keys($lines);

        if ($reasons !== []) {
            return response()->json([
                'message' => __('api.auth.delete_blocked.intro').' '.implode(' ', $lines),
                'code' => 'account_delete_blocked',
                'data' => [
                    'reasons' => $reasons,
                    'upcoming_bookings' => $upcoming,
                    'pending_refunds' => $refunds,
                    'pending_orders' => $unpaid,
                    'wallet_balance' => $wallet,
                ],
            ], 422);
        }

        DB::transaction(function () use ($user) {
            $user->tokens()->delete();
            $user->deviceTokens()->delete();
            // The number and the e-mail are free again: kept on the deleted row, they were refused as "used in
            // another account" when their owner put them on a store or team account.
            $user->forceFill(['phone' => null, 'email' => null])->saveQuietly();
            $user->delete();
        });

        return response()->json(['message' => __('api.auth.deleted')]);
    }

    private function appVersion(Request $request): ?string
    {
        $version = trim((string) $request->header('X-App-Version'));

        return preg_match(AppVersion::FORMAT, $version) ? $version : null;
    }

    public function storeDeviceToken(DeviceTokenRequest $request): JsonResponse
    {
        // A phone signed in to another account before: its pushes now belong to this account only.
        DeviceToken::where('token', $request->token)->where('user_id', '!=', $request->user()->id)->delete();

        $request->user()->deviceTokens()->updateOrCreate(
            ['token' => $request->token],
            // The version this phone runs: a release is required of everyone only once a real phone reports it (StoreReleases).
            ['platform' => $request->platform, 'app_version' => $this->appVersion($request), 'last_used_at' => now()],
        );

        return response()->json(['message' => __('api.saved')], 201);
    }

    public function destroyDeviceToken(DeviceTokenRequest $request): JsonResponse
    {
        $request->user()->deviceTokens()->where('token', $request->token)->delete();

        return response()->json(['message' => __('api.deleted')]);
    }
}
