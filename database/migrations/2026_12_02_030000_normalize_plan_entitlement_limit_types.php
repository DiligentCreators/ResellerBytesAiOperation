<?php

use App\Support\Billing\EntitlementNormalizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Coerce string/float entitlement limit values to integers on catalog plans.
     * Idempotent; never touches price columns. Subscription snapshots stay
     * immutable (DB trigger) — NormalizedEntitlements cast normalizes those
     * at read time instead.
     */
    public function up(): void
    {
        DB::table('plans')->orderBy('id')->chunkById(100, function ($rows): void {
            foreach ($rows as $row) {
                $raw = $row->entitlements ?? null;
                if (! is_string($raw) || $raw === '') {
                    continue;
                }

                try {
                    /** @var mixed $decoded */
                    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    continue;
                }

                if (! is_array($decoded) || ! EntitlementNormalizer::needsNormalization($decoded)) {
                    continue;
                }

                $normalized = EntitlementNormalizer::normalize($decoded);

                try {
                    $encoded = json_encode($normalized, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    continue;
                }

                if ($encoded === $raw) {
                    continue;
                }

                DB::table('plans')->where('id', $row->id)->update([
                    'entitlements' => $encoded,
                    'updated_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        // Irreversible data normalization — prior string limit types are not restored.
    }
};
