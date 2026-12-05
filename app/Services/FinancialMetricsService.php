<?php

namespace App\Services;

use App\Models\Order;
use App\Models\VirtualNumberOrder;
use App\Models\VtuOrder;
use App\Models\LogOrder;
use App\Models\Payment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Cache;

/**
 * Class FinancialMetricsService
 *
 * Authoritative financial calculation service for Linkocial.com.
 * Centralizes the auditing and calculation of:
 *  1. Customer Total Spent
 *  2. Customer Total Deposits
 *  3. Admin Management Financial Performance
 *  4. Admin Management Total Profit & Growth Trends
 */
class FinancialMetricsService
{
    protected CurrencyConversionService $currencyService;

    public function __construct(CurrencyConversionService $currencyService)
    {
        $this->currencyService = $currencyService;
    }

    /**
     * Get the authoritative USD to NGN exchange rate for provider cost conversions.
     */
    public function getExchangeRate(): float
    {
        return $this->currencyService->getUsdToNgnRate();
    }

    /**
     * Calculate authoritative Total Spent (in NGN) for a specific user across all product categories.
     *
     * Only completed and delivered portions of customer-funded orders are included.
     * Excludes pending, processing, canceled, failed, and refunded transactions.
     *
     * @param int|string $userId
     * @return float
     */
    public function getUserTotalSpent($userId): float
    {
        $userId = (int) $userId;

        $smmSpent = $this->getSmmSpent($userId);
        $vnSpent = $this->getVirtualNumberSpent($userId);
        $vtuSpent = $this->getVtuSpent($userId);
        $logSpent = $this->getLogSpent($userId);
        $aiToolsSpent = $this->getAiToolsSpent($userId);
        // AI Marketplace spent removed
        $aiSpent = 0.0;

        return round($smmSpent + $vnSpent + $vtuSpent + $logSpent + $aiToolsSpent + $aiSpent, 2);
    }

    /**
     * Calculate Total Spent (in NGN) for a user within a specific date range (e.g. weekly growth tracking).
     *
     * @param int|string $userId
     * @param Carbon|null $startDate
     * @param Carbon|null $endDate
     * @return float
     */
    public function getUserSpentPeriod($userId, ?Carbon $startDate = null, ?Carbon $endDate = null): float
    {
        $userId = (int) $userId;

        $smmSpent = $this->getSmmSpent($userId, $startDate, $endDate);
        $vnSpent = $this->getVirtualNumberSpent($userId, $startDate, $endDate);
        $vtuSpent = $this->getVtuSpent($userId, $startDate, $endDate);
        $logSpent = $this->getLogSpent($userId, $startDate, $endDate);
        $aiToolsSpent = $this->getAiToolsSpent($userId, $startDate, $endDate);
        $aiSpent = $this->getAiSpent($userId, $startDate, $endDate);

        return round($smmSpent + $vnSpent + $vtuSpent + $logSpent + $aiToolsSpent + $aiSpent, 2);
    }

    /**
     * Calculate authoritative Total Deposits (in NGN) for a specific user.
     *
     * Counts qualifying successful external deposits and admin adjustments.
     * Excludes pending and failed payments.
     *
     * @param int|string $userId
     * @return float
     */
    public function getUserTotalDeposits($userId): float
    {
        $userId = (int) $userId;

        $total = Payment::where('user_id', $userId)
            ->where('status', 'success')
            ->sum('amount');

        return round((float) $total, 2);
    }

