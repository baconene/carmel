<?php

namespace App\Support\Iws;

/**
 * Evaluates test-case assertions against a captured response.
 *
 * Supported assertion types:
 *   status             expected: 200 | "2xx" | "200,201"
 *   duration_max       expected: milliseconds
 *   body_contains      expected: substring
 *   body_not_contains  expected: substring (e.g. "faultstring", "ERROR")
 *   json_path_exists   target:   dot path, e.g. accounts[0].accountId
 *   json_path_equals   target + expected (string compare; "true"/"false"/"null" honoured)
 *   json_path_not_equals  passes when the path is missing or differs (e.g. errorInformation.isInError != true)
 *   header_exists      target:   header name
 *   xml_contains       target:   element local-name, expected: optional text value
 */
class IwsAssertionEvaluator
{
    /**
     * @param  list<array<string, mixed>>  $assertions
     * @param  array{status: int|null, headers: array<string, string>, body: string, duration_ms: int|null}  $response
     * @return list<array{type: string, target: string|null, expected: string|null, actual: string|null, passed: bool, message: string}>
     */
    public static function evaluate(array $assertions, array $response): array
    {
        $results = [];
        $json = null;
        $jsonDecoded = false;

        foreach ($assertions as $assertion) {
            $type = (string) ($assertion['type'] ?? '');
            $target = isset($assertion['target']) && $assertion['target'] !== '' ? (string) $assertion['target'] : null;
            $expected = isset($assertion['expected']) && $assertion['expected'] !== '' ? (string) $assertion['expected'] : null;

            if (! $jsonDecoded && in_array($type, ['json_path_exists', 'json_path_equals', 'json_path_not_equals'], true)) {
                $json = json_decode($response['body'], true);
                $jsonDecoded = true;
            }

            [$passed, $actual, $message] = match ($type) {
                'status' => self::status($response['status'], $expected ?? '2xx'),
                'duration_max' => self::durationMax($response['duration_ms'], (int) ($expected ?? 0)),
                'body_contains' => self::contains($response['body'], $expected, true),
                'body_not_contains' => self::contains($response['body'], $expected, false),
                'json_path_exists' => self::jsonPath($json, $target, null, false),
                'json_path_equals' => self::jsonPath($json, $target, $expected, true),
                'json_path_not_equals' => self::jsonPathNot($json, $target, $expected),
                'header_exists' => self::header($response['headers'], $target),
                'xml_contains' => self::xml($response['body'], $target, $expected),
                default => [false, null, "Unknown assertion type '{$type}'"],
            };

            $results[] = [
                'type' => $type,
                'target' => $target,
                'expected' => $expected,
                'actual' => $actual,
                'passed' => $passed,
                'message' => $message,
            ];
        }

        return $results;
    }

    /** @return array{0: bool, 1: string|null, 2: string} */
    private static function status(?int $status, string $expected): array
    {
        if ($status === null) {
            return [false, null, 'No HTTP response received'];
        }

        foreach (array_map('trim', explode(',', $expected)) as $option) {
            if (preg_match('/^([1-5])xx$/i', $option, $m) && intdiv($status, 100) === (int) $m[1]) {
                return [true, (string) $status, "Status {$status} matches {$option}"];
            }
            if (ctype_digit($option) && (int) $option === $status) {
                return [true, (string) $status, "Status {$status}"];
            }
        }

        return [false, (string) $status, "Expected status {$expected}, got {$status}"];
    }

    /** @return array{0: bool, 1: string|null, 2: string} */
    private static function durationMax(?int $duration, int $max): array
    {
        if ($duration === null) {
            return [false, null, 'No timing captured'];
        }

        return $duration <= $max
            ? [true, (string) $duration, "{$duration} ms ≤ {$max} ms"]
            : [false, (string) $duration, "{$duration} ms exceeds {$max} ms"];
    }

    /** @return array{0: bool, 1: string|null, 2: string} */
    private static function contains(string $body, ?string $needle, bool $shouldContain): array
    {
        if ($needle === null) {
            return [false, null, 'No expected text given'];
        }

        $found = str_contains($body, $needle);
        $passed = $found === $shouldContain;
        $verb = $shouldContain ? 'contains' : 'does not contain';

        return [$passed, $found ? 'found' : 'not found', $passed
            ? "Body {$verb} \"{$needle}\""
            : ($shouldContain ? "Body is missing \"{$needle}\"" : "Body unexpectedly contains \"{$needle}\"")];
    }

