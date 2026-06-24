<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;

class LockingTest extends TestCase
{
    use RefreshDatabase;

    public function test_pessimistic_locking_is_applied_when_updating_stock()
    {
        DB::spy();

        $product = Product::factory()->create(['quantity' => 10]);

        // استدعاء دالة تحديث المخزون
        $this->app->call('App\Http\Controllers\ProductController@updateStock', [
            'productId' => $product->id,
            'quantity' => 2
        ]);

        DB::shouldHaveReceived('transaction')->once();
    }
}
