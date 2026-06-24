<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Product;
use App\Models\Cart;
use App\Models\CartItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Jobs\SendInvoiceJob;
use App\Jobs\SendNotificationJob;
use Illuminate\Support\Facades\Queue;
use App\Models\Order;
use Illuminate\Support\Facades\Cache;
class CheckoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_successful_checkout_with_enough_balance_and_stock()
    {
        $user = User::factory()->create([
            'balance' => 1000,
        ]);

        $product = Product::factory()->create([
            'quantity' => 10,
            'price' => 50,
        ]);

        $cart = Cart::create([
            'user_id' => $user->id,
        ]);

        CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'quantity' => 2,
        ]);

        $this->be($user); // تسجيل دخول المستخدم

        $response = $this->post('/api/checkout');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'message',
            'order_id',
        ]);
    }

    public function test_checkout_fails_when_balance_is_not_enough()
    {
        $user = User::factory()->create([
            'balance' => 10,
        ]);

        $product = Product::factory()->create([
            'quantity' => 10,
            'price' => 50,
        ]);

        $cart = Cart::create([
            'user_id' => $user->id,
        ]);

        CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'quantity' => 2,
        ]);

        $this->be($user);

        $response = $this->post('/api/checkout');

        $response->assertStatus(400);
        $response->assertJson([
            'message' => 'رصيدك غير كافٍ لإتمام عملية الدفع',
        ]);
    }
    public function test_concurrent_stock_update_is_safe()
    {
        $product = \App\Models\Product::factory()->create([
            'quantity' => 5,
            'price' => 10,
        ]);

        $responses = [];

        for ($i = 0; $i < 2; $i++) {
            $responses[] = $this->post('/api/checkout-concurrent', [
                'product_id' => $product->id,
                'quantity'   => 5,
            ]);
        }

        $successCount = 0;
        $failCount    = 0;

        foreach ($responses as $res) {
            if ($res->status() === 200) $successCount++;
            if ($res->status() === 400) $failCount++;
        }

        $this->assertEquals(1, $successCount);
        $this->assertEquals(1, $failCount);
    }



    /**
     * الطلب الثاني والسابع: فحص قدرة النظام على تحديد العمليات المتوازية وحماية الموارد
     */
    public function test_system_limits_parallel_operations()
    {
        // محاكاة حجز القفل الموزع يدوياً في الـ Cache لمنع معالجة الـ Controller
        $lock = Cache::lock('limited_operation_lock', 10);
        $lock->get();

        // إرسال طلب أثناء حجز القفل؛ يجب أن يرفضه النظام فوراً بالطاقة الاستيعابية القصوى ويرد بـ 429
        $response = $this->post('/api/limited-operation');
        $response->assertStatus(429);

        // تعديل النص هنا ليطابق الرسالة الفعلية القادمة من الـ Controller
        $response->assertJson(['message' => 'Too many parallel operations']);

        // تحرير القفل وإعادة المحاولة
        $lock->release();

        $responseAfterRelease = $this->post('/api/limited-operation');
        // ينجح الطلب الآن بعد توفر المورد
        $responseAfterRelease->assertStatus(200);
    }
    public function test_async_jobs_are_dispatched()
    {
        Queue::fake();

        $response = $this->post('/api/checkout-async');

        $response->assertStatus(200);

        Queue::assertPushed(SendInvoiceJob::class);
        Queue::assertPushed(SendNotificationJob::class);
    }
    public function test_batch_processing_dispatches_jobs()
    {
        \Illuminate\Support\Facades\Queue::fake();

        \App\Models\Product::factory()->count(250)->create();

        $response = $this->post('/api/process-batch');

        $response->assertStatus(200);

        \Illuminate\Support\Facades\Queue::assertPushed(
            \App\Jobs\ProcessProductsBatchJob::class,
            3
        );
    }
    public function test_load_is_distributed_across_servers()
    {
        $servers = ['Server-A', 'Server-B', 'Server-C'];

        foreach ($servers as $server) {
            $response = $this->get('/api/simulate-load', [
                'X-Server-Name' => $server
            ]);

            $response->assertStatus(200);
            $this->assertEquals($server, $response->json('server'));
        }
    }
    public function test_checkout_rolls_back_when_payment_fails()
    {
        $user = User::factory()->create(['balance' => 0]);

        $product = Product::factory()->create([
            'quantity' => 5,
            'price' => 10
        ]);

        $cart = Cart::factory()->create(['user_id' => $user->id]);

        CartItem::factory()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'quantity' => 3
        ]);

        $response = $this->actingAs($user)->post('/api/checkout');

        $response->assertStatus(400);

        // rollback
        $this->assertEquals(5, $product->fresh()->quantity);
        $this->assertEquals(0, Order::count());
    }
    public function test_stress_test_simulates_100_users()
    {
        $response = $this->get('/api/stress-test');

        $response->assertStatus(200);

        $response->assertJson([
            'status' => 'OK',
            'message' => 'System handled 100 simulated users without failure',
        ]);

        $json = $response->json();

        // كل عملية لازم تكون انحسبت 100 مرة
        $this->assertEquals(100, $json['results']['products_index']);
        $this->assertEquals(100, $json['results']['cart_add']);
        $this->assertEquals(100, $json['results']['cart_get']);
        $this->assertEquals(100, $json['results']['checkout']);
        $this->assertEquals(100, $json['results']['limited_operation']);
        $this->assertEquals(100, $json['results']['popular_products']);
    }
}
