<?php

namespace App\Pixelforge;

use App\Models\Generation;
use UnexpectedValueException;

class GenerationState
{
    public function __construct(private Pricing $pricing) {}

    /**
     * Apply a provider snapshot while the caller holds a transaction and row lock.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function apply(Generation $generation, array $snapshot, bool $fromWebhook = false): void
    {
        $status = $snapshot['status'] ?? null;
        $providerId = $snapshot['id'] ?? null;
        $localId = $snapshot['metadata']['local_id'] ?? null;

        if ($generation->isTerminal()) {
            return;
        }

        if (! in_array($status, ['queued', 'processing', 'succeeded', 'failed'], true)
            || ! is_string($providerId) || ! preg_match('/\Agen_[\w-]{1,251}\z/', $providerId)
            || ($generation->provider_id !== null && $generation->provider_id !== $providerId)
            || ($localId !== null && $generation->correlation_id !== $localId)) {
            throw new UnexpectedValueException('Invalid Pixelforge generation snapshot.');
        }

        $graceSeconds = config('services.pixelforge.webhook_grace_seconds');
        if ($generation->provider_id === null) {
            $generation->fill([
                'provider_id' => $providerId,
                'submission_uncertain' => false,
                'sync_attempts' => 0,
                'next_sync_at' => now()->addSeconds($graceSeconds),
                'message' => null,
            ]);
        } elseif ($fromWebhook && $generation->status === 'queued' && $status === 'processing' && $generation->next_sync_at !== null) {
            $generation->next_sync_at = $generation->next_sync_at->max(now()->addSeconds($graceSeconds));
        }

        if ($status === 'failed') {
            $this->fail($generation, match ($snapshot['error']['code'] ?? null) {
                'generation_failed' => 'Pixelforge could not generate an image from this prompt. Try revising it.',
                'internal_error' => 'Pixelforge encountered an error while generating the image. Try again.',
                default => 'Pixelforge could not finish this generation.',
            });

            return;
        }

        if ($status === 'succeeded') {
            $usage = $snapshot['usage'] ?? [];
            $rates = $snapshot['rates'] ?? [];

            $generation->fill($this->pricing->charges($usage, $rates) + [
                'usage' => $usage,
                'rates' => $rates,
                'image_url' => $snapshot['image_url'] ?? null,
                'image_url_expires_at' => $snapshot['image_url_expires_at'] ?? null,
                'next_sync_at' => null,
                'message' => null,
            ]);
        }

        // A slow create response can still say queued after a processing webhook.
        if ($generation->status !== 'processing' || $status !== 'queued') {
            $generation->status = $status;
        }

        $generation->save();
    }

    public function fail(Generation $generation, string $message): void
    {
        $generation->update([
            'status' => 'failed',
            'provider_cost_usd' => '0',
            'final_charge_usd' => '0',
            'message' => $message.' No charge.',
            'next_sync_at' => null,
        ]);
    }
}
