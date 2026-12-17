<?php

namespace Tests\Feature\Api;

use App\Models\Order;
use App\Models\Provider;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;

/** The attacks of the security checklist that SecurityTest and the QA tests do not already try. */
class AttackListTest extends ApiTestCase
{
    public function test_sql_in_any_input_is_only_text(): void
    {
        $venue = $this->venue($this->provider());
        $users = User::count();
        $attacks = ["' OR '1'='1", "'; DROP TABLE users; -- ", "x') UNION SELECT password FROM users -- ", '1 OR 1=1', "\\' OR SLEEP(5) -- "];
        Sanctum::actingAs($this->customer());

        foreach ($attacks as $attack) {
            $text = urlencode($attack);
            $started = microtime(true);
            $this->getJson("/api/v1/venues?q={$text}")->assertOk()->assertJsonCount(0, 'data');
            $this->assertLessThan(4, microtime(true) - $started);
            foreach (['sector_id', 'city_id', 'price_min', 'lat', 'sort', 'per_page'] as $field) {
                $this->getJson("/api/v1/venues?{$field}={$text}")->assertStatus(422);
            }
            foreach (['venues', 'payments', 'pages'] as $place) {
                $this->getJson("/api/v1/{$place}/".rawurlencode($attack))->assertNotFound();
            }
            $this->postJson('/api/v1/auth/otp/verify', ['identifier' => $attack, 'code' => $attack])->assertStatus(422);
        }

        $this->assertSame($users + 1, User::count());
        $this->assertNotNull(Venue::find($venue->id));
    }

    public function test_a_customer_cannot_write_fields_the_form_does_not_have(): void
    {
        $customer = $this->customer();
        Sanctum::actingAs($customer);
        $hidden = ['id' => 1, 'type' => 'admin', 'status' => 'suspended', 'wallet_balance' => 9999, 'password' => 'hacked-12345',
            'phone' => '+966500000001', 'email_verified_at' => '2020-01-01', 'phone_verified_at' => '2020-01-01', 'roles' => ['super_admin'], 'is_admin' => true];
        $before = $customer->fresh()->only(array_diff(array_keys($hidden), ['roles', 'is_admin']));

        $this->putJson('/api/v1/me', ['name' => 'سارة العتيبي'] + $hidden)->assertOk();

        $this->assertSame('سارة العتيبي', $customer->fresh()->name);
        $this->assertEquals($before, $customer->fresh()->only(array_keys($before)));
        $this->assertCount(0, $customer->fresh()->roles);
    }

    public function test_a_store_cannot_approve_itself_or_write_its_own_rating(): void
    {
        $provider = $this->provider();
        $provider->update(['status' => 'pending', 'approved_at' => null]);
        $other = $this->provider();
        Sanctum::actingAs($provider->owner);
        $hidden = ['status' => 'approved', 'approved_at' => now()->toDateTimeString(), 'owner_id' => $other->owner_id, 'rating_avg' => 5, 'rating_count' => 900, 'is_featured' => true];

        $this->putJson('/api/v1/provider/profile', ['bio_ar' => 'نبذة'] + $hidden)->assertOk();

        $now = $provider->fresh();
        $this->assertSame('pending', $now->status->value);
        $this->assertNull($now->approved_at);
        $this->assertSame($provider->owner_id, $now->owner_id);
        $this->assertEquals(0, $now->rating_avg);
        $this->assertSame('نبذة', $now->bio_ar); // the request itself was accepted

        // The store itself: still not published by its owner's own hand.
        Sanctum::actingAs($other->owner);
        $venue = $this->venue($other);
        $venue->update(['status' => 'draft']);
        $this->putJson("/api/v1/provider/venues/{$venue->id}", ['summary_ar' => 'ملخص', 'status' => 'published', 'is_featured' => true, 'rating_avg' => 5, 'provider_id' => $provider->id])->assertOk();
        $this->assertSame('ملخص', $venue->fresh()->summary_ar);
        $this->assertSame('draft', $venue->fresh()->status->value);
        $this->assertFalse((bool) $venue->fresh()->is_featured);
        $this->assertSame($other->id, $venue->fresh()->provider_id);
        $this->assertSame(2, Provider::count());
    }

    public function test_the_price_is_the_servers_whatever_the_app_sends(): void
    {
        $line = $this->line($this->venue($this->provider()), 1);
        Sanctum::actingAs($this->customer());

        $this->postJson('/api/v1/bookings', ['slots' => -1] + $line)->assertStatus(422);
        $this->postJson('/api/v1/bookings', ['slots' => 0] + $line)->assertStatus(422);
        $this->assertSame(0, Order::count());

        $this->postJson('/api/v1/bookings', $line + ['total' => 1, 'price' => 0.01, 'price_per_hour' => 0, 'commission_amount' => 0, 'status' => 'confirmed', 'user_id' => 1])->assertCreated();
        $order = Order::firstOrFail();
        $this->assertEquals(100.0, $order->total);
        $this->assertSame('pending_payment', $order->status->value);
    }

    public function test_files_of_the_server_cannot_be_read_through_a_link(): void
    {
        Storage::fake('local')->put('providers/1/documents/cr.pdf', 'secret');

        // Without a signature, and with one made for another file.
        $this->get('/private-file?path=providers/1/documents/cr.pdf')->assertForbidden();
        $signed = URL::temporarySignedRoute('files.private', now()->addMinute(), ['path' => 'providers/1/documents/cr.pdf']);
        $this->get($signed)->assertOk();
        $this->get(str_replace('cr.pdf', 'other.pdf', $signed))->assertForbidden();
        // Even a signed climb out of the folder finds nothing.
        foreach (['../../.env', '..\\..\\.env', 'providers/../../../.env', '/etc/passwd'] as $path) {
            $this->get(URL::temporarySignedRoute('files.private', now()->addMinute(), ['path' => $path]))->assertNotFound();
        }
        foreach (['/..%2f..%2f.env', '/api/v1/pages/..%2f..%2f.env', '/places/..%2f..%2f.env'] as $path) {
            $this->assertStringNotContainsString('APP_KEY', (string) $this->get($path)->assertNotFound()->getContent());
        }
    }

    public function test_a_page_dressed_up_as_a_picture_is_never_stored_as_a_page(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($this->customer());
        $path = tempnam(sys_get_temp_dir(), 'atk');
        // A real picture with code behind it, sent under names a web server could run or show as a page.
        file_put_contents($path, UploadedFile::fake()->image('a.png', 20, 20)->getContent().'<?php system($_GET["c"]); ?><script>alert(1)</script>');

        foreach (['shell.php', 'page.html', 'a.png.phtml', '../../public/shell.php'] as $name) {
            $this->post('/api/v1/me', ['avatar' => new UploadedFile($path, $name, 'image/png', null, true)], ['Accept' => 'application/json']);
        }

        $this->assertNotEmpty(Storage::disk('public')->allFiles());
        foreach (Storage::disk('public')->allFiles() as $file) {
            $this->assertMatchesRegularExpression('#^avatars/\w+\.png$#', $file);
        }
        unlink($path);
    }
}
