<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\Alerts\AdminAlerts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    private const POOR_RATING = 2;

    public function store(Request $request, Product $product, AdminAlerts $alerts): RedirectResponse
    {
        $user = $request->user();

        abort_unless($product->isPurchasedBy($user), 403, 'Only customers who purchased this product can leave a review.');

        if ($product->reviews()->where('user_id', $user->id)->exists()) {
            return back()->with('status', 'You have already reviewed this product.');
        }

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'body' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        $review = $product->reviews()->create([
            'user_id' => $user->id,
            'rating' => $validated['rating'],
            'body' => $validated['body'],
        ]);

        if ($review->rating <= self::POOR_RATING) {
            $alerts->poorReview($review);
        }

        return back()->with('status', 'Thanks for your review!');
    }
}
