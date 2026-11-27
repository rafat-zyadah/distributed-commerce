<?php

namespace App\Modules\Orders\Listeners;

use App\Mail\OrderConfirmationMail;
use App\Modules\Orders\Events\OrderPlaced;
use App\Modules\Orders\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Sends the order confirmation email once, even with three workers on the same queue.
 *
 * RabbitMQ gives each message to one worker. The same message can still arrive twice:
 * a worker stopped or killed (--timeout) after sending but before acknowledging,
 * a retry after a failure, or the event published twice. Two guards (Requirement 5):
 *
 * 1. A lock in Redis per order: only one worker at a time handles a given order.
 *    A worker that finds the lock taken puts the message back and checks again later.
 * 2. A row in order_confirmations (unique order_id), written after the email is sent:
 *    a worker that finds the row knows the email went out, and does not send it again.
 *
 * What remains: a worker that stops between sending and writing the row. The email
 * cannot be sent and recorded in one step, so that short window can still repeat it.
 */
class SendOrderConfirmationEmail implements ShouldQueue
{
    use InteractsWithQueue;

    public int $tries = 5;

    public array $backoff = [10, 12, 14, 16];

    /** Longer than the worker --timeout (45 s), so a slow send keeps the lock. */
    private const LOCK_SECONDS = 60;

    /** When another worker holds the lock, try again after this delay. */
    private const RETRY_SECONDS = 30;

    /**
     * rabbitmq in every container (QUEUE_CONNECTION in docker-compose.yml), sync in tests.
     * With a fixed 'rabbitmq', a test run inside a container put its jobs on the real queue,
     * where a worker would look up the test order id in the main database.
     */
    public function viaConnection(): string
    {
        return (string) config('queue.default');
    }

    public function viaQueue(): string
    {
        return 'emails';
    }

    public function handle(OrderPlaced $event): void
    {
        //throw new \RuntimeException('Testing RabbitMQ retry and DLQ');

        $orderId = $event->orderId;
        $worker = (string) config('app.instance');

        $lock = Cache::lock("order-confirmation:{$orderId}", self::LOCK_SECONDS);

        if (! $lock->get()) {
            Log::info("Order #{$orderId}: confirmation is being sent by another worker; {$worker} will check again later.");
            $this->release(self::RETRY_SECONDS);

            return;
        }

        try {
            $sentBy = DB::table('order_confirmations')->where('order_id', $orderId)->value('sent_by');

            if ($sentBy !== null) {
                Log::info("Order #{$orderId}: confirmation already sent by {$sentBy}; duplicate ignored by {$worker}.");

                return;
            }

            // items.product: the email lists product names. Without it each line runs its own query
            // and, outside production, preventLazyLoading throws for orders with two or more lines.
            $order = Order::with(['user', 'items.product'])->findOrFail($orderId);

            Mail::to($order->user->email)->send(new OrderConfirmationMail($order));

            DB::table('order_confirmations')->insert([
                'order_id' => $orderId,
                'sent_by' => $worker,
                'sent_at' => now(),
            ]);

            Log::info("Order #{$orderId}: confirmation sent by {$worker}.");
        } finally {
            $lock->release();
        }
    }
}
