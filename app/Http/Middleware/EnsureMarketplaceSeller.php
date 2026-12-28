<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMarketplaceSeller
{
    public function handle(Request $request, Closure $next): Response
    {
        $requiredBusinessSlug = match ($request->path()) {
            'api/products' => 'pet-product-sellers',
            'api/pet-sales' => 'pet-sellers',
            default => null,
        };

        if (! $request->isMethod('POST') || $requiredBusinessSlug === null) {
            return $next($request);
        }

        $user = $request->user() ?? auth('sanctum')->user();

        if (! $user) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if (
            ! $user->is_active
            || $user->email_verified_at === null
        ) {
            return response()->json([
                'message' => 'An active, verified account is required.',
            ], 403);
        }

        $hasApprovedBusiness = $user->businesses()
            ->where('status', 'approved')
            ->whereHas('businessType', function ($query) use ($requiredBusinessSlug) {
                $query->where('slug', $requiredBusinessSlug)
                    ->where('is_active', true);
            })
            ->exists();

        if (! $hasApprovedBusiness) {
            return response()->json([
                'message' => 'An approved business is required to create marketplace listings.',
            ], 403);
        }

        return $next($request);
    }
}
