<?php

namespace App\Console\Commands;

use App\Models\Generation;
use App\Pixelforge\Client;
use App\Pixelforge\GenerationState;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

class SyncGenerations extends Command
{
    protected $signature = 'pixelforge:sync';

    protected $description = 'Submit due image generations and reconcile missed webhooks';

    private const CREATE_ATTEMPTS = 4;

    private const POLL_ATTEMPTS = 12;

    private const REVIEW_MESSAGE = 'Pixelforge confirmation is unavailable. This request is still awaiting a webhook.';

    public function handle(Client $client, GenerationState $state): void
    {
        if (! $client->configured()) {
            return;
        }

        $due = Generation::pending()->where('next_sync_at', '<=', now())
            ->orderBy('next_sync_at')->orderBy('id')->limit(3)->pluck('id');

        foreach ($due as $id) {
            if (Cache::has('pixelforge:rate-limit')) {
                break;
            }

            $claim = $this->claim($id);

            if ($claim !== null) {
                [$generation, $wasUncertain] = $claim;
                $this->sync($generation, $wasUncertain, $client, $state);
            }
        }
    }

    /** @return array{Generation, bool}|null */
    private function claim(int $id): ?array
    {
        return DB::transaction(function () use ($id) {
            $generation = Generation::pending()->where('next_sync_at', '<=', now())->lockForUpdate()->find($id);

            if ($generation === null) {
                return null;
            }

            $limit = $generation->provider_id === null ? self::CREATE_ATTEMPTS : self::POLL_ATTEMPTS;
            if ($generation->sync_attempts >= $limit) {
                $generation->update(['next_sync_at' => null, 'message' => self::REVIEW_MESSAGE]);

                return null;
            }

            // Commit the lease before doing HTTP so an early webhook can proceed.
            $wasUncertain = $generation->submission_uncertain;
            $generation->update([
                'next_sync_at' => now()->addSeconds(60),
                'sync_attempts' => $generation->sync_attempts + 1,
                'submission_uncertain' => $generation->provider_id === null,
            ]);

            return [$generation, $wasUncertain];
        });
    }

    private function sync(Generation $claim, bool $wasUncertain, Client $client, GenerationState $state): void
    {
        try {
            $response = $client->sync($claim);

            if ($response->successful()) {
                $snapshot = $response->json();
                if (! is_array($snapshot)) {
                    throw new UnexpectedValueException('Invalid Pixelforge response.');
                }

                DB::transaction(function () use ($claim, $snapshot, $state) {
                    $generation = Generation::lockForUpdate()->find($claim->id);
                    if ($generation === null) {
                        return;
                    }

                    $state->apply($generation, $snapshot);

                    if ($claim->provider_id !== null && $this->holdsLease($generation, $claim)) {
                        $this->reschedule($generation, $claim, 15);
                    }
                });

                return;
            }
        } catch (ConnectionException|UnexpectedValueException) {
            $this->handleError($claim, $wasUncertain, $state, 'connection', true, 0);

            return;
        }

        $code = $response->json('error.code');
        $retryable = $response->serverError() || ($response->status() === 429 && $code !== 'daily_limit_exceeded');
        $retryAfter = $client->retryAfter($response);

        if ($code === 'rate_limit_exceeded') {
            Cache::put('pixelforge:rate-limit', true, max(5, $retryAfter));
        }

        $this->handleError($claim, $wasUncertain, $state, is_string($code) ? $code : 'unknown', $retryable, $retryAfter);
    }

    private function handleError(
        Generation $claim,
        bool $wasUncertain,
        GenerationState $state,
        string $code,
        bool $retryable,
        int $retryAfter,
    ): void {
        $message = match ($code) {
            'content_policy_violation' => 'Pixelforge rejected this prompt. Try rewording it.',
            'daily_limit_exceeded' => 'Pixelforge’s daily generation quota is used up. Try again after midnight UTC.',
            'concurrency_limit_exceeded' => 'Pixelforge is already generating the maximum number of images. Try again once one finishes.',
            'rate_limit_exceeded' => 'Pixelforge’s request limit was reached. Try again shortly.',
            'overloaded' => 'Pixelforge is temporarily overloaded. Try again shortly.',
            'invalid_api_key' => 'Pixelforge rejected the API key. Contact the app operator.',
            'validation_failed' => 'Pixelforge rejected the generation settings. Check the prompt and reference URLs.',
            'idempotency_key_reused' => 'Pixelforge reported a request conflict. Contact the app operator.',
            default => 'The app could not get a response from Pixelforge.',
        };

        DB::transaction(function () use ($claim, $wasUncertain, $state, $code, $retryable, $retryAfter, $message) {
            $generation = Generation::lockForUpdate()->find($claim->id);
            if ($generation === null || ! $this->holdsLease($generation, $claim)) {
                return;
            }

            $creating = $claim->provider_id === null;
            // A definitive rejection only resolves this attempt. A previous lost response may have created an image.
            $definitive = in_array($code, [
                'content_policy_violation', 'daily_limit_exceeded', 'concurrency_limit_exceeded',
                'rate_limit_exceeded', 'overloaded', 'invalid_api_key', 'validation_failed',
            ], true);

            $generation->submission_uncertain = $creating && ($wasUncertain || ! $definitive);
            $limit = $creating ? self::CREATE_ATTEMPTS : self::POLL_ATTEMPTS;

            if ($retryable && $generation->sync_attempts < $limit) {
                $backoff = min(60, 5 * (2 ** ($generation->sync_attempts - 1)));
                $this->reschedule($generation, $claim, max($retryAfter, $backoff), $message.' Retrying automatically.');
            } elseif ($creating && ! $generation->submission_uncertain) {
                $state->fail($generation, $message);
            } else {
                $generation->update(['next_sync_at' => null, 'message' => $message.' '.self::REVIEW_MESSAGE]);
            }
        });
    }

    private function holdsLease(Generation $generation, Generation $claim): bool
    {
        return ! $generation->isTerminal()
            && $generation->provider_id === $claim->provider_id
            && $generation->sync_attempts === $claim->sync_attempts
            && $generation->next_sync_at !== null;
    }

    private function reschedule(Generation $generation, Generation $claim, int $seconds, ?string $message = null): void
    {
        $exhausted = $generation->provider_id !== null && $generation->sync_attempts >= self::POLL_ATTEMPTS;

        $deadline = now()->addSeconds($seconds);
        // A processing webhook may have extended the deadline during this HTTP request.
        if ($generation->next_sync_at !== null && ! $generation->next_sync_at->equalTo($claim->next_sync_at)) {
            $deadline = $deadline->max($generation->next_sync_at);
        }

        $generation->update([
            'next_sync_at' => $exhausted ? null : $deadline,
            'message' => $exhausted ? self::REVIEW_MESSAGE : $message,
        ]);
    }
}
