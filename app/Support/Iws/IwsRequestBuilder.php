<?php

namespace App\Support\Iws;

/**
 * Builds a concrete HTTP request for an IWS test case.
 *
 * Framework-free on purpose: takes plain arrays so it can be unit tested
 * without booting Laravel and reused by the Postman exporter.
 *
 * Substitution rules (Postman-compatible):
 *   {{name}}  environment variable (built-in: baseUrl)
 *   {name}    path parameter declared in the operation URI component
 */
class IwsRequestBuilder
{
    /**
     * @param  array<string, string>  $variables  environment variables incl. baseUrl
     * @param  array<string, mixed>  $testCase  http_method, operation_uri, path_params, query_params, headers, content_type, body
     * @param  array<string, string>  $defaultHeaders  environment-level headers
     * @return array{method: string, url: string, template_url: string, headers: array<string, string>, body: string|null, unresolved: list<string>}
     */
    public static function build(string $servicePath, array $testCase, array $variables, array $defaultHeaders = []): array
    {
        $templateUrl = self::templateUrl($servicePath, $testCase);

        $unresolved = [];
        // baseUrl goes in verbatim; every other value placed in the URL is encoded
        $url = str_replace('{{baseUrl}}', rtrim((string) ($variables['baseUrl'] ?? '{{baseUrl}}'), '/'), $templateUrl);
        $url = self::substitute($url, $variables, $unresolved, true);

        // path parameters left without a value
        $path = explode('?', $url, 2)[0];
        if (preg_match_all('/(?<!\{)\{([A-Za-z0-9_\-]+)\}(?!\})/', $path, $missing)) {
            foreach ($missing[1] as $name) {
                $unresolved[] = '{'.$name.'}';
            }
        }

        $headers = [];
        foreach (array_merge($defaultHeaders, (array) ($testCase['headers'] ?? [])) as $name => $value) {
            if (trim((string) $name) === '') {
                continue;
            }
            $headers[trim((string) $name)] = self::substitute((string) $value, $variables, $unresolved);
        }

        $method = strtoupper((string) ($testCase['http_method'] ?? 'GET'));
        $body = $testCase['body'] ?? null;
        $body = is_string($body) && trim($body) !== '' ? self::substitute($body, $variables, $unresolved) : null;

        if ($body !== null && ! self::hasHeader($headers, 'Content-Type')) {
            $headers['Content-Type'] = ($testCase['content_type'] ?? null) ?: self::guessContentType($body);
        }
        if (! self::hasHeader($headers, 'Accept')) {
            $headers['Accept'] = str_contains((string) ($headers['Content-Type'] ?? ''), 'xml')
                ? 'application/xml'
                : 'application/json';
        }

        return [
            'method' => $method,
            'url' => $url,
            'template_url' => $templateUrl,
            'headers' => $headers,
            'body' => $body,
            'unresolved' => array_values(array_unique($unresolved)),
        ];
    }

    /**
     * Path after {{baseUrl}} for a service (array of IwsService attributes).
     *
     *  rest_v2 : /rest/apis/{owner_uri}/{resource_category_uri}/{uri_component}
     *  rest_v1 : /rest/ouaf/api/iws/{IN_SVC_NAME}
     *  soap    : /webservices/{IN_SVC_NAME}
     *  custom  : /{custom_path}
     *
     * @param  array<string, mixed>  $s
     */
    public static function servicePath(array $s): string
    {
        $segments = match ($s['url_style'] ?? 'rest_v2') {
            'rest_v1' => ['rest/ouaf/api/iws', $s['in_svc_name']],
            'soap' => ['webservices', $s['in_svc_name']],
            'custom' => [$s['custom_path'] ?? ''],
            default => ['rest/apis', $s['owner_uri'] ?? '', $s['resource_category_uri'] ?? '', $s['uri_component'] ?? ''],
        };

        $segments = array_filter(array_map(fn ($x) => trim((string) $x, '/'), $segments), fn ($x) => $x !== '');

        return '/'.implode('/', $segments);
    }

    /**
     * URL with {{variables}} still in place, path params already applied.
     *
     * @param  array<string, mixed>  $testCase
     */
    public static function templateUrl(string $servicePath, array $testCase): string
    {
        $operationUri = trim((string) ($testCase['operation_uri'] ?? ''));
        $pathParams = (array) ($testCase['path_params'] ?? []);

        $operationUri = preg_replace_callback(
            '/(?<!\{)\{([A-Za-z0-9_\-]+)\}(?!\})/',
            // a blank value keeps the {placeholder} so build() can report it
            fn (array $m) => trim((string) ($pathParams[$m[1]] ?? '')) !== ''
                ? self::encodeKeepingVariables((string) $pathParams[$m[1]])
                : $m[0],
            $operationUri,
        );

        $url = '{{baseUrl}}'.'/'.ltrim($servicePath, '/');
        if ($operationUri !== '' && $operationUri !== '/') {
            $url = rtrim($url, '/').'/'.ltrim((string) $operationUri, '/');
        }

        $query = [];
        foreach ((array) ($testCase['query_params'] ?? []) as $key => $value) {
            if (trim((string) $key) === '') {
                continue;
            }
            $query[] = rawurlencode((string) $key).'='.self::encodeKeepingVariables((string) $value);
        }

        return $query ? $url.'?'.implode('&', $query) : $url;
    }

    /**
     * @param  array<string, string>  $variables
     * @param  list<string>  $unresolved
     */
    public static function substitute(string $text, array $variables, array &$unresolved = [], bool $urlEncode = false): string
    {
        return (string) preg_replace_callback(
            '/\{\{\s*([A-Za-z0-9_\-.]+)\s*\}\}/',
            function (array $m) use ($variables, &$unresolved, $urlEncode) {
                if (array_key_exists($m[1], $variables)) {
                    return $urlEncode ? rawurlencode((string) $variables[$m[1]]) : (string) $variables[$m[1]];
                }
                $unresolved[] = $m[1];

                return $m[0];
            },
            $text,
        );
    }

    /**
     * URL-encode a value but leave {{variable}} placeholders intact so they
     * can still be substituted (or exported to Postman as variables).
     */
    public static function encodeKeepingVariables(string $value): string
    {
        $parts = preg_split('/(\{\{\s*[A-Za-z0-9_\-.]+\s*\}\})/', $value, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$value];

        return implode('', array_map(
            fn (string $part) => preg_match('/^\{\{.*\}\}$/', $part) ? $part : rawurlencode($part),
            $parts,
        ));
    }

    public static function guessContentType(string $body): string
    {
        return str_starts_with(ltrim($body), '<') ? 'application/xml' : 'application/json';
    }

    /** @param array<string, string> $headers */
    private static function hasHeader(array $headers, string $name): bool
    {
        foreach (array_keys($headers) as $key) {
            if (strcasecmp((string) $key, $name) === 0) {
                return true;
            }
        }

        return false;
    }
}
