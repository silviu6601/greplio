<?php

namespace App\Services;

use App\Models\ProspectUsageDay;
use App\Services\AiBrain\BudgetGuard;
use Illuminate\Support\Facades\DB;

/** Shared reservation ceiling for development audits and AI, per application day. */
final class TestingSpend
{
    public const DAILY_USD = 100.00;

    public static function active(): bool
    {
        if (config('profile_audit.shared_test_budget', true) !== true) {
            return false;
        }

        if (app()->environment('local', 'dev', 'development', 'test', 'testing')) {
            return true;
        }

        return config('profile_audit.development_tier', 'production') === 'development';
    }

    /** Called at the start of both reservation transactions, before any snapshot reads. */
    public static function lockDay(): ProspectUsageDay
    {
        $date = today()->toDateString();
        ProspectUsageDay::query()->insertOrIgnore([
            'usage_date' => $date,
            'reserved_usd' => 0,
            'spent_usd' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ProspectUsageDay::query()->where('usage_date', $date)->lockForUpdate()->firstOrFail();
    }

    public static function exceeds(float $amount): bool
    {
        // Count public and internal reservations together. Keep uncertain costs
        // reserved and conservatively include any overlapping AI ledger entries.
        // AI reservations also flow through BudgetGuard, so exclude those
        // prospect-ledger categories here. Counting them again would double
        // count the same AI operation against the shared development ceiling.
        $audits = DB::table('prospect_budget_reservations')
            ->where('usage_date', today()->toDateString())
            ->where('category', 'not like', 'ai')
            ->where('category', 'not like', 'internal\_ai')
            ->selectRaw('SUM(CASE WHEN status = ? THEN COALESCE(actual_usd, reserved_usd) ELSE reserved_usd END) as committed', ['settled'])
            ->value('committed');

        return self::overLimit((float) $audits, app(BudgetGuard::class)->committedToday(), $amount);
    }

    public static function overLimit(float $audits, float $ai, float $amount): bool
    {
        $total = $audits + $ai + $amount;

        return ! is_finite($total) || min($audits, $ai, $amount) < 0
            || round($total, 6) > self::DAILY_USD;
    }
}
