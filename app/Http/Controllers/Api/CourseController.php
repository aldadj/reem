<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class CourseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Course::with('user')->where('is_published', true);

        if ($request->has('category')) {
            $query->where('category', $request->category);
        }

        $courses = $query->latest()->paginate(12);
        return response()->json($courses);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            'category' => 'required|string',
            'price' => 'nullable|numeric|min:0',
            'is_published' => 'boolean',
        ]);

        $validated['user_id'] = $request->user()->id;
        $course = Course::create($validated);

        return response()->json($course, 201);
    }

    public function show(Course $course): JsonResponse
    {
        return response()->json($course->load('user'));
    }

    public function update(Request $request, Course $course): JsonResponse
    {
        if ($course->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }

        $validated = $request->validate([
            'title' => 'sometimes|string|max:255',
            'description' => 'sometimes|string',
            'category' => 'sometimes|string',
            'is_published' => 'sometimes|boolean',
        ]);

        $course->update($validated);
        return response()->json($course);
    }

    public function destroy(Request $request, Course $course): JsonResponse
    {
        if ($course->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }

        $course->delete();
        return response()->json(['message' => 'Cours supprimé']);
    }
}