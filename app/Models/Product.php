<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use App\Models\Order;

class Product extends Model
{
    protected $fillable = [
        'name',
        'price',
        'stock',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'stock' => 'integer',
        ];
    }

    public function holds(): HasMany
    {
        return $this->hasMany(Hold::class);
    }

    public function getAvailableStock(): int
    {
        // Optimized: Use single query with subquery instead of loading all records
        $activeHoldsQuantity = $this->holds()
            ->where('used', false)
            ->where('expires_at', '>', now())
            ->sum('quantity');

        // Optimized: Use join instead of whereHas + get() + sum in PHP
        $paidOrdersQuantity = DB::table('orders')
            ->join('holds', 'orders.hold_id', '=', 'holds.id')
            ->where('holds.product_id', $this->id)
            ->where('orders.status', Order::STATUS_PAID)
            ->sum('holds.quantity') ?? 0;

        return max(0, $this->stock - $activeHoldsQuantity - $paidOrdersQuantity);
    }
}
