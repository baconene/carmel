<?php

namespace App\Http\Controllers;

use App\Models\Environment;
use App\Models\IwsService;
use App\Models\IwsTestCase;
use App\Models\IwsTestRun;
use App\Services\Iws\IwsTestRunner;
use App\Support\Iws\IwsRequestBuilder;
use App\Support\Iws\OpenApiImporter;
use App\Support\Iws\PostmanExporter;
use App\Support\Iws\PostmanImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class IwsTesterController extends Controller
{
    public function __construct(private readonly IwsTestRunner $runner) {}

    /** Everything the tester page needs in one call. */
    public function bootstrap(Request $request): JsonResponse
    {
        return response()->json([
            'environments' => Environment::ordered()->get(),
            'current_environment_id' => Environment::current($request->user())?->id,
            'services' => IwsService::with('testCases')->orderBy('in_svc_name')->get()
                ->map(fn (IwsService $s) => $s->toArray() + ['computed_path' => $s->computedPath()]),
            'runs' => $this->recentRuns(),
            'meta' => [
                'url_styles' => IwsService::URL_STYLES,
                'methods' => IwsTestCase::METHODS,
                'assertion_types' => IwsTestCase::ASSERTION_TYPES,
            ],
        ]);
    }

    // ---- Environment variables ----------------------------------------
    // Environments are managed in Settings > Environments. The tester only
    // edits the {{variables}} each environment carries.

    public function updateVariables(Request $request, Environment $environment): JsonResponse
    {
        $data = $request->validate([
            'variables' => ['nullable', 'array'],
            'variables.*' => ['nullable', 'string', 'max:2000'],
        ]);

        $environment->update(['variables' => $data['variables'] ?? []]);

        return response()->json($environment->fresh());
    }

    // ---- Services -----------------------------------------------------

    public function storeService(Request $request): JsonResponse
    {
        $service = IwsService::create($this->validateService($request));

        return response()->json($service->load('testCases')->toArray() + ['computed_path' => $service->computedPath()], 201);
    }

    public function updateService(Request $request, IwsService $service): JsonResponse
    {
        $service->update($this->validateService($request, $service));

        return response()->json($service->load('testCases')->toArray() + ['computed_path' => $service->computedPath()]);
    }

    public function destroyService(IwsService $service): JsonResponse
    {
        $service->delete();

        return response()->json(['deleted' => true]);
    }

    // ---- Test cases ---------------------------------------------------

    public function storeTestCase(Request $request): JsonResponse
    {
        $data = $this->validateTestCase($request);

        return response()->json(IwsTestCase::create($data), 201);
    }

    public function updateTestCase(Request $request, IwsTestCase $testCase): JsonResponse
    {
        $testCase->update($this->validateTestCase($request, $testCase));

        return response()->json($testCase->fresh());
    }

    public function duplicateTestCase(IwsTestCase $testCase): JsonResponse
    {
        $copy = $testCase->replicate();
        $base = $testCase->name.' (copy)';
        $name = $base;
        $i = 2;
        while (IwsTestCase::where('iws_service_id', $testCase->iws_service_id)->where('name', $name)->exists()) {
            $name = $base.' '.$i++;
        }
        $copy->name = $name;
        $copy->save();

        return response()->json($copy, 201);
    }

    public function destroyTestCase(IwsTestCase $testCase): JsonResponse
    {
        $testCase->delete();

        return response()->json(['deleted' => true]);
    }

    // ---- Execution ----------------------------------------------------

    /**
     * Run a request. The editor sends its current (possibly unsaved) definition,
     * so you can try changes before saving them.
     */
    public function run(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'environment_id' => ['required', 'integer', 'exists:environments,id'],
            'service_id' => ['required', 'integer', 'exists:iws_services,id'],
            'test_case_id' => ['nullable', 'integer', 'exists:iws_test_cases,id'],
            'definition' => ['required', 'array'],
        ]);

        $definition = validator($validated['definition'], $this->testCaseRules(false))->validate();
        $environment = Environment::findOrFail((int) $validated['environment_id']);
        $testCase = isset($validated['test_case_id']) ? IwsTestCase::find((int) $validated['test_case_id']) : null;

        // the saved flag counts too, so unticking it in the editor can't skip the guard
        $mutating = ! empty($definition['is_mutating']) || (bool) $testCase?->is_mutating;
        if ($environment->is_production && $mutating && ! $request->boolean('confirm_production_write')) {
            return response()->json([
                'message' => "This request writes data and {$environment->name} is a production environment. Confirm to send it.",
                'requires_confirmation' => true,
            ], 409);
        }

        $run = $this->runner->run(
            IwsService::findOrFail((int) $validated['service_id']),
            $definition,
            $environment,
            $testCase,
            $request->user()?->id,
        );

        return response()->json($run->load('testCase:id,name', 'environment:id,name'));
    }

    /** Run every saved test case of a service against one environment. */
    public function runService(Request $request, IwsService $service): JsonResponse
    {
        $validated = $request->validate([
            'environment_id' => ['required', 'integer', 'exists:environments,id'],
        ]);
        $environment = Environment::findOrFail((int) $validated['environment_id']);

        // never run write operations against production in a bulk run
        [$skipped, $cases] = $service->testCases->partition(
            fn (IwsTestCase $case) => $environment->is_production && $case->is_mutating,
        );

        $runs = $cases->map(fn (IwsTestCase $case) => $this->runner->run(
            $service,
            $case->toArray(),
            $environment,
            $case,
            $request->user()?->id,
        )->load('testCase:id,name', 'environment:id,name'));

        return response()->json([
            'total' => $runs->count(),
            'passed' => $runs->where('passed', true)->count(),
            'skipped' => $skipped->pluck('name')->values(),
            'runs' => $runs->values(),
        ]);
    }

    /**
     * Import a REST IWS OpenAPI document (CCS "View Specification" JSON), or a
     * Postman v2.1 collection (one folder per IWS, assertions in the test scripts).
     * Creates or updates the service, adds test cases whose names don't exist
     * yet (edited ones are left alone) and adds any new variable names, empty,
     * to every environment.
     */
    public function importOpenApi(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'spec' => ['required', 'string', 'max:5000000'],
            'in_svc_name' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9_\-]+$/'],
        ]);

        $spec = json_decode($validated['spec'], true);
        if (! is_array($spec)) {
            return response()->json(['message' => 'The file is not valid JSON.', 'errors' => ['spec' => ['The file is not valid JSON.']]], 422);
        }

        if (PostmanImporter::isCollection($spec)) {
            return $this->importCollection($spec);
        }

        try {
            $imported = OpenApiImporter::import($spec, $validated['in_svc_name'] ?? null);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['spec' => [$e->getMessage()]]], 422);
        }

        $result = DB::transaction(function () use ($imported) {
            $service = IwsService::firstOrNew(['in_svc_name' => $imported['service']['in_svc_name']]);
            $service->fill(array_filter($imported['service'], fn ($v) => $v !== null) + ['web_service_class' => 'REST'])->save();

            $added = [];
            $order = (int) $service->testCases()->max('order');
            foreach ($imported['test_cases'] as $case) {
                if ($service->testCases()->where('name', $case['name'])->exists()) {
                    continue;
                }
                $service->testCases()->create($case + ['order' => ++$order]);
                $added[] = $case['name'];
            }

            foreach (Environment::all() as $env) {
                $vars = $env->variables ?? [];
                foreach ($imported['variables'] as $name) {
                    $vars[$name] ??= '';
                }
                $env->update(['variables' => $vars]);
            }

            return ['service' => $service->fresh('testCases'), 'added' => $added];
        });

        return response()->json([
            'service' => $result['service']->toArray() + ['computed_path' => $result['service']->computedPath()],
            'added' => $result['added'],
            'base_url' => $imported['base_url'],
            'variables' => $imported['variables'],
            'environments' => Environment::ordered()->get(),
        ]);
    }

    /**
     * Same rules as the OpenAPI import: services are created or kept, only test
     * cases whose names are new are added, new variable names are added empty.
     *
     * @param  array<string, mixed>  $doc
     */
    private function importCollection(array $doc): JsonResponse
    {
        $paths = IwsService::all()->mapWithKeys(fn (IwsService $s) => [$s->in_svc_name => $s->computedPath()])->all();

        try {
            $imported = PostmanImporter::import($doc, $paths);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['spec' => [$e->getMessage()]]], 422);
        }

        $result = DB::transaction(function () use ($imported) {
            $services = [];
            $added = [];
            foreach ($imported['services'] as $group) {
                $service = IwsService::firstOrNew(['in_svc_name' => $group['service']['in_svc_name']]);
                if (! $service->exists) {
                    $service->fill(array_filter($group['service'], fn ($v) => $v !== null) + ['web_service_class' => 'REST', 'url_style' => 'rest_v2'])->save();
                }

                $order = (int) $service->testCases()->max('order');
                foreach ($group['test_cases'] as $case) {
                    if ($service->testCases()->where('name', $case['name'])->exists()) {
                        continue;
                    }
                    $service->testCases()->create($case + ['order' => ++$order]);
                    $added[] = $service->in_svc_name.' / '.$case['name'];
                }
                $services[] = $service->load('testCases');
            }

            foreach (Environment::all() as $env) {
                $vars = $env->variables ?? [];
                foreach ($imported['variables'] as $name) {
                    $vars[$name] ??= '';
                }
                $env->update(['variables' => $vars]);
            }

            return ['services' => $services, 'added' => $added];
        });

        $services = array_map(fn (IwsService $s) => $s->toArray() + ['computed_path' => $s->computedPath()], $result['services']);

        return response()->json([
            'service' => $services[0] ?? null,
            'services' => $services,
            'added' => $result['added'],
            'base_url' => null,
            'variables' => $imported['variables'],
            'environments' => Environment::ordered()->get(),
        ]);
    }

    /** Resolve the URL/headers without sending anything (for the preview line). */
    public function preview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'environment_id' => ['nullable', 'integer', 'exists:environments,id'],
            'service_id' => ['required', 'integer', 'exists:iws_services,id'],
            'definition' => ['required', 'array'],
        ]);

        $service = IwsService::findOrFail((int) $validated['service_id']);
        $env = isset($validated['environment_id']) ? Environment::find((int) $validated['environment_id']) : null;

        return response()->json(IwsRequestBuilder::build(
            $service->computedPath(),
            $validated['definition'],
            $env?->resolvedVariables() ?? [],
            $env->default_headers ?? [],
        ));
    }

    public function runs(Request $request): JsonResponse
    {
        return response()->json($this->recentRuns(
            $request->integer('test_case_id') ?: null,
            $request->integer('environment_id') ?: null,
        ));
    }

    /**
     * Call a link found in a run's response against the same environment and
     * record it as a new run. Only links on that environment's own CCS
     * (relative, or same host under its base URL) are followed, so the OUAF
     * credentials never go to another host.
     *
     * GET links are called as they are. POST links follow the CCS REST
     * convention of an {"input": {...}} body: the input of the run the link
     * came from (its body input, or its query parameters) plus the link's own
     * id fields, so e.g. a payments link inherits the accountId. Operations
     * whose name says they write (update, delete, …) are refused.
     */
    public function followLink(Request $request, IwsTestRun $run): JsonResponse
    {
        $validated = $request->validate([
            'href' => ['required', 'string', 'max:2000'],
            'method' => ['nullable', Rule::in(['GET', 'POST'])],
            'fields' => ['nullable', 'array'],
            'fields.*' => ['nullable', 'string', 'max:2000'],
        ]);
        $method = $validated['method'] ?? 'GET';

        $environment = $run->environment ?? Environment::current($request->user());
        if (! $environment) {
            return response()->json(['message' => 'No environment to call the link on.'], 422);
        }

        $target = $this->linkTarget($validated['href'], $environment->base_url);
        if (is_string($target)) {
            return response()->json(['message' => $target, 'errors' => ['href' => [$target]]], 422);
        }
        [$path, $query] = $target;

        $operation = (string) Str::of($path)->rtrim('/')->afterLast('/');
        if (OpenApiImporter::isMutating($operation)) {
            $message = "{$operation} writes data, so it isn't called from here. Open it in the tester to send it on purpose.";

            return response()->json(['message' => $message, 'errors' => ['href' => [$message]]], 422);
        }

        $body = null;
        if ($method === 'POST') {
            $fields = array_map(fn ($v) => (string) $v, array_filter((array) ($validated['fields'] ?? []), fn ($v) => $v !== null && $v !== ''));
            $body = json_encode(['input' => ($fields + $this->inputOf($run)) ?: new \stdClass], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }

        // a throwaway service whose path is the link's path; the run isn't tied to a test case
        $service = new IwsService(['url_style' => 'custom', 'custom_path' => $path]);

        $followed = $this->runner->run(
            $service,
            [
                'http_method' => $method,
                'operation_uri' => '',
                'query_params' => $query,
                'content_type' => $body !== null ? 'application/json' : null,
                'body' => $body,
                'assertions' => [['type' => 'status', 'expected' => '200']],
            ],
            $environment,
            null,
            $request->user()?->id,
        );

        return response()->json($followed->load('environment:id,name'));
    }

    /**
     * The scalar input a run was called with: its JSON body's "input" group,
     * else its query parameters. Passed on to POST links followed from it.
     *
     * @return array<string, string>
     */
    private function inputOf(IwsTestRun $run): array
    {
        $source = [];
        $decoded = json_decode((string) $run->request_body, true);
        if (is_array($decoded) && is_array($decoded['input'] ?? null)) {
            $source = $decoded['input'];
        } else {
            parse_str((string) parse_url($run->url, PHP_URL_QUERY), $source);
        }

        $input = [];
        foreach ($source as $key => $value) {
            if (is_scalar($value) && (string) $value !== '') {
                $input[(string) $key] = (string) $value;
            }
        }

        return $input;
    }

    /**
     * Path (relative to the environment base URL) and query of a link, or an
     * error message when the link points somewhere else.
     *
     * @return array{0: string, 1: array<string, string>}|string
     */
    private function linkTarget(string $href, string $baseUrl): array|string
    {
        $href = trim($href);
        $parts = parse_url($href);
        if ($parts === false) {
            return 'That link is not a valid URL.';
        }

        $base = parse_url($baseUrl) ?: [];
        $basePath = '/'.trim((string) ($base['path'] ?? ''), '/');

        if (isset($parts['scheme']) || isset($parts['host'])) {
            $sameHost = strcasecmp((string) ($parts['host'] ?? ''), (string) ($base['host'] ?? '')) === 0
                && ($parts['port'] ?? null) === ($base['port'] ?? null);
            if (! $sameHost) {
                return 'Only links on this environment\'s CCS host are called.';
            }
        }

        $path = '/'.ltrim(rawurldecode((string) ($parts['path'] ?? '')), '/');
        if (preg_match('#(^|/)\.\.?(/|$)#', $path)) {
            return 'Links with "." or ".." segments are not called.';
        }

        // links may carry the base path (/TENANT/DOMAIN/ccs/rest/...) or start at /rest/...
        if ($basePath !== '/' && str_starts_with($path.'/', $basePath.'/')) {
            $path = substr($path, strlen($basePath)) ?: '/';
        } elseif (isset($parts['host'])) {
            return 'Only links under this environment\'s base URL are called.';
        }

        $raw = [];
        parse_str((string) ($parts['query'] ?? ''), $raw);
        $query = [];
        foreach ($raw as $key => $value) {
            if (is_string($value)) {
                $query[(string) $key] = $value;
            }
        }

        return [$path, $query];
    }

    /** Full-page visual view of one run's response (Tester > Visualize). */
    public function visualize(IwsTestRun $run): InertiaResponse
    {
        $run->load([
            'testCase:id,name,iws_service_id',
            'testCase.service:id,in_svc_name',
            'environment:id,name,is_production',
        ]);

        return Inertia::render('IwsVisualize', ['run' => $run]);
    }

    public function showRun(IwsTestRun $run): JsonResponse
    {
        return response()->json($run->load('testCase:id,name', 'environment:id,name'));
    }

    // ---- Postman export -----------------------------------------------

    public function exportCollection(Request $request): StreamedResponse|JsonResponse
    {
        $query = IwsService::with('testCases')->orderBy('in_svc_name');
        if ($request->filled('service_id')) {
            $query->whereKey($request->integer('service_id'));
        }

        $collection = PostmanExporter::collection(
            $query->get()->map(fn (IwsService $s) => [
                'in_svc_name' => $s->in_svc_name,
                'description' => $s->description,
                'path' => $s->computedPath(),
                'test_cases' => $s->testCases->map->toArray()->all(),
            ])->all(),
        );

        return $this->jsonDownload($collection, 'Carmel-IWS.postman_collection.json', $request->boolean('inline'));
    }

    public function exportEnvironment(Request $request, Environment $environment): StreamedResponse|JsonResponse
    {
        return $this->jsonDownload(
            PostmanExporter::environment($environment->only(['name', 'base_url', 'username', 'variables', 'is_production'])),
            Str::slug($environment->name).'.postman_environment.json',
            $request->boolean('inline'),
        );
    }

    // ---- Helpers ------------------------------------------------------

    /** @return Collection<int, IwsTestRun> */
    private function recentRuns(?int $testCaseId = null, ?int $environmentId = null)
    {
        return IwsTestRun::with('testCase:id,name', 'environment:id,name')
            ->when($testCaseId, fn ($q) => $q->where('iws_test_case_id', $testCaseId))
            ->when($environmentId, fn ($q) => $q->where('iws_environment_id', $environmentId))
            ->latest('id')
            ->limit(50)
            ->get(['id', 'iws_test_case_id', 'iws_environment_id', 'http_method', 'url', 'status_code', 'duration_ms', 'passed', 'error', 'created_at']);
    }

    /** @param array<string, mixed> $payload */
    private function jsonDownload(array $payload, string $filename, bool $inline): StreamedResponse|JsonResponse
    {
        if ($inline) {
            return response()->json($payload);
        }

        return response()->streamDownload(
            fn () => print (json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
            $filename,
            ['Content-Type' => 'application/json'],
        );
    }

    /** @return array<string, mixed> */
    private function validateService(Request $request, ?IwsService $service = null): array
    {
        return $request->validate([
            'in_svc_name' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_\-]+$/', Rule::unique('iws_services')->ignore($service?->id)],
            'description' => ['nullable', 'string', 'max:255'],
            'web_service_class' => ['required', Rule::in(['REST', 'SOAP'])],
            'url_style' => ['required', Rule::in(IwsService::URL_STYLES)],
            'owner_uri' => ['nullable', 'string', 'max:100'],
            'resource_category_uri' => ['nullable', 'string', 'max:100'],
            'uri_component' => ['nullable', 'string', 'max:200'],
            'custom_path' => ['nullable', 'string', 'max:500', 'required_if:url_style,custom'],
            'notes' => ['nullable', 'string', 'max:10000'],
        ]);
    }

    /** @return array<string, mixed> */
    private function validateTestCase(Request $request, ?IwsTestCase $case = null): array
    {
        $serviceId = $request->input('iws_service_id', $case?->iws_service_id);

        // specific rules first: `+` keeps the left-hand key
        return $request->validate([
            'iws_service_id' => ['required', 'integer', 'exists:iws_services,id'],
            'name' => [
                'required', 'string', 'max:150',
                Rule::unique('iws_test_cases')->where('iws_service_id', $serviceId)->ignore($case?->id),
            ],
        ] + $this->testCaseRules(true));
    }

    /** @return array<string, mixed> */
    private function testCaseRules(bool $persisted): array
    {
        return [
            'name' => [$persisted ? 'required' : 'nullable', 'string', 'max:150'],
            'operation_name' => ['nullable', 'string', 'max:100'],
            'http_method' => ['required', Rule::in(IwsTestCase::METHODS)],
            'operation_uri' => ['nullable', 'string', 'max:500'],
            'path_params' => ['nullable', 'array'],
            'path_params.*' => ['nullable', 'string', 'max:500'],
            'query_params' => ['nullable', 'array'],
            'query_params.*' => ['nullable', 'string', 'max:2000'],
            'headers' => ['nullable', 'array'],
            'headers.*' => ['nullable', 'string', 'max:2000'],
            'content_type' => ['nullable', 'string', 'max:100'],
            'body' => ['nullable', 'string', 'max:2000000'],
            'assertions' => ['nullable', 'array'],
            'assertions.*.type' => ['required', Rule::in(IwsTestCase::ASSERTION_TYPES)],
            'assertions.*.target' => ['nullable', 'string', 'max:500'],
            'assertions.*.expected' => ['nullable', 'string', 'max:2000'],
            'is_mutating' => ['boolean'],
            'description' => ['nullable', 'string', 'max:5000'],
            'order' => ['integer'],
        ];
    }
}
