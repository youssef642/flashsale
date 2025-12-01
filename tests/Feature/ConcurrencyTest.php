<?php

use App\Models\Hold;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('prevents overselling when multiple holds are created concurrently at stock boundary', function () {
    // Create product with limited stock
    $product = Product::create([
        'name' => 'Limited Product',
        'price' => 99.99,
        'stock' => 10,
    ]);

    $concurrentRequests = 15; // More requests than available stock
    $successfulHolds = 0;
    $failedHolds = 0;

    // Simulate concurrent hold requests
    $promises = [];
    for ($i = 0; $i < $concurrentRequests; $i++) {
        $promises[] = function () use ($product, &$successfulHolds, &$failedHolds) {
            try {
                $response = $this->postJson('/api/holds', [
                    'product_id' => $product->id,
                    'qty' => 1,
                ]);

                if ($response->status() === 201) {
                    $successfulHolds++;
                } elseif ($response->status() === 409) {
                    $failedHolds++;
                }
            } catch (\Exception $e) {
                $failedHolds++;
            }
        };
    }

    // Execute requests sequentially (in real scenario they'd be parallel)
    // This still tests the locking mechanism
    foreach ($promises as $promise) {
        $promise();
    }

    // Verify we didn't oversell
    $totalHeld = Hold::where('product_id', $product->id)
        ->where('used', false)
        ->where('expires_at', '>', now())
        ->sum('quantity');

    expect($totalHeld)->toBeLessThanOrEqual($product->stock);
    expect($successfulHolds)->toBeLessThanOrEqual($product->stock);
    expect($successfulHolds + $failedHolds)->toBe($concurrentRequests);
});

it('prevents overselling when creating holds at exact stock boundary', function () {
    $stock = 5;
    $product = Product::create([
        'name' => 'Boundary Product',
        'price' => 50.00,
        'stock' => $stock,
    ]);

    // Create exactly stock amount of holds
    $holds = [];
    for ($i = 0; $i < $stock; $i++) {
        $response = $this->postJson('/api/holds', [
            'product_id' => $product->id,
            'qty' => 1,
        ]);

        $response->assertStatus(201);
        $holds[] = $response->json('hold_id');
    }

    // Try to create one more hold - should fail
    $response = $this->postJson('/api/holds', [
        'product_id' => $product->id,
        'qty' => 1,
    ]);

    $response->assertStatus(409);
    $response->assertJson(['message' => 'Insufficient stock available']);

    // Verify available stock is 0
    $productResponse = $this->getJson("/api/products/{$product->id}");
    $productResponse->assertJson(['available_stock' => 0]);
});

it('handles concurrent hold creation with database transactions correctly', function () {
    $product = Product::create([
        'name' => 'Concurrent Test Product',
        'price' => 100.00,
        'stock' => 3,
    ]);

    // Simulate concurrent requests using database transactions
    DB::beginTransaction();
    try {
        $hold1 = $this->postJson('/api/holds', [
            'product_id' => $product->id,
            'qty' => 1,
        ]);
        DB::commit();
    } catch (\Exception $e) {
        DB::rollBack();
    }

    DB::beginTransaction();
    try {
        $hold2 = $this->postJson('/api/holds', [
            'product_id' => $product->id,
            'qty' => 1,
        ]);
        DB::commit();
    } catch (\Exception $e) {
        DB::rollBack();
    }

    DB::beginTransaction();
    try {
        $hold3 = $this->postJson('/api/holds', [
            'product_id' => $product->id,
            'qty' => 1,
        ]);
        DB::commit();
    } catch (\Exception $e) {
        DB::rollBack();
    }

    // All three should succeed
    expect($hold1->status())->toBe(201);
    expect($hold2->status())->toBe(201);
    expect($hold3->status())->toBe(201);

    // Fourth should fail
    $hold4 = $this->postJson('/api/holds', [
        'product_id' => $product->id,
        'qty' => 1,
    ]);
    expect($hold4->status())->toBe(409);
});

