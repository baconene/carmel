<?php

namespace App\Support\Iws;

use InvalidArgumentException;

/**
 * Reads a Postman v2.1 collection back into IWS services and test cases, so a
 * collection written by PostmanExporter (or by hand in the same shape) can be
 * imported into the Tester with its assertions.
 *
 * - Each top-level folder is one IWS; its name is the IWS name. Requests at the
 *   top level go to a service named after the collection.
 * - The URL after {{baseUrl}} gives the rest_v2 parts: /rest/apis/{owner}/{category}/{uri...}/{operation}.
 *   When the service already exists, its own path is taken off the URL instead.
 * - Assertions are read from the test script lines PostmanExporter writes
 *   (pm.test(...) one per line); other script lines are ignored.
 * - The production-write guard in the pre-request script marks a case is_mutating.
 */
class PostmanImporter
{
    private const STR = '("(?:[^"\\\\]|\\\\.)*")';

    private const EXP = '("(?:[^"\\\\]|\\\\.)*"|pm\.variables\.replaceIn\("(?:[^"\\\\]|\\\\.)*"\))';

    private const RESERVED = ['baseUrl', 'username', 'password', 'isProduction', 'allowProductionWrites'];

    /** @param array<string, mixed> $doc */
    public static function isCollection(array $doc): bool
    {
        return isset($doc['info']['schema'], $doc['item'])
            && str_contains((string) $doc['info']['schema'], 'getpostman.com/json/collection/v2');
    }

    /**
     * @param  array<string, mixed>  $doc  decoded collection
     * @param  array<string, string>  $existingPaths  in_svc_name => computed path of services already in the Tester
     * @return array{services: list<array{service: array<string, mixed>, test_cases: list<array<string, mixed>>}>, variables: list<string>}
     */
    public static function import(array $doc, array $existingPaths = []): array
    {
        if (! self::isCollection($doc)) {
            throw new InvalidArgumentException('Not a Postman v2.1 collection (missing info.schema or item).');
        }

        $groups = [];
        $loose = [];
        foreach ((array) $doc['item'] as $node) {
            if (! is_array($node)) {
                continue;
            }
            if (isset($node['item']) && is_array($node['item'])) {
                $groups[] = [(string) ($node['name'] ?? ''), (string) ($node['description'] ?? ''), self::flatten($node['item'])];
            } elseif (isset($node['request'])) {
                $loose[] = $node;
            }
        }
        if ($loose !== []) {
            $groups[] = [(string) ($doc['info']['name'] ?? ''), '', $loose];
        }

        $services = [];
        $variables = [];
        foreach ($groups as [$name, $description, $items]) {
            $name = trim($name);
            if ($name === '' || ! preg_match('/^[A-Za-z0-9_\-]+$/', $name)) {
                throw new InvalidArgumentException("Folder \"{$name}\" is not an IWS name (letters, digits, _ and - only).");
            }

            $service = null;
            $cases = [];
            foreach ($items as $item) {
                [$case, $parts] = self::testCase($item, $existingPaths[$name] ?? null);
                $service ??= $parts;
                $cases[] = $case;
                self::collectVariables($case, $variables);
            }

            $services[] = [
                'service' => ['in_svc_name' => $name, 'description' => trim($description) ?: null] + ($service ?? []),
                'test_cases' => $cases,
            ];
        }

        return ['services' => $services, 'variables' => array_values(array_unique($variables))];
    }

