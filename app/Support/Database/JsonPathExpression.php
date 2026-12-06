<?php

namespace App\Support\Database;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/**
 * Cross-driver JSON path expressions for SQLite tests and PostgreSQL production.
 *
 * Known paths are expressed as literal SQL so Larastan can treat them as safe.
 */
class JsonPathExpression
{
    /**
     * Extract system.whmcs_version from diagnostic_runs.payload.
     */
    public static function whmcsVersion(): Expression
    {
        return DB::connection()->getDriverName() === 'pgsql'
            ? DB::raw("payload->'system'->>'whmcs_version' as whmcs_version")
            : DB::raw("json_extract(payload, '$.system.whmcs_version') as whmcs_version");
    }

    /**
     * Extract whmcs.billing.recovered_paid_7d_total from diagnostic_runs.payload.
     */
    public static function recoveredPaid7dTotal(): Expression
    {
        return DB::connection()->getDriverName() === 'pgsql'
            ? DB::raw("payload->'whmcs'->'billing'->>'recovered_paid_7d_total' as recovered_paid_7d_total")
            : DB::raw("json_extract(payload, '$.whmcs.billing.recovered_paid_7d_total') as recovered_paid_7d_total");
    }
}