    /** @return array{0: bool, 1: string|null, 2: string} */
    private static function jsonPath(mixed $json, ?string $path, ?string $expected, bool $compare): array
    {
        if ($path === null) {
            return [false, null, 'No JSON path given'];
        }
        if (! is_array($json)) {
            return [false, null, 'Response body is not JSON'];
        }

        [$exists, $value] = self::resolvePath($json, $path);
        if (! $exists) {
            return [false, null, "Path {$path} not found"];
        }

        $actual = self::stringify($value);
        if (! $compare) {
            return [true, $actual, "Path {$path} exists"];
        }

        return $actual === (string) $expected
            ? [true, $actual, "{$path} = {$actual}"]
            : [false, $actual, "{$path}: expected \"{$expected}\", got \"{$actual}\""];
    }

    /** @return array{0: bool, 1: string|null, 2: string} */
    private static function jsonPathNot(mixed $json, ?string $path, ?string $expected): array
    {
        if ($path === null) {
            return [false, null, 'No JSON path given'];
        }
        if (! is_array($json)) {
            return [false, null, 'Response body is not JSON'];
        }

        [$exists, $value] = self::resolvePath($json, $path);
        if (! $exists) {
            return [true, null, "{$path} not present"];
        }

        $actual = self::stringify($value);

        return $actual !== (string) $expected
            ? [true, $actual, "{$path} = {$actual} (not {$expected})"]
            : [false, $actual, "{$path} should not be {$expected}"];
    }

    /**
     * Resolve "a.b[0].c" (an optional leading "$." is ignored).
     *
     * @param  array<mixed>  $data
     * @return array{0: bool, 1: mixed}
     */
    public static function resolvePath(array $data, string $path): array
    {
        $path = preg_replace('/^\$\.?/', '', trim($path)) ?? '';
        if ($path === '') {
            return [true, $data];
        }

        preg_match_all('/[^.\[\]]+|\[(\d+)\]/', $path, $tokens, PREG_SET_ORDER);

        $current = $data;
        foreach ($tokens as $token) {
            // group 1 (an [index]) is only present when it matched
            $key = isset($token[1]) ? (int) $token[1] : $token[0];
            if (! is_array($current) || ! array_key_exists($key, $current)) {
                return [false, null];
            }
            $current = $current[$key];
        }

        return [true, $current];
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{0: bool, 1: string|null, 2: string}
     */
    private static function header(array $headers, ?string $name): array
    {
        if ($name === null) {
            return [false, null, 'No header name given'];
        }
        foreach ($headers as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                return [true, (string) $value, "Header {$name} present"];
            }
        }

        return [false, null, "Header {$name} missing"];
    }

    /** @return array{0: bool, 1: string|null, 2: string} */
    private static function xml(string $body, ?string $element, ?string $expected): array
    {
        if ($element === null) {
            return [false, null, 'No element name given'];
        }

        $previous = libxml_use_internal_errors(true);
        $doc = new \DOMDocument;
        $loaded = trim($body) !== '' && $doc->loadXML($body, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return [false, null, 'Response body is not XML'];
        }

        // local-name() so SOAP / OUAF namespaces don't get in the way
        $nodes = (new \DOMXPath($doc))->query(sprintf('//*[local-name()="%s"]', str_replace('"', '', $element)));
        if ($nodes === false || $nodes->length === 0) {
            return [false, null, "Element <{$element}> not found"];
        }

        $actual = trim((string) $nodes->item(0)?->nodeValue);
        if ($expected === null) {
            return [true, $actual, "Element <{$element}> found"];
        }

        foreach ($nodes as $node) {
            if (trim((string) $node->nodeValue) === $expected) {
                return [true, $expected, "<{$element}> = {$expected}"];
            }
        }

        return [false, $actual, "<{$element}>: expected \"{$expected}\", got \"{$actual}\""];
    }

    private static function stringify(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value),
        };
    }
}
