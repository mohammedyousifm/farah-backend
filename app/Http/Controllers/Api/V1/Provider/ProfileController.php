<?php

namespace App\Http\Controllers\Api\V1\Provider;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Http\Requests\Api\Provider\RegisterProviderRequest;
use App\Http\Requests\Api\Provider\UpdateProviderProfileRequest;
use App\Http\Resources\ProviderProfileResource;
use App\Models\ProviderDocument;
use App\Services\ProviderService;
use App\Support\Thumb;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ProfileController extends ProviderController
{
    /** Any signed-in user can apply to become a provider (reviewed by admins). */
    public function register(RegisterProviderRequest $request, ProviderService $providers): JsonResponse
    {
        $provider = $providers->register($request->user(), $request->validated());
        // Resources read the container's request (the FormRequest is a copy): expose owner-only fields.
        request()->attributes->set('provider', $provider);

        return response()->json([
            'message' => __('api.providers.registered'),
            'data' => new ProviderProfileResource($provider->load('city', 'sectors')),
        ], 201);
    }

    public function show(Request $request): ProviderProfileResource
    {
        return new ProviderProfileResource($this->provider($request)->load('city', 'sectors'));
    }

    public function update(UpdateProviderProfileRequest $request): ProviderProfileResource
    {
        $provider = $this->provider($request);
        $data = $request->safe()->except(['logo', 'cover', 'iban_certificate']);

        // The IBAN cannot be emptied, and another one comes with the bank's certificate for it.
        if (blank($data['iban'] ?? null)) {
            unset($data['iban']);
        }
        $newIban = ProviderService::ibanNeedsCertificate($provider, $data['iban'] ?? null);
        if ($newIban && ! $request->hasFile('iban_certificate')) {
            throw ValidationException::withMessages(['iban_certificate' => __('api.providers.iban_certificate_required')]);
        }

        foreach (['logo', 'cover'] as $image) {
            if ($request->hasFile($image)) {
                $data[$image] = $request->file($image)->store("providers/{$provider->id}", 'public');
                if ($provider->{$image}) {
                    Storage::disk('public')->delete($provider->{$image});
                    Thumb::forget($provider->{$image});
                }
            }
        }

        if ($newIban) {
            ProviderService::closeIbanCertificates($provider);
        }
        $provider->update($data);

        if ($newIban) {
            $certificate = $provider->documents()->create([
                'type' => DocumentType::IbanLetter,
                'number' => $provider->iban,
                'file_path' => $request->file('iban_certificate')->store("providers/{$provider->id}/documents", ProviderDocument::DISK),
                'status' => DocumentStatus::Pending,
            ]);
            app(ProviderService::class)->documentUploaded($certificate);
        }

        return new ProviderProfileResource($provider->fresh()->load('city', 'sectors'));
    }
}
