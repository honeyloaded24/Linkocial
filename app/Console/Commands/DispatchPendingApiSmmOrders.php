<?php

namespace App\Console\Commands;

use App\Jobs\ProcessSmmOrder;
use App\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class DispatchPendingApiSmmOrders extends Command
{
    protected $signature = 'smm:dispatch-pending-api-orders {--limit=100 : Maximum orders to dispatch per run}';

    protected $description = 'Recover API SMM orders whose processing job was not successfully dispatched';

    public function handle(): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        $retryBefore = now()->subMinutes(5);

        $orders = Order::with('service')
            ->whereNotNull('api_idempotency_key')
            ->where('status', 'pending')
            ->where('is_refunded', false)
            ->where(function ($query) use ($retryBefore) {
                $query->whereNull('api_dispatch_attempted_at')
                    ->orWhere('api_dispatch_attempted_at', '<=', $retryBefore);
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $dispatched = 0;
        foreach ($orders as $order) {
            if (!$order->service) {
                Log::warning('API SMM dispatch recovery skipped an order with no service.', [
                    'order_id' => $order->id,
                ]);
                continue;
            }

            try {
                ProcessSmmOrder::dispatch($order, $order->service);

                // Set only after the queue accepts the job. If dispatch throws,
                // the order remains eligible for the next recovery run.
                $order->forceFill(['api_dispatch_attempted_at' => now()])->save();
                $dispatched++;
            } catch (Throwable $exception) {
                Log::error('API SMM order dispatch recovery failed.', [
                    'order_id' => $order->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $this->info("Dispatched {$dispatched} pending API SMM order(s).");

        return self::SUCCESS;
    }
}
