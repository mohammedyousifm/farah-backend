<?php

namespace Tests\Feature\Admin;

use Filament\Facades\Filament;

/** The admin dashboard on its own host (ADMIN_DOMAIN, e.g. admin.farah.com.sa) served from "/". */
class AdminDomainTest extends AdminTestCase
{
    private const HOST = 'admin.farah.test';

    protected function setUp(): void
    {
        // Read while the panels are built, so it has to be in the environment before the app boots.
        putenv('ADMIN_DOMAIN='.self::HOST);
        $_ENV['ADMIN_DOMAIN'] = $_SERVER['ADMIN_DOMAIN'] = self::HOST;
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        putenv('ADMIN_DOMAIN');
        unset($_ENV['ADMIN_DOMAIN'], $_SERVER['ADMIN_DOMAIN']);
    }

    public function test_the_dashboard_lives_at_the_root_of_its_own_host(): void
    {
        $this->assertSame(self::HOST, parse_url(route('filament.admin.pages.dashboard'), PHP_URL_HOST));
        $this->assertSame('', Filament::getPanel('admin')->getPath());

        $this->get('http://'.self::HOST.'/')->assertRedirect('http://'.self::HOST.'/login');
        $login = $this->get('http://'.self::HOST.'/login')->assertOk();
        $this->assertStringContainsString("'unsafe-eval'", (string) $login->headers->get('Content-Security-Policy')); // panel policy
        $this->assertSame('noindex, nofollow', $login->headers->get('X-Robots-Tag'));

        $this->actingAs($this->superAdmin(email: 'domain-boss@farah.test'));
        $home = $this->get('http://'.self::HOST.'/')->assertOk();
        $home->assertSee('http://'.self::HOST.'/providers?', false); // work-queue cards point at the admin host
        $this->get('http://'.self::HOST.'/orders')->assertOk();
    }

    public function test_the_main_site_keeps_its_pages_and_no_longer_serves_the_dashboard(): void
    {
        $this->get('http://localhost/')->assertOk()->assertDontSee('fi-simple-layout', false);
        $this->get('http://localhost/admin/login')->assertNotFound();
        $this->get('http://localhost/provider/login')->assertOk();
    }
}
