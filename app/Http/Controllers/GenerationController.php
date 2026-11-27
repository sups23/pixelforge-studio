<?php

namespace App\Http\Controllers;

use App\Models\Generation;
use App\Pixelforge\Client;
use App\Pixelforge\Pricing;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use UnexpectedValueException;

class GenerationController extends Controller
{
    public function index(Request $request, Client $client): Response
    {
        return Inertia::render('Dashboard', [
            'configured' => $client->configured(),
            'submissionId' => fn () => (string) Str::uuid(),
            'history' => fn () => Generation::where('user_id', $request->user()->id)
                ->orderByDesc('id')->simplePaginate(12)
                ->through(fn (Generation $generation) => $generation->only([
                    'id', 'request_id', 'prompt', 'size', 'quality', 'status', 'estimated_charge_usd', 'final_charge_usd',
                    'message', 'image_url', 'image_url_expires_at', 'created_at',
                ]) + ['receipt' => $generation->receipt(), 'reference_count' => count($generation->reference_images)]),
        ]);
    }

    public function download(Request $request, Generation $generation): \Illuminate\Http\Response
    {
        abort_unless($generation->user_id == $request->user()->id && $generation->status === 'succeeded', 404);
        abort_if($generation->image_url_expires_at?->isPast(), 410);

        $url = $generation->image_url;
        $host = parse_url(config('services.pixelforge.base_url'), PHP_URL_HOST);
        abort_unless(is_string($url) && str_starts_with($url, "https://{$host}/images/"), 404);

        try {
            $image = Http::withoutRedirecting()->timeout(15)->get($url);
        } catch (ConnectionException) {
            abort(502);
        }
        abort_if(in_array($image->status(), [403, 404, 410], true), 410);
        abort_unless($image->ok() && str_starts_with($image->body(), "\x89PNG\r\n\x1a\n"), 502);

        return response($image->body(), 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'attachment; filename="print-'.$generation->id.'.png"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function quote(Request $request, Client $client, Pricing $pricing): JsonResponse
    {
        $input = $this->validateInput($request);

        return response()->json(['estimate' => $this->estimate($input, $client, $pricing)]);
    }

    public function store(Request $request, Client $client, Pricing $pricing): RedirectResponse
    {
        $validated = $request->validate(['request_id' => ['required', 'uuid']]);
        $input = $this->validateInput($request);
        $key = ['user_id' => $request->user()->id, 'request_id' => $validated['request_id']];

        $generation = Generation::where($key)->first();

        if ($generation === null) {
            if (! $client->configured()) {
                throw ValidationException::withMessages(['estimate' => 'Add a Pixelforge API key to enable generations.']);
            }

            $generation = Generation::firstOrCreate($key, $input + [
                'correlation_id' => (string) Str::uuid(),
                'estimated_charge_usd' => $this->estimate($input, $client, $pricing),
                'next_sync_at' => now(),
            ]);
        }

        if ($generation->only(array_keys($input)) !== $input) {
            throw ValidationException::withMessages(['request_id' => 'This request ID is already in use. Refresh the page to start a new request.']);
        }

        return to_route('dashboard');
    }

    /** @return array{prompt: string, size: string, quality: string, reference_images: list<string>} */
    private function validateInput(Request $request): array
    {
        $validated = $request->validate([
            'prompt' => ['required', 'string', 'max:4000'],
            'size' => ['required', Rule::in(Generation::SIZES)],
            'quality' => ['required', Rule::in(Generation::QUALITIES)],
            'reference_images' => ['sometimes', 'array', 'list', 'max:4'],
            'reference_images.*' => ['required', 'string', 'url:http,https'],
        ]);

        return [
            'prompt' => $validated['prompt'],
            'size' => $validated['size'],
            'quality' => $validated['quality'],
            'reference_images' => $validated['reference_images'] ?? [],
        ];
    }

    /** @param array{prompt: string, size: string, quality: string, reference_images: list<string>} $input */
    private function estimate(array $input, Client $client, Pricing $pricing): string
    {
        try {
            return $pricing->estimate($input['prompt'], $input['size'], $input['quality'], count($input['reference_images']), $client->pricing());
        } catch (UnexpectedValueException) {
            throw ValidationException::withMessages(['estimate' => 'Pixelforge pricing is temporarily unavailable. Try again shortly.']);
        }
    }
}
