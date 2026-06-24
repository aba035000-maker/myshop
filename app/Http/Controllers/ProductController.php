<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Models\Product;
use Illuminate\Http\Request;

class ProductController extends Controller
{
 // إنشاء منتج جديد
 public function store(Request $request)
 {
 $product = Product::create([
 'name' => $request->name,
 'description' => $request->description,
 'price' => $request->price,
 'quantity' => $request->quantity,
 ]);

 // حذف الكاش القديم لأنه صار في منتج جديد
 Cache::forget('products_list');

 return response()->json([
 'message' => 'Product created successfully',
 'product' => $product
 ]);
 }

 // عرض كل المنتجات (مضاف كاش)
 public function index()
 {
     $products = Cache::remember('products_list', 60, function () {
         return Product::all();
 });

 return $products;
 }

 // عرض منتج واحد (مضاف كاش)
 public function show($id)
 {
     $product = Cache::remember("product_{$id}", 60, function () use ($id) {
         return Product::findOrFail($id);
 });

 return response()->json($product);
 }

 // المنتجات الأكثر شعبية (عندك جاهزة وممتازة)
 public function getPopularProducts()
 {
     Cache::put('debug_test', 'cached', 60);

 $products = Cache::remember('popular_products', 60, function () {
         \Log::info('CACHE REMEMBER EXECUTED');
         return Product::orderBy('views', 'desc')->take(10)->get();
 });

 return response()->json($products);
 }

 // تحديث المخزون (ما منضيف كاش هون لأنه عملية كتابة)
 public function updateStock($productId, $quantity)
 {
     DB::transaction(function () use ($productId, $quantity) {

         $product = Product::where('id', $productId)
 ->lockForUpdate()
 ->first();

 $product->stock -= $quantity;
 $product->save();

 // حذف كاش المنتج لأنه تغيّر
  Cache::forget("product_{$productId}");
            Cache::forget('products_list');
        });
    }

}
