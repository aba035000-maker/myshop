<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Cache;
class ResourceController extends Controller
{
    public function limitedOperation()
    {
        try {
            return Cache::lock('limited_operation_lock', 10)->block(0, function () {

                usleep(5000000); // 5 seconds

                return response()->json([
                    'message' => 'Operation executed with distributed lock'
                ], 200);
            });
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            return response()->json([
                'message' => 'Too many parallel operations'
            ], 429);
        }
    }}
