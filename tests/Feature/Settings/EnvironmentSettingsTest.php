<?php

namespace Tests\Feature\Settings;

use App\Models\Environment;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EnvironmentSettingsTest extends TestCase
{
    use RefreshDatabase;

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
            'variables' => ['personId' => '1234567890'],
        ]);
    }

    public function test_guests_cannot_reach_environment_settings(): void
    {
        $this->get('/settings/environments')->assertRedirect(route('login'));
    }

    public function test_page_lists_environments_and_the_current_one(): void
    {
        $this->actingAs(User::factory()->create());
        $dev = $this->env(['is_default' => true]);

        $this->get('/settings/environments')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/Environments')
                ->has('environments', 1)
                ->where('currentEnvironmentId', $dev->id)
                ->where('environment.current.name', 'CARMEL-DEV'));
    }

    public function test_password_is_encrypted_hidden_and_preserved(): void
    {
        $this->actingAs(User::factory()->create());

        $id = $this->postJson('/settings/environments', [
            'name' => 'CARMEL-TEST',
            'base_url' => 'https://ccs.test/ouaf',
            'username' => 'SYSUSER',
            'password' => 'p@ss',
        ])->assertCreated()
            ->assertJsonMissingPath('password')
            ->assertJsonPath('has_password', true)
            ->json('id');

        $raw = DB::table('environments')->where('id', $id)->value('password');
        $this->assertNotSame('p@ss', $raw);
        $this->assertSame('p@ss', Environment::find($id)->password);

        // blank password keeps the stored one
        $this->putJson("/settings/environments/{$id}", [
            'name' => 'CARMEL-TEST', 'base_url' => 'https://ccs.test/ouaf', 'username' => 'OTHER', 'password' => '',
        ])->assertOk()->assertJsonPath('has_password', true);
        $this->assertSame('p@ss', Environment::find($id)->password);

        // explicit clear
        $this->putJson("/settings/environments/{$id}", [
            'name' => 'CARMEL-TEST', 'base_url' => 'https://ccs.test/ouaf', 'clear_password' => true,
        ])->assertOk()->assertJsonPath('has_password', false);
    }

    public function test_saving_connection_settings_keeps_the_testers_variables(): void
    {
        $this->actingAs(User::factory()->create());
        $env = $this->env();

        $this->putJson("/settings/environments/{$env->id}", [
            'name' => 'CARMEL-DEV',
            'base_url' => 'https://ccs2.test/ouaf',
            'variables' => ['personId' => 'overwritten?'],
        ])->assertOk();

        $this->assertSame(['personId' => '1234567890'], $env->fresh()->variables);
        $this->assertSame('https://ccs2.test/ouaf', $env->fresh()->base_url);
    }

    public function test_only_one_default_environment(): void
    {
        $this->actingAs(User::factory()->create());
        $a = $this->env(['is_default' => true]);

        $this->postJson('/settings/environments', [
            'name' => 'CARMEL-TEST', 'base_url' => 'https://ccs.test/ouaf', 'is_default' => true,
        ])->assertCreated();

        $this->assertFalse($a->fresh()->is_default);
    }

    public function test_user_switches_their_current_environment(): void
    {
        $user = User::factory()->create();
        $this->env(['is_default' => true]);
        $prod = $this->env(['name' => 'CARMEL-PROD', 'is_production' => true]);

        $this->actingAs($user)
            ->from('/dashboard')
            ->put('/settings/environments/active', ['environment_id' => $prod->id])
            ->assertRedirect('/dashboard');

        $this->assertSame($prod->id, $user->fresh()->active_environment_id);

        // shared with every page for the header
        $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('environment.current.name', 'CARMEL-PROD')
            ->where('environment.current.is_production', true)
            ->has('environment.options', 2));
    }

    public function test_current_environment_falls_back_to_the_default_when_the_choice_is_deleted(): void
    {
        $user = User::factory()->create();
        $dev = $this->env(['is_default' => true]);
        $test = $this->env(['name' => 'CARMEL-TEST']);
        $user->forceFill(['active_environment_id' => $test->id])->save();

        $this->assertSame($test->id, Environment::current($user)->id);

        $this->actingAs($user)->deleteJson("/settings/environments/{$test->id}")->assertOk();

        $this->assertNull($user->fresh()->active_environment_id);
        $this->assertSame($dev->id, Environment::current($user->fresh())->id);
    }
}
