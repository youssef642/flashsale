<?php

namespace App\Jobs;

use App\Models\Hold;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class ExpireHoldsJob implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct()
    {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        // Find expired, unused holds and update in batch for better performance
        $expiredHolds = Hold::expired()->get();
        
        if ($expiredHolds->isEmpty()) {
            return;
        }
        
        $productIds = $expiredHolds->pluck('product_id')->unique()->toArray();
        
        // Batch update for better performance
        Hold::whereIn('id', $expiredHolds->pluck('id'))
            ->update(['used' => true]);
        
        // Invalidate cache for affected products (both old and new cache keys)
        foreach ($productIds as $productId) {
            Cache::forget("product_{$productId}_available_stock");
            Cache::forget("product_{$productId}_response");
        }
    }
}
