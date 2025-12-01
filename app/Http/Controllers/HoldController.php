<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreHoldRequest;
use App\Models\Hold;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class HoldController extends Controller
{
    public function store(StoreHoldRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $productId = $validated['product_id'];
        $quantity = $validated['qty'];

        try {
            $hold = DB::transaction(function () use ($productId, $quantity) {
                // Lock the product row for update to prevent race conditions
                $product = Product::lockForUpdate()->findOrFail($productId);
                
                // Calculate available stock
                $availableStock = $product->getAvailableStock();
                
                if ($availableStock < $quantity) {
                    abort(409, 'Insufficient stock available');
                }
                
                // Create hold with 2 minute expiration
                $hold = Hold::create([
                    'product_id' => $productId,
                    'quantity' => $quantity,
                    'expires_at' => now()->addMinutes(2),
                    'used' => false,
                ]);
                
                // Invalidate cache for this product (both old and new cache keys)
                Cache::forget("product_{$productId}_available_stock");
                Cache::forget("product_{$productId}_response");
                
                return $hold;
            });
            
            return response()->json([
                'hold_id' => $hold->id,
                'expires_at' => $hold->expires_at->toIso8601String(),
            ], 201);
            
        } catch (\Exception $e) {
            if ($e->getCode() === 409) {
                return response()->json([
                    'message' => $e->getMessage(),
                ], 409);
            }
            
            throw $e;
        }
    }
}
