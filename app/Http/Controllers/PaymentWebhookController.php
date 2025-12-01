<?php

namespace App\Http\Controllers;

use App\Http\Requests\PaymentWebhookRequest;
use App\Models\Order;
use App\Models\PaymentWebhook;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PaymentWebhookController extends Controller
{
    public function webhook(PaymentWebhookRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $idempotencyKey = $validated['idempotency_key'];
        $orderId = $validated['order_id'];
        $status = $validated['status'];

        try {
            return DB::transaction(function () use ($idempotencyKey, $orderId, $status, $request) {
                // Check if webhook with same idempotency key already exists
                // Use lockForUpdate to prevent race conditions
                $existingWebhook = PaymentWebhook::where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();
                
                if ($existingWebhook) {
                    // Return existing result for idempotency
                    return response()->json([
                        'message' => 'Webhook already processed',
                        'order_id' => $existingWebhook->order_id,
                        'status' => $existingWebhook->status,
                        'processed_at' => $existingWebhook->processed_at?->toIso8601String(),
                    ]);
                }
                
                // Lock order for update and eager load hold to avoid N+1
                // Handle out-of-order: if order doesn't exist yet, return 202 for retry
                $order = Order::with('hold.product')
                    ->lockForUpdate()
                    ->find($orderId);
                
                if (!$order) {
                    // Order doesn't exist yet - return 202 Accepted
                    // Payment provider should retry when order exists
                    return response()->json([
                        'message' => 'Order not found. Webhook will need to be retried.',
                    ], 202);
                }
                
                // Process webhook based on status
                if ($status === 'success') {
                    $order->update(['status' => Order::STATUS_PAID]);
                } else {
                    // Failure: cancel order and release hold
                    $order->update(['status' => Order::STATUS_CANCELLED]);
                    
                    // Mark hold as unused to release stock (already loaded via eager loading)
                    if ($order->hold) {
                        $order->hold->update(['used' => false]);
                        // Invalidate product cache since stock availability changed
                        Cache::forget("product_{$order->hold->product_id}_response");
                    }
                }
                
                // Store webhook record
                $webhook = PaymentWebhook::create([
                    'idempotency_key' => $idempotencyKey,
                    'order_id' => $orderId,
                    'status' => $status,
                    'payload' => $request->all(),
                    'processed_at' => now(),
                ]);
                
                return response()->json([
                    'message' => 'Webhook processed successfully',
                    'order_id' => $order->id,
                    'order_status' => $order->status,
                    'processed_at' => $webhook->processed_at->toIso8601String(),
                ]);
            });
            
        } catch (\Illuminate\Database\QueryException $e) {
            // Handle unique constraint violation (duplicate idempotency key)
            if ($e->getCode() === '23000') {
                $existingWebhook = PaymentWebhook::where('idempotency_key', $idempotencyKey)->first();
                if ($existingWebhook) {
                    return response()->json([
                        'message' => 'Webhook already processed',
                        'order_id' => $existingWebhook->order_id,
                        'status' => $existingWebhook->status,
                        'processed_at' => $existingWebhook->processed_at?->toIso8601String(),
                    ]);
                }
            }
            throw $e;
        }
    }
}
