<?php

namespace App\Console\Commands;

use App\Modules\Orders\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Counts the SQL queries of the order list (GET /api/v1/orders) for several page sizes,
 * once without and once with eager loading of the items.
 *
 * Expected: without eager loading the count is 2 + N (the page COUNT, the page itself,
 * and one items query per order). With eager loading it is always 3.
 *
 * Run: php artisan perf:nplusone            (or: --customer=ID)
 */
class PerfNPlusOne extends Command
{
    protected $signature = 'perf:nplusone {--customer= : User id to list (defaults to the user with the most orders)}';

    protected $description = 'Count the queries of the order list with and without eager loading (N+1 check)';

    public function handle(): int
    {
        $customerId = (int) ($this->option('customer') ?: $this->busiestCustomer());
        $total = $customerId ? Order::where('user_id', $customerId)->count() : 0;

        if ($total === 0) {
            $this->error('No orders found for this customer. Run perf:seed first, or pass --customer=ID.');

            return self::FAILURE;
        }

        $sizes = array_values(array_filter([5, 10, 20, 40], fn (int $size) => $size <= $total)) ?: [$total];

        $this->info("Customer {$customerId} has {$total} orders.");

        $rows = [];
        foreach ($sizes as $size) {
            $without = $this->measure($customerId, $size, eager: false);
            $with = $this->measure($customerId, $size, eager: true);

            $rows[] = [
                $size,
                $without['queries'],
                $with['queries'],
                number_format($without['ms'], 2),
                number_format($with['ms'], 2),
            ];
        }

        $this->table(
            ['Page size (N)', 'Queries without eager loading', 'Queries with eager loading', 'ms without', 'ms with'],
            $rows
        );

        return self::SUCCESS;
    }

    /**
     * Runs the list query once. Returns the number of SQL statements it sent and the time it took.
     *
     * @return array{queries: int, ms: float}
     */
    private function measure(int $customerId, int $size, bool $eager): array
    {
        // Lazy loading is allowed in the "without" run and blocked in the "with" run.
        Model::preventLazyLoading($eager);

        try {
            $query = Order::query()->where('user_id', $customerId)->latest('id');

            if ($eager) {
                $query->with('items');
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            $start = hrtime(true);

            $page = $query->paginate($size);

            foreach ($page as $order) {
                $order->items->count(); // without eager loading, this runs one query per order
            }

            $ms = (hrtime(true) - $start) / 1_000_000;
            $queries = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            Model::preventLazyLoading(! app()->isProduction()); // back to the AppServiceProvider setting
        }

        return ['queries' => $queries, 'ms' => $ms];
    }

    /** The customer with the most orders, so that every page size can be tried. */
    private function busiestCustomer(): ?int
    {
        $id = Order::query()
            ->select('user_id')
            ->groupBy('user_id')
            ->orderByRaw('COUNT(*) DESC')
            ->value('user_id');

        return $id ? (int) $id : null;
    }
}