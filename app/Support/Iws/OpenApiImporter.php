<?php

namespace App\Support\Iws;

use InvalidArgumentException;

/**
 * Turns the OpenAPI document CCS produces for a REST IWS ("View Specification")
 * into an IWS service definition plus one starter test case per operation.
 *
 * - servers[0].url ".../rest/apis/{owner}/{category}/{uri}" gives the base URL
 *   and the rest_v2 URI parts.
 * - Each operation's request schema "input" group becomes a JSON body with
 *   {{variable}} placeholders (array items get "parent.field" names).
 * - Path parameters ("/{accountId}") and required query parameters become
 *   {{variables}} of the same name; optional query parameters are listed in
 *   the description so they can be added in the editor.
 * - Assertions: 200, no OUAF problem document, "output" present (or, for
 *   base-product APIs without an output group, the first response field), and
 *   errorInformation.isInError != true when the response schema has it.
 * - Operations whose id starts with Update/Create/Add/Delete/Remove/Link/Set/
 *   Cancel/Stop/Start are flagged is_mutating (guarded on production).
 */
class OpenApiImporter
{
    public const MUTATING_PREFIXES = ['update', 'create', 'add', 'delete', 'remove', 'link', 'set', 'cancel', 'stop', 'start', 'insert', 'save'];

