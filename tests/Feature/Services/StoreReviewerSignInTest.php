<?php

namespace Tests\Feature\Services;

use App\Exceptions\BusinessException;
use App\Services\OtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StoreReviewerSignInTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['farah.otp.dev_code' => null, 'farah.otp.length' => 6,
            'farah.otp.review_phone' => '0555000111', 'farah.otp.review_code' => '246810']);
    }

    public function test_the_reviewer_number_signs_in_with_the_agreed_code(): void
    {
        $otp = app(OtpService::class);
        $otp->send('+966555000111');
        $otp->verify('0555000111', '246810');
        $this->addToAssertionCount(1);
    }

    public function test_the_agreed_code_opens_no_other_number(): void
    {
        $otp = app(OtpService::class);
        $otp->send('0501234567');

        $this->expectException(BusinessException::class);
        $otp->verify('0501234567', '246810');
    }

    public function test_page_explains_account_deletion(): void
    {
        $this->get('/delete-account?lang=en')->assertOk()->assertSee('Delete your account');
        $this->get('/delete-account?lang=ar')->assertOk()->assertSee('حذف الحساب');
    }
}