    /**
     * Calculate Admin Financial Performance summary metrics across the platform.
     *
     * All metrics denominated in Nigerian Naira (NGN).
     * Converts foreign provider wholesale costs (USD) using the authoritative exchange rate.
     *
     * @return array
     */
    public function getAdminFinancialPerformance(): array
    {
        $fxRate = $this->getExchangeRate();

        // 1. Lifetime Successful Deposits
        $totalDeposited = round((float) Payment::where('status', 'success')->sum('amount'), 2);

        // 2. SMM Spent & Provider Cost in NGN
        $smmMetrics = $this->getSmmPlatformMetrics();
        $smmSpent = $smmMetrics['spent'];
        $smmCostNgn = $smmMetrics['cost'];

        // 3. Virtual Numbers Spent & Provider Cost in NGN
        $vnMetrics = $this->getVirtualNumberPlatformMetrics();
        $vnSpent = $vnMetrics['spent'];
        $vnCostNgn = $vnMetrics['cost'];

        // 4. VTU Spent & Provider Cost
        // Provider cost is recorded separately from the customer charge. Never
        // substitute zero for missing costs when presenting platform profit.
        $completedVtuOrders = VtuOrder::where('status', 'completed');
        $vtuSpent = round((float) (clone $completedVtuOrders)->sum('cost'), 2);
        $vtuCostNgn = 0.0;
        $vtuReconciledSpent = 0.0;
        $vtuMissingCostCount = 0;
        $vtuMissingDataCostCount = 0;
        $vtuMissingOtherCostCount = 0;
        if (Schema::hasColumn('vtu_orders', 'provider_cost')) {
            $vtuReconciledOrders = (clone $completedVtuOrders)->where('provider_cost', '>', 0);
            $vtuCostNgn = round((float) (clone $vtuReconciledOrders)->sum('provider_cost'), 2);
            $vtuReconciledSpent = round((float) (clone $vtuReconciledOrders)->sum('cost'), 2);

            $missingVtuCosts = (clone $completedVtuOrders)->where(function ($query) {
                $query->whereNull('provider_cost')->orWhere('provider_cost', '<=', 0);
            });
            $vtuMissingCostCount = (clone $missingVtuCosts)->count();
            $vtuMissingDataCostCount = (clone $missingVtuCosts)->where('service_type', 'data')->count();
            $vtuMissingOtherCostCount = (clone $missingVtuCosts)->where(function ($query) {
                $query->whereNull('service_type')->orWhere('service_type', '!=', 'data');
            })->count();
        } else {
            $vtuMissingCostCount = (clone $completedVtuOrders)->count();
            $vtuMissingDataCostCount = (clone $completedVtuOrders)->where('service_type', 'data')->count();
            $vtuMissingOtherCostCount = $vtuMissingCostCount - $vtuMissingDataCostCount;
        }

        // 5. Logs Marketplace Spent & Provider Cost
        $logSpent = 0.0;
        $logCostNgn = 0.0;
        if (\Illuminate\Support\Facades\Schema::hasTable('log_orders')) {
            $logSpent = round((float) \App\Models\LogOrder::where('status', 'completed')->sum('total_cost'), 2);
            if (\Illuminate\Support\Facades\Schema::hasTable('log_products')) {
                $logCostNgn = round((float) (\App\Models\LogOrder::where('log_orders.status', 'completed')
                    ->join('log_products', 'log_orders.log_product_id', '=', 'log_products.id')
                    ->sum(DB::raw('log_orders.quantity * coalesce(log_products.base_api_price, 0)')) ?? 0.0), 2);
            }
        }

        // 5b. AI TOOLS Spent & Provider Cost
        $aiToolsSpent = 0.0;
        $aiToolsCostNgn = 0.0;
        if (\Illuminate\Support\Facades\Schema::hasTable('ai_tool_orders')) {
            $aiToolsSpent = round((float) \App\Models\AiToolOrder::where('status', 'completed')->sum('total_paid_ngn'), 2);
            $aiToolsCostNgn = round((float) \App\Models\AiToolOrder::where('status', 'completed')->sum('provider_cost_ngn'), 2);
        }

        // 6. AI Marketplace Spent & Provider Cost (in NGN)
        $aiSpent = 0.0;
        $aiCostNgn = 0.0;
        try {
            if (class_exists(\App\Models\AiOrder::class) && \Illuminate\Support\Facades\Schema::hasTable('ai_orders')) {
                $aiSpent = round((float) \App\Models\AiOrder::where('status', 'fulfilled')->sum('total_price'), 2);
                $aiCostNgn = round((float) \App\Models\AiOrder::where('status', 'fulfilled')->sum('provider_cost'), 2);
            }
        } catch (\Throwable $e) {
            $aiSpent = 0.0;
            $aiCostNgn = 0.0;
        }

        // Aggregations
        $totalSpent = round($smmSpent + $vnSpent + $vtuSpent + $logSpent + $aiToolsSpent + $aiSpent, 2);
        $totalCost = round($smmCostNgn + $vnCostNgn + $vtuCostNgn + $logCostNgn + $aiToolsCostNgn + $aiCostNgn, 2);
        // Use only VTU revenue from orders with a recorded positive provider cost.
        // This provides a transparent partial estimate without treating unknown costs as zero.
        $profitIsPartial = $vtuMissingCostCount > 0;
        $profitEligibleSpent = round($totalSpent - $vtuSpent + $vtuReconciledSpent, 2);
        $profitAvailable = true;
        $totalProfit = round($profitEligibleSpent - $totalCost, 2);

        return [
            'totalDeposited' => $totalDeposited,
            'smmSpent'       => $smmSpent,
            'smmCost'        => $smmCostNgn,
            'vnSpent'        => $vnSpent,
            'vnCost'         => $vnCostNgn,
            'vtuSpent'       => $vtuSpent,
            'vtuCost'        => $vtuCostNgn,
            'vtuMissingCostCount' => $vtuMissingCostCount,
            'vtuMissingDataCostCount' => $vtuMissingDataCostCount,
            'vtuMissingOtherCostCount' => $vtuMissingOtherCostCount,
            'profitAvailable' => $profitAvailable,
            'profitIsPartial' => $profitIsPartial,
            'logSpent'       => $logSpent,
            'logCost'        => $logCostNgn,
            'aiToolsSpent'   => $aiToolsSpent,
            'aiToolsCost'    => $aiToolsCostNgn,
            'aiSpent'        => $aiSpent,
            'aiCost'         => $aiCostNgn,
            'totalSpent'     => $totalSpent,
            'totalCost'      => $totalCost,
            'totalProfit'    => $totalProfit,
            'exchangeRate'   => $fxRate,
        ];
    }

