<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ProductController extends Controller
{
    /**
     * List all products with pagination (15 per page).
     */
    public function index(): AnonymousResourceCollection
    {
        $products = Product::query()
            ->orderBy('id')
            ->paginate(15);

        return ProductResource::collection($products);
    }
}
