<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\FoodItem;
use App\Models\Cinema;
use App\Models\Movie;
use App\Services\InventoryAvailabilityService;
use Illuminate\View\View;

class StarShopController extends Controller
{
    public function index(): View
    {
        $products = FoodItem::query()
            ->where('is_hidden', false)
            ->orderBy('price')
            ->orderBy('name')
            ->get();
        $stockAvailableAnywhere = array_fill_keys($products->pluck('id')->all(), false);
        $availability = app(InventoryAvailabilityService::class);
        foreach (Cinema::where('status', 'active')->pluck('id') as $cinemaId) {
            foreach ($availability->limitsForCinema((int) $cinemaId, $products->pluck('id')) as $productId => $limit) {
                $stockAvailableAnywhere[$productId] = $stockAvailableAnywhere[$productId] || $limit > 0;
            }
        }

        return view('frontend.star-shop', [
            'products' => $products,
            'stockAvailableAnywhere' => $stockAvailableAnywhere,
            'navNow' => Movie::where('status', 'now_showing')->orderByDesc('release_date')->take(4)->get(),
            'navUpcoming' => Movie::where('status', 'upcoming')->orderByDesc('release_date')->take(4)->get(),
            'navImax' => Movie::imax()->orderByDesc('release_date')->take(4)->get(),
        ]);
    }
}
