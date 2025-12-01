<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreOrderRequest;
use App\Models\Hold;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function store(StoreOrderRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $holdId = $validated['hold_id'];

        try {
            $order = DB::transaction(function () use ($holdId) {
                // Lock the hold row for update and eager load product to avoid N+1
                $hold = Hold::with('product')
                    ->lockForUpdate()
                    ->findOrFail($holdId);
                
                // Verify hold is active (not expired, not used)
                if ($hold->used) {
                    abort(409, 'Hold has already been used');
                }
                
                if ($hold->expires_at <= now()) {
                    abort(409, 'Hold has expired');
                }
                
                // Mark hold as used
                $hold->update(['used' => true]);
                
                // Calculate total from hold's product (already loaded via eager loading)
                $totalAmount = $hold->product->price * $hold->quantity;
                
                // Invalidate product cache since stock availability changed
                Cache::forget("product_{$hold->product_id}_response");
                
                // Create order with pending status
                $order = Order::create([
                    'hold_id' => $holdId,
                    'status' => Order::STATUS_PENDING,
                    'total_amount' => $totalAmount,
                ]);
                
                return $order;
            });
            
            return response()->json([
                'id' => $order->id,
                'hold_id' => $order->hold_id,
                'status' => $order->status,
                'total_amount' => $order->total_amount,
                'created_at' => $order->created_at->toIso8601String(),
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
