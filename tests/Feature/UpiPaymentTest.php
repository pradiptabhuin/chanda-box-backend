<?php

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\TokenAbility;
use App\Models\CashRequest;
use App\Models\Event;
use App\Models\EventMember;
use App\Models\User;
use App\Notifications\CashRequestReceived;
use App\Notifications\CashRequestReviewed;
use App\Notifications\PaidOnYourBehalf;
use App\Notifications\PaymentReceived;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Direct UPI: members pay the organiser's UPI ID from their own app, optionally send the UTR
 * and a screenshot, and the organiser confirms it. The money never passes through the platform.
 */
class UpiPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $member;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('local');
        Storage::fake('public');

        $this->owner = User::factory()->create(['first_name' => 'Ananya', 'last_name' => 'Roy']);
        $this->member = User::factory()->create(['first_name' => 'Arijit', 'last_name' => 'Sen']);
        $this->event = Event::factory()->for($this->owner, 'owner')->create([
            'name' => 'Kali Puja',
            'upi_id' => 'kalipuja@okaxis',
            'upi_payee_name' => 'Kali Puja Committee',
        ]);
        EventMember::factory()->owner()->for($this->event)->create(['user_id' => $this->owner->id, 'phone' => $this->owner->phone]);
        EventMember::factory()->for($this->event)->create(['user_id' => $this->member->id, 'phone' => $this->member->phone]);
    }

    public function test_the_organiser_sets_a_upi_id_on_the_event(): void
    {
        $this->signIn($this->owner);

        $this->postJson('/api/v1/events', [
            'name' => 'Saraswati Puja',
            'proposed_amount' => 501,
            'start_date' => now()->addWeek()->toIso8601String(),
            'upi_id' => '  Ananya.Roy@OKSBI ',
        ])
            ->assertCreated()
            ->assertJsonPath('data.accepts_upi', true)
            ->assertJsonPath('data.upi.upi_id', 'ananya.roy@oksbi')
            ->assertJsonPath('data.upi.payee_name', 'Ananya Roy')
            ->assertJsonPath('data.upi.uri', 'upi://pay?pa=ananya.roy%40oksbi&pn=Ananya%20Roy&cu=INR&tn=Chanda%20Saraswati%20Puja');

        $this->postJson('/api/v1/events', [
            'name' => 'Saraswati Puja',
            'proposed_amount' => 501,
            'start_date' => now()->addWeek()->toIso8601String(),
            'upi_id' => 'not-a-upi-id',
        ])->assertUnprocessable()->assertJsonValidationErrors('upi_id');
    }

    public function test_the_organiser_uploads_replaces_and_removes_a_qr_code_members_can_see(): void
    {
        $this->signIn($this->owner);
        $this->uploadQr()->assertOk();
        $first = $this->event->refresh()->upi_qr;
        Storage::disk('local')->assertExists($first);

        $this->uploadQr()->assertOk();
        $second = $this->event->refresh()->upi_qr;
        Storage::disk('local')->assertMissing($first);

        $this->signIn($this->member);
        $url = $this->getJson("/api/v1/events/{$this->event->id}")->assertOk()->json('data.upi.qr_url');
        $this->assertStringContainsString($second, $url);

        $this->signIn($this->owner);
        $this->deleteJson("/api/v1/events/{$this->event->id}/upi-qr")->assertOk()->assertJsonPath('data.upi.qr_url', null);
        Storage::disk('local')->assertMissing($second);
    }

    public function test_only_the_organiser_changes_the_qr_code_and_it_must_be_an_image_with_a_upi_id(): void
    {
        $this->signIn($this->member);
        $this->uploadQr()->assertForbidden();
        $this->deleteJson("/api/v1/events/{$this->event->id}/upi-qr")->assertForbidden();

        $this->signIn($this->owner);
        $this->uploadQr(UploadedFile::fake()->create('qr.pdf', 10, 'application/pdf'))
            ->assertUnprocessable()->assertJsonValidationErrors('qr');

        $this->event->update(['upi_id' => null]);
        $this->uploadQr()->assertUnprocessable()->assertJsonValidationErrors('qr');
    }

    public function test_changing_the_upi_id_deletes_the_old_qr_code(): void
    {
        $this->signIn($this->owner);
        $this->uploadQr()->assertOk();
        $path = $this->event->refresh()->upi_qr;
        $body = ['name' => 'Kali Puja', 'proposed_amount' => 501, 'start_date' => now()->addWeek()->toIso8601String()];

        $this->putJson("/api/v1/events/{$this->event->id}", [...$body, 'upi_id' => 'kalipuja@okaxis'])->assertOk();
        Storage::disk('local')->assertExists($path);

        $this->putJson("/api/v1/events/{$this->event->id}", [...$body, 'upi_id' => 'new@okaxis'])
            ->assertOk()
            ->assertJsonPath('data.upi.qr_url', null);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_members_see_the_payee_before_paying(): void
    {
        $this->signIn($this->member);

        $this->getJson("/api/v1/events/{$this->event->id}")
            ->assertOk()
            ->assertJsonPath('data.accepts_upi', true)
            ->assertJsonPath('data.upi.payee_name', 'Kali Puja Committee');

        $this->event->update(['upi_id' => null]);

        $this->getJson("/api/v1/events/{$this->event->id}")
            ->assertJsonPath('data.accepts_upi', false)
            ->assertJsonPath('data.upi', null);
    }

    public function test_a_member_reports_a_upi_payment_and_the_owner_confirms_it(): void
    {
        $this->signIn($this->member);

        $id = $this->postJson($this->url(), ['amount' => 1001, 'method' => 'upi', 'utr' => '4123 4567 8901'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.method', 'upi')
            ->assertJsonPath('data.utr', '412345678901')
            ->json('data.id');

        Notification::assertSentTo(
            $this->owner,
            CashRequestReceived::class,
            fn (CashRequestReceived $notification) => $notification->title() === 'UPI payment to confirm'
                && str_contains($notification->body(), 'UTR 412345678901'),
        );
        $this->assertDatabaseCount('contributions', 0);

        $this->signIn($this->owner);
        $this->postJson("/api/v1/cash-requests/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');

        $this->assertDatabaseHas('contributions', [
            'cash_request_id' => $id,
            'user_id' => $this->member->id,
            'method' => PaymentMethod::Upi->value,
            'payment_ref' => '412345678901',
        ]);
        Notification::assertSentTo(
            $this->member,
            CashRequestReviewed::class,
            fn (CashRequestReviewed $notification) => $notification->title() === 'UPI payment confirmed',
        );
        // The owner confirmed it themselves: no "payment received" push.
        Notification::assertNotSentTo($this->owner, PaymentReceived::class);

        $this->getJson("/api/v1/events/{$this->event->id}")->assertJsonPath('data.total_collected', 1001);
    }

    public function test_the_utr_and_screenshot_are_both_optional(): void
    {
        $this->signIn($this->member);

        $id = $this->postJson($this->url(), ['amount' => 501, 'method' => 'upi'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.utr', null)
            ->assertJsonPath('data.screenshot_url', null)
            ->json('data.id');

        Notification::assertSentTo(
            $this->owner,
            CashRequestReceived::class,
            fn (CashRequestReceived $notification) => ! str_contains($notification->body(), 'UTR'),
        );

        $this->signIn($this->owner);
        $this->postJson("/api/v1/cash-requests/{$id}/approve")->assertOk();
        $this->assertDatabaseHas('contributions', ['cash_request_id' => $id, 'payment_ref' => "UPI-{$id}"]);
    }

    public function test_the_owner_sees_the_screenshot_through_a_signed_link_and_withdrawing_deletes_it(): void
    {
        $this->signIn($this->member);

        $id = $this->post($this->url(), [
            'amount' => '1001',
            'method' => 'upi',
            'screenshot' => UploadedFile::fake()->image('gpay.png', 1080, 2400),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        $path = CashRequest::findOrFail($id)->screenshot;
        Storage::disk('local')->assertExists($path);
        Storage::disk('public')->assertMissing($path);

        $this->signIn($this->owner);
        $url = $this->getJson($this->url())->assertOk()->json('data.0.screenshot_url');
        $this->assertStringContainsString($path, $url);
        $this->assertStringContainsString('expiration=', $url);

        $this->signIn($this->member);
        $this->postJson("/api/v1/cash-requests/{$id}/cancel")->assertOk()->assertJsonPath('data.screenshot_url', null);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_the_screenshot_must_be_an_image_of_a_upi_payment(): void
    {
        $this->signIn($this->member);
        $headers = ['Accept' => 'application/json'];

        $this->post($this->url(), [
            'amount' => 501, 'method' => 'upi', 'screenshot' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf'),
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('screenshot');
        $this->post($this->url(), [
            'amount' => 501, 'method' => 'cash', 'screenshot' => UploadedFile::fake()->image('proof.jpg'),
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('screenshot');
    }

    public function test_a_utr_must_be_valid_when_sent(): void
    {
        $this->signIn($this->member);

        $this->postJson($this->url(), ['amount' => 501, 'method' => 'upi', 'utr' => '12345'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('utr');
        $this->postJson($this->url(), ['amount' => 501, 'utr' => '412345678901'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('utr');
        $this->postJson($this->url(), ['amount' => 501, 'method' => 'razorpay'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('method');
    }

    public function test_a_utr_cannot_be_claimed_twice_in_an_event(): void
    {
        CashRequest::factory()->upi()->approved()->for($this->event)->create([
            'user_id' => $this->owner->id,
            'utr' => '412345678901',
        ]);
        $this->signIn($this->member);

        $this->postJson($this->url(), ['amount' => 501, 'method' => 'upi', 'utr' => '412345678901'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('utr');

        // A rejected claim frees the UTR again.
        CashRequest::query()->update(['status' => 'rejected']);
        $this->postJson($this->url(), ['amount' => 501, 'method' => 'upi', 'utr' => '412345678901'])->assertCreated();
    }

    public function test_upi_needs_the_event_to_have_a_upi_id(): void
    {
        $this->event->update(['upi_id' => null]);
        $this->signIn($this->member);

        $this->postJson($this->url(), ['amount' => 501, 'method' => 'upi', 'utr' => '412345678901'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('method');

        // Cash still works.
        $this->postJson($this->url(), ['amount' => 501])->assertCreated()->assertJsonPath('data.method', 'cash');
    }

    public function test_the_owner_records_a_upi_payment_for_a_member_without_a_utr(): void
    {
        $this->signIn($this->owner);

        $id = $this->postJson($this->url(), ['amount' => 701, 'method' => 'upi', 'member_id' => $this->member->id])
            ->assertCreated()
            ->assertJsonPath('data.status', 'approved')
            ->json('data.id');

        $this->assertDatabaseHas('contributions', [
            'user_id' => $this->member->id,
            'paid_by' => $this->owner->id,
            'method' => PaymentMethod::Upi->value,
            'payment_ref' => "UPI-{$id}",
        ]);
        Notification::assertSentTo(
            $this->member,
            PaidOnYourBehalf::class,
            fn (PaidOnYourBehalf $notification) => str_contains($notification->body(), 'recorded a UPI payment of ₹701'),
        );
    }

    private function uploadQr(?UploadedFile $file = null): TestResponse
    {
        return $this->post(
            "/api/v1/events/{$this->event->id}/upi-qr",
            ['qr' => $file ?? UploadedFile::fake()->image('qr.png', 800, 800)],
            ['Accept' => 'application/json'],
        );
    }

    private function url(): string
    {
        return "/api/v1/events/{$this->event->id}/cash-requests";
    }

    private function signIn(User $user): void
    {
        Sanctum::actingAs($user, [TokenAbility::AccessApi->value]);
    }
}
