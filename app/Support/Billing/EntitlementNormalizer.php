<?php

namespace App\Support\Billing;

/**
 * Normalizes plan/subscription entitlement payloads at read/write time.
 * Coerces numeric limit strings (e.g. "10") to ints so fail-closed limit
 * checks that require is_int() do not reject otherwise-valid catalog data.
 * Never touches prices or other billing amounts.
 */
final class EntitlementNormalizer
{
    /**
     * @param  array<string, mixed>  $entitlements
     * @return array<string, mixed>
     */
    public static function normalize(array $entitlements): array
    {
        if (! array_key_exists('limits', $entitlements)) {
            return $entitlements;
        }

        $limits = $entitlements['limits'];
        if (! is_array($limits)) {
            return $entitlements;
        }

        $normalized = [];
        foreach ($limits as $key => $value) {
            if (! is_string($key) || $key === '') {
                continue;
            }

            $normalized[$key] = self::normalizeLimitValue($value);
        }

        $entitlements['limits'] = $normalized;

        return $entitlements;
    }

    /**
     * True when normalize() would change the payload (used by idempotent migrations).
     *
     * @param  array<string, mixed>  $entitlements
     */
    public static function needsNormalization(array $entitlements): bool
    {
        return self::normalize($entitlements) !== $entitlements;
    }

    private static function normalizeLimitValue(mixed $value): mixed
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value) && floor($value) === $value && $value >= 0 && $value <= PHP_INT_MAX) {
            return (int) $value;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed !== '' && ctype_digit($trimmed)) {
                // Cap at PHP_INT_MAX digit length safety via filter_var.
                $asInt = filter_var($trimmed, FILTER_VALIDATE_INT);
                if ($asInt !== false && $asInt >= 0) {
                    return $asInt;
                }
            }
        }

        return $value;
    }
}
