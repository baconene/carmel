<?php

namespace App\Http\Controllers;

use App\Models\Tool;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ToolController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(
            Tool::active()
                ->orderBy('order')
                ->orderBy('name')
                ->get()
                ->map(fn (Tool $tool) => $this->present($tool)),
        );
    }

    public function search(Request $request): JsonResponse
    {
        $query = $request->string('q')->toString();

        if (blank($query)) {
            return $this->index();
        }

        return response()->json(
            Tool::active()
                ->search($query)
                ->orderBy('order')
                ->orderBy('name')
                ->get()
                ->map(fn (Tool $tool) => $this->present($tool)),
        );
    }

    public function store(Request $request): Tool
    {
        $validated = $request->validate([
            'name' => 'required|string|unique:tools',
            'slug' => 'required|string|unique:tools',
            'description' => 'nullable|string',
            'icon' => 'nullable|string',
            'route' => 'required|string',
            'category' => 'required|string',
        ]);

        return Tool::create($validated);
    }

    /** @return array<string, mixed> */
    private function present(Tool $tool): array
    {
        return [
            'id' => $tool->id,
            'name' => $tool->name,
            'slug' => $tool->slug,
            'description' => $tool->description,
            'icon' => $tool->icon,
            'route' => $tool->route,
            'category' => $tool->category,
        ];
    }
}
