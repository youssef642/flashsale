<?php

use App\Models\Hold;
use App\Models\Order;
use App\Models\Product;
use App\Models\PaymentWebhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function createProductWithHoldAndOrder(int $qty = 1): array
{
    $product = Product::create([
        'name' => 'Test Product',
        'price' => 100,
        'stock' => 100,
    ]);

    $hold = Hold::create([
        'product_id' => $product->id,
        'quantity' => $qty,
        'expires_at' => now()->addMinutes(2),
        'used' => true, // used once order is created
    ]);

    $order = Order::create([
        'hold_id' => $hold->id,
        'status' => Order::STATUS_PENDING,
        'total_amount' => $product->price * $qty,
    ]);

    return [$product, $hold, $order];
}

it('processes a successful payment webhook idempotently', function () {
    [$product, $hold, $order] = createProductWithHoldAndOrder(2);

    $idempotencyKey = Str::uuid()->toString();

    // First webhook call - success
    $response1 = $this->postJson('/api/payments/webhook', [
        'idempotency_key' => $idempotencyKey,
        'order_id' => $order->id,
        'status' => 'success',
    ]);

    $response1->assertStatus(200);

    $order->refresh();
    expect($order->status)->toBe(Order::STATUS_PAID);

    expect(PaymentWebhook::where('idempotency_key', $idempotencyKey)->count())
        ->toBe(1);

    // Second webhook call with same idempotency key (duplicate)
    $response2 = $this->postJson('/api/payments/webhook', [
        'idempotency_key' => $idempotencyKey,
        'order_id' => $order->id,
        'status' => 'success',
    ]);

    $response2->assertStatus(200);
    $response2->assertJson(['message' => 'Webhook already processed']);

    // Order should still be paid and no extra webhooks created
    $order->refresh();
    expect($order->status)->toBe(Order::STATUS_PAID);
    expect(PaymentWebhook::where('idempotency_key', $idempotencyKey)->count())
        ->toBe(1);
});

it('processes a failed payment webhook idempotently and releases the hold', function () {
    [$product, $hold, $order] = createProductWithHoldAndOrder(1);

    $idempotencyKey = Str::uuid()->toString();

    // First webhook call - failure
    $response1 = $this->postJson('/api/payments/webhook', [
        'idempotency_key' => $idempotencyKey,
        'order_id' => $order->id,
        'status' => 'failure',
    ]);

    $response1->assertStatus(200);

    $order->refresh();
    $hold->refresh();

    expect($order->status)->toBe(Order::STATUS_CANCELLED);
    // Hold should be marked unused again, releasing availability
    expect($hold->used)->toBeFalse();

    expect(PaymentWebhook::where('idempotency_key', $idempotencyKey)->count())
        ->toBe(1);

    // Second webhook call with same idempotency key (duplicate)
    $response2 = $this->postJson('/api/payments/webhook', [
        'idempotency_key' => $idempotencyKey,
        'order_id' => $order->id,
        'status' => 'failure',
    ]);

    $response2->assertStatus(200);
    $response2->assertJson(['message' => 'Webhook already processed']);

    $order->refresh();
    $hold->refresh();

    // Order and hold state should be unchanged
    expect($order->status)->toBe(Order::STATUS_CANCELLED);
    expect($hold->used)->toBeFalse();
    expect(PaymentWebhook::where('idempotency_key', $idempotencyKey)->count())
        ->toBe(1);
});

it('handles webhook arriving before order exists (out-of-order delivery)', function () {
    // Create product and hold but not order yet
    $product = Product::create([
        'name' => 'Out of Order Test',
        'price' => 100.00,
        'stock' => 10,
    ]);

    $hold = Hold::create([
        'product_id' => $product->id,
        'quantity' => 1,
        'expires_at' => now()->addMinutes(2),
        'used' => false,
    ]);

    // Webhook arrives before order is created
    $idempotencyKey = Str::uuid()->toString();
    $futureOrderId = 9999; // Order doesn't exist yet

    $response = $this->postJson('/api/payments/webhook', [
        'idempotency_key' => $idempotencyKey,
        'order_id' => $futureOrderId,
        'status' => 'success',
    ]);

    // Current implementation: validation requires order to exist, so returns 422
    // In a production system, you might want to store pending webhooks
    $response->assertStatus(422);

    // Now create the order
    $order = Order::create([
        'hold_id' => $hold->id,
        'status' => Order::STATUS_PENDING,
        'total_amount' => $product->price * $hold->quantity,
    ]);

    // Webhook should now work
    $response2 = $this->postJson('/api/payments/webhook', [
        'idempotency_key' => Str::uuid()->toString(), // Different key
        'order_id' => $order->id,
        'status' => 'success',
    ]);

    $response2->assertStatus(200);
    expect($order->fresh()->status)->toBe(Order::STATUS_PAID);
});