    /**
     * Compute 30-day Chart Data for Admin Dashboard.
     *
     * Accurately converts provider costs into NGN for daily profit trends.
     * Excludes pending/unfulfilled orders from profit recognition.
     *
     * @return array
     */
    public function getAdmin30DayChartData(): array
    {
        return Cache::remember('admin_dashboard_chart_v4', 300, function () {
            $startDate = now()->subDays(29)->startOfDay();
            $fxRate = $this->getExchangeRate();

            // SMM daily orders and profit in NGN (completed & partial non-refunded orders only)
            $smmStats = Order::where('created_at', '>=', $startDate)
                ->whereIn('status', ['completed', 'partial'])
                ->where('is_refunded', false)
                ->selectRaw("
                    DATE(created_at) as date, 
                    count(*) as count, 
                    sum(
                        CASE 
                            WHEN status = 'completed' THEN (
                                (CASE WHEN charge <= 100 THEN (charge * {$fxRate}) ELSE charge END) - 
                                (CASE 
                                    WHEN provider_cost IS NULL OR provider_cost <= 0 THEN 0
                                    WHEN charge <= 100 THEN (provider_cost * {$fxRate})
                                    WHEN (provider_cost * {$fxRate}) <= charge THEN (provider_cost * {$fxRate})
                                    WHEN provider_cost <= charge THEN provider_cost
                                    ELSE charge
                                END)
                            )
                            WHEN status = 'partial' AND remains IS NOT NULL AND remains > 0 AND quantity > 0 AND remains < quantity 
                            THEN (
                                (
                                    (CASE WHEN charge <= 100 THEN (charge * {$fxRate}) ELSE charge END) - 
                                    (CASE 
                                        WHEN provider_cost IS NULL OR provider_cost <= 0 THEN 0
                                        WHEN charge <= 100 THEN (provider_cost * {$fxRate})
                                        WHEN (provider_cost * {$fxRate}) <= charge THEN (provider_cost * {$fxRate})
                                        WHEN provider_cost <= charge THEN provider_cost
                                        ELSE charge
                                    END)
                                ) * 1.0 * (quantity - remains) / quantity
                            )
                            ELSE (
                                (CASE WHEN charge <= 100 THEN (charge * {$fxRate}) ELSE charge END) - 
                                (CASE 
                                    WHEN provider_cost IS NULL OR provider_cost <= 0 THEN 0
                                    WHEN charge <= 100 THEN (provider_cost * {$fxRate})
                                    WHEN (provider_cost * {$fxRate}) <= charge THEN (provider_cost * {$fxRate})
                                    WHEN provider_cost <= charge THEN provider_cost
                                    ELSE charge
                                END)
                            )
                        END
                    ) as profit
                ")
                ->groupBy('date')
                ->get()
                ->keyBy('date');

            // Virtual Numbers daily orders and profit in NGN (fulfilled received/finished only)
            $vnStats = VirtualNumberOrder::where('created_at', '>=', $startDate)
                ->whereIn('status', ['received', 'finished'])
                ->selectRaw("
                    DATE(created_at) as date, 
                    count(*) as count, 
                    sum(
                        (CASE WHEN cost <= 100 THEN (cost * {$fxRate}) ELSE cost END) - 
                        (CASE 
                            WHEN provider_cost IS NULL OR provider_cost <= 0 THEN 0
                            WHEN cost <= 100 THEN (provider_cost * {$fxRate})
                            WHEN (provider_cost * {$fxRate}) <= cost THEN (provider_cost * {$fxRate})
                            WHEN provider_cost <= cost THEN provider_cost
                            ELSE cost
                        END)
                    ) as profit
                ")
                ->groupBy('date')
                ->get()
                ->keyBy('date');

            // VTU orders counts (completed only)
            $vtuCounts = VtuOrder::where('created_at', '>=', $startDate)
                ->where('status', 'completed')
                ->selectRaw("DATE(created_at) as date, count(*) as count")
                ->groupBy('date')
                ->pluck('count', 'date');

            // Log orders counts (completed only)
            $logCounts = collect();
            if (\Illuminate\Support\Facades\Schema::hasTable('log_orders')) {
                $logCounts = LogOrder::where('created_at', '>=', $startDate)
                    ->where('status', 'completed')
                    ->selectRaw("DATE(created_at) as date, count(*) as count")
                    ->groupBy('date')
                    ->pluck('count', 'date');
            }

            // AI Tools daily orders and profit in NGN (completed only)
            $aiToolsStats = collect();
            if (\Illuminate\Support\Facades\Schema::hasTable('ai_tool_orders')) {
                $aiToolsStats = \App\Models\AiToolOrder::where('created_at', '>=', $startDate)
                    ->where('status', 'completed')
                    ->selectRaw("
                        DATE(created_at) as date,
                        count(*) as count,
                        sum(profit_ngn) as profit
                    ")
                    ->groupBy('date')
                    ->get()
                    ->keyBy('date');
            }

            // AI Marketplace daily orders and profit in NGN (fulfilled & processing only)
            $aiStats = collect();
            try {
                if (class_exists(\App\Models\AiOrder::class) && \Illuminate\Support\Facades\Schema::hasTable('ai_orders')) {
                    $aiStats = \App\Models\AiOrder::where('created_at', '>=', $startDate)
                        ->whereIn('status', ['fulfilled', 'processing'])
                        ->selectRaw("
                            DATE(created_at) as date,
                            count(*) as count,
                            sum(GREATEST(0, COALESCE(total_price, 0) - COALESCE(provider_cost, 0))) as profit
                        ")
                        ->groupBy('date')
                        ->get()
                        ->keyBy('date');
                }
            } catch (\Throwable $e) {
                $aiStats = collect();
            }

            // User registrations
            $userCounts = User::where('created_at', '>=', $startDate)
                ->selectRaw("DATE(created_at) as date, count(*) as count")
                ->groupBy('date')
                ->pluck('count', 'date');

            $days = [];
            $orderData = [];
            $profitData = [];
            $userData = [];

            for ($i = 29; $i >= 0; $i--) {
                $targetDate = now()->subDays($i);
                $dateKey = $targetDate->format('Y-m-d');
                $days[] = $targetDate->format('M d');

                $smmCount = (int) ($smmStats[$dateKey]->count ?? 0);
                $smmProfit = (float) ($smmStats[$dateKey]->profit ?? 0);
                $vnCount = (int) ($vnStats[$dateKey]->count ?? 0);
                $vnProfit = (float) ($vnStats[$dateKey]->profit ?? 0);
                $vtuCount = (int) ($vtuCounts[$dateKey] ?? 0);
                $logCount = (int) ($logCounts[$dateKey] ?? 0);
                $aiToolsCount = (int) ($aiToolsStats[$dateKey]->count ?? 0);
                $aiToolsProfit = (float) ($aiToolsStats[$dateKey]->profit ?? 0);
                $aiCount = (int) ($aiStats[$dateKey]->count ?? 0);
                $aiProfit = (float) ($aiStats[$dateKey]->profit ?? 0);

                $orderData[] = $smmCount + $vnCount + $vtuCount + $logCount + $aiToolsCount + $aiCount;
                $profitData[] = max(0.0, round($smmProfit + $vnProfit + $aiToolsProfit + $aiProfit, 2));
                $userData[] = (int) ($userCounts[$dateKey] ?? 0);
            }

            return [
                'labels'  => $days,
                'orders'  => $orderData,
                'profits' => $profitData,
                'users'   => $userData,
            ];
        });
    }

    // =========================================================================
    // INTERNAL QUERY HELPERS
    // =========================================================================

    /**
     * Compute completed customer spent on SMM orders.
     * Correctly handles completed orders and fulfilled portions of partial orders.
     */
    protected function getSmmSpent(?int $userId = null, ?Carbon $startDate = null, ?Carbon $endDate = null): float
    {
        $query = Order::query();

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        if ($startDate !== null && $endDate !== null) {
            $query->whereBetween('created_at', [$startDate, $endDate]);
        } elseif ($startDate !== null) {
            $query->where('created_at', '>=', $startDate);
        }

        $fxRate = $this->getExchangeRate();

        // Single SQL expression handles completed orders and partial delivered portions
        $result = $query->selectRaw("
            COALESCE(SUM(
                CASE 
                    WHEN status = 'completed' AND is_refunded = 0 THEN 
                        CASE WHEN charge <= 100 THEN (charge * {$fxRate}) ELSE charge END
                    WHEN status = 'partial' THEN 
                        CASE 
                            WHEN remains IS NOT NULL AND remains > 0 AND quantity > 0 AND remains < quantity 
                            THEN ((CASE WHEN charge <= 100 THEN (charge * {$fxRate}) ELSE charge END) * 1.0 * (quantity - remains) / quantity)
                            WHEN is_refunded = 0 THEN 
                                CASE WHEN charge <= 100 THEN (charge * {$fxRate}) ELSE charge END
                            ELSE 0 
                        END
                    ELSE 0 
                END
            ), 0) as eligible_spent
        ")->value('eligible_spent');

        return round((float) $result, 2);
    }

    /**
     * Compute platform-wide SMM spent (in NGN) and provider cost (in NGN).
     */
    protected function getSmmPlatformMetrics(): array
    {
        $fxRate = $this->getExchangeRate();

        $result = Order::selectRaw("
            COALESCE(SUM(
                CASE 
                    WHEN status = 'completed' AND is_refunded = 0 THEN 
                        CASE WHEN charge <= 100 THEN (charge * {$fxRate}) ELSE charge END
                    WHEN status = 'partial' THEN 
                        CASE 
                            WHEN remains IS NOT NULL AND remains > 0 AND quantity > 0 AND remains < quantity 
                            THEN ((CASE WHEN charge <= 100 THEN (charge * {$fxRate}) ELSE charge END) * 1.0 * (quantity - remains) / quantity)
                            WHEN is_refunded = 0 THEN 
                                CASE WHEN charge <= 100 THEN (charge * {$fxRate}) ELSE charge END
                            ELSE 0 
                        END
                    ELSE 0 
                END
            ), 0) as eligible_spent,
            COALESCE(SUM(
                CASE 
                    WHEN status = 'completed' AND is_refunded = 0 AND provider_cost IS NOT NULL AND provider_cost > 0 THEN 
                        CASE 
                            WHEN charge <= 100 THEN (provider_cost * {$fxRate})
                            WHEN (provider_cost * {$fxRate}) <= charge THEN (provider_cost * {$fxRate})
                            WHEN provider_cost <= charge THEN provider_cost
                            ELSE charge
                        END
                    WHEN status = 'partial' AND provider_cost IS NOT NULL AND provider_cost > 0 THEN 
                        CASE 
                            WHEN remains IS NOT NULL AND remains > 0 AND quantity > 0 AND remains < quantity 
                            THEN (
                                (CASE 
                                    WHEN charge <= 100 THEN (provider_cost * {$fxRate})
                                    WHEN (provider_cost * {$fxRate}) <= charge THEN (provider_cost * {$fxRate})
                                    WHEN provider_cost <= charge THEN provider_cost
                                    ELSE charge
                                END) * 1.0 * (quantity - remains) / quantity
                            )
                            WHEN is_refunded = 0 THEN 
                                CASE 
                                    WHEN charge <= 100 THEN (provider_cost * {$fxRate})
                                    WHEN (provider_cost * {$fxRate}) <= charge THEN (provider_cost * {$fxRate})
                                    WHEN provider_cost <= charge THEN provider_cost
                                    ELSE charge
                                END
                            ELSE 0 
                        END
                    ELSE 0 
                END
            ), 0) as eligible_cost_ngn
        ")->first();

        $spent = round((float) ($result->eligible_spent ?? 0.0), 2);
        $cost = round((float) ($result->eligible_cost_ngn ?? 0.0), 2);

        if ($cost > $spent) {
            $cost = $spent;
        }

        return [
            'spent'    => $spent,
            'cost'     => $cost,
            'cost_usd' => $fxRate > 0 ? round($cost / $fxRate, 4) : 0.0,
        ];
    }

    /**
     * Compute Virtual Number customer spent in NGN.
     */
    protected function getVirtualNumberSpent(?int $userId = null, ?Carbon $startDate = null, ?Carbon $endDate = null): float
    {
        $query = VirtualNumberOrder::whereIn('status', ['received', 'finished']);

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        if ($startDate !== null && $endDate !== null) {
            $query->whereBetween('created_at', [$startDate, $endDate]);
        } elseif ($startDate !== null) {
            $query->where('created_at', '>=', $startDate);
        }

        $fxRate = $this->getExchangeRate();

        $result = $query->selectRaw("
            COALESCE(SUM(
                CASE 
                    WHEN cost <= 100 THEN (cost * {$fxRate})
                    ELSE cost
                END
            ), 0) as eligible_spent
        ")->value('eligible_spent');

        return round((float) $result, 2);
    }

    /**
     * Compute platform-wide Virtual Number customer spent (in NGN) and provider cost (in NGN).
     */
    protected function getVirtualNumberPlatformMetrics(): array
    {
        $fxRate = $this->getExchangeRate();

        $result = VirtualNumberOrder::whereIn('status', ['received', 'finished'])
            ->selectRaw("
                COALESCE(SUM(
                    CASE 
                        WHEN cost <= 100 THEN (cost * {$fxRate})
                        ELSE cost
                    END
                ), 0) as eligible_spent,
                COALESCE(SUM(
                    CASE 
                        WHEN provider_cost IS NULL OR provider_cost <= 0 THEN 0
                        WHEN cost <= 100 THEN (provider_cost * {$fxRate})
                        WHEN (provider_cost * {$fxRate}) <= cost THEN (provider_cost * {$fxRate})
                        WHEN provider_cost <= cost THEN provider_cost
                        ELSE cost
                    END
                ), 0) as eligible_cost_ngn
            ")->first();

        $spent = round((float) ($result->eligible_spent ?? 0.0), 2);
        $cost = round((float) ($result->eligible_cost_ngn ?? 0.0), 2);

        if ($cost > $spent) {
            $cost = $spent;
        }

        return [
            'spent'    => $spent,
            'cost'     => $cost,
            'cost_usd' => $fxRate > 0 ? round($cost / $fxRate, 4) : 0.0,
        ];
    }

    /**
     * Compute VTU customer spent in NGN.
     */
    protected function getVtuSpent(?int $userId = null, ?Carbon $startDate = null, ?Carbon $endDate = null): float
    {
        $query = VtuOrder::where('status', 'completed');

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        if ($startDate !== null && $endDate !== null) {
            $query->whereBetween('created_at', [$startDate, $endDate]);
        } elseif ($startDate !== null) {
            $query->where('created_at', '>=', $startDate);
        }

        return round((float) $query->sum('cost'), 2);
    }

    /**
     * Compute Log Marketplace customer spent in NGN.
     */
    protected function getLogSpent(?int $userId = null, ?Carbon $startDate = null, ?Carbon $endDate = null): float
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('log_orders')) {
            return 0.0;
        }

        $query = LogOrder::where('status', 'completed');

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        if ($startDate !== null && $endDate !== null) {
            $query->whereBetween('created_at', [$startDate, $endDate]);
        } elseif ($startDate !== null) {
            $query->where('created_at', '>=', $startDate);
        }

        return round((float) $query->sum('total_cost'), 2);
    }

    /**
     * Compute AI TOOLS customer spent in NGN.
     */
    protected function getAiToolsSpent(?int $userId = null, ?Carbon $startDate = null, ?Carbon $endDate = null): float
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('ai_tool_orders')) {
            return 0.0;
        }

        $query = \App\Models\AiToolOrder::where('status', 'completed');

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        if ($startDate !== null && $endDate !== null) {
            $query->whereBetween('created_at', [$startDate, $endDate]);
        } elseif ($startDate !== null) {
            $query->where('created_at', '>=', $startDate);
        }

        return round((float) $query->sum('total_paid_ngn'), 2);
    }

    /**
     * Compute AI Marketplace customer spent in NGN.
     */
    protected function getAiSpent(?int $userId = null, ?Carbon $startDate = null, ?Carbon $endDate = null): float
    {
        try {
            if (!\Illuminate\Support\Facades\Schema::hasTable('ai_orders')) {
                return 0.0;
            }

            $query = \App\Models\AiOrder::whereIn('status', ['fulfilled', 'processing']);

            if ($userId !== null) {
                $query->where('user_id', $userId);
            }

            if ($startDate !== null && $endDate !== null) {
                $query->whereBetween('created_at', [$startDate, $endDate]);
            } elseif ($startDate !== null) {
                $query->where('created_at', '>=', $startDate);
            }

            return round((float) $query->sum('total_price'), 2);
        } catch (\Throwable $e) {
            return 0.0;
        }
    }

    // =========================================================================
    // PRODUCT-LEVEL FINANCIAL RECORD SUMMARIES
    // =========================================================================

    /**
     * Get SMM (Social Boosting) product metrics and status breakdown.
     */
    public function getSmmSummary(?Carbon $startDate = null, ?Carbon $endDate = null): array
    {
        $fxRate = $this->getExchangeRate();
        $baseQuery = Order::query();
        if ($startDate !== null && $endDate !== null) {
            $baseQuery->whereBetween('created_at', [$startDate, $endDate]);
        } elseif ($startDate !== null) {
            $baseQuery->where('created_at', '>=', $startDate);
        }

        $counts = [
            'total'       => (clone $baseQuery)->count(),
            'completed'   => (clone $baseQuery)->where('status', 'completed')->where('is_refunded', false)->count(),
            'pending'     => (clone $baseQuery)->where('status', 'pending')->count(),
            'processing'  => (clone $baseQuery)->whereIn('status', ['processing', 'in_progress'])->count(),
            'partial'     => (clone $baseQuery)->where('status', 'partial')->count(),
            'failed'      => (clone $baseQuery)->whereIn('status', ['failed', 'canceled'])->count(),
        ];

        // Charges are NGN. provider_cost is denominated in the linked
        // provider's currency; never infer currency from the amount.
        $costNgnExpression = "CASE
            WHEN providers.id IS NULL THEN NULL
            WHEN UPPER(COALESCE(NULLIF(providers.currency, ''), 'USD')) = 'USD' THEN orders.provider_cost * {$fxRate}
            WHEN UPPER(COALESCE(NULLIF(providers.currency, ''), 'USD')) = 'NGN' THEN orders.provider_cost
            ELSE NULL
        END";

        $financials = (clone $baseQuery)
            ->leftJoin('providers', 'orders.provider_id', '=', 'providers.id')
            ->selectRaw("
                COALESCE(SUM(
                    CASE
                        WHEN orders.status = 'completed' AND orders.is_refunded = 0 THEN orders.charge
                        WHEN orders.status = 'partial'
                            AND orders.remains IS NOT NULL AND orders.remains > 0
                            AND orders.quantity > 0 AND orders.remains < orders.quantity
                            THEN (orders.charge * 1.0 * (orders.quantity - orders.remains) / orders.quantity)
                        WHEN orders.status = 'partial' AND orders.is_refunded = 0 THEN orders.charge
                        ELSE 0
                    END
                ), 0) as eligible_revenue,
                COALESCE(SUM(
                    CASE
                        WHEN orders.status = 'completed' AND orders.is_refunded = 0
                            AND orders.provider_cost IS NOT NULL AND orders.provider_cost > 0
                            THEN ({$costNgnExpression})
                        WHEN orders.status = 'partial' AND orders.provider_cost IS NOT NULL AND orders.provider_cost > 0
                            AND orders.remains IS NOT NULL AND orders.remains > 0
                            AND orders.quantity > 0 AND orders.remains < orders.quantity
                            THEN (({$costNgnExpression}) * 1.0 * (orders.quantity - orders.remains) / orders.quantity)
                        WHEN orders.status = 'partial' AND orders.is_refunded = 0
                            AND orders.provider_cost IS NOT NULL AND orders.provider_cost > 0
                            THEN ({$costNgnExpression})
                        ELSE 0
                    END
                ), 0) as eligible_cost_ngn,
                SUM(CASE
                    WHEN orders.status IN ('completed', 'partial')
                        AND (orders.provider_cost IS NULL OR orders.provider_cost <= 0 OR providers.id IS NULL
                            OR UPPER(COALESCE(NULLIF(providers.currency, ''), 'USD')) NOT IN ('USD', 'NGN'))
                        THEN 1 ELSE 0
                END) as missing_cost_count
            ")
            ->first();

        $revenue = round((float) ($financials->eligible_revenue ?? 0.0), 2);
        $costNgn = round((float) ($financials->eligible_cost_ngn ?? 0.0), 2);
        $profit = round($revenue - $costNgn, 2);
        $missingCostCount = (int) ($financials->missing_cost_count ?? 0);

        return array_merge($counts, [
            'revenue'          => $revenue,
            'provider_cost'    => $costNgn,
            'profit'           => $profit,
            'exchange_rate'    => $fxRate,
            'missing_cost_count' => $missingCostCount,
            'cost_is_recorded' => $missingCostCount === 0,
        ]);
    }

    /**
     * Get Virtual Number product metrics and status breakdown.
     */
    public function getVirtualNumberSummary(?Carbon $startDate = null, ?Carbon $endDate = null): array
    {
        $fxRate = $this->getExchangeRate();
        $baseQuery = VirtualNumberOrder::query();
        if ($startDate !== null && $endDate !== null) {
            $baseQuery->whereBetween('created_at', [$startDate, $endDate]);
        } elseif ($startDate !== null) {
            $baseQuery->where('created_at', '>=', $startDate);
        }

        $counts = [
            'total'     => (clone $baseQuery)->count(),
            'completed' => (clone $baseQuery)->whereIn('status', ['received', 'finished'])->count(),
            'pending'   => (clone $baseQuery)->where('status', 'pending')->count(),
            'failed'    => (clone $baseQuery)->where('status', 'canceled')->count(),
        ];

        $financials = (clone $baseQuery)->whereIn('status', ['received', 'finished'])->selectRaw("
            COALESCE(SUM(
                CASE 
                    WHEN cost <= 100 THEN (cost * {$fxRate})
                    ELSE cost
                END
            ), 0) as eligible_revenue,
            COALESCE(SUM(
                CASE 
                    WHEN provider_cost IS NULL OR provider_cost <= 0 THEN 0
                    WHEN cost <= 100 THEN (provider_cost * {$fxRate})
                    WHEN (provider_cost * {$fxRate}) <= cost THEN (provider_cost * {$fxRate})
                    WHEN provider_cost <= cost THEN provider_cost
                    ELSE cost
                END
            ), 0) as eligible_cost_ngn
        ")->first();

        $revenue = round((float) ($financials->eligible_revenue ?? 0.0), 2);
        $costNgn = min($revenue, round((float) ($financials->eligible_cost_ngn ?? 0.0), 2));
        $profit = max(0.0, round($revenue - $costNgn, 2));

        return array_merge($counts, [
            'revenue'          => $revenue,
            'provider_cost'    => $costNgn,
            'profit'           => $profit,
            'exchange_rate'    => $fxRate,
            'cost_is_recorded' => true,
        ]);
    }

    /**
     * Get VTU product metrics and status breakdown.
     */
    public function getVtuSummary(?Carbon $startDate = null, ?Carbon $endDate = null): array
    {
        $baseQuery = VtuOrder::query();
        if ($startDate !== null && $endDate !== null) {
            $baseQuery->whereBetween('created_at', [$startDate, $endDate]);
        } elseif ($startDate !== null) {
            $baseQuery->where('created_at', '>=', $startDate);
        }

        $counts = [
            'total'     => (clone $baseQuery)->count(),
            'completed' => (clone $baseQuery)->where('status', 'completed')->count(),
            'pending'   => (clone $baseQuery)->whereIn('status', ['pending', 'processing'])->count(),
            'failed'    => (clone $baseQuery)->whereIn('status', ['failed', 'refunded'])->count(),
        ];

        $completed = (clone $baseQuery)->where('status', 'completed');
        $revenue = round((float) (clone $completed)->sum('cost'), 2);

        // Gongoz's supplied transaction-history endpoint exposes costs for Data only.
        $dataCompleted = (clone $completed)->where('service_type', 'data');
        $dataRevenue = round((float) (clone $dataCompleted)->sum('cost'), 2);
        $dataProviderCost = round((float) (clone $dataCompleted)->whereNotNull('provider_cost')->sum('provider_cost'), 2);
        $unreconciledData = (clone $dataCompleted)->whereNull('provider_cost')->count();
        $completedNonData = (clone $completed)->where(function ($query) {
            $query->whereNull('service_type')->orWhere('service_type', '!=', 'data');
        })->count();

        $dataProfit = $unreconciledData === 0
            ? round($dataRevenue - $dataProviderCost, 2)
            : null;

        // Total VTU profit is only authoritative when every completed service has a recorded cost.
        $unreconciled = $unreconciledData + $completedNonData;
        $profit = $unreconciled === 0 ? $dataProfit : null;

        return array_merge($counts, [
            'revenue'                => $revenue,
            'provider_cost'          => $dataProviderCost,
            'profit'                 => $profit,
            'data_revenue'           => $dataRevenue,
            'data_provider_cost'     => $dataProviderCost,
            'data_profit'            => $dataProfit,
            'unreconciled'           => $unreconciled,
            'unreconciled_data'      => $unreconciledData,
            'unreconciled_non_data'  => $completedNonData,
            'cost_is_recorded'       => $unreconciled === 0,
        ]);
    }

    /**
     * Get Logs Marketplace product metrics and status breakdown.
     */
    public function getLogSummary(?Carbon $startDate = null, ?Carbon $endDate = null): array
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('log_orders')) {
            return [
                'total'            => 0,
                'completed'        => 0,
                'pending'          => 0,
                'failed'           => 0,
                'revenue'          => 0.0,
                'provider_cost'    => 0.0,
                'profit'           => 0.0,
                'cost_is_recorded' => true,
            ];
        }

        $baseQuery = LogOrder::query();
        if ($startDate !== null && $endDate !== null) {
            $baseQuery->whereBetween('created_at', [$startDate, $endDate]);
        } elseif ($startDate !== null) {
            $baseQuery->where('created_at', '>=', $startDate);
        }

        $counts = [
            'total'     => (clone $baseQuery)->count(),
            'completed' => (clone $baseQuery)->where('status', 'completed')->count(),
            'pending'   => (clone $baseQuery)->where('status', 'pending')->count(),
            'failed'    => (clone $baseQuery)->whereIn('status', ['failed', 'refunded'])->count(),
        ];

        $revenue = round((float) (clone $baseQuery)->where('status', 'completed')->sum('total_cost'), 2);
        
        $costQuery = (clone $baseQuery)->where('log_orders.status', 'completed')
            ->join('log_products', 'log_orders.log_product_id', '=', 'log_products.id');
        $cost = round((float) ($costQuery->sum(DB::raw('log_orders.quantity * coalesce(log_products.base_api_price, 0)')) ?? 0.0), 2);
        $profit = round($revenue - $cost, 2);

        return array_merge($counts, [
            'revenue'          => $revenue,
            'provider_cost'    => $cost,
            'profit'           => $profit,
            'cost_is_recorded' => true,
        ]);
    }
}
