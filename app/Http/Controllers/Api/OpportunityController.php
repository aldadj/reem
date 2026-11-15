<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Opportunity;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class OpportunityController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Opportunity::with('user')->where('is_active', true);

        if ($request->has('type')) {
            $query->where('type', $request->type);
        }

        if ($request->has('domain')) {
            $query->where('domain', $request->domain);
        }

        $opportunities = $query->latest()->paginate(15);
        return response()->json($opportunities);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => 'required|string|in:job,internship,freelance,project_call,partner_search',
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            'country' => 'nullable|string|max:100',
            'city' => 'nullable|string|max:100',
            'domain' => 'nullable|string|max:100',
            'contact_email' => 'nullable|email',
            'application_link' => 'nullable|url',
            'deadline' => 'nullable|date|after:today',
        ]);

        $validated['user_id'] = $request->user()->id;
        $opportunity = Opportunity::create($validated);

        return response()->json($opportunity, 201);
    }

    public function show(Opportunity $opportunity): JsonResponse
    {
        return response()->json($opportunity->load('user'));
    }

    public function update(Request $request, Opportunity $opportunity): JsonResponse
    {
        if ($opportunity->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }

        $validated = $request->validate([
            'title' => 'sometimes|string|max:255',
            'description' => 'sometimes|string',
            'is_active' => 'sometimes|boolean',
            'deadline' => 'nullable|date',
        ]);

        $opportunity->update($validated);
        return response()->json($opportunity);
    }

    public function destroy(Request $request, Opportunity $opportunity): JsonResponse
    {
        if ($opportunity->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }

        $opportunity->delete();
        return response()->json(['message' => 'Opportunité supprimée']);
    }
}