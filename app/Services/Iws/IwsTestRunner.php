<?php

namespace App\Services\Iws;

use App\Models\IwsEnvironment;
use App\Models\IwsService;
use App\Models\IwsTestCase;
use App\Models\IwsTestRun;
use App\Support\Iws\IwsAssertionEvaluator;
use App\Support\Iws\IwsRequestBuilder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Executes an IWS request from the Laravel backend (no CORS, credentials
 * never reach the browser) and records the run.
 */
class IwsTestRunner
{
    /** Stored response bodies are capped to keep the runs table sane. */
    public const MAX_STORED_BODY = 1_000_000;

    /**
     * @param  array<string, mixed>  $definition  test-case attributes (saved or ad-hoc from the editor)
     */
    public function run(
        IwsService $service,
        array $definition,
        IwsEnvironment $environment,
        ?IwsTestCase $testCase = null,
        ?int $userId = null,
    ): IwsTestRun {
        $request = IwsRequestBuilder::build(
            $service->computedPath(),
            $definition,
            $environment->resolvedVariables(),
            $environment->default_headers ?? [],
        );

        $status = null;
        $responseHeaders = [];
        $responseBody = '';
        $error = null;
        $started = hrtime(true);

        if ($request['unresolved'] !== []) {
            $error = 'Unresolved variables: '.implode(', ', $request['unresolved']);
        } else {
            try {
                $pending = Http::withHeaders($request['headers'])
                    ->timeout(max(1, $environment->timeout_seconds))
                    ->withOptions(['verify' => $environment->verify_ssl, 'http_errors' => false]);

                if (filled($environment->username)) {
                    $pending = $pending->withBasicAuth((string) $environment->username, (string) $environment->password);
                }

                if ($request['body'] !== null) {
                    $pending = $pending->withBody($request['body'], $request['headers']['Content-Type'] ?? 'application/json');
                }

                $response = $pending->send($request['method'], $request['url']);

                $status = $response->status();
                $responseBody = $response->body();
                foreach ($response->headers() as $name => $values) {
                    $responseHeaders[strtolower($name)] = implode(', ', (array) $values);
                }
            } catch (ConnectionException $e) {
                $error = 'Connection failed: '.$e->getMessage();
            } catch (Throwable $e) {
                $error = class_basename($e).': '.$e->getMessage();
            }
        }

        $durationMs = (int) round((hrtime(true) - $started) / 1_000_000);

        $variables = $environment->resolvedVariables();
        $assertions = array_map(function ($a) use ($variables) {
            foreach (['target', 'expected'] as $key) {
                if (isset($a[$key]) && is_string($a[$key])) {
                    $a[$key] = IwsRequestBuilder::substitute($a[$key], $variables);
                }
            }

            return $a;
        }, array_values((array) ($definition['assertions'] ?? [])));

        $assertionResults = IwsAssertionEvaluator::evaluate(
            $assertions,
            [
                'status' => $status,
                'headers' => $responseHeaders,
                'body' => $responseBody,
                'duration_ms' => $status === null ? null : $durationMs,
            ],
        );

        $passed = $error === null
            && $status !== null
            && collect($assertionResults)->every(fn (array $r) => $r['passed'])
            // with no assertions, a 2xx counts as a pass
            && ($assertionResults !== [] || ($status >= 200 && $status < 300));

        return IwsTestRun::create([
            'iws_test_case_id' => $testCase?->id,
            'iws_environment_id' => $environment->id,
            'user_id' => $userId,
            'http_method' => $request['method'],
            'url' => $request['url'],
            'request_headers' => $this->maskHeaders($request['headers'], filled($environment->username)),
            'request_body' => $request['body'],
            'status_code' => $status,
            'duration_ms' => $durationMs,
            'response_headers' => $responseHeaders,
            'response_body' => Str::limit($responseBody, self::MAX_STORED_BODY, "\n…[truncated]"),
            'error' => $error,
            'assertion_results' => $assertionResults,
            'passed' => $passed,
        ]);
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private function maskHeaders(array $headers, bool $basicAuth): array
    {
        foreach ($headers as $name => $value) {
            if (preg_match('/^(authorization|cookie|x-api-key)$/i', $name)) {
                $headers[$name] = '••••••';
            }
        }
        if ($basicAuth) {
            $headers['Authorization'] = 'Basic ••••••';
        }

        return $headers;
    }
}
