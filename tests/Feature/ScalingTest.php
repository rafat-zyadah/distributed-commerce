<?php

namespace Tests\Feature;

use App\Modules\Orders\Events\OrderPlaced;
use App\Modules\Orders\Listeners\SendOrderConfirmationEmail;
use App\Modules\Orders\Models\Order;
use App\Modules\Products\Models\Product;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Requirement 5: what must hold when the app runs as three instances behind nginx,
 * with three workers on the same queue. See SCALING.md.
 */
class ScalingTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_response_names_the_instance_that_served_it(): void
    {
        config(['app.instance' => 'app-2']);

        $this->getJson('/api/v1/products')->assertOk()->assertHeader('X-Served-By', 'app-2');

        // Errors too: the load test counts every response, not only the successful ones.
        $this->getJson('/api/v1/auth/me')->assertUnauthorized()->assertHeader('X-Served-By', 'app-2');
    }

    public function test_behind_the_load_balancer_the_login_limit_counts_each_client_ip(): void
    {
        User::factory()->create(['email' => 'victim@example.com']);
        $nginx = ['REMOTE_ADDR' => '172.18.0.5'];

        // An attacker sends five wrong passwords through nginx and is then blocked.
        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables($nginx)
                ->withHeader('X-Forwarded-For', '203.0.113.7')
                ->postJson('/api/v1/auth/login', ['email' => 'victim@example.com', 'password' => 'wrong'])
                ->assertUnauthorized();
        }

        $this->withServerVariables($nginx)
            ->withHeader('X-Forwarded-For', '203.0.113.7')
            ->postJson('/api/v1/auth/login', ['email' => 'victim@example.com', 'password' => 'wrong'])
            ->assertStatus(429);

        // The owner, through the same nginx but from another IP, can still log in.
        // Without trusted proxies both clients look like nginx (172.18.0.5) and share one limit.
        $this->withServerVariables($nginx)
            ->withHeader('X-Forwarded-For', '198.51.100.20')
            ->postJson('/api/v1/auth/login', ['email' => 'victim@example.com', 'password' => 'password'])
            ->assertOk();
    }

    public function test_a_message_delivered_three_times_sends_one_confirmation_email(): void
    {
        $order = $this->orderWithTwoLines();
        config(['app.instance' => 'worker-2']);

        // The same RabbitMQ message, handled three times (redelivery after a stopped worker, a retry...).
        for ($i = 0; $i < 3; $i++) {
            app(SendOrderConfirmationEmail::class)->handle(new OrderPlaced($order->id));
        }

        $this->assertCount(1, $this->sentEmails());
        $this->assertDatabaseCount('order_confirmations', 1);
        $this->assertDatabaseHas('order_confirmations', ['order_id' => $order->id, 'sent_by' => 'worker-2']);
    }

    public function test_a_worker_does_not_send_while_another_worker_holds_the_order(): void
    {
        $order = $this->orderWithTwoLines();

        // Another worker is sending this order's email right now.
        $lock = Cache::lock("order-confirmation:{$order->id}", 60);
        $this->assertTrue($lock->get());

        app(SendOrderConfirmationEmail::class)->handle(new OrderPlaced($order->id));

        $this->assertCount(0, $this->sentEmails());
        $this->assertDatabaseCount('order_confirmations', 0);

        // Once the other worker is done, a later attempt sends it.
        $lock->release();
        app(SendOrderConfirmationEmail::class)->handle(new OrderPlaced($order->id));

        $this->assertCount(1, $this->sentEmails());
    }

    /** Two lines, so the email template reads the product of more than one line. */
    private function orderWithTwoLines(): Order
    {
        $customer = User::factory()->create();
        $products = Product::factory()->count(2)->create(['price' => 10]);

        $order = Order::create([
            'user_id' => $customer->id,
            'status' => Order::STATUS_PENDING,
            'total' => 20,
        ]);

        foreach ($products as $product) {
            $order->items()->create([
                'product_id' => $product->id,
                'quantity' => 1,
                'unit_price' => $product->price,
            ]);
        }

        return $order;
    }

    /** Emails rendered and "sent" by the array mailer (phpunit.xml: MAIL_MAILER=array). */
    private function sentEmails(): \Illuminate\Support\Collection
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages();
    }
}
