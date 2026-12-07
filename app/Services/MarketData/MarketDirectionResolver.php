<?php

namespace App\Services\MarketData;

use App\Models\ScanSetting;

class MarketDirectionResolver
{
    protected float $advanceThreshold;
    protected float $declineThreshold;
    protected bool $bothMustAgree;

    public function __construct(
        ?float $advanceThreshold = null,
        ?float $declineThreshold = null,
        ?bool $bothMustAgree = null
    ) {
        $this->advanceThreshold = $advanceThreshold ?? (float) ScanSetting::get('advance_threshold_percentage', 60.0);
        $this->declineThreshold = $declineThreshold ?? (float) ScanSetting::get('decline_threshold_percentage', 60.0);
        $this->bothMustAgree = $bothMustAgree ?? (bool) ScanSetting::get('both_universes_must_agree', true);
    }

    /**
     * Resolve individual universe direction (BULLISH, BEARISH, NEUTRAL, or INVALID).
     */
    public function resolveUniverseDirection(array $breadth): array
    {
        // CASE 6: Incomplete coverage
        $coveragePassed = $breadth['coverage_passed'] ?? true;
        $coveragePercentage = $breadth['coverage_percentage'] ?? 100.0;
        if (!$coveragePassed) {
            return [
                'direction' => 'INVALID',
                'status' => 'FAIL',
                'reason' => sprintf(
                    'Data coverage %.2f%% is below minimum required threshold.',
                    $coveragePercentage
                ),
            ];
        }

        // CASE 7: No directional stocks (no advances and no declines)
        $directionalTotal = $breadth['directional_total'] ?? (($breadth['advances'] ?? 0) + ($breadth['declines'] ?? 0));
        if ($directionalTotal === 0) {
            return [
                'direction' => 'INVALID',
                'status' => 'FAIL',
                'reason' => 'Zero directional stocks found (advances + declines = 0).',
            ];
        }

        // 60:40 Condition evaluation
        $advPerc = $breadth['advance_percentage'];
        $decPerc = $breadth['decline_percentage'];

        if ($advPerc >= $this->advanceThreshold) {
            return [
                'direction' => 'BULLISH',
                'status' => 'PASS',
                'reason' => sprintf('Advances (%.2f%%) >= %.2f%% threshold.', $advPerc, $this->advanceThreshold),
            ];
        }

        if ($decPerc >= $this->declineThreshold) {
            return [
                'direction' => 'BEARISH',
                'status' => 'PASS',
                'reason' => sprintf('Declines (%.2f%%) >= %.2f%% threshold.', $decPerc, $this->declineThreshold),
            ];
        }

        return [
            'direction' => 'NEUTRAL',
            'status' => 'FAIL',
            'reason' => sprintf(
                'Neither advances (%.2f%%) nor declines (%.2f%%) meet the %.2f%% threshold.',
                $advPerc,
                $decPerc,
                $this->advanceThreshold
            ),
        ];
    }

    /**
     * Resolve final market gate by evaluating Nifty 50 and F&O breadths.
     */
    public function resolve(array $niftyBreadth, array $fnoBreadth): array
    {
        $niftyResolution = $this->resolveUniverseDirection($niftyBreadth);
        $fnoResolution = $this->resolveUniverseDirection($fnoBreadth);

        $niftyDir = $niftyResolution['direction'];
        $fnoDir = $fnoResolution['direction'];

        // CASE 6 / 7: Invalid coverage or directional stocks
        if ($niftyDir === 'INVALID' || $fnoDir === 'INVALID') {
            $invalidReasons = [];
            if ($niftyDir === 'INVALID') {
                $invalidReasons[] = "Nifty 50 invalid: {$niftyResolution['reason']}";
            }
            if ($fnoDir === 'INVALID') {
                $invalidReasons[] = "F&O invalid: {$fnoResolution['reason']}";
            }

            return [
                'final_direction' => 'INVALID',
                'nifty_direction' => $niftyDir,
                'nifty_status' => $niftyResolution['status'],
                'fno_direction' => $fnoDir,
                'fno_status' => $fnoResolution['status'],
                'reason' => implode(' ', $invalidReasons),
                'gate_passed' => false,
            ];
        }

        // Format breadth display percentages
        $niftyAdvFormatted = number_format($niftyBreadth['advance_percentage'], 2);
        $niftyDecFormatted = number_format($niftyBreadth['decline_percentage'], 2);
        $fnoAdvFormatted = number_format($fnoBreadth['advance_percentage'], 2);
        $fnoDecFormatted = number_format($fnoBreadth['decline_percentage'], 2);

        // CASE 1: Both Bullish
        if ($niftyDir === 'BULLISH' && $fnoDir === 'BULLISH') {
            $reason = "Nifty 50 has {$niftyAdvFormatted}% advances. F&O universe has {$fnoAdvFormatted}% advances. Both satisfy the {$this->advanceThreshold}% bullish condition. Final market direction is BULLISH.";
            return [
                'final_direction' => 'BULLISH',
                'nifty_direction' => 'BULLISH',
                'nifty_status' => 'PASS',
                'fno_direction' => 'BULLISH',
                'fno_status' => 'PASS',
                'reason' => $reason,
                'gate_passed' => true,
            ];
        }

        // CASE 2: Both Bearish
        if ($niftyDir === 'BEARISH' && $fnoDir === 'BEARISH') {
            $reason = "Nifty 50 has {$niftyDecFormatted}% declines. F&O universe has {$fnoDecFormatted}% declines. Both satisfy the {$this->declineThreshold}% bearish condition. Final market direction is BEARISH.";
            return [
                'final_direction' => 'BEARISH',
                'nifty_direction' => 'BEARISH',
                'nifty_status' => 'PASS',
                'fno_direction' => 'BEARISH',
                'fno_status' => 'PASS',
                'reason' => $reason,
                'gate_passed' => true,
            ];
        }

        // CASE 3 & 4: Conflicting directions (one bullish, one bearish)
        if (($niftyDir === 'BULLISH' && $fnoDir === 'BEARISH') || ($niftyDir === 'BEARISH' && $fnoDir === 'BULLISH')) {
            $reason = "Conflicting market directions: Nifty 50 is {$niftyDir} (Adv: {$niftyAdvFormatted}%, Dec: {$niftyDecFormatted}%) while F&O universe is {$fnoDir} (Adv: {$fnoAdvFormatted}%, Dec: {$fnoDecFormatted}%). Gate requires both universes to agree. Final market direction is NEUTRAL.";
            return [
                'final_direction' => 'NEUTRAL',
                'nifty_direction' => $niftyDir,
                'nifty_status' => $niftyResolution['status'],
                'fno_direction' => $fnoDir,
                'fno_status' => $fnoResolution['status'],
                'reason' => $reason,
                'gate_passed' => false,
            ];
        }

        // CASE 5: One passes and the other fails / neutral
        $reason = "Market agreement condition failed: Nifty 50 is {$niftyDir} (Adv: {$niftyAdvFormatted}%, Dec: {$niftyDecFormatted}%), F&O universe is {$fnoDir} (Adv: {$fnoAdvFormatted}%, Dec: {$fnoDecFormatted}%). Both universes must satisfy the 60:40 threshold. Final market direction is NEUTRAL.";
        return [
            'final_direction' => 'NEUTRAL',
            'nifty_direction' => $niftyDir,
            'nifty_status' => $niftyResolution['status'],
            'fno_direction' => $fnoDir,
            'fno_status' => $fnoResolution['status'],
            'reason' => $reason,
            'gate_passed' => false,
        ];
    }
}
