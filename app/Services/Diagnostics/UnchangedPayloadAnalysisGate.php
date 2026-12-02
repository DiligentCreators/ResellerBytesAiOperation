<?php

namespace App\Services\Diagnostics;

use App\Models\DiagnosticFinding;
use App\Models\DiagnosticRecommendation;
use App\Models\DiagnosticRun;

/**
 * Skips billable AI analysis when the redacted snapshot payload is unchanged
 * from the previous analyzed (or skipped-reuse) run for the same integration.
 */
final class UnchangedPayloadAnalysisGate
{
    public const SKIP_STATUS = 'analysis_skipped';

    public const SKIP_REASON = 'payload_unchanged';

    public function previousComparableRun(DiagnosticRun $run): ?DiagnosticRun
    {
        return DiagnosticRun::query()
            ->where('integration_id', $run->integration_id)
            ->whereKeyNot($run->id)
            ->whereIn('status', ['analyzed', self::SKIP_STATUS])
            ->where(function ($query) use ($run): void {
                if ($run->received_at === null) {
                    return;
                }

                $query->where('received_at', '<', $run->received_at)
                    ->orWhere(function ($sameMoment) use ($run): void {
                        $sameMoment->where('received_at', '=', $run->received_at)
                            ->where('id', '<', $run->id);
                    });
            })
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->first();
    }

    public function payloadsMatch(DiagnosticRun $current, DiagnosticRun $previous): bool
    {
        return hash_equals($this->redactedPayloadHash($previous), $this->redactedPayloadHash($current));
    }

    public function redactedPayloadHash(DiagnosticRun $run): string
    {
        $payload = $run->payload ?? [];

        return hash(
            'sha256',
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }

    /**
     * Mark the run as skipped and reuse prior AI findings without calling the provider.
     * Caller must hold a row lock on $run. Does not raise critical alerts for reused findings.
     */
    public function applySkipAndReuse(DiagnosticRun $run, DiagnosticRun $previous): void
    {
        if (in_array($run->status, ['analyzed', self::SKIP_STATUS], true)) {
            return;
        }

        $previous->loadMissing(['findings' => fn ($query) => $query->where('source', DiagnosticFinding::SOURCE_AI)->with('recommendations')]);

        foreach ($previous->findings as $finding) {
            if ($finding->source !== DiagnosticFinding::SOURCE_AI) {
                continue;
            }

            $copy = DiagnosticFinding::query()->create([
                'diagnostic_run_id' => $run->id,
                'tenant_id' => $run->tenant_id,
                'fingerprint' => $finding->fingerprint,
                'issue_key' => $finding->issue_key,
                'source' => DiagnosticFinding::SOURCE_AI,
                'affected_count' => $finding->affected_count,
                'fix_mode' => $finding->fix_mode,
                'ignored_until' => $finding->ignored_until,
                'category' => $finding->category,
                'severity' => $finding->severity,
                'title' => $finding->title,
                'summary' => $finding->summary,
                'evidence' => $finding->evidence,
                'confidence' => $finding->confidence,
                'status' => DiagnosticFinding::STATUS_OPEN,
            ]);

            foreach ($finding->recommendations as $recommendation) {
                DiagnosticRecommendation::query()->create([
                    'diagnostic_finding_id' => $copy->id,
                    'tenant_id' => $run->tenant_id,
                    'recommendation' => $recommendation->recommendation,
                    'rationale' => $recommendation->rationale,
                    'risk_level' => $recommendation->risk_level,
                    'requires_manual_action' => $recommendation->requires_manual_action,
                ]);
            }

            app(FindingContinuityService::class)->supersedePriorOpenCopies($copy);
        }

        $summary = is_string($previous->analysis_summary) && $previous->analysis_summary !== ''
            ? $previous->analysis_summary
            : 'AI analysis skipped: redacted payload unchanged from the previous analyzed snapshot.';

        $run->forceFill([
            'status' => self::SKIP_STATUS,
            'analysis_model' => $previous->analysis_model,
            'analysis_prompt_version' => $previous->analysis_prompt_version,
            'analysis_response_id' => null,
            'analysis_summary' => $summary,
            'no_findings_reason' => $previous->no_findings_reason,
            'analysis_started_at' => null,
            'analysis_completed_at' => now(),
            'analysis_error_code' => null,
            'analysis_attempts' => max(1, (int) $run->analysis_attempts),
            'analysis_usage' => null,
        ])->save();
    }
}
