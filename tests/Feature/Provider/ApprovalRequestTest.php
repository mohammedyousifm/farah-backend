<?php

namespace Tests\Feature\Provider;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\ProviderStatus;
use App\Exceptions\BusinessException;
use App\Models\Provider;
use App\Models\ProviderDocument;
use App\Models\Setting;
use App\Services\ProviderService;
use Illuminate\Support\Facades\Storage;

/**
 * The approval request (5 Dec 2026): an account made on the website is not with the Farah team until its owner
 * sends it, and one approval covers the details, the attached documents and the store.
 */
class ApprovalRequestTest extends ProviderPanelTestCase
{
    private function unsentProvider(): Provider
    {
        $provider = $this->provider(name: 'Unsent Store');
        $provider->update(['status' => ProviderStatus::Pending, 'approved_at' => null, 'submitted_at' => null]);
        $provider->sectors()->updateExistingPivot($this->sector->id, ['status' => 'pending']);

        return $provider->fresh();
    }

    private function document(Provider $provider, DocumentStatus $status): ProviderDocument
    {
        Storage::disk(ProviderDocument::DISK)->put("providers/{$provider->id}/documents/cr.pdf", '%PDF-1.4 test');

        return $provider->documents()->create([
            'type' => DocumentType::CommercialRegister, 'title' => 'cr', 'status' => $status,
            'file_path' => "providers/{$provider->id}/documents/cr.pdf",
        ]);
    }

    private function awaitingApproval(): int
    {
        return Provider::where('status', ProviderStatus::Pending)->whereNotNull('submitted_at')->count();
    }

    public function test_an_unsent_account_is_not_in_the_admin_queue_until_its_owner_sends_it(): void
    {
        $before = $this->awaitingApproval();
        $provider = $this->unsentProvider();

        $this->assertTrue($provider->isDraft());
        $this->assertSame($before, $this->awaitingApproval());

        app(ProviderService::class)->submit($provider);

        $this->assertFalse($provider->fresh()->isDraft());
        $this->assertNotNull($provider->fresh()->submitted_at);
        $this->assertSame($before + 1, $this->awaitingApproval());
    }

    public function test_a_request_is_sent_once(): void
    {
        $provider = $this->unsentProvider();
        $service = app(ProviderService::class);
        $service->submit($provider);

        $this->expectException(BusinessException::class);
        $service->submit($provider->fresh());
    }

    public function test_an_unsent_account_cannot_be_approved(): void
    {
        Storage::fake(ProviderDocument::DISK);
        $provider = $this->unsentProvider();
        $this->document($provider, DocumentStatus::Approved);

        try {
            app(ProviderService::class)->approve($provider, $this->admin);
            $this->fail('approved an account that was never sent');
        } catch (BusinessException $e) {
            $this->assertSame('not_submitted', $e->errorCode);
        }
        $this->assertSame(ProviderStatus::Pending, $provider->fresh()->status);
    }

    public function test_one_approval_accepts_the_attached_documents(): void
    {
        Storage::fake(ProviderDocument::DISK);
        $provider = $this->unsentProvider();
        $document = $this->document($provider, DocumentStatus::Pending);
        $service = app(ProviderService::class);
        $service->submit($provider);

        $service->approve($provider->fresh(), $this->admin);

        $this->assertSame(ProviderStatus::Approved, $provider->fresh()->status);
        $this->assertSame(DocumentStatus::Approved, $document->fresh()->status);
        $this->assertSame($this->admin->id, $document->fresh()->reviewed_by);
    }

    public function test_a_refused_document_still_blocks_the_approval(): void
    {
        Storage::fake(ProviderDocument::DISK);
        Setting::put('required_document_types', 'commercial_register', 'providers'); // the register is asked for in this case
        $provider = $this->unsentProvider();
        $this->document($provider, DocumentStatus::Rejected);
        $service = app(ProviderService::class);
        $service->submit($provider);

        try {
            $service->approve($provider->fresh(), $this->admin);
            $this->fail('approved with a refused commercial register');
        } catch (BusinessException $e) {
            $this->assertSame('missing_commercial_register', $e->errorCode);
        }
        $this->assertSame(ProviderStatus::Pending, $provider->fresh()->status);
    }
}