    /**
     * @param  array<string, mixed>  $spec  decoded OpenAPI 3 document
     * @return array{service: array<string, mixed>, base_url: string|null, variables: list<string>, test_cases: list<array<string, mixed>>}
     */
    public static function import(array $spec, ?string $serviceName = null): array
    {
        if (! isset($spec['openapi'], $spec['paths']) || ! is_array($spec['paths'])) {
            throw new InvalidArgumentException('Not an OpenAPI 3 document (missing "openapi" or "paths").');
        }

        $name = $serviceName ?: trim((string) ($spec['info']['title'] ?? ''));
        if ($name === '' || ! preg_match('/^[A-Za-z0-9_\-]+$/', $name)) {
            throw new InvalidArgumentException('Cannot tell the IWS name from info.title; pass it explicitly.');
        }

        [$baseUrl, $service] = self::serviceFromServer((string) ($spec['servers'][0]['url'] ?? ''), $name);
        $service['description'] = trim((string) ($spec['info']['description'] ?? '')) ?: null;

        $schemas = (array) ($spec['components']['schemas'] ?? []);
        $variables = [];
        $cases = [];
        $i = 0;

        foreach ($spec['paths'] as $path => $operations) {
            foreach ((array) $operations as $method => $op) {
                if (! in_array(strtolower((string) $method), ['get', 'post', 'put', 'patch', 'delete'], true) || ! is_array($op)) {
                    continue;
                }
                $i++;
                $operationId = (string) ($op['operationId'] ?? trim((string) $path, '/'));
                $summary = trim((string) ($op['summary'] ?? $operationId));

                $requestSchema = self::resolve(
                    $op['requestBody']['content']['application/json']['schema'] ?? null,
                    $schemas,
                );
                $responseSchema = self::resolve(
                    $op['responses']['200']['content']['application/json']['schema'] ?? null,
                    $schemas,
                );

                $body = null;
                $input = $requestSchema['properties']['input'] ?? null;
                if (is_array($input)) {
                    $template = self::template(self::resolve($input, $schemas), $schemas, '', $variables);
                    $body = json_encode(['input' => $template ?: new \stdClass], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                }

                [$pathParams, $queryParams, $optionalQuery] = self::parameters((array) ($op['parameters'] ?? []), $variables);

                $assertions = [
                    ['type' => 'status', 'expected' => '200'],
                    ['type' => 'body_not_contains', 'expected' => 'problemType'],
                ];
                $responseFields = array_keys((array) ($responseSchema['properties'] ?? []));
                $mustHave = in_array('output', $responseFields, true) ? 'output' : ($responseFields[0] ?? null);
                if ($mustHave !== null) {
                    $assertions[] = ['type' => 'json_path_exists', 'target' => (string) $mustHave];
                }
                if (isset($responseSchema['properties']['errorInformation'])) {
                    $assertions[] = ['type' => 'json_path_not_equals', 'target' => 'errorInformation.isInError', 'expected' => 'true'];
                }

                $mutating = self::isMutating($operationId);
                $cases[] = [
                    'name' => sprintf('%02d %s%s', $i, $summary, $mutating ? ' [writes]' : ''),
                    'operation_name' => $operationId,
                    'http_method' => strtoupper((string) $method),
                    'operation_uri' => '/'.ltrim((string) $path, '/'),
                    'path_params' => $pathParams ?: null,
                    'query_params' => $queryParams ?: null,
                    'content_type' => $body !== null ? 'application/json' : null,
                    'body' => $body,
                    'assertions' => $assertions,
                    'is_mutating' => $mutating,
                    'description' => trim(implode("\n", array_filter([
                        $summary !== $operationId ? $summary : null,
                        trim((string) ($op['description'] ?? '')) ?: null,
                        isset($requestSchema['xml']['name'])
                            ? 'Internal schema: '.$requestSchema['xml']['name']
                            : (isset($responseSchema['xml']['name']) ? 'Internal schema: '.$responseSchema['xml']['name'] : null),
                        $optionalQuery ? 'Optional query parameters: '.implode('; ', $optionalQuery) : null,
                        $mutating ? 'Writes data: blocked on production environments unless you confirm.' : null,
                    ]))) ?: null,
                ];
            }
        }

        return [
            'service' => $service,
            'base_url' => $baseUrl,
            'variables' => array_values(array_unique($variables)),
            'test_cases' => $cases,
        ];
    }

    /**
     * Path parameters and required query parameters become {{name}}; optional
     * query parameters are only described (a blank one would still be sent).
     *
     * @param  array<mixed>  $parameters
     * @param  list<string>  $variables
     * @return array{0: array<string, string>, 1: array<string, string>, 2: list<string>}
     */
    private static function parameters(array $parameters, array &$variables): array
    {
        $path = [];
        $query = [];
        $optional = [];

        foreach ($parameters as $param) {
            if (! is_array($param) || ! isset($param['name'], $param['in'])) {
                continue;
            }
            $name = (string) $param['name'];

            if ($param['in'] === 'path') {
                $path[$name] = '{{'.$name.'}}';
                $variables[] = $name;
            } elseif ($param['in'] === 'query' && ! empty($param['required'])) {
                $query[$name] = '{{'.$name.'}}';
                $variables[] = $name;
            } elseif ($param['in'] === 'query') {
                $example = isset($param['example']) ? ' (e.g. '.$param['example'].')' : '';
                $optional[] = $name.$example;
            }
        }

        return [$path, $query, $optional];
    }

    public static function isMutating(string $operationId): bool
    {
        $id = strtolower($operationId);
        foreach (self::MUTATING_PREFIXES as $prefix) {
            if (str_starts_with($id, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: string|null, 1: array<string, mixed>}
     */
    private static function serviceFromServer(string $url, string $name): array
    {
        $service = [
            'in_svc_name' => $name,
            'web_service_class' => 'REST',
            'url_style' => 'rest_v2',
            'owner_uri' => null,
            'resource_category_uri' => null,
            'uri_component' => null,
            'custom_path' => null,
        ];

        if ($url === '') {
            return [null, $service];
        }

        // drop a default :443 / :80 so the base URL reads the way people type it
        $url = (string) preg_replace('#^(https://[^/:]+):443(?=/|$)#', '$1', $url);
        $url = (string) preg_replace('#^(http://[^/:]+):80(?=/|$)#', '$1', $url);

        $pos = strpos($url, '/rest/apis/');
        if ($pos === false) {
            $parts = parse_url($url);
            $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
            $service['url_style'] = 'custom';
            $service['custom_path'] = (string) ($parts['path'] ?? '');

            return [$origin, $service];
        }

        $segments = array_values(array_filter(explode('/', substr($url, $pos + strlen('/rest/apis/')))));
        $service['owner_uri'] = $segments[0] ?? null;
        $service['resource_category_uri'] = $segments[1] ?? null;
        $service['uri_component'] = implode('/', array_slice($segments, 2)) ?: null;

        return [rtrim(substr($url, 0, $pos), '/'), $service];
    }

    /**
     * @param  array<string, mixed>|null  $schema
     * @param  array<string, mixed>  $schemas
     * @return array<string, mixed>
     */
    private static function resolve(?array $schema, array $schemas, int $depth = 0): array
    {
        if ($schema === null) {
            return [];
        }
        if (isset($schema['$ref']) && $depth < 10) {
            $key = substr((string) $schema['$ref'], strrpos((string) $schema['$ref'], '/') + 1);

            return self::resolve($schemas[$key] ?? null, $schemas, $depth + 1);
        }

        return $schema;
    }

    /**
     * Placeholder value tree for a schema node.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $schemas
     * @param  list<string>  $variables
     */
    private static function template(array $schema, array $schemas, string $prefix, array &$variables, int $depth = 0): mixed
    {
        if ($depth > 6) {
            return null;
        }

        $type = $schema['type'] ?? (isset($schema['properties']) ? 'object' : 'string');

        if ($type === 'object') {
            $out = [];
            foreach ((array) ($schema['properties'] ?? []) as $key => $child) {
                // OUAF schemas often carry an error field in the input group; it's not something you send
                if (preg_match('/^error/i', (string) $key)) {
                    continue;
                }
                $out[$key] = self::template(self::resolve((array) $child, $schemas), $schemas, $prefix === '' ? (string) $key : $prefix.'.'.$key, $variables, $depth + 1);
            }

            return $out;
        }

        if ($type === 'array') {
            $item = self::resolve((array) ($schema['items'] ?? []), $schemas);

            return [self::template($item, $schemas, $prefix, $variables, $depth + 1)];
        }

        // leaf: one {{variable}} per field; nested names keep their parent ("updates.object")
        $variables[] = $prefix;

        return '{{'.$prefix.'}}';
    }
}
