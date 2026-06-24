<?php

namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Support\Facades\Cache;
use App\Models\Product;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;

class CacheTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function popular_products_are_cached()
    {
        Cache::spy();

        Product::factory()->count(5)->create([
            'views' => 10
        ]);

        $this->get('/api/popular-products')->assertStatus(200);

        Cache::shouldHaveReceived('remember')
            ->with('popular_products', \Mockery::any(), \Mockery::any())
            ->once();
    }

    #[Test]
    public function products_list_is_cached()
    {
        Cache::spy();

        Product::factory()->count(3)->create();

        $this->get('/api/products')->assertStatus(200);

        Cache::shouldHaveReceived('remember')
            ->with('products_list', \Mockery::any(), \Mockery::any())
            ->once();
    }

    #[Test]
    public function product_details_are_cached()
    {
        Cache::spy();

        $product = Product::factory()->create();

        $this->get('/api/products/' . $product->id)->assertStatus(200);

        Cache::shouldHaveReceived('remember')
            ->with("product_{$product->id}", \Mockery::any(), \Mockery::any())
            ->once();
    }

    #[Test]
    public function cart_is_cached()
    {
        Cache::spy();

        $cart = Cart::factory()->create(['user_id' => 1]);
        CartItem::factory()->create(['cart_id' => $cart->id]);

        $this->get('/api/cart')->assertStatus(200);

        Cache::shouldHaveReceived('remember')
            ->with("cart_user_1", \Mockery::any(), \Mockery::any())
            ->once();
    }

    #[Test]
    public function cart_cache_is_cleared_after_adding_item()
    {
        Cache::spy();

        $cart = Cart::factory()->create(['user_id' => 1]);
        Product::factory()->create(['id' => 1]);

        $this->post('/api/cart/add', [
            'product_id' => 1,
            'quantity' => 1
        ])->assertStatus(200);

        Cache::shouldHaveReceived('forget')
            ->with("cart_user_1")
            ->once();
    }

    #[Test]
    public function orders_count_is_cached()
    {
        Cache::spy();

        Order::create([
            'user_id' => 1,
            'total_price' => 50
        ]);

        $this->get('/api/orders/count')->assertStatus(200);

        Cache::shouldHaveReceived('remember')
            ->with("orders_count", \Mockery::any(), \Mockery::any())
            ->once();
    }

    #[Test]
    public function orders_count_cache_is_cleared_after_checkout()
    {
        Cache::spy();

        $user = User::factory()->create(['balance' => 200]);
        $this->actingAs($user);

        $cart = Cart::factory()->create(['user_id' => $user->id]);
        $product = Product::factory()->create(['quantity' => 10, 'price' => 20]);

        CartItem::factory()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'quantity' => 1
        ]);

        $this->post('/api/checkout')->assertStatus(200);

        Cache::shouldHaveReceived('forget')
            ->with("orders_count")
            ->once();
    }
}
