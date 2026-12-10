<?php

namespace Tests\Feature;

use App\Models\IwsEnvironment;
use App\Models\IwsService;
use App\Models\IwsTestCase;
use App\Models\IwsTestRun;
use App\Models\User;
use Database\Seeders\IwsTesterSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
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

    private function env(array $overrides = []): IwsEnvironment
    {
        return IwsEnvironment::create($overrides + [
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
            ->assertJsonPath('services.0.in_svc_name', 'CM-MyAccounts')
            ->assertJsonPath('services.0.computed_path', '/rest/apis/cm/customers/accounts')
            ->assertJsonCount(14, 'services.0.test_cases')
            ->assertJsonCount(2, 'environments');
    }

    public function test_seeder_is_idempotent(): void
    {
        $this->seed(IwsTesterSeeder::class);
        $this->seed(IwsTesterSeeder::class);

        $this->assertSame(1, IwsService::count());
        $this->assertSame(14, IwsTestCase::count());
        $this->assertSame(3, IwsTestCase::where('is_mutating', true)->count());
        $this->assertTrue(IwsEnvironment::where('name', 'CARMEL-PROD')->value('is_production'));
        $this->assertSame(2, IwsEnvironment::count());
    }

    public function test_environment_password_is_encrypted_hidden_and_preserved(): void
    {
        $this->actingAs(User::factory()->create());

        $id = $this->postJson(self::API.'/environments', [
            'name' => 'CARMEL-TEST',
            'base_url' => 'https://ccs.test/ouaf',
            'username' => 'SYSUSER',
            'password' => 'p@ss',
        ])->assertCreated()
            ->assertJsonMissingPath('password')
            ->assertJsonPath('has_password', true)
            ->json('id');

        $raw = DB::table('iws_environments')->where('id', $id)->value('password');
        $this->assertNotSame('p@ss', $raw);
        $this->assertSame('p@ss', IwsEnvironment::find($id)->password);

        // blank password keeps the stored one
        $this->putJson(self::API."/environments/{$id}", [
            'name' => 'CARMEL-TEST', 'base_url' => 'https://ccs.test/ouaf', 'username' => 'OTHER', 'password' => '',
        ])->assertOk()->assertJsonPath('has_password', true);
        $this->assertSame('p@ss', IwsEnvironment::find($id)->password);

        // explicit clear
        $this->putJson(self::API."/environments/{$id}", [
            'name' => 'CARMEL-TEST', 'base_url' => 'https://ccs.test/ouaf', 'clear_password' => true,
        ])->assertOk()->assertJsonPath('has_password', false);
    }

    public function test_only_one_default_environment(): void
    {
        $this->actingAs(User::factory()->create());
        $a = $this->env(['is_default' => true]);

        $this->postJson(self::API.'/environments', [
            'name' => 'CARMEL-TEST', 'base_url' => 'https://ccs.test/ouaf', 'is_default' => true,
        ])->assertCreated();

        $this->assertFalse($a->fresh()->is_default);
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
        $env = IwsEnvironment::where('name', 'CARMEL-TEST')->first();
        $env->update(['base_url' => 'https://ccs.test/tenant/test/ccs']);

        Http::fake(['*' => Http::response(['output' => ['accountId' => '1']], 200)]);

        $this->postJson(self::API.'/services/'.IwsService::first()->id.'/run', ['environment_id' => $env->id])
            ->assertOk()
            ->assertJsonPath('total', 14)
            ->assertJsonCount(0, 'skipped');

        Http::assertSentCount(14);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r->url() === 'https://ccs.test/tenant/test/ccs/rest/apis/cm/customers/accounts/accountsAndServices');
    }

    public function test_run_all_on_production_skips_write_operations(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seed(IwsTesterSeeder::class);
        $prod = IwsEnvironment::where('name', 'CARMEL-PROD')->first();

        Http::fake(['*' => Http::response(['output' => []], 200)]);

        $this->postJson(self::API.'/services/'.IwsService::first()->id.'/run', ['environment_id' => $prod->id])
            ->assertOk()
            ->assertJsonPath('total', 11)
            ->assertJsonCount(3, 'skipped');

        Http::assertSentCount(11);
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
        $env = IwsEnvironment::first();
        $env->update(['password' => 'super-secret']);

        $collection = $this->getJson(self::API.'/export/postman/collection?inline=1')
            ->assertOk()
            ->assertJsonPath('info.schema', 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json')
            ->assertJsonPath('auth.type', 'basic')
            ->assertJsonPath('item.0.name', 'CM-MyAccounts')
            ->assertJsonCount(14, 'item.0.item')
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
}
