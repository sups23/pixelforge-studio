<?php

namespace App\Models;

use App\Pixelforge\Pricing;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property list<string> $reference_images
 * @property array<string, int> $usage
 * @property array<string, string> $rates
 * @property Carbon|null $image_url_expires_at
 * @property Carbon|null $next_sync_at
 */
class Generation extends Model
{
    public const SIZES = ['1024x1024', '1536x1024', '1024x1536'];

    public const QUALITIES = ['low', 'medium', 'high'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'reference_images' => 'array',
            'rates' => 'array',
            'usage' => 'array',
            'image_url_expires_at' => 'datetime',
            'next_sync_at' => 'datetime',
            'submission_uncertain' => 'boolean',
        ];
    }

    /** @param Builder<Generation> $query */
    public function scopePending(Builder $query): void
    {
        $query->whereIn('status', ['queued', 'processing']);
    }

    /** @return array<string, mixed>|null */
    public function receipt(): ?array
    {
        if ($this->status !== 'succeeded') {
            return null;
        }

        $lines = [];
        foreach (Pricing::CATEGORIES as $category) {
            $count = $this->usage[$category];
            $rate = $this->rates[$category];
            $lines[] = [
                'category' => $category,
                'tokens' => $count,
                'rate' => $rate,
                'amount' => (string) Pricing::tokenCost($rate, $count)->strippedOfTrailingZeros(),
            ];
        }

        $final = BigDecimal::of($this->final_charge_usd);

        return [
            'lines' => $lines,
            'subtotal' => $this->provider_cost_usd,
            'markup' => (string) $final->minus($this->provider_cost_usd)->strippedOfTrailingZeros(),
            'difference' => (string) $final->minus($this->estimated_charge_usd)->strippedOfTrailingZeros(),
        ];
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, ['succeeded', 'failed'], true);
    }
}
