<?php

namespace Tests\Feature;

use App\Models\PresentationSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PresentationLibraryTest extends TestCase
{
    use RefreshDatabase;

    private const SLUG = 'acar-1410-linked-accounts-iws';

    public function test_guests_can_open_a_public_presentation(): void
    {
        $this->get('/docs/'.self::SLUG)
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('getLinkedAccounts', false);
    }

    public function test_guests_get_404_once_an_admin_makes_it_private(): void
    {
        $this->actingAs(User::factory()->create())
            ->patch('/library/presentations/'.self::SLUG, ['public' => false])
            ->assertRedirect();

        $this->assertDatabaseHas('presentation_settings', ['slug' => self::SLUG, 'is_public' => false]);

        auth()->logout();
        $this->get('/docs/'.self::SLUG)->assertNotFound();
    }

    public function test_signed_in_users_can_preview_a_private_presentation(): void
    {
        PresentationSetting::create(['slug' => self::SLUG, 'is_public' => false]);

        $this->actingAs(User::factory()->create())
            ->get('/docs/'.self::SLUG)
            ->assertOk();
    }

    public function test_unknown_or_unsafe_slugs_are_not_served(): void
    {
        $this->get('/docs/does-not-exist')->assertNotFound();
        $this->get('/docs/..%2F..%2F.env')->assertNotFound();
    }

    public function test_the_library_requires_sign_in(): void
    {
        $this->get('/library/presentations')->assertRedirect(route('login'));
        $this->patch('/library/presentations/'.self::SLUG, ['public' => false])->assertRedirect(route('login'));
        $this->assertDatabaseCount('presentation_settings', 0);
    }

    public function test_the_library_lists_presentations_with_their_visibility(): void
    {
        PresentationSetting::create(['slug' => self::SLUG, 'is_public' => false]);

        $this->actingAs(User::factory()->create())
            ->get('/library/presentations')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('presentations/Index')
                ->has('presentations', 1)
                ->where('presentations.0.slug', self::SLUG)
                ->where('presentations.0.ticket', 'ACAR-1410')
                ->where('presentations.0.public', false)
                ->where('presentations.0.url', url('/docs/'.self::SLUG)));
    }

    public function test_toggle_validates_input_and_unknown_slugs(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->patch('/library/presentations/'.self::SLUG, ['public' => 'maybe'])
            ->assertSessionHasErrors('public');
        $this->actingAs($user)->patch('/library/presentations/nope', ['public' => true])
            ->assertNotFound();
    }

    public function test_public_page_carries_no_real_customer_sample(): void
    {
        $html = (string) file_get_contents(resource_path('presentations/'.self::SLUG.'.html'));

        $this->assertStringNotContainsString('2808000000', $html);
        $this->assertStringNotContainsString('0625000000', $html);
        $this->assertStringNotContainsString('106th', $html);
        $this->assertStringNotContainsString('href="/library', $html);
        $this->assertStringContainsString('noindex', $html);
    }
}
