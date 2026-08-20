<?php

namespace App\Http\Controllers;

use App\Models\CustomOrderRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CustomOrderController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('CustomOrder/Index');
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email',
            'phone' => 'nullable|string|max:20',
            'character_name' => 'required|string|max:255',
            'series_reference' => 'nullable|string|max:255',
            'size_preference' => 'required|in:chibi,standard,large',
            'budget_range' => 'nullable|string',
            'notes' => 'nullable|string',
            'reference_images.*' => 'nullable|image|max:5120',
        ]);

        $imagePaths = [];
        if ($request->hasFile('reference_images')) {
            foreach ($request->file('reference_images') as $file) {
                $path = $file->store('custom-orders', 'public');
                $imagePaths[] = asset('storage/' . $path);
            }
        }

        $customOrder = CustomOrderRequest::create([
            'user_id' => $request->user()?->id,
            'name' => $validated['name'],
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? '',
            'character_name' => $validated['character_name'],
            'series_reference' => $validated['series_reference'],
            'size_preference' => $validated['size_preference'],
            'budget_range' => $validated['budget_range'],
            'notes' => $validated['notes'],
            'reference_images' => $imagePaths,
            'status' => 'new',
        ]);

        return redirect()->route('custom-order.success', ['ref' => $customOrder->reference_number]);
    }

    public function success(Request $request): Response
    {
        $ref = $request->query('ref', 'COR-SAMPLE');
        return Inertia::render('CustomOrder/Success', [
            'referenceNumber' => $ref,
        ]);
    }
}
