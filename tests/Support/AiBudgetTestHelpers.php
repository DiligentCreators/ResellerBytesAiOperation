<?php

namespace Tests\Support;

use Illuminate\Support\Carbon;

final class AiBudgetTestHelpers
{
    /**
     * Keep configured AI model price cards valid relative to the current clock
     * so budget reservation tests do not depend on production valid_until dates.
     */
    public static function ensurePriceCardsValid(?string $model = null): void
    {
        $priceCards = config('ai_budget.price_cards');
        if (! is_array($priceCards)) {
            return;
        }

        $validUntil = Carbon::now('UTC')->addYear()->format('Y-m-d\TH:i:s\Z');

        foreach ($priceCards as $key => $card) {
            if ($model !== null && $key !== $model) {
                continue;
            }

            if (! is_array($card)) {
                continue;
            }

            $priceCards[$key]['valid_until'] = $validUntil;
        }

        config()->set('ai_budget.price_cards', $priceCards);
    }

    /**
     * Expire a model price card relative to the current clock for expiry-path tests.
     */
    public static function expirePriceCard(string $model = 'gpt-5.6-sol'): void
    {
        $priceCards = config('ai_budget.price_cards');
        if (! is_array($priceCards) || ! is_array($priceCards[$model] ?? null)) {
            return;
        }

        $priceCards[$model]['valid_until'] = Carbon::now('UTC')->subSecond()->format('Y-m-d\TH:i:s\Z');
        config()->set('ai_budget.price_cards', $priceCards);
    }
}
