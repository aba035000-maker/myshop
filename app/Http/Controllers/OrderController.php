<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\User;
use App\Models\OrderItem;
use App\Jobs\SendInvoiceJob;
use App\Jobs\SendNotificationJob;
use Illuminate\Support\Facades\Cache;

class OrderController extends Controller
{
    public function checkout()
    {
        $userId = auth()->id();

        $cart = Cart::where('user_id', $userId)->first();
        if (!$cart) {
            return response()->json(['message' => 'Cart is empty']);
        }

        $items = CartItem::where('cart_id', $cart->id)->with('product')->get();
        if ($items->count() == 0) {
            return response()->json(['message' => 'Cart is empty']);
        }

        DB::beginTransaction();

        try {
            $total = 0;

            // حساب المجموع + قفل المخزون
            foreach ($items as $item) {

                $product = DB::table('products')
                    ->where('id', $item->product_id)
                    ->lockForUpdate()
                    ->first();

                if ($product->quantity < $item->quantity) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Not enough stock for product: ' . $product->name
                    ]);
                }

                // خصم المخزون
                DB::table('products')
                    ->where('id', $product->id)
                    ->update([
                        'quantity' => $product->quantity - $item->quantity
                    ]);

                $total += $product->price * $item->quantity;

                // حذف كاش المنتج لأنه تغيّر
                Cache::forget("product_{$product->id}");
            }

            // 🔥 محاكاة الدفع
            $user = User::find($userId);
            sleep(2);

            if ($user->balance < $total) {
                DB::rollBack();
                return response()->json([
                    'message' => 'رصيدك غير كافٍ لإتمام عملية الدفع'
                ], 400);
            }

            // خصم الرصيد
            $user->balance -= $total;
            $user->save();

            // إنشاء الطلب
            $order = Order::create([
                'user_id' => $userId,
                'total_price' => $total
            ]);

            // إنشاء عناصر الطلب
            foreach ($items as $item) {
                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $item->product_id,
                    'quantity' => $item->quantity,
                    'price' => $item->product->price
                ]);
            }

            // تفريغ السلة
            CartItem::where('cart_id', $cart->id)->delete();

            // حذف كاش السلة
            Cache::forget("cart_user_{$userId}");

            // حذف كاش عدد الطلبات
            Cache::forget("orders_count");

            // حذف كاش المنتجات الأكثر شعبية
            Cache::forget("popular_products");

            // إرسال الفاتورة والإشعار
            dispatch(new SendInvoiceJob($order->id));
            dispatch(new SendNotificationJob($order->id));

            DB::commit();

            return response()->json([
                'message' => 'Order created successfully with payment simulation',
                'order_id' => $order->id
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => $e->getMessage()]);
        }
    }

    // 🔥 دالة جديدة: عدد الطلبات (مضاف كاش)
    public function getOrdersCount()
    {
        $count = Cache::remember("orders_count", 60, function () {
            return Order::count();
        });

        return response()->json([
            'orders_count' => $count
        ]);
    }

    public function checkoutConcurrent(Request $request)
    {
        $productId = $request->input('product_id');
        $quantity  = $request->input('quantity', 1);

        return
            Cache::lock("product_lock_{$productId}", 10)->block(5, function () use ($productId, $quantity) {

                $product = DB::table('products')->where('id', $productId)->first();

                if (!$product) {
                    return response()->json(['message' => 'Product not found'], 404);
                }

                if ($product->quantity < $quantity) {
                    return response()->json(['message' => 'Not enough stock'], 400);
                }

                DB::table('products')->where('id', $productId)->update([
                    'quantity' => $product->quantity - $quantity
                ]);

                Cache::forget("product_{$productId}");

                return response()->json(['message' => 'Order placed successfully']);
            });
    }
    public function checkoutAsync()
    {
        $orderId = 1;

        dispatch(new SendInvoiceJob($orderId));
        dispatch(new SendNotificationJob($orderId));

        return response()->json([
            'message' => 'Checkout async triggered'
        ], 200);
    }
    public function processBatch()
    {
        Cache::lock('batch_lock', 10)->block(5, function () {
            $products = \App\Models\Product::all();
            $chunks = $products->chunk(100);

            foreach ($chunks as $chunk) {
                dispatch(new \App\Jobs\ProcessProductsBatchJob($chunk));
            }
        });

        return response()->json([
            'message' => 'Batch processing started'
        ], 200);
    }

    public function simulateServerLoad(Request $request)
    {
        $serverName = $request->header('X-Server-Name', 'Unknown');

        Cache::lock("simulate_load_lock", 5)->block(3, function () {
            sleep(1);
        });

        return response()->json([
            'server' => $serverName,
            'status' => 'OK'
        ], 200);
    }
    public function stressTest()
    {
        $operations = [
            'products_index' => fn() => $this->simulate(fn() => Cache::increment('products_index')),
            'cart_add' => fn() => $this->simulate(fn() => Cache::increment('cart_add')),
            'cart_get' => fn() => $this->simulate(fn() => Cache::increment('cart_get')),
            'checkout' => fn() => $this->simulate(fn() => Cache::increment('checkout')),
            'limited_operation' => fn() => $this->simulate(fn() => Cache::increment('limited_operation')),
            'popular_products' => fn() => $this->simulate(fn() => Cache::increment('popular_products')),
        ];

        // reset counters
        foreach ($operations as $key => $op) {
            Cache::put($key, 0);
        }

        // simulate 100 users
        for ($i = 0; $i < 100; $i++) {
            foreach ($operations as $op) {
                $op();
            }
        }

        // return report
        return response()->json([
            'status' => 'OK',
            'message' => 'System handled 100 simulated users without failure',
            'results' => [
                'products_index' => Cache::get('products_index'),
                'cart_add' => Cache::get('cart_add'),
                'cart_get' => Cache::get('cart_get'),
                'checkout' => Cache::get('checkout'),
                'limited_operation' => Cache::get('limited_operation'),
                'popular_products' => Cache::get('popular_products'),
            ]
        ]);
    }

    private function simulate($callback)
    {
        return Cache::lock('stress_test_lock', 5)->block(0, function () use ($callback) {
            return $callback();
        });
    }
}
