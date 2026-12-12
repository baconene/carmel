<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Environment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings > Environments: the CCS environments the whole application uses,
 * and which one the signed-in user is currently working against.
 *
 * Connection settings only. The per-environment {{variables}} are edited in
 * the IWS API Tester and are never touched here.
 */
class EnvironmentController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('settings/Environments', [
            'environments' => Environment::ordered()->get(),
            'currentEnvironmentId' => Environment::current($request->user())?->id,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        $env = DB::transaction(function () use ($data) {
            if (! empty($data['is_default'])) {
                Environment::query()->update(['is_default' => false]);
            }

            return Environment::create($data);
        });

        return response()->json($env, 201);
    }

    public function update(Request $request, Environment $environment): JsonResponse
    {
        $data = $this->validated($request, $environment);

        // blank password = keep the stored one; clear_password = remove it
        if ($request->boolean('clear_password')) {
            $data['password'] = null;
        } elseif (blank($data['password'] ?? null)) {
            unset($data['password']);
        }

        DB::transaction(function () use ($data, $environment) {
            if (! empty($data['is_default'])) {
                Environment::whereKeyNot($environment->id)->update(['is_default' => false]);
            }
            $environment->update($data);
        });

        return response()->json($environment->fresh());
    }

    public function destroy(Environment $environment): JsonResponse
    {
        $environment->delete();

        return response()->json(['deleted' => true]);
    }

    /** Switch the environment the signed-in user is working against. */
    public function activate(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'environment_id' => ['required', 'integer', 'exists:environments,id'],
        ]);

        $request->user()->forceFill(['active_environment_id' => $validated['environment_id']])->save();

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json(Environment::findOrFail((int) $validated['environment_id'])->summary());
        }

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Environment $env = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('environments')->ignore($env?->id)],
            'base_url' => ['required', 'url:http,https', 'max:500'],
            'username' => ['nullable', 'string', 'max:100'],
            'password' => ['nullable', 'string', 'max:500'],
            'verify_ssl' => ['boolean'],
            'timeout_seconds' => ['integer', 'min:1', 'max:600'],
            'default_headers' => ['nullable', 'array'],
            'default_headers.*' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'is_default' => ['boolean'],
            'is_production' => ['boolean'],
        ]);
    }
}
