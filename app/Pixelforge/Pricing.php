<?php

namespace App\Pixelforge;

use Brick\Math\BigDecimal;
use UnexpectedValueException;

class Pricing
{
    public const CATEGORIES = ['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'];

    /**
     * @param  array<string, mixed>  $pricing
     */
    public function estimate(string $prompt, string $size, string $quality, int $references, array $pricing): string
    {
        $tokens = $pricing['tokens'] ?? [];
        $charactersPerToken = $tokens['characters_per_text_token'] ?? 0;
        $perReference = $tokens['per_reference_image'] ?? null;
        $output = $tokens['output'][$quality][$size] ?? null;
        $reasoning = $tokens['reasoning'][$quality] ?? [];

        if (! is_int($charactersPerToken) || $charactersPerToken < 1 || ! is_int($perReference)
            || ! is_int($output) || ! is_int($reasoning['min'] ?? null) || ! is_int($reasoning['max'] ?? null)) {
            throw new UnexpectedValueException('Missing Pixelforge token estimates.');
        }

        $usage = [
            'input_text_tokens' => intdiv(mb_strlen($prompt) + $charactersPerToken - 1, $charactersPerToken),
            'input_image_tokens' => $references * $perReference,
            'output_tokens' => $output,
            'reasoning_tokens' => intdiv($reasoning['min'] + $reasoning['max'] + 1, 2),
        ];

        return $this->charges($usage, $pricing['rates'] ?? [])['final_charge_usd'];
    }

    public static function tokenCost(string $rate, int $count): BigDecimal
    {
        return BigDecimal::of($rate)->multipliedBy($count)->withPointMovedLeft(6);
    }

    /**
     * @return array{provider_cost_usd: string, final_charge_usd: string}
     */
    public function charges(mixed $usage, mixed $rates): array
    {
        if (! is_array($usage) || ! is_array($rates)) {
            throw new UnexpectedValueException('Missing Pixelforge usage or rates.');
        }

        $cost = BigDecimal::zero();

        foreach (self::CATEGORIES as $category) {
            $count = $usage[$category] ?? null;
            $rate = $rates[$category] ?? null;

            if (! is_int($count) || $count < 0 || ! is_string($rate) || ! preg_match('/\A\d+(\.\d+)?\z/', $rate)) {
                throw new UnexpectedValueException("Invalid Pixelforge usage or rate for {$category}.");
            }

            $cost = $cost->plus(self::tokenCost($rate, $count));
        }

        return [
            'provider_cost_usd' => (string) $cost->strippedOfTrailingZeros(),
            'final_charge_usd' => (string) $cost->multipliedBy('1.25')->strippedOfTrailingZeros(),
        ];
    }
}
