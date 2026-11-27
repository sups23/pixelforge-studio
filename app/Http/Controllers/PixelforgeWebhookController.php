<?php

namespace App\Http\Controllers;

use App\Models\Generation;
use App\Pixelforge\GenerationState;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

class PixelforgeWebhookController extends Controller
{
    public function __invoke(Request $request, GenerationState $state): Response
    {
        $raw = $request->getContent();
        $secret = config('services.pixelforge.webhook_secret');
        $header = (string) $request->header('Pixelforge-Signature');

        abort_unless(filled($secret) && preg_match('/\At=(\d{1,12}),\s*v1=([a-f0-9]{64})\z/', $header, $signature), 400);
        [$timestamp, $mac] = [$signature[1], $signature[2]];
        abort_unless(abs(now()->getTimestamp() - (int) $timestamp) <= 300
            && hash_equals(hash_hmac('sha256', $timestamp.'.'.$raw, $secret), $mac), 400);

        $event = json_decode($raw, true);
        abort_unless(is_string($event['id'] ?? null) && preg_match('/\Aevt_[\w-]{1,251}\z/', $event['id']), 400);

        try {
            DB::transaction(function () use ($event, $state) {
                if (! DB::table('pixelforge_events')->insertOrIgnore(['id' => $event['id'], 'received_at' => now()])) {
                    return;
                }

                if (! in_array($event['type'] ?? null, ['generation.processing', 'generation.succeeded', 'generation.failed'], true)) {
                    return; // Includes dashboard pings.
                }

                $snapshot = $event['data']['object'] ?? [];
                $providerId = $snapshot['id'] ?? null;
                $localId = $snapshot['metadata']['local_id'] ?? null;
                if (! is_string($providerId)) {
                    throw new UnexpectedValueException('Missing Pixelforge generation ID.');
                }

                $generation = Generation::where('provider_id', $providerId)->lockForUpdate()->first();
                if ($generation === null && is_string($localId)) {
                    $generation = Generation::where('correlation_id', $localId)->lockForUpdate()->first();
                }

                if ($generation !== null) {
                    $state->apply($generation, $snapshot, fromWebhook: true);
                }
            });
        } catch (UnexpectedValueException) {
            abort(400, 'Invalid Pixelforge event.');
        }

        return response()->noContent();
    }
}
