<?php

namespace Tests\Unit;

use App\Support\Iws\IwsAssertionEvaluator;
use App\Support\Iws\IwsRequestBuilder;
use App\Support\Iws\OpenApiImporter;
use App\Support\Iws\PostmanExporter;
use App\Support\Iws\PostmanImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IwsSupportTest extends TestCase
{
    /** @return array<string, array{0: array<string, string>, 1: string}> */
    public static function servicePaths(): array
    {
        return [
            'rest v2' => [['in_svc_name' => 'CM-MyAccounts', 'url_style' => 'rest_v2', 'owner_uri' => 'cm', 'resource_category_uri' => 'customer', 'uri_component' => '/myAccounts/'], '/rest/apis/cm/customer/myAccounts'],
            'rest v1' => [['in_svc_name' => 'CM-MyAccounts', 'url_style' => 'rest_v1'], '/rest/ouaf/api/iws/CM-MyAccounts'],
            'soap' => [['in_svc_name' => 'CM-MyAccounts', 'url_style' => 'soap'], '/webservices/CM-MyAccounts'],
            'custom' => [['in_svc_name' => 'X', 'url_style' => 'custom', 'custom_path' => '/soap/api/iws/X'], '/soap/api/iws/X'],
        ];
    }

    #[DataProvider('servicePaths')]
    public function test_service_paths(array $service, string $expected): void
    {
        $this->assertSame($expected, IwsRequestBuilder::servicePath($service));
    }

    public function test_build_substitutes_and_encodes(): void
    {
        $r = IwsRequestBuilder::build('/rest/apis/cm/customer/myAccounts', [
            'http_method' => 'get',
            'operation_uri' => '/{accountId}',
            'path_params' => ['accountId' => '{{accountId}}'],
            'query_params' => ['personId' => '{{personId}}'],
        ], ['baseUrl' => 'https://h/ouaf/', 'accountId' => '98', 'personId' => '12 34']);

        $this->assertSame('GET', $r['method']);
        $this->assertSame('https://h/ouaf/rest/apis/cm/customer/myAccounts/98?personId=12%2034', $r['url']);
        $this->assertSame('{{baseUrl}}/rest/apis/cm/customer/myAccounts/{{accountId}}?personId={{personId}}', $r['template_url']);
        $this->assertSame([], $r['unresolved']);
    }

    public function test_build_reports_unresolved_variables(): void
    {
        $r = IwsRequestBuilder::build('/x', ['http_method' => 'GET', 'headers' => ['X-A' => '{{nope}}']], ['baseUrl' => 'https://h']);
        $this->assertSame(['nope'], $r['unresolved']);
    }

    public function test_blank_path_param_is_reported_not_dropped(): void
    {
        $r = IwsRequestBuilder::build('/rest/apis/cm/customer/myAccounts', [
            'http_method' => 'GET',
            'operation_uri' => '/{accountId}/bills',
            'path_params' => ['accountId' => ''],
        ], ['baseUrl' => 'https://h/ouaf']);

        $this->assertSame('https://h/ouaf/rest/apis/cm/customer/myAccounts/{accountId}/bills', $r['url']);
        $this->assertSame(['{accountId}'], $r['unresolved']);
    }

    public function test_assertions(): void
    {
        $results = IwsAssertionEvaluator::evaluate([
            ['type' => 'status', 'expected' => '2xx'],
            ['type' => 'status', 'expected' => '404'],
            ['type' => 'json_path_equals', 'target' => '$.accounts[0].active', 'expected' => 'true'],
            ['type' => 'json_path_exists', 'target' => 'accounts[3]'],
            ['type' => 'body_not_contains', 'expected' => 'faultstring'],
            ['type' => 'duration_max', 'expected' => '100'],
        ], [
            'status' => 200,
            'headers' => ['content-type' => 'application/json'],
            'body' => '{"accounts":[{"active":true}]}',
            'duration_ms' => 250,
        ]);

        $this->assertSame([true, false, true, false, true, false], array_column($results, 'passed'));
    }

    public function test_json_path_not_equals_passes_when_missing_or_different(): void
    {
        $check = fn (string $body) => IwsAssertionEvaluator::evaluate(
            [['type' => 'json_path_not_equals', 'target' => 'errorInformation.isInError', 'expected' => 'true']],
            ['status' => 200, 'headers' => [], 'body' => $body, 'duration_ms' => 1],
        )[0]['passed'];

        $this->assertTrue($check('{"output":{}}'));
        $this->assertTrue($check('{"errorInformation":{"isInError":false}}'));
        $this->assertFalse($check('{"errorInformation":{"isInError":true}}'));
    }

    public function test_openapi_import_of_cm_myaccounts(): void
    {
        $spec = json_decode((string) file_get_contents(__DIR__.'/../../docs/iws/openapi/CM-MyAccounts.json'), true);
        $r = OpenApiImporter::import($spec);

        $this->assertSame('https://ccs-host.example.invalid/TENANT/DOMAIN/ccs', $r['base_url']);
        $this->assertSame(['cm', 'customers', 'accounts'], [$r['service']['owner_uri'], $r['service']['resource_category_uri'], $r['service']['uri_component']]);
        $this->assertCount(9, $r['test_cases']);

        $byOp = array_column($r['test_cases'], null, 'operation_name');
        $this->assertSame('/bills', $byOp['HistoricalBills']['operation_uri']);
        $this->assertSame(
            ['input' => ['accountId' => '{{accountId}}', 'startDt' => '{{startDt}}', 'endDt' => '{{endDt}}']],
            json_decode($byOp['HistoricalBills']['body'], true),
        );
        $this->assertSame(['input' => ['accountId' => '{{accountId}}']], json_decode($byOp['GetLinkedAccounts']['body'], true));
        $writes = array_values(array_map(fn ($c) => $c['operation_name'], array_filter($r['test_cases'], fn ($c) => $c['is_mutating'])));
        sort($writes);
        $this->assertSame(['UpdateDetails', 'UpdateEmailAddressAfterLinking', 'UpdateMailingAddress'], $writes);
        $this->assertContains(
            ['type' => 'json_path_not_equals', 'target' => 'errorInformation.isInError', 'expected' => 'true'],
            $byOp['AccountsAndServices']['assertions'],
        );
    }

    public function test_openapi_import_of_a_get_with_path_and_query_parameters(): void
    {
        $spec = json_decode((string) file_get_contents(__DIR__.'/../../docs/iws/openapi/C1-CustomerActivityHistory.json'), true);
        $r = OpenApiImporter::import($spec);

        $this->assertSame(['customer', 'interactions', 'customerActivityHistory'], [$r['service']['owner_uri'], $r['service']['resource_category_uri'], $r['service']['uri_component']]);
        $this->assertSame(['accountId', 'fromDateTime', 'toDateTime'], $r['variables']);

        $case = $r['test_cases'][0];
        $this->assertSame('GET', $case['http_method']);
        $this->assertSame('/{accountId}', $case['operation_uri']);
        $this->assertSame(['accountId' => '{{accountId}}'], $case['path_params']);
        // required query params only; optional ones are described, not sent blank
        $this->assertSame(['fromDateTime' => '{{fromDateTime}}', 'toDateTime' => '{{toDateTime}}'], $case['query_params']);
        $this->assertNull($case['body']);
        $this->assertStringContainsString('interactionCategories', (string) $case['description']);
        $this->assertStringContainsString('C1-GtCuAcHi', (string) $case['description']);
        // no "output" group in base-product responses: check the first response field instead
        $this->assertContains(['type' => 'json_path_exists', 'target' => 'accountId'], $case['assertions']);
        $this->assertNotContains(['type' => 'json_path_exists', 'target' => 'output'], $case['assertions']);
        $this->assertFalse($case['is_mutating']);
    }

    public function test_postman_guards_writes_on_production(): void
    {
        $collection = PostmanExporter::collection([[
            'in_svc_name' => 'X', 'path' => '/p', 'test_cases' => [
                ['name' => 'read', 'http_method' => 'POST', 'is_mutating' => false],
                ['name' => 'write', 'http_method' => 'POST', 'is_mutating' => true],
            ],
        ]]);
        $events = fn (int $i) => array_column($collection['item'][0]['item'][$i]['event'] ?? [], 'listen');

        $this->assertNotContains('prerequest', $events(0));
        $this->assertContains('prerequest', $events(1));
        $this->assertSame('true', array_column(PostmanExporter::environment(['name' => 'P', 'base_url' => 'https://h', 'is_production' => true])['values'], 'value', 'key')['isProduction']);
    }

    public function test_xml_assertion_ignores_namespaces(): void
    {
        $body = '<s:Envelope xmlns:s="x"><s:Body><cm:r xmlns:cm="y"><cm:accountId>123</cm:accountId></cm:r></s:Body></s:Envelope>';
        $results = IwsAssertionEvaluator::evaluate([['type' => 'xml_contains', 'target' => 'accountId', 'expected' => '123']], [
            'status' => 200, 'headers' => [], 'body' => $body, 'duration_ms' => 1,
        ]);

        $this->assertTrue($results[0]['passed']);
    }

    public function test_postman_environment_never_holds_a_password(): void
    {
        $env = PostmanExporter::environment(['name' => 'CARMEL-DEV', 'base_url' => 'https://h/ouaf/', 'username' => 'U', 'variables' => ['password' => 'leak', 'personId' => '1']]);
        $values = array_column($env['values'], 'value', 'key');

        $this->assertSame('https://h/ouaf', $values['baseUrl']);
        $this->assertSame('', $values['password']);
        $this->assertSame('1', $values['personId']);
    }

    public function test_postman_importer_reads_back_every_assertion_type(): void
    {
        $assertions = [
            ['type' => 'status', 'expected' => '200,4xx'],
            ['type' => 'duration_max', 'expected' => '5000'],
            ['type' => 'body_contains', 'expected' => 'Say "hi" {{name}}'],
            ['type' => 'body_not_contains', 'expected' => 'ORA-'],
            ['type' => 'json_path_exists', 'target' => 'output.list[0].id'],
            ['type' => 'json_path_equals', 'target' => 'output.accountId', 'expected' => '{{accountId}}'],
            ['type' => 'json_path_not_equals', 'target' => 'errorInformation.isInError', 'expected' => 'true'],
            ['type' => 'header_exists', 'target' => 'Content-Type'],
            ['type' => 'xml_contains', 'target' => 'accountId', 'expected' => '42'],
            ['type' => 'xml_contains', 'target' => 'personId'],
        ];

        $back = array_values(array_filter(array_map([PostmanImporter::class, 'assertion'], PostmanExporter::testScript($assertions))));

        $this->assertSame($assertions, $back);
    }
}
