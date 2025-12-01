<?php

use App\Jobs\ExpireHoldsJob;
use App\Models\Hold;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

it('releases availability when hold expires', function () {
    $product = Product::create([
        'name' => 'Expiry Test Product',
        'price' => 100.00,
        'stock' => 10,
    ]);

    // Create an active hold (not expired yet)
    $hold = Hold::create([
        'product_id' => $product->id,
        'quantity' => 3,
        'expires_at' => now()->addMinute(), // Still active
        'used' => false,
    ]);

    // Check available stock before expiry - should be reduced
    $productResponse = $this->getJson("/api/products/{$product->id}");
    $productResponse->assertJson(['available_stock' => 7]); // 10 - 3 = 7

    // Manually expire the hold by setting expires_at to past
    $hold->update(['expires_at' => now()->subMinute()]);
    
    // Clear cache to get fresh data
    Cache::forget("product_{$product->id}_response");

    // Available stock should already reflect expiration (expired holds don't count)
    $productResponse = $this->getJson("/api/products/{$product->id}");
    $productResponse->assertJson(['available_stock' => 10]); // Full stock available

    // Run the expire holds job to mark it as used
    (new ExpireHoldsJob)->handle();

    // Hold should be marked as used
    $hold->refresh();
    expect($hold->used)->toBeTrue();

    // Available stock should still be full
    $productResponse = $this->getJson("/api/products/{$product->id}");
    $productResponse->assertJson(['available_stock' => 10]); // Full stock available
});

it('expires multiple holds and releases all availability', function () {
    $product = Product::create([
        'name' => 'Multi Expiry Product',
        'price' => 50.00,
        'stock' => 20,
    ]);

    // Create multiple active holds first
    $hold1 = Hold::create([
        'product_id' => $product->id,
        'quantity' => 2,
        'expires_at' => now()->addMinutes(5),
        'used' => false,
    ]);

    $hold2 = Hold::create([
        'product_id' => $product->id,
        'quantity' => 3,
        'expires_at' => now()->addMinutes(3),
        'used' => false,
    ]);

    // Create one active hold (not expired)
    $activeHold = Hold::create([
        'product_id' => $product->id,
        'quantity' => 1,
        'expires_at' => now()->addMinutes(2),
        'used' => false,
    ]);

    // Check initial available stock - all holds are active
    $productResponse = $this->getJson("/api/products/{$product->id}");
    $productResponse->assertJson(['available_stock' => 14]); // 20 - 2 - 3 - 1 = 14

    // Manually expire the first two holds
    $hold1->update(['expires_at' => now()->subMinutes(5)]);
    $hold2->update(['expires_at' => now()->subMinutes(3)]);
    
    // Clear cache to get fresh data
    Cache::forget("product_{$product->id}_response");

    // Available stock should already reflect expiration (expired holds don't count)
    $productResponse = $this->getJson("/api/products/{$product->id}");
    $productResponse->assertJson(['available_stock' => 19]); // 20 - 1 = 19 (only active hold counts)

    // Run expire job to mark expired holds as used
    (new ExpireHoldsJob)->handle();

    // Expired holds should be marked as used
    $expiredHolds = Hold::where('product_id', $product->id)
        ->where('expires_at', '<=', now())
        ->where('used', true)
        ->count();
    expect($expiredHolds)->toBe(2);

    // Active hold should still be unused
    $activeHold->refresh();
    expect($activeHold->used)->toBeFalse();

    // Available stock should reflect only active hold
    $productResponse = $this->getJson("/api/products/{$product->id}");
    $productResponse->assertJson(['available_stock' => 19]); // 20 - 1 = 19
});

it('does not expire active holds', function () {
    $product = Product::create([
        'name' => 'Active Hold Product',
        'price' => 75.00,
        'stock' => 15,
    ]);

    // Create active hold
    $activeHold = Hold::create([
        'product_id' => $product->id,
        'quantity' => 5,
        'expires_at' => now()->addMinutes(2),
        'used' => false,
    ]);

    // Run expire job
    (new ExpireHoldsJob)->handle();

    // Active hold should remain unused
    $activeHold->refresh();
    expect($activeHold->used)->toBeFalse();

    // Available stock should still reflect the active hold
    $productResponse = $this->getJson("/api/products/{$product->id}");
    $productResponse->assertJson(['available_stock' => 10]); // 15 - 5 = 10
});

it('releases availability immediately after hold expires and job runs', function () {
    $product = Product::create([
        'name' => 'Immediate Release Product',
        'price' => 200.00,
        'stock' => 5,
    ]);

    // Create active hold first
    $hold = Hold::create([
        'product_id' => $product->id,
        'quantity' => 2,
        'expires_at' => now()->addSeconds(30), // Still active
        'used' => false,
    ]);

    // Verify stock is reduced while hold is active
    expect($product->fresh()->getAvailableStock())->toBe(3);

    // Expire the hold
    $hold->update(['expires_at' => now()->subSeconds(30)]);

    // Stock should already be fully available (expired holds don't count)
    expect($product->fresh()->getAvailableStock())->toBe(5);

    // Run expire job to mark as used
    (new ExpireHoldsJob)->handle();

    // Stock should still be fully available
    expect($product->fresh()->getAvailableStock())->toBe(5);

    // New hold should be able to use the released stock
    $newHoldResponse = $this->postJson('/api/holds', [
        'product_id' => $product->id,
        'qty' => 2,
    ]);

    $newHoldResponse->assertStatus(201);
});

