<?php

namespace Tests\Feature;

use App\Models\Environment;
use App\Models\IwsService;
use App\Models\IwsTestCase;
use App\Models\IwsTestRun;
use App\Models\User;
use App\Support\Iws\IwsRequestBuilder;
use Database\Seeders\IwsTesterSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class IwsTesterTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/tools/iws-tester/api';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
    }

    private function env(array $overrides = []): Environment
    {
        return Environment::create($overrides + [
            'name' => 'CARMEL-DEV',
            'base_url' => 'https://ccs.test/ouaf/',
            'username' => 'SYSUSER',
            'password' => 's3cret',
            'variables' => ['personId' => '1234567890'],
        ]);
    }

    private function service(): IwsService
    {
        return IwsService::create([
            'in_svc_name' => 'CM-MyAccounts',
            'web_service_class' => 'REST',
            'url_style' => 'rest_v2',
            'owner_uri' => 'cm',
            'resource_category_uri' => 'customer',
            'uri_component' => 'myAccounts',
        ]);
    }

    public function test_guests_cannot_reach_the_tester(): void
    {
        $this->get(route('iws-tester'))->assertRedirect(route('login'));
        $this->getJson(self::API.'/bootstrap')->assertUnauthorized();
    }

    public function test_page_and_bootstrap_load_for_authenticated_users(): void
    {
        $this->seed(IwsTesterSeeder::class);
        $this->actingAs(User::factory()->create());

        $this->get(route('iws-tester'))->assertOk();

        $this->getJson(self::API.'/bootstrap')
            ->assertOk()
            // ordered by name: C1-CustomerActivityHistory, then CM-MyAccounts
            ->assertJsonPath('services.0.in_svc_name', 'C1-CustomerActivityHistory')
            ->assertJsonPath('services.0.computed_path', '/rest/apis/customer/interactions/customerActivityHistory')
            ->assertJsonCount(4, 'services.0.test_cases')
            ->assertJsonPath('services.1.in_svc_name', 'CM-MyAccounts')
            ->assertJsonPath('services.1.computed_path', '/rest/apis/cm/customers/accounts')
            ->assertJsonCount(42, 'services.1.test_cases')
            ->assertJsonCount(2, 'environments');
    }

    public function test_seeder_is_idempotent(): void
    {
        $this->seed(IwsTesterSeeder::class);
        $this->seed(IwsTesterSeeder::class);

        $this->assertSame(2, IwsService::count());
        $this->assertSame(46, IwsTestCase::count());
        $this->assertSame(8, IwsTestCase::where('is_mutating', true)->count());
        $this->assertTrue(Environment::where('name', 'CARMEL-PROD')->value('is_production'));
        $this->assertSame(2, Environment::count());
    }

    public function test_reseeding_adds_new_variables_without_touching_existing_values(): void
    {
        $env = $this->env(['name' => 'CARMEL-TEST', 'variables' => ['accountId' => '1589809888']]);

        $this->seed(IwsTesterSeeder::class);

        $vars = $env->fresh()->variables;
        $this->assertSame('1589809888', $vars['accountId']);
        $this->assertSame('2026-01-01T00:00:00-05:00', $vars['fromDateTime']);
        $this->assertArrayHasKey('toDateTime', $vars);
    }

    public function test_get_service_with_path_and_query_parameters_resolves_its_url(): void
    {
        $this->seed(IwsTesterSeeder::class);
        $this->actingAs(User::factory()->create());

        $service = IwsService::where('in_svc_name', 'C1-CustomerActivityHistory')->firstOrFail();
        $env = Environment::where('name', 'CARMEL-TEST')->firstOrFail();
        $env->update(['base_url' => 'https://ccs.test/T/D/ccs', 'variables' => ['accountId' => '1589809888'] + $env->variables]);
        $case = $service->testCases()->orderBy('order')->firstOrFail();

        $this->postJson(self::API.'/preview', [
            'environment_id' => $env->id,
            'service_id' => $service->id,
            'definition' => $case->toArray(),
        ])->assertOk()->assertJsonPath(
            'url',
            'https://ccs.test/T/D/ccs/rest/apis/customer/interactions/customerActivityHistory/1589809888'
                .'?fromDateTime=2026-01-01T00%3A00%3A00-05%3A00&toDateTime=2026-12-31T23%3A59%3A59-05%3A00',
        )->assertJsonPath('method', 'GET');
    }

    public function test_visualize_page_renders_a_run(): void
    {
        $this->actingAs(User::factory()->create());
        $env = $this->env();
        $run = IwsTestRun::create([
            'iws_environment_id' => $env->id,
            'http_method' => 'GET',
            'url' => 'https://ccs.test/ouaf/rest/apis/customer/interactions/customerActivityHistory/1',
            'status_code' => 200,
            'duration_ms' => 120,
            'response_headers' => ['content-type' => 'application/json'],
            'response_body' => '{"accountId":"1","interactions":[]}',
            'passed' => true,
        ]);

        $this->get("/tools/iws-tester/runs/{$run->id}/visualize")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('IwsVisualize')
                ->where('run.id', $run->id)
                ->where('run.environment.name', 'CARMEL-DEV')
                ->where('run.response_body', '{"accountId":"1","interactions":[]}'));
    }

    private function runOn(Environment $env): IwsTestRun
    {
        return IwsTestRun::create([
            'iws_environment_id' => $env->id,
            'http_method' => 'POST',
            'url' => rtrim($env->base_url, '/').'/rest/apis/cm/customers/accounts/accountsAndServices',
            'status_code' => 200,
            'response_body' => '{"output":{"links":[{"rel":"bills","href":"/rest/apis/cm/customers/accounts/bills?accountId=1"}]}}',
            'passed' => true,
        ]);
    }

    public function test_follow_link_calls_a_relative_get_link_on_the_runs_environment(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $env = $this->env(['base_url' => 'https://ccs.test/T/D/ccs']);
        $run = $this->runOn($env);

        Http::fake(['ccs.test/*' => Http::response(['output' => ['billData' => [['billId' => '1']]]], 200)]);

        $this->postJson(self::API."/runs/{$run->id}/follow", [
            'href' => '/rest/apis/cm/customers/accounts/bills?accountId=1',
        ])->assertOk()
            ->assertJsonPath('status_code', 200)
            ->assertJsonPath('http_method', 'GET')
            ->assertJsonPath('environment.name', 'CARMEL-DEV');

        Http::assertSent(fn (Request $r) => $r->method() === 'GET'
            && $r->url() === 'https://ccs.test/T/D/ccs/rest/apis/cm/customers/accounts/bills?accountId=1'
            && $r->hasHeader('Authorization'));
        $this->assertSame(2, IwsTestRun::count());
    }

    public function test_follow_link_accepts_absolute_links_under_the_base_url(): void
    {
        $this->actingAs(User::factory()->create());
        $env = $this->env(['base_url' => 'https://ccs.test/T/D/ccs']);
        Http::fake(['ccs.test/*' => Http::response('{}', 200)]);

        $this->postJson(self::API."/runs/{$this->runOn($env)->id}/follow", [
            'href' => 'https://ccs.test/T/D/ccs/rest/apis/cm/customers/accounts/payments',
        ])->assertOk();

        Http::assertSent(fn (Request $r) => $r->url() === 'https://ccs.test/T/D/ccs/rest/apis/cm/customers/accounts/payments');
    }

    public function test_follow_post_link_sends_input_from_the_parent_run_plus_link_fields(): void
    {
        $this->actingAs(User::factory()->create());
        $env = $this->env(['base_url' => 'https://ccs.test/T/D/ccs']);
        $run = $this->runOn($env);
        $run->update(['request_body' => '{"input":{"accountId":"1589809888","startDt":""}}']);
        Http::fake(['ccs.test/*' => Http::response(['output' => ['paymentData' => []]], 200)]);

        $followed = $this->postJson(self::API."/runs/{$run->id}/follow", [
            'href' => '/rest/apis/cm/customers/accounts/payments',
            'method' => 'POST',
            'fields' => ['billId' => '651909230071'],
        ])->assertOk()->assertJsonPath('http_method', 'POST')->json();

        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r->url() === 'https://ccs.test/T/D/ccs/rest/apis/cm/customers/accounts/payments'
            && $r->data() === ['input' => ['billId' => '651909230071', 'accountId' => '1589809888']]);

        // a POST link followed from that result inherits the same input
        $this->postJson(self::API."/runs/{$followed['id']}/follow", [
            'href' => '/rest/apis/cm/customers/accounts/getLinkedAccounts',
            'method' => 'POST',
        ])->assertOk();
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/getLinkedAccounts')
            && ($r->data()['input']['accountId'] ?? null) === '1589809888');
    }

    public function test_follow_post_link_takes_input_from_a_get_runs_query(): void
    {
        $this->actingAs(User::factory()->create());
        $env = $this->env(['base_url' => 'https://ccs.test/T/D/ccs']);
        $run = IwsTestRun::create([
            'iws_environment_id' => $env->id,
            'http_method' => 'GET',
            'url' => 'https://ccs.test/T/D/ccs/rest/apis/cm/customers/accounts/getAccountBills?accountId=42',
            'passed' => true,
        ]);
        Http::fake(['ccs.test/*' => Http::response('{}', 200)]);

        $this->postJson(self::API."/runs/{$run->id}/follow", [
            'href' => '/rest/apis/cm/customers/accounts/payments', 'method' => 'POST',
        ])->assertOk();

        Http::assertSent(fn (Request $r) => $r->data() === ['input' => ['accountId' => '42']]);
    }

    public function test_follow_link_refuses_operations_that_write(): void
    {
        $this->actingAs(User::factory()->create());
        $run = $this->runOn($this->env(['base_url' => 'https://ccs.test/T/D/ccs']));
        Http::fake();

        $this->postJson(self::API."/runs/{$run->id}/follow", [
            'href' => '/rest/apis/cm/customers/accounts/updateEmailAfterLink', 'method' => 'POST',
        ])->assertStatus(422);
        $this->postJson(self::API."/runs/{$run->id}/follow", [
            'href' => '/rest/apis/cm/customers/accounts/payments', 'method' => 'DELETE',
        ])->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_follow_link_never_sends_credentials_to_another_host(): void
    {
        $this->actingAs(User::factory()->create());
        $run = $this->runOn($this->env(['base_url' => 'https://ccs.test/T/D/ccs']));
        Http::fake();

        foreach ([
            'https://evil.test/rest/apis/x',
            '//evil.test/rest/apis/x',
            'https://ccs.test/OTHER/ccs/rest/apis/x',
            '/rest/apis/../../admin',
        ] as $href) {
            $this->postJson(self::API."/runs/{$run->id}/follow", ['href' => $href])
                ->assertStatus(422);
        }

        Http::assertNothingSent();
    }

    public function test_visualize_requires_login(): void
    {
        $run = IwsTestRun::create(['http_method' => 'GET', 'url' => 'https://x.test', 'passed' => false]);

        $this->get("/tools/iws-tester/runs/{$run->id}/visualize")->assertRedirect(route('login'));
    }

    public function test_tester_edits_only_the_variables_of_an_environment(): void
    {
        $this->actingAs(User::factory()->create());
        $env = $this->env();

        $this->putJson(self::API."/environments/{$env->id}/variables", [
            'variables' => ['personId' => '999', 'accountId' => '42'],
            'base_url' => 'https://evil.test', // ignored: connection settings live in Settings
        ])->assertOk()->assertJsonPath('variables.accountId', '42');

        $fresh = $env->fresh();
        $this->assertSame(['personId' => '999', 'accountId' => '42'], $fresh->variables);
        $this->assertSame('https://ccs.test/ouaf/', $fresh->base_url);
    }

    public function test_bootstrap_reports_the_users_current_environment(): void
    {
        $user = User::factory()->create();
        $this->env(['is_default' => true]);
        $test = $this->env(['name' => 'CARMEL-TEST']);
        $user->forceFill(['active_environment_id' => $test->id])->save();

        $this->actingAs($user)->getJson(self::API.'/bootstrap')
            ->assertOk()
            ->assertJsonPath('current_environment_id', $test->id);
    }

    public function test_run_calls_ccs_with_basic_auth_and_records_a_passing_run(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $env = $this->env();
        $service = $this->service();

        Http::fake([
            'ccs.test/*' => Http::response(['accounts' => [['accountId' => '9876543210']]], 200),
        ]);

        $this->postJson(self::API.'/run', [
            'environment_id' => $env->id,
            'service_id' => $service->id,
            'definition' => [
                'http_method' => 'GET',
                'query_params' => ['personId' => '{{personId}}'],
                'assertions' => [
                    ['type' => 'status', 'expected' => '200'],
                    ['type' => 'json_path_equals', 'target' => 'accounts[0].accountId', 'expected' => '9876543210'],
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('passed', true)
            ->assertJsonPath('status_code', 200)
            ->assertJsonPath('url', 'https://ccs.test/ouaf/rest/apis/cm/customer/myAccounts?personId=1234567890')
            ->assertJsonPath('request_headers.Authorization', 'Basic ••••••');

        Http::assertSent(fn (Request $r) => $r->method() === 'GET'
            && $r->url() === 'https://ccs.test/ouaf/rest/apis/cm/customer/myAccounts?personId=1234567890'
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('SYSUSER:s3cret')));

        $this->assertDatabaseHas('iws_test_runs', ['user_id' => $user->id, 'passed' => true]);
    }

    public function test_failed_assertion_marks_run_failed(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake(['*' => Http::response('<faultstring>boom</faultstring>', 500)]);

        $this->postJson(self::API.'/run', [
            'environment_id' => $this->env()->id,
            'service_id' => $this->service()->id,
            'definition' => [
                'http_method' => 'POST',
                'body' => '{"personId":"{{personId}}"}',
                'assertions' => [
                    ['type' => 'status', 'expected' => '2xx'],
                    ['type' => 'body_not_contains', 'expected' => 'faultstring'],
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('passed', false)
            ->assertJsonPath('assertion_results.0.passed', false)
            ->assertJsonPath('assertion_results.1.passed', false)
            ->assertJsonPath('request_body', '{"personId":"1234567890"}');
    }

    public function test_unresolved_variables_block_the_call(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake();

        $this->postJson(self::API.'/run', [
            'environment_id' => $this->env()->id,
            'service_id' => $this->service()->id,
            'definition' => ['http_method' => 'GET', 'query_params' => ['accountId' => '{{accountId}}']],
        ])->assertOk()
            ->assertJsonPath('passed', false)
            ->assertJsonPath('error', 'Unresolved variables: accountId');

        Http::assertNothingSent();
    }

    public function test_connection_failures_are_recorded(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake(fn () => throw new ConnectionException('Could not resolve host'));

        $this->postJson(self::API.'/run', [
            'environment_id' => $this->env()->id,
            'service_id' => $this->service()->id,
            'definition' => ['http_method' => 'GET'],
        ])->assertOk()
            ->assertJsonPath('passed', false)
            ->assertJsonPath('status_code', null);

        $this->assertStringContainsString('Could not resolve host', IwsTestRun::first()->error);
    }

    public function test_run_service_executes_every_saved_case(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seed(IwsTesterSeeder::class);
        $env = Environment::where('name', 'CARMEL-TEST')->first();
        $env->update(['base_url' => 'https://ccs.test/tenant/test/ccs']);

        Http::fake(['*' => Http::response(['output' => ['accountId' => '1']], 200)]);

        $this->postJson(self::API.'/services/'.IwsService::first()->id.'/run', ['environment_id' => $env->id])
            ->assertOk()
            ->assertJsonPath('total', 42)
            ->assertJsonCount(0, 'skipped');

        Http::assertSentCount(42);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r->url() === 'https://ccs.test/tenant/test/ccs/rest/apis/cm/customers/accounts/accountsAndServices');
    }

    public function test_run_all_on_production_skips_write_operations(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seed(IwsTesterSeeder::class);
        $prod = Environment::where('name', 'CARMEL-PROD')->first();

        Http::fake(['*' => Http::response(['output' => []], 200)]);

        $this->postJson(self::API.'/services/'.IwsService::first()->id.'/run', ['environment_id' => $prod->id])
            ->assertOk()
            ->assertJsonPath('total', 34)
            ->assertJsonCount(8, 'skipped');

        Http::assertSentCount(34);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/update'));
    }

    public function test_single_write_on_production_needs_confirmation(): void
    {
        $this->actingAs(User::factory()->create());
        $prod = $this->env(['name' => 'CARMEL-PROD', 'is_production' => true]);
        $service = $this->service();
        $case = IwsTestCase::create([
            'iws_service_id' => $service->id, 'name' => 'Update mailing address', 'http_method' => 'POST',
            'operation_uri' => '/updateMailingAddress', 'body' => '{"input":{}}', 'is_mutating' => true,
        ]);
        Http::fake(['*' => Http::response(['output' => ['updateFlg' => 'Y']], 200)]);

        // unticking the flag in the editor doesn't bypass the saved flag
        $payload = [
            'environment_id' => $prod->id,
            'service_id' => $service->id,
            'test_case_id' => $case->id,
            'definition' => ['http_method' => 'POST', 'operation_uri' => '/updateMailingAddress', 'body' => '{"input":{}}', 'is_mutating' => false],
        ];

        $this->postJson(self::API.'/run', $payload)
            ->assertStatus(409)
            ->assertJsonPath('requires_confirmation', true);
        Http::assertNothingSent();

        $this->postJson(self::API.'/run', $payload + ['confirm_production_write' => true])
            ->assertOk()
            ->assertJsonPath('passed', true);
        Http::assertSentCount(1);
    }

    public function test_openapi_import_creates_service_cases_and_variables(): void
    {
        $this->actingAs(User::factory()->create());
        $env = $this->env(['variables' => ['accountId' => '42']]);
        $spec = file_get_contents(base_path('docs/iws/openapi/CM-MyAccounts.json'));

        $this->postJson(self::API.'/services/import-openapi', ['spec' => $spec])
            ->assertOk()
            ->assertJsonPath('service.in_svc_name', 'CM-MyAccounts')
            ->assertJsonPath('service.computed_path', '/rest/apis/cm/customers/accounts')
            ->assertJsonCount(9, 'added')
            ->assertJsonPath('base_url', 'https://ccs-host.example.invalid/TENANT/DOMAIN/ccs');

        $vars = $env->fresh()->variables;
        $this->assertSame('42', $vars['accountId']);
        $this->assertArrayHasKey('lastFourId', $vars);
        $this->assertArrayNotHasKey('errorMessage', $vars);

        // re-import keeps existing (possibly edited) cases
        IwsTestCase::where('operation_name', 'HistoricalBills')->update(['body' => '{"edited":true}']);
        $this->postJson(self::API.'/services/import-openapi', ['spec' => $spec])
            ->assertOk()
            ->assertJsonCount(0, 'added');
        $this->assertSame('{"edited":true}', IwsTestCase::where('operation_name', 'HistoricalBills')->value('body'));

        $this->postJson(self::API.'/services/import-openapi', ['spec' => '{"not":"openapi"}'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('spec');
    }

    public function test_test_case_crud_and_duplicate(): void
    {
        $this->actingAs(User::factory()->create());
        $service = $this->service();

        $id = $this->postJson(self::API.'/test-cases', [
            'iws_service_id' => $service->id,
            'name' => 'Happy path',
            'http_method' => 'GET',
            'assertions' => [['type' => 'status', 'expected' => '200']],
        ])->assertCreated()->json('id');

        $this->postJson(self::API.'/test-cases', [
            'iws_service_id' => $service->id, 'name' => 'Happy path', 'http_method' => 'GET',
        ])->assertUnprocessable()->assertJsonValidationErrors('name');

        $this->postJson(self::API."/test-cases/{$id}/duplicate")->assertCreated()->assertJsonPath('name', 'Happy path (copy)');

        $this->putJson(self::API."/test-cases/{$id}", [
            'iws_service_id' => $service->id, 'name' => 'Happy path', 'http_method' => 'POST',
            'assertions' => [['type' => 'bogus']],
        ])->assertUnprocessable()->assertJsonValidationErrors('assertions.0.type');

        $this->deleteJson(self::API."/test-cases/{$id}")->assertOk();
        $this->assertSame(1, IwsTestCase::count());
    }

    public function test_postman_export_never_contains_the_password(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seed(IwsTesterSeeder::class);
        $env = Environment::first();
        $env->update(['password' => 'super-secret']);

        $collection = $this->getJson(self::API.'/export/postman/collection?inline=1')
            ->assertOk()
            ->assertJsonPath('info.schema', 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json')
            ->assertJsonPath('auth.type', 'basic')
            ->assertJsonPath('item.0.name', 'C1-CustomerActivityHistory')
            ->assertJsonCount(4, 'item.0.item')
            ->assertJsonPath('item.1.name', 'CM-MyAccounts')
            ->assertJsonCount(42, 'item.1.item')
            ->json();

        $environment = $this->getJson(self::API."/export/postman/environments/{$env->id}?inline=1")->assertOk()->json();

        $this->assertStringNotContainsString('super-secret', json_encode($collection).json_encode($environment));

        $this->get(self::API.'/export/postman/collection')
            ->assertOk()
            ->assertDownload('Carmel-IWS.postman_collection.json');
    }

    public function test_export_command_writes_files_from_seed(): void
    {
        $dir = 'storage/framework/testing/postman-'.uniqid();

        $this->artisan('iws:export-postman', ['--from-seed' => true, '--path' => $dir])->assertSuccessful();

        $this->assertFileExists(base_path($dir.'/Carmel-IWS.postman_collection.json'));
        $this->assertFileExists(base_path($dir.'/carmel-test.postman_environment.json'));
        $this->assertFileExists(base_path($dir.'/carmel-prod.postman_environment.json'));

        File::deleteDirectory(base_path($dir));
    }

    public function test_postman_collection_import_round_trips_cases_and_assertions(): void
    {
        $this->actingAs(User::factory()->create());
        $env = $this->env(['variables' => ['accountId' => '42']]);
        $seed = require database_path('data/iws_tester_seed.php');
        $collection = (string) file_get_contents(base_path('postman/Carmel-IWS.postman_collection.json'));

        $this->postJson(self::API.'/services/import-openapi', ['spec' => $collection])
            ->assertOk()
            ->assertJsonCount(2, 'services')
            ->assertJsonPath('services.0.in_svc_name', 'CM-MyAccounts')
            ->assertJsonPath('services.0.computed_path', '/rest/apis/cm/customers/accounts')
            ->assertJsonPath('services.1.computed_path', '/rest/apis/customer/interactions/customerActivityHistory');

        $expected = collect($seed['services'])->flatMap(fn ($s) => $s['test_cases'])->keyBy('name');
        $this->assertSame($expected->count(), IwsTestCase::count());

        foreach (IwsTestCase::all() as $case) {
            $want = $expected[$case->name];
            // path parameters come back already in the operation URI, as {{variables}}
            $this->assertSame(IwsRequestBuilder::templateUrl('', $want), IwsRequestBuilder::templateUrl('', $case->toArray()), $case->name);
            $this->assertSame((bool) $want['is_mutating'], (bool) $case->is_mutating, $case->name);
            $this->assertSame(
                array_map(fn ($a) => array_filter($a, fn ($v) => $v !== ''), $want['assertions']),
                array_map(fn ($a) => array_filter($a, fn ($v) => $v !== ''), $case->assertions),
                $case->name,
            );
        }

        $sec = IwsTestCase::where('name', 'like', 'SEC-08%')->firstOrFail();
        $this->assertSame('SecondaryUser', $sec->operation_name);
        $this->assertStringContainsString('{{secLinkedAcctId}}', (string) $sec->body);

        $vars = $env->fresh()->variables;
        $this->assertSame('42', $vars['accountId']);
        $this->assertArrayHasKey('acdAcctHomeEmail', $vars);
        $this->assertArrayHasKey('secPersonId', $vars);
        $this->assertArrayNotHasKey('baseUrl', $vars);

        // re-import adds nothing
        $this->postJson(self::API.'/services/import-openapi', ['spec' => $collection])
            ->assertOk()
            ->assertJsonCount(0, 'added');

        $this->postJson(self::API.'/services/import-openapi', ['spec' => json_encode(['info' => ['schema' => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json'], 'item' => [['name' => 'bad name!', 'item' => []]]])])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('spec');
    }

    public function test_recent_changes_collection_matches_the_seed(): void
    {
        $recent = json_decode((string) file_get_contents(base_path('postman/CM-MyAccounts-recent-changes.postman_collection.json')), true);
        $names = array_column($recent['item'][0]['item'], 'name');

        $this->assertSame('CM-MyAccounts', $recent['item'][0]['name']);
        $this->assertCount(28, $names);
        foreach (['ACD-' => 11, 'LAL-' => 5, 'SEC-' => 12] as $prefix => $n) {
            $this->assertCount($n, array_filter($names, fn ($x) => str_starts_with($x, $prefix)));
        }
        $this->assertStringNotContainsString('oracleindustry.com', json_encode($recent));
    }
}
