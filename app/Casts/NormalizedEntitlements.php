<?php

namespace App\Casts;

use App\Support\Billing\EntitlementNormalizer;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use JsonException;

/**
 * @implements CastsAttributes<array<string, mixed>, array<string, mixed>|string|null>
 */
class NormalizedEntitlements implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (is_array($value)) {
            return EntitlementNormalizer::normalize($value);
        }

        if (! is_string($value)) {
            return [];
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return EntitlementNormalizer::normalize(is_array($decoded) ? $decoded : []);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        $payload = is_array($value) ? $value : [];

        try {
            return json_encode(
                EntitlementNormalizer::normalize($payload),
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $exception) {
            throw new \InvalidArgumentException('entitlements_json_invalid', previous: $exception);
        }
    }
}
