<?php

namespace App\Pixelforge;

use App\Models\Generation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class Client
{
    public function configured(): bool
    {
        return filled(config('services.pixelforge.key'));
    }

    /** @return array<string, mixed> */
    public function pricing(): array
    {
        if (($cached = Cache::get('pixelforge:pricing')) !== null) {
            return $cached;
        }

        try {
            $response = $this->request()->get('pricing');
        } catch (ConnectionException) {
            Cache::put('pixelforge:pricing', [], 15);

            return [];
        }

        $pricing = $response->successful() && is_array($response->json()) ? $response->json() : [];
        Cache::put('pixelforge:pricing', $pricing, $pricing ? 300 : max(15, $this->retryAfter($response)));

        return $pricing;
    }

    public function sync(Generation $generation): Response
    {
        $request = $this->request()->withToken(config('services.pixelforge.key'));

        if ($generation->provider_id !== null) {
            return $request->get('generations/'.rawurlencode($generation->provider_id));
        }

        return $request->withHeader('Idempotency-Key', $generation->correlation_id)->post('generations', [
            'prompt' => $generation->prompt,
            'size' => $generation->size,
            'quality' => $generation->quality,
            'reference_images' => $generation->reference_images,
            'metadata' => ['local_id' => $generation->correlation_id],
        ]);
    }

    public function retryAfter(Response $response): int
    {
        // Pixelforge sends Retry-After as a number of seconds.
        return ctype_digit($response->header('Retry-After')) ? (int) $response->header('Retry-After') : 0;
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl(config('services.pixelforge.base_url'))
            ->acceptJson()
            ->withoutRedirecting()
            ->connectTimeout(3)
            ->timeout(8);
    }
}