    /**
     * @param  array<mixed>  $items
     * @return list<array<string, mixed>>
     */
    private static function flatten(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            if (isset($item['item']) && is_array($item['item'])) {
                $out = array_merge($out, self::flatten($item['item']));
            } elseif (isset($item['request'])) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private static function testCase(array $item, ?string $existingPath): array
    {
        $req = is_array($item['request']) ? $item['request'] : ['url' => (string) $item['request']];
        $raw = is_array($req['url'] ?? null) ? (string) ($req['url']['raw'] ?? '') : (string) ($req['url'] ?? '');
        [$pathPart, $queryPart] = array_pad(explode('?', $raw, 2), 2, '');
        $path = '/'.ltrim((string) preg_replace('#^\{\{baseUrl\}\}#', '', (string) $pathPart), '/');

        [$service, $operationUri] = self::splitPath($path, $existingPath);

        $query = [];
        foreach (array_filter(explode('&', (string) $queryPart)) as $pair) {
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            $query[rawurldecode($k)] = rawurldecode($v);
        }

        $headers = [];
        $contentType = null;
        foreach ((array) ($req['header'] ?? []) as $h) {
            if (! is_array($h) || ! empty($h['disabled'])) {
                continue;
            }
            $key = (string) ($h['key'] ?? '');
            if (strcasecmp($key, 'Content-Type') === 0) {
                $contentType = (string) ($h['value'] ?? '');
            } elseif (strcasecmp($key, 'Accept') !== 0 && $key !== '') {
                $headers[$key] = (string) ($h['value'] ?? '');
            }
        }

        $body = (string) ($req['body']['raw'] ?? '');
        $description = is_array($req['description'] ?? null) ? (string) ($req['description']['content'] ?? '') : (string) ($req['description'] ?? '');
        $operation = null;
        if (preg_match('/^IWS operation: (\S+)\s*$/m', $description, $m)) {
            $operation = $m[1];
            $description = trim((string) preg_replace('/\n*^IWS operation: \S+\s*$/m', '', $description));
        }

        $mutating = false;
        $assertions = [];
        foreach ((array) ($item['event'] ?? []) as $event) {
            $exec = $event['script']['exec'] ?? [];
            $lines = is_array($exec) ? array_map('strval', $exec) : explode("\n", (string) $exec);
            if (($event['listen'] ?? '') === 'prerequest' && str_contains(implode("\n", $lines), 'allowProductionWrites')) {
                $mutating = true;
            }
            if (($event['listen'] ?? '') === 'test') {
                foreach ($lines as $line) {
                    if (($a = self::assertion($line)) !== null) {
                        $assertions[] = $a;
                    }
                }
            }
        }

        return [[
            'name' => mb_substr(trim((string) ($item['name'] ?? $operationUri)), 0, 150),
            'operation_name' => $operation,
            'http_method' => strtoupper((string) ($req['method'] ?? 'GET')),
            'operation_uri' => $operationUri,
            'path_params' => null,
            'query_params' => $query ?: null,
            'headers' => $headers ?: null,
            'content_type' => $body !== '' ? ($contentType ?: IwsRequestBuilder::guessContentType($body)) : null,
            'body' => $body !== '' ? $body : null,
            'assertions' => $assertions,
            'is_mutating' => $mutating,
            'description' => $description !== '' ? $description : null,
        ], $service];
    }

    /** @return array{0: array<string, mixed>, 1: string} */
    private static function splitPath(string $path, ?string $existingPath): array
    {
        if ($existingPath !== null && $existingPath !== '/' && str_starts_with($path, rtrim($existingPath, '/').'/')) {
            return [[], substr($path, strlen(rtrim($existingPath, '/')))];
        }

        if (str_starts_with($path, '/rest/apis/')) {
            $seg = array_values(array_filter(explode('/', substr($path, strlen('/rest/apis/'))), fn ($s) => $s !== ''));
            if (count($seg) >= 3) {
                $op = array_pop($seg);

                return [[
                    'web_service_class' => 'REST',
                    'url_style' => 'rest_v2',
                    'owner_uri' => $seg[0],
                    'resource_category_uri' => $seg[1],
                    'uri_component' => implode('/', array_slice($seg, 2)) ?: null,
                ], '/'.$op];
            }
        }

        return [['web_service_class' => 'REST', 'url_style' => 'custom', 'custom_path' => $path], ''];
    }

    /** @return array<string, string>|null */
    public static function assertion(string $line): ?array
    {
        $line = trim($line);
        if (! str_starts_with($line, 'pm.test(')) {
            return null;
        }
        $s = self::STR;
        $e = self::EXP;

        if (preg_match('/^pm\.test\('.$s.',/', $line, $m) && str_starts_with((string) json_decode($m[1]), 'Status is ')) {
            return ['type' => 'status', 'expected' => substr((string) json_decode($m[1]), strlen('Status is '))];
        }
        if (preg_match('/responseTime\)\.to\.be\.below\((\d+)\)/', $line, $m)) {
            return ['type' => 'duration_max', 'expected' => (string) ((int) $m[1] - 1)];
        }
        if (preg_match('/pm\.response\.text\(\)\)\.to\.not\.include\('.$e.'\)/', $line, $m)) {
            return ['type' => 'body_not_contains', 'expected' => self::value($m[1])];
        }
        if (preg_match('/pm\.response\.text\(\)\)\.to\.include\('.$e.'\)/', $line, $m)) {
            return ['type' => 'body_contains', 'expected' => self::value($m[1])];
        }
        if (preg_match('/iwsPath\(json, '.$s.'\)\)\.to\.not\.equal\(undefined\)/', $line, $m)) {
            return ['type' => 'json_path_exists', 'target' => self::value($m[1])];
        }
        if (preg_match('/String\(iwsPath\(json, '.$s.'\)\)\)\.to\.eql\('.$e.'\)/', $line, $m)) {
            return ['type' => 'json_path_equals', 'target' => self::value($m[1]), 'expected' => self::value($m[2])];
        }
        if (preg_match('/var v = iwsPath\(json, '.$s.'\);.*\.to\.not\.eql\('.$e.'\)/', $line, $m)) {
            return ['type' => 'json_path_not_equals', 'target' => self::value($m[1]), 'expected' => self::value($m[2])];
        }
        if (preg_match('/to\.have\.header\('.$s.'\)/', $line, $m)) {
            return ['type' => 'header_exists', 'target' => self::value($m[1])];
        }
        if (preg_match('/xmlText\(pm\.response\.text\(\), '.$s.'\)\)\.to\.include\('.$e.'\)/', $line, $m)) {
            return ['type' => 'xml_contains', 'target' => self::value($m[1]), 'expected' => self::value($m[2])];
        }
        if (preg_match('/xmlText\(pm\.response\.text\(\), '.$s.'\)\)\.to\.not\.equal\(null\)/', $line, $m)) {
            return ['type' => 'xml_contains', 'target' => self::value($m[1])];
        }

        return null;
    }

    private static function value(string $literal): string
    {
        if (preg_match('/^pm\.variables\.replaceIn\((.*)\)$/s', $literal, $m)) {
            $literal = $m[1];
        }

        return (string) json_decode($literal);
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  list<string>  $variables
     */
    private static function collectVariables(array $case, array &$variables): void
    {
        $text = json_encode([$case['operation_uri'], $case['query_params'], $case['headers'], $case['body'], $case['assertions']]) ?: '';
        preg_match_all('/\{\{([A-Za-z0-9_.\-]+)\}\}/', $text, $m);
        foreach ($m[1] as $name) {
            if (! in_array($name, self::RESERVED, true)) {
                $variables[] = $name;
            }
        }
    }
}
