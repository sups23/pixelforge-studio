<?php

namespace Tests\Feature;

use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class PixelforgeTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://pixelforge.promptedit.dev/v1/';

    private const SECRET = 'whsec_test';

    private const RATES = [
        'input_text_tokens' => '5.00',
        'input_image_tokens' => '10.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.pixelforge.key' => 'test-key',
            'services.pixelforge.webhook_secret' => self::SECRET,
        ]);
        Http::preventStrayRequests();
        Http::fake([self::BASE.'pricing' => Http::response([
            'rates' => self::RATES,
            'tokens' => [
                'characters_per_text_token' => 4,
                'per_reference_image' => 765,
                'output' => ['medium' => ['1024x1024' => 1100], 'high' => ['1536x1024' => 6450]],
                'reasoning' => ['medium' => ['min' => 200, 'max' => 2000], 'high' => ['min' => 1000, 'max' => 8000]],
            ],
        ])]);
    }

    public function test_download_serves_only_the_owners_unexpired_print(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $generation = $this->submit();
        $this->webhook('evt_download', $this->snapshot($generation, 'succeeded'))->assertNoContent();
        $url = route('generations.download', $generation);
        $png = "\x89PNG\r\n\x1a\nfixture";
        Http::fake(['https://pixelforge.promptedit.dev/images/result.png' => Http::response($png)]);

        $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
        $response = $this->actingAs($owner)->get($url)->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="print-'.$generation->id.'.png"');
        $this->assertSame($png, $response->getContent());
        $this->travel(25)->hours();
        $this->get($url)->assertGone();
    }

    public function test_estimate_uses_live_pricing_and_validates_and_forwards_references(): void
    {
        $payload = $this->input([
            'prompt' => '🎨🎨🎨🎨🎨🎨🎨🎨🎨',
            'quality' => 'high',
            'size' => '1536x1024',
            'reference_images' => ['https://example.com/a.png', 'http://example.com/b.png'],
        ]);

        $this->actingAs(User::factory()->create());
        $this->postJson(route('generations.quote'), $payload)
            ->assertOk()->assertExactJson(['estimate' => '0.41195625']);
        $this->postJson(route('generations.store'), array_replace($payload, ['reference_images' => ['ftp://example.com/a']]))
            ->assertUnprocessable()->assertJsonValidationErrors('reference_images.0');
        $this->postJson(route('generations.store'), array_replace($payload, ['reference_images' => array_fill(0, 5, 'https://example.com/a')]))
            ->assertUnprocessable()->assertJsonValidationErrors('reference_images');
        $this->assertDatabaseEmpty('generations');

        $generation = $this->submit($payload);
        $this->assertSame('0.41195625', $generation->estimated_charge_usd);
        Http::assertSentCount(1); // Quote and submission reuse the cached rates. No create in the web request.

        Http::fake([self::BASE.'generations' => function (Request $request) use ($generation, $payload) {
            $this->assertSame($payload['reference_images'], $request['reference_images']);
            $this->assertSame(['local_id' => $generation->correlation_id], $request['metadata']);
            $this->assertSame('Bearer test-key', $request->header('Authorization')[0]);

            return Http::response($this->snapshot($generation, 'queued'), 202);
        }]);

        $this->artisan('pixelforge:sync')->assertSuccessful();
        $this->assertSame('gen_'.$generation->id, $generation->refresh()->provider_id);
        $this->assertNull($generation->final_charge_usd);
    }

    public function test_success_uses_the_attached_rates_for_all_categories_and_keeps_sub_nanodollar_markup(): void
    {
        $this->actingAs(User::factory()->create());
        $generation = $this->submit();
        $snapshot = $this->snapshot($generation, 'succeeded');
        $snapshot['usage'] = array_fill_keys(array_keys(self::RATES), 1) + ['total_tokens' => 999];
        $snapshot['rates'] = array_combine(array_keys(self::RATES), ['0.01', '0.02', '0.03', '0.01']);

        $this->webhook('evt_success', $snapshot)->assertNoContent();

        $generation->refresh();
        $this->assertSame('0.0722', $generation->estimated_charge_usd);
        $this->assertSame('0.00000007', $generation->provider_cost_usd);
        $this->assertSame('0.0000000875', $generation->final_charge_usd);
        $this->assertSame($snapshot['rates'], $generation->rates);
        $this->get(route('dashboard'))->assertInertia(fn (AssertableInertia $page) => $page
            ->has('history.data.0.receipt.lines', 4)
            ->where('history.data.0.receipt.lines.0.amount', '0.00000001')
            ->where('history.data.0.receipt.markup', '0.0000000175')
            ->where('history.data.0.receipt.difference', '-0.0721999125'));

    }

    public function test_duplicate_and_late_events_are_recorded_once_and_cannot_change_terminal_billing(): void
    {
        $this->actingAs(User::factory()->create());
        $generation = $this->submit();
        $snapshot = $this->snapshot($generation, 'succeeded');

        $this->webhook('evt_done', $snapshot)->assertNoContent();
        $this->webhook('evt_done', $snapshot)->assertNoContent();
        $this->webhook('evt_old', $this->snapshot($generation, 'processing'))->assertNoContent();
        $this->webhook('evt_late_failure', $this->snapshot($generation, 'failed'))->assertNoContent();

        $this->assertDatabaseCount('pixelforge_events', 3);
        $this->assertDatabaseHas('generations', [
            'id' => $generation->id, 'status' => 'succeeded',
            'provider_cost_usd' => '0.30551', 'final_charge_usd' => '0.3818875', 'next_sync_at' => null,
        ]);
    }

    public function test_failed_generation_costs_zero_and_remains_failed(): void
    {
        $this->actingAs(User::factory()->create());
        $generation = $this->submit();

        $this->webhook('evt_fail', $this->snapshot($generation, 'failed'))->assertNoContent();
        $this->webhook('evt_late_success', $this->snapshot($generation, 'succeeded'))->assertNoContent();

        $generation->refresh();
        $this->assertSame('failed', $generation->status);
        $this->assertSame('0', $generation->provider_cost_usd);
        $this->assertSame('0', $generation->final_charge_usd);
        $this->assertStringContainsString('No charge', $generation->message);
        $this->assertSame('0.0722', $generation->estimated_charge_usd);
    }

    public function test_webhook_can_finish_before_the_create_response(): void
    {
        $this->actingAs(User::factory()->create());
        $generation = $this->submit();

        Http::fake([self::BASE.'generations' => function () use ($generation) {
            $this->assertNull($generation->fresh()->provider_id);
            $this->webhook('evt_early', $this->snapshot($generation, 'succeeded'))->assertNoContent();

            return Http::response($this->snapshot($generation, 'queued'), 202);
        }]);

        $this->artisan('pixelforge:sync')->assertSuccessful();
        $this->assertSame('succeeded', $generation->refresh()->status);
        $this->assertSame('0.3818875', $generation->final_charge_usd);
        $this->assertNull($generation->next_sync_at);
    }

    public function test_raw_body_signature_timestamp_and_ping_deduplication(): void
    {
        $this->webhook('evt_tampered', tamper: true)->assertBadRequest();
        $this->webhook('evt_old', timestamp: now()->subSeconds(301)->timestamp)->assertBadRequest();
        $this->webhook('evt_future', timestamp: now()->addSeconds(301)->timestamp)->assertBadRequest();
        $this->assertDatabaseEmpty('pixelforge_events');

        $this->webhook('evt_ping')->assertNoContent();
        $this->webhook('evt_ping')->assertNoContent();
        $this->assertDatabaseCount('pixelforge_events', 1);
    }

    public function test_malformed_success_rolls_back_the_event_and_can_be_retried(): void
    {
        $this->actingAs(User::factory()->create());
        $generation = $this->submit();
        $snapshot = $this->snapshot($generation, 'succeeded');

        $this->webhook('evt_retry', array_replace($snapshot, ['usage' => null]))->assertBadRequest();
        $this->assertDatabaseEmpty('pixelforge_events');
        $this->assertSame('queued', $generation->fresh()->status);

        $this->webhook('evt_retry', $snapshot)->assertNoContent();
        $this->assertSame('succeeded', $generation->fresh()->status);
    }

    public function test_retried_creates_use_the_same_key_and_payload_and_respect_retry_after(): void
    {
        $this->actingAs(User::factory()->create());
        $payload = $this->input();
        $generation = $this->submit($payload);
        $this->assertSame($generation->id, $this->submit($payload)->id);
        $this->assertDatabaseCount('generations', 1);

        $requests = [];
        $sequence = Http::sequence()
            ->push(['error' => ['code' => 'concurrency_limit_exceeded']], 429, ['Retry-After' => '25'])
            ->pushFailedConnection()
            ->push($this->snapshot($generation, 'succeeded'), 202);
        Http::fake([self::BASE.'generations' => function (Request $request) use (&$requests, $sequence) {
            $requests[] = $request;

            return $sequence($request);
        }]);

        $this->artisan('pixelforge:sync')->assertSuccessful();
        $this->travel(24)->seconds();
        $this->artisan('pixelforge:sync')->assertSuccessful();
        $this->assertCount(1, $requests);

        $this->travel(1)->second();
        $this->artisan('pixelforge:sync')->assertSuccessful();
        $this->assertTrue($generation->fresh()->submission_uncertain);
        $this->travel(10)->seconds();
        $this->artisan('pixelforge:sync')->assertSuccessful();

        $this->assertCount(3, $requests);
        foreach ($requests as $request) {
            $this->assertTrue($request->hasHeader('Idempotency-Key', $generation->correlation_id));
            $this->assertSame($requests[0]->data(), $request->data());
        }
        $this->assertSame('succeeded', $generation->fresh()->status);
    }

    public function test_polling_waits_and_uses_the_same_billing_logic(): void
    {
        $this->actingAs(User::factory()->create());
        $generation = $this->submit();

        Http::fake([
            self::BASE.'generations' => Http::response($this->snapshot($generation, 'queued'), 202),
            self::BASE.'generations/*' => Http::sequence()
                ->push($this->snapshot($generation, 'processing'))
                ->push($this->snapshot($generation, 'succeeded')),
        ]);
        $this->artisan('pixelforge:sync')->assertSuccessful();
        $this->travel(14)->seconds();
        $this->artisan('pixelforge:sync')->assertSuccessful();
        Http::assertSentCount(1);
        $this->travel(1)->second();
        $this->artisan('pixelforge:sync')->assertSuccessful();
        $this->assertSame('processing', $generation->fresh()->status);
        $this->travel(15)->seconds();
        $this->artisan('pixelforge:sync')->assertSuccessful();
        $this->assertSame('0.3818875', $generation->fresh()->final_charge_usd);
        $this->travel(15)->seconds();
        $this->artisan('pixelforge:sync')->assertSuccessful();
        Http::assertSentCount(3);
    }

    public function test_processing_webhook_extends_the_first_poll_deadline_only_once(): void
    {
        $this->freezeSecond();
        config(['services.pixelforge.webhook_grace_seconds' => 45]);
        $this->actingAs(User::factory()->create());
        $generation = $this->submit();
        Http::fake([
            self::BASE.'generations' => Http::response($this->snapshot($generation, 'queued'), 202),
            self::BASE.'generations/*' => Http::response($this->snapshot($generation, 'succeeded')),
        ]);
        $this->artisan('pixelforge:sync')->assertSuccessful();
        $this->assertEquals(now()->addSeconds(45), $generation->fresh()->next_sync_at);
        $this->travel(40)->seconds();
        $processing = $this->snapshot($generation, 'processing');
        $this->webhook('evt_processing', $processing)->assertNoContent();
        $this->travel(44)->seconds();
        $this->webhook('evt_processing_again', $processing)->assertNoContent();
        $this->artisan('pixelforge:sync')->assertSuccessful();
        Http::assertSentCount(1);
        $this->travel(1)->second();
        $this->artisan('pixelforge:sync')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertNull($generation->fresh()->next_sync_at);
    }

    public function test_processing_webhook_preserves_a_longer_provider_retry_deadline(): void
    {
        $this->freezeSecond();
        $this->actingAs(User::factory()->create());
        $generation = $this->submit();
        Http::fake([
            self::BASE.'generations' => Http::response($this->snapshot($generation, 'queued'), 202),
            self::BASE.'generations/*' => Http::response([], 503, ['Retry-After' => '120']),
        ]);
        $this->artisan('pixelforge:sync')->assertSuccessful();
        $this->travel(15)->seconds();
        $this->artisan('pixelforge:sync')->assertSuccessful();
        $this->webhook('evt_processing', $this->snapshot($generation, 'processing'))->assertNoContent();
        $this->assertEquals(now()->addSeconds(120), $generation->fresh()->next_sync_at);
    }

    public function test_retry_after_is_honored_when_a_webhook_arrives_during_the_poll(): void
    {
        $this->freezeSecond();
        config(['services.pixelforge.webhook_grace_seconds' => 90]);
        $this->actingAs(User::factory()->create());
        $generation = $this->submit();
        Http::fake([
            self::BASE.'generations' => Http::response($this->snapshot($generation, 'queued'), 202),
            self::BASE.'generations/*' => function () use ($generation) {
                $this->webhook('evt_during_poll', $this->snapshot($generation, 'processing'))->assertNoContent();

                return Http::response([], 503, ['Retry-After' => '120']);
            },
        ]);
        $this->artisan('pixelforge:sync')->assertSuccessful();
        $this->travel(90)->seconds();
        $this->artisan('pixelforge:sync')->assertSuccessful();
        $this->assertEquals(now()->addSeconds(120), $generation->fresh()->next_sync_at);
    }

    public function test_known_overload_stops_after_four_attempts_with_no_charge(): void
    {
        $this->actingAs(User::factory()->create());
        $generation = $this->submit();
        Http::fake([self::BASE.'generations' => Http::response(['error' => ['code' => 'overloaded']], 503, ['Retry-After' => '2'])]);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->artisan('pixelforge:sync')->assertSuccessful();
            $this->travel(60)->seconds();
        }

        Http::assertSentCount(4);
        $this->assertSame('failed', $generation->refresh()->status);
        $this->assertSame('0', $generation->final_charge_usd);
        $this->assertStringContainsString('overloaded', $generation->message);
    }

    public function test_ambiguous_submission_stays_reconcilable_after_retries_are_exhausted(): void
    {
        $this->actingAs(User::factory()->create());
        $generation = $this->submit();
        Http::fake([self::BASE.'generations' => Http::sequence()->pushFailedConnection()
            ->push(['error' => ['code' => 'daily_limit_exceeded']], 429)]);

        $this->artisan('pixelforge:sync')->assertSuccessful();
        $this->travel(5)->seconds();
        $this->artisan('pixelforge:sync')->assertSuccessful();

        $this->assertSame('queued', $generation->refresh()->status);
        $this->assertNull($generation->next_sync_at);
        $this->assertNull($generation->final_charge_usd);
        $this->webhook('evt_recovered', $this->snapshot($generation, 'succeeded'))->assertNoContent();
        $this->assertSame('0.3818875', $generation->fresh()->final_charge_usd);
    }

    public function test_prompt_rejection_and_daily_quota_are_clear_and_do_not_retry(): void
    {
        $this->actingAs(User::factory()->create());
        $blocked = $this->submit();
        $quota = $this->submit($this->input(['prompt' => 'A second prompt']));
        Http::fake([self::BASE.'generations' => Http::sequence()
            ->push(['error' => ['code' => 'content_policy_violation']], 400)
            ->push(['error' => ['code' => 'daily_limit_exceeded']], 429)]);

        $this->artisan('pixelforge:sync')->assertSuccessful();
        $this->travel(1)->minute();
        $this->artisan('pixelforge:sync')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertStringContainsString('rejected this prompt', $blocked->refresh()->message);
        $this->assertStringContainsString('daily generation quota', $quota->refresh()->message);
        $this->assertSame('0', $blocked->final_charge_usd);
        $this->assertSame('0', $quota->final_charge_usd);
    }

    public function test_history_and_submission_replays_are_scoped_to_the_signed_in_user(): void
    {
        $payload = $this->input(['prompt' => 'Only the first user can see this']);
        $this->postJson(route('generations.quote'), $payload)->assertUnauthorized();
        $this->postJson(route('generations.store'), $payload)->assertUnauthorized();

        $this->actingAs(User::factory()->create());
        $first = $this->submit($payload);
        $this->actingAs(User::factory()->create());
        $second = $this->submit(array_replace($payload, ['prompt' => 'The second user']));
        $this->assertNotSame($first->correlation_id, $second->correlation_id);

        $this->get(route('dashboard'))->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Dashboard')->has('history.data', 1)
            ->where('history.data.0.prompt', 'The second user')
            ->missing('history.data.0.correlation_id'));
        $this->assertDatabaseCount('generations', 2);
    }

    public function test_quotes_do_not_exhaust_the_submission_rate_limit(): void
    {
        $this->actingAs(User::factory()->create());
        $payload = $this->input();

        for ($quote = 0; $quote < 20; $quote++) {
            $this->postJson(route('generations.quote'), $payload)->assertOk();
        }

        $this->submit($payload);
    }

    private function input(array $overrides = []): array
    {
        return array_replace([
            'request_id' => (string) Str::uuid(),
            'prompt' => 'A studio',
            'size' => '1024x1024',
            'quality' => 'medium',
            'reference_images' => [],
        ], $overrides);
    }

    private function submit(?array $input = null): Generation
    {
        $input ??= $this->input();
        $this->post(route('generations.store'), $input)->assertRedirect(route('dashboard'))->assertSessionHasNoErrors();

        return Generation::where('request_id', $input['request_id'])->where('user_id', auth()->id())->firstOrFail();
    }

    private function snapshot(Generation $generation, string $status): array
    {
        return [
            'id' => 'gen_'.$generation->id,
            'status' => $status,
            'metadata' => ['local_id' => $generation->correlation_id],
            'rates' => self::RATES,
            'usage' => $status === 'succeeded'
                ? array_combine(array_keys(self::RATES), [12, 765, 6450, 3184])
                : null,
            'error' => $status === 'failed' ? ['code' => 'generation_failed'] : null,
            'image_url' => $status === 'succeeded' ? 'https://pixelforge.promptedit.dev/images/result.png' : null,
            'image_url_expires_at' => $status === 'succeeded' ? now()->addDay()->toIso8601String() : null,
        ];
    }

    private function webhook(string $id, ?array $snapshot = null, ?int $timestamp = null, bool $tamper = false): TestResponse
    {
        $timestamp ??= now()->timestamp;
        $raw = json_encode([
            'id' => $id,
            'type' => $snapshot ? 'generation.'.$snapshot['status'] : 'ping',
            'data' => ['object' => $snapshot],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

        $mac = hash_hmac('sha256', $timestamp.'.'.$raw, self::SECRET);

        return $this->call('POST', '/webhooks/pixelforge', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_PIXELFORGE_SIGNATURE' => "t={$timestamp},v1={$mac}",
        ], $tamper ? $raw."\n" : $raw);
    }
}
