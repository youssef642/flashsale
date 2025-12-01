<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class ProductController extends Controller
{
    public function show($id): JsonResponse
    {
        $cacheKey = "product_{$id}_response";
        
        // Cache entire response for better performance
        $response = Cache::remember($cacheKey, 3, function () use ($id) {
            $product = Product::findOrFail($id);
            
            return [
                'id' => $product->id,
                'name' => $product->name,
                'price' => $product->price,
                'stock' => $product->stock,
                'available_stock' => $product->getAvailableStock(),
            ];
        });
        
        return response()->json($response);
    }
}
