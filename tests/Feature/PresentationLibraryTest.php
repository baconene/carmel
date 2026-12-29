<?php

namespace Tests\Feature;

use App\Models\PresentationSetting;
use App\Models\User;
use App\Services\PresentationLibrary;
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
                ->has('presentations', 10)
                ->where('presentations.0.slug', self::SLUG)
                ->where('presentations.0.ticket', 'ACAR-1410')
                ->where('presentations.0.public', false)
                ->where('presentations.0.url', url('/docs/'.self::SLUG))
                ->where('presentations.1.slug', 'cmsevcanfee-testing-review')
                ->where('presentations.1.ticket', null)
                ->where('presentations.1.public', true)
                ->where('presentations.1.slides', null)
                ->where('presentations.2.slug', 'cm-myaccounts-accountsandservices-redesign')
                ->where('presentations.2.public', true)
                ->where('presentations.3.slug', 'acar-1421-landlord-premise-defect')
                ->where('presentations.3.ticket', 'ACAR-1421')
                ->where('presentations.4.slug', 'hth-accounts-and-services-config')
                ->where('presentations.4.ticket', null)
                ->where('presentations.5.slug', 'hth-accounts-and-services-flow')
                ->where('presentations.6.slug', 'hth-custom-messages-master-config')
                ->where('presentations.7.slug', 'hth-cm-legacclk-custom-messages')
                ->where('presentations.8.slug', 'hth-secondary-person-review'));
    }

    public function test_toggle_validates_input_and_unknown_slugs(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->patch('/library/presentations/'.self::SLUG, ['public' => 'maybe'])
            ->assertSessionHasErrors('public');
        $this->actingAs($user)->patch('/library/presentations/nope', ['public' => true])
            ->assertNotFound();
    }

    public function test_public_page_uses_only_example_identifiers_and_addresses(): void
    {
        $html = (string) file_get_contents(resource_path('presentations/'.self::SLUG.'.html'));

        $this->assertOnlyExampleData($html);
        $this->assertStringNotContainsString('href="/library', $html);
        $this->assertStringContainsString('noindex', $html);
        $this->assertStringContainsString('/docs/'.self::SLUG.'/slides.pptx', $html);
    }

    public function test_powerpoint_uses_only_example_identifiers_and_addresses(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('ext-zip is not available.');
        }

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open(resource_path('presentations/'.self::SLUG.'.pptx')) === true);

        $text = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (preg_match('#^ppt/(slides|notesSlides)/[a-zA-Z]+\d+\.xml$#', $name)) {
                $text .= ' '.strip_tags((string) $zip->getFromIndex($i));
            }
        }
        $zip->close();

        $this->assertOnlyExampleData($text);
    }

    public function test_guests_can_download_the_slides_while_public(): void
    {
        $this->get('/docs/'.self::SLUG.'/slides.pptx')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.presentationml.presentation')
            ->assertDownload(self::SLUG.'.pptx');
    }

    public function test_slides_follow_the_private_switch(): void
    {
        PresentationSetting::create(['slug' => self::SLUG, 'is_public' => false]);

        $this->get('/docs/'.self::SLUG.'/slides.pptx')->assertNotFound();

        $this->actingAs(User::factory()->create())
            ->get('/docs/'.self::SLUG.'/slides.pptx')
            ->assertOk();
    }

    public function test_the_library_links_the_slides(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/library/presentations')
            ->assertInertia(fn (Assert $page) => $page
                ->where('presentations.0.slides', url('/docs/'.self::SLUG.'/slides.pptx'))
                ->where('presentations.0.pdf', url('/docs/'.self::SLUG.'/document.pdf')));
    }

    public function test_every_page_has_a_pdf_download(): void
    {
        foreach (array_keys(config('presentations.items')) as $slug) {
            $file = resource_path('presentations/'.$slug.'.pdf');
            $this->assertFileExists($file);
            $this->assertStringStartsWith('%PDF', (string) file_get_contents($file, false, null, 0, 4));

            $this->get('/docs/'.$slug.'/document.pdf')
                ->assertOk()
                ->assertHeader('Content-Type', 'application/pdf')
                ->assertDownload($slug.'.pdf');
        }
    }

    public function test_pages_show_a_download_pdf_button_at_the_top(): void
    {
        $html = $this->get('/docs/hth-cm-legacclk-custom-messages')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<body[^>]*><style>\.cm-pdf-bar/', (string) $html);
        $this->assertStringContainsString('href="'.url('/docs/hth-cm-legacclk-custom-messages/document.pdf').'" download', (string) $html);
        $this->assertStringContainsString('@media print{.cm-pdf-bar{display:none}}', (string) $html);
    }

    public function test_pdf_follows_the_private_switch(): void
    {
        PresentationSetting::create(['slug' => self::SLUG, 'is_public' => false]);

        $this->get('/docs/'.self::SLUG.'/document.pdf')->assertNotFound();

        $this->actingAs(User::factory()->create())
            ->get('/docs/'.self::SLUG.'/document.pdf')
            ->assertOk();
    }

    public function test_published_pages_carry_no_progress_or_approval_status(): void
    {
        // every served file, sub-pages ({slug}--{page}.html) included
        foreach ((array) glob(resource_path('presentations/*.html')) as $file) {
            $slug = basename((string) $file, '.html');

            if ($slug === 'cmsevcanfee-testing-review') {
                continue; // a review of a testing document: its verdicts are the content
            }

            $html = (string) file_get_contents((string) $file);

            $this->assertDoesNotMatchRegularExpression('/\b(draft|not yet (approved|deployed|imported|confirmed|verified)|for review before|needs design approval)\b/i', $html, $slug);
        }
    }

    public function test_guests_can_open_the_sevcanfee_review(): void
    {
        $this->get('/docs/cmsevcanfee-testing-review')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('CmSevCanFee testing review', false);
    }

    public function test_sevcanfee_review_carries_no_customer_identifiers(): void
    {
        $html = (string) file_get_contents(resource_path('presentations/cmsevcanfee-testing-review.html'));

        // No account, SA, premise, severance process or FT ids (10+ digit runs).
        $this->assertDoesNotMatchRegularExpression('/(?<!\d)\d{10,}(?!\d)/', $html);

        // No street addresses and no environment host.
        $this->assertDoesNotMatchRegularExpression('/\b\d+ [A-Z][a-z]+ (?:Ave|Blvd|Cir|Ct|Dr|Rd|Ln|Trl|Way|St)\b/', $html);
        $this->assertStringNotContainsString('oracleindustry.com', $html);
    }

    public function test_accountsandservices_redesign_is_public(): void
    {
        $this->get('/docs/cm-myaccounts-accountsandservices-redesign')
            ->assertOk()
            ->assertSee('accountsAndServices, split into links', false)
            ->assertSee('CMChkBillAct', false)
            ->assertSee('How CM-MyAccounts is set up after the change', false)
            ->assertSee('/accountsAndServicesV2', false)
            ->assertSee('Operation parameters', false)
            ->assertSee('input/page', false)
            ->assertSee('id="opDlg"', false);

        // URI cells carry <wbr> break hints; the paths themselves must be intact.
        $html = (string) preg_replace('#<wbr\s*/?>#', '', (string) file_get_contents(resource_path('presentations/cm-myaccounts-accountsandservices-redesign.html')));
        $this->assertStringContainsString('/getBillDetails/{accountId}/{billId}', $html);
    }

    public function test_accountsandservices_redesign_uses_only_example_data(): void
    {
        $html = (string) file_get_contents(resource_path('presentations/cm-myaccounts-accountsandservices-redesign.html'));

        // Accounts 1000000xxx, premises 2000000xxx, persons 5000000xxx, SAs 6000000xxx,
        // service points 300000000xxx, bills 400000000xxx.
        preg_match_all('/(?<!\d)\d{10,}(?!\d)/', $html, $ids);
        $this->assertNotEmpty($ids[0]);
        foreach ($ids[0] as $id) {
            $this->assertMatchesRegularExpression('/^(1000000\d{3}|2000000\d{3}|5000000\d{3}|6000000\d{3}|300000000\d{3}|400000000\d{3})$/', $id);
        }

        preg_match_all('/\b\d+ ([A-Z][a-z]+) (?:Ave|Blvd|Cir|Ct|Dr|Rd|Ln|Trl|Way|St)\b/', $html, $streets);
        foreach ($streets[1] as $street) {
            $this->assertContains($street, ['Example', 'Sample']);
        }

        // No live object-storage links or environment hosts.
        $this->assertStringNotContainsString('oraclecloud.com', $html);
        $this->assertStringNotContainsString('oracleindustry.com', $html);
    }

    public function test_acar_1421_defect_page_is_served_without_customer_data(): void
    {
        $this->get('/docs/acar-1421-landlord-premise-defect')
            ->assertOk()
            ->assertSee('ACAR-1421 landlord premise defect', false)
            ->assertSee('Where the call breaks', false)
            ->assertSee('C1-GetPremiseAddress', false);

        $html = (string) file_get_contents(resource_path('presentations/acar-1421-landlord-premise-defect.html'));

        // No account, premise or person ids, no street addresses, no environment host.
        $this->assertDoesNotMatchRegularExpression('/(?<!\d)\d{9,}(?!\d)/', $html);
        $this->assertDoesNotMatchRegularExpression('/\b\d+ [A-Z][a-z]+ (?:Ave|Blvd|Cir|Ct|Dr|Rd|Ln|Trl|Way|St)\b/', $html);
        $this->assertStringNotContainsString('oracleindustry.com', $html);
        $this->assertStringNotContainsString('oraclecloud.com', $html);
    }

    public function test_hth_accounts_and_services_config_page_is_served_without_secrets(): void
    {
        $this->get('/docs/hth-accounts-and-services-config')
            ->assertOk()
            ->assertSee('HomeTownHub accountsAndServices configuration', false)
            ->assertSee('HTHSCMLkdAcc', false)
            ->assertSee('HTH-SCMLkdAcc', false);

        $html = (string) file_get_contents(resource_path('presentations/hth-accounts-and-services-config.html'));

        // No ids, no environment hosts, no live object-storage link.
        $this->assertDoesNotMatchRegularExpression('/(?<!\d)\d{9,}(?!\d)/', $html);
        $this->assertStringNotContainsString('oracleindustry.com', $html);
        $this->assertStringNotContainsString('oraclecloud.com', $html);
        $this->assertMatchesRegularExpression('/pre-authenticated\s+URL\s+masked/', $html);

        // Links to the pages of the scripts changed behind the Hub.
        foreach (['/docs/hth-cm-legacclk-custom-messages', '/docs/hth-secondary-person-review/refactor', '/docs/hth-secondary-person-review/followups'] as $link) {
            $this->assertStringContainsString($link, $html);
        }
    }

    public function test_hth_code_flow_page_is_served_and_linked_from_the_map(): void
    {
        $this->get('/docs/hth-accounts-and-services-flow')
            ->assertOk()
            ->assertSee('accountsAndServices code flow', false)
            ->assertSee('HTHSCMLkdAcc', false);

        $html = (string) file_get_contents(resource_path('presentations/hth-accounts-and-services-flow.html'));
        $map = (string) file_get_contents(resource_path('presentations/hth-accounts-and-services-config.html'));

        $this->assertStringContainsString('/docs/hth-accounts-and-services-flow#hth', $map);
        $this->assertOnlyExampleData($html);
        $this->assertStringContainsString('Request fields', $html);
        $this->assertStringContainsString('Account ID is missing.', $html);
        $this->assertStringNotContainsString('oracleindustry.com', $html);
        $this->assertStringNotContainsString('oraclecloud.com', $html);
    }

    public function test_custom_messages_guide_is_served_and_links_the_change(): void
    {
        $this->get('/docs/hth-custom-messages-master-config')
            ->assertOk()
            ->assertSee('HTH-CustomMessages', false)
            ->assertSee('LEGACY_ACCOUNT_NOT_FOUND', false);

        $html = (string) file_get_contents(resource_path('presentations/hth-custom-messages-master-config.html'));

        $this->assertStringContainsString('/docs/hth-cm-legacclk-custom-messages', $html);
        $this->assertDoesNotMatchRegularExpression('/(?<!\d)\d{9,}(?!\d)/', $html);
        $this->assertStringNotContainsString('oracleindustry.com', $html);
        $this->assertStringNotContainsString('oraclecloud.com', $html);
    }

    public function test_cm_legacclk_change_page_is_served_with_example_data_only(): void
    {
        $this->get('/docs/hth-cm-legacclk-custom-messages')
            ->assertOk()
            ->assertSee('CM_LegAccLk', false)
            ->assertSee('Custom Messages not Configured yet', false);

        $html = (string) file_get_contents(resource_path('presentations/hth-cm-legacclk-custom-messages.html'));

        $this->assertStringContainsString('/docs/hth-custom-messages-master-config', $html);
        $this->assertStringContainsString('START - REMOVE- JBITIC', $html);

        // Any long number is a sample id from the invented ranges.
        preg_match_all('/(?<!\d)\d{9,}(?!\d)/', $html, $ids);
        $this->assertNotEmpty($ids[0]);
        foreach ($ids[0] as $id) {
            $this->assertMatchesRegularExpression('/^[1-7]000000\d{3}$/', $id);
        }
        $this->assertStringNotContainsString('oracleindustry.com', $html);
        $this->assertStringNotContainsString('oraclecloud.com', $html);
    }

    public function test_secondary_person_review_is_served_with_example_data_only(): void
    {
        $this->get('/docs/hth-secondary-person-review')
            ->assertOk()
            ->assertSee('Cm-SecPerson', false)
            ->assertSee('HTH-SCMLkdAcc', false);

        $html = (string) file_get_contents(resource_path('presentations/hth-secondary-person-review.html'));

        preg_match_all('/(?<!\d)\d{9,}(?!\d)/', $html, $ids);
        $this->assertNotEmpty($ids[0]);
        foreach ($ids[0] as $id) {
            $this->assertMatchesRegularExpression('/^[1-7]000000\d{3}$/', $id);
        }
        $this->assertStringContainsString('/docs/hth-custom-messages-master-config', $html);
        $this->assertStringNotContainsString('oracleindustry.com', $html);
        $this->assertStringNotContainsString('oraclecloud.com', $html);
    }

    public function test_secondary_person_sub_pages_are_served_with_example_data_only(): void
    {
        $this->get('/docs/hth-secondary-person-review/refactor')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('Cm-SecPerson v2: before and after', false)
            ->assertSee('START - REMOVE- JBITIC', false);

        $this->get('/docs/hth-secondary-person-review/testing')
            ->assertOk()
            ->assertSee('Cm-SecPerson v2: test steps', false);

        $this->get('/docs/hth-secondary-person-review/followups')
            ->assertOk()
            ->assertSee('Follow-ups and performance tuning', false)
            ->assertSee('maxSelectedAccounts', false);

        $this->get('/docs/hth-secondary-person-review/missing')->assertNotFound();
        $this->get('/docs/hth-cm-legacclk-custom-messages/refactor')->assertNotFound();

        foreach (['refactor', 'testing', 'followups'] as $page) {
            $html = (string) file_get_contents(resource_path('presentations/hth-secondary-person-review--'.$page.'.html'));

            preg_match_all('/(?<!\d)\d{9,}(?!\d)/', $html, $ids);
            $this->assertNotEmpty($ids[0], $page);
            foreach ($ids[0] as $id) {
                $this->assertMatchesRegularExpression('/^[1-7]000000\d{3}$/', $id, $page);
            }
            $this->assertStringContainsString('/docs/hth-secondary-person-review', $html);
            $this->assertStringNotContainsString('oracleindustry.com', $html);
            $this->assertStringNotContainsString('oraclecloud.com', $html);
        }

        $review = (string) file_get_contents(resource_path('presentations/hth-secondary-person-review.html'));
        $this->assertStringContainsString('/docs/hth-secondary-person-review/refactor', $review);
        $this->assertStringContainsString('/docs/hth-secondary-person-review/testing', $review);
    }

    public function test_sub_pages_have_a_pdf_and_follow_the_private_switch(): void
    {
        foreach (['refactor', 'testing', 'followups'] as $page) {
            $file = resource_path('presentations/hth-secondary-person-review--'.$page.'.pdf');
            $this->assertFileExists($file);
            $this->assertStringStartsWith('%PDF', (string) file_get_contents($file, false, null, 0, 4));

            $url = url('/docs/hth-secondary-person-review/'.$page.'/document.pdf');
            $html = (string) $this->get('/docs/hth-secondary-person-review/'.$page)->getContent();
            $this->assertMatchesRegularExpression('/<body[^>]*><style>\.cm-pdf-bar/', $html);
            $this->assertStringContainsString('href="'.$url.'" download', $html);

            $this->get('/docs/hth-secondary-person-review/'.$page.'/document.pdf')
                ->assertOk()
                ->assertHeader('Content-Type', 'application/pdf')
                ->assertDownload('hth-secondary-person-review-'.$page.'.pdf');
        }

        PresentationSetting::create(['slug' => 'hth-secondary-person-review', 'is_public' => false]);

        $this->get('/docs/hth-secondary-person-review/testing')->assertNotFound();
        $this->get('/docs/hth-secondary-person-review/testing/document.pdf')->assertNotFound();

        $this->actingAs(User::factory()->create())
            ->get('/docs/hth-secondary-person-review/testing')
            ->assertOk();
    }

    public function test_the_library_lists_sub_pages(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/library/presentations')
            ->assertInertia(fn (Assert $page) => $page
                ->where('presentations.8.slug', 'hth-secondary-person-review')
                ->has('presentations.8.pages', 3)
                ->where('presentations.8.pages.0.page', 'refactor')
                ->where('presentations.8.pages.0.url', url('/docs/hth-secondary-person-review/refactor'))
                ->where('presentations.8.pages.1.pdf', url('/docs/hth-secondary-person-review/testing/document.pdf'))
                ->where('presentations.0.pages', []));
    }

    public function test_acct_contact_details_page_is_served_with_example_data_only(): void
    {
        $this->get('/docs/cm-myaccounts-acct-contact-details')
            ->assertOk()
            ->assertSee('/acctContactDetails', false)
            ->assertSee('CmLkdAccConD', false)
            ->assertSee('CM-GETPERCD', false);

        $html = (string) file_get_contents(resource_path('presentations/cm-myaccounts-acct-contact-details.html'));

        preg_match_all('/(?<!\d)\d{9,}(?!\d)/', $html, $ids);
        $this->assertNotEmpty($ids[0]);
        foreach ($ids[0] as $id) {
            $this->assertMatchesRegularExpression('/^[1-7]000000\d{3}$/', $id);
        }
        $this->assertStringNotContainsString('oracleindustry.com', $html);
        $this->assertStringNotContainsString('oraclecloud.com', $html);
    }

    public function test_acct_contact_details_tuning_page_is_served_and_linked(): void
    {
        $this->get('/docs/cm-myaccounts-acct-contact-details/tuning')
            ->assertOk()
            ->assertSee('mainPerMobileTypes', false)
            ->assertSee('CM-GETPERCD2', false);

        $html = (string) file_get_contents(resource_path('presentations/cm-myaccounts-acct-contact-details--tuning.html'));
        $parent = (string) file_get_contents(resource_path('presentations/cm-myaccounts-acct-contact-details.html'));

        $this->assertStringContainsString('/docs/cm-myaccounts-acct-contact-details/tuning', $parent);
        $this->assertStringContainsString('/docs/cm-myaccounts-acct-contact-details', $html);
        preg_match_all('/(?<!\d)\d{9,}(?!\d)/', $html, $ids);
        $this->assertNotEmpty($ids[0]);
        foreach ($ids[0] as $id) {
            $this->assertMatchesRegularExpression('/^[1-7]000000\d{3}$/', $id);
        }
        $this->assertStringNotContainsString('oracleindustry.com', $html);
        $this->assertStringNotContainsString('oraclecloud.com', $html);
    }

    public function test_acct_contact_details_bundle_page_is_served_and_linked(): void
    {
        $this->get('/docs/cm-myaccounts-acct-contact-details/bundle')
            ->assertOk()
            ->assertSee('CmLkdAccConD-v2.bundle.xml', false)
            ->assertSee('CmLkdAccConD-rollback.bundle.xml', false)
            ->assertSee('isPrimeKey', false);

        $html = (string) file_get_contents(resource_path('presentations/cm-myaccounts-acct-contact-details--bundle.html'));
        $tuning = (string) file_get_contents(resource_path('presentations/cm-myaccounts-acct-contact-details--tuning.html'));

        $this->assertStringContainsString('/docs/cm-myaccounts-acct-contact-details/bundle', $tuning);
        preg_match_all('/(?<!\d)\d{9,}(?!\d)/', $html, $ids);
        foreach ($ids[0] as $id) {
            $this->assertMatchesRegularExpression('/^[1-7]000000\d{3}$/', $id);
        }
        $this->assertStringNotContainsString('oracleindustry.com', $html);
        $this->assertStringNotContainsString('oraclecloud.com', $html);
    }

    public function test_acct_contact_details_bundle_page_offers_both_bundles_to_download(): void
    {
        $base = '/docs/cm-myaccounts-acct-contact-details/bundle/files/';

        $this->get('/docs/cm-myaccounts-acct-contact-details/bundle')
            ->assertOk()
            ->assertSee('href="'.$base.'CmLkdAccConD-v2.bundle.xml"', false)
            ->assertSee('href="'.$base.'CmLkdAccConD-rollback.bundle.xml"', false);

        foreach (['CmLkdAccConD-v2.bundle.xml' => 6, 'CmLkdAccConD-rollback.bundle.xml' => 4] as $name => $entities) {
            $response = $this->get($base.$name)->assertOk();

            $this->assertStringStartsWith('application/xml', (string) $response->headers->get('Content-Type'));
            $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
            $this->assertStringContainsString($name, (string) $response->headers->get('Content-Disposition'));
            $this->assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));

            $xml = (string) file_get_contents($response->baseResponse->getFile()->getPathname());
            $doc = new \DOMDocument;
            $this->assertTrue($doc->loadXML('<export>'.$xml.'</export>'), $name.' is not well-formed XML');
            $this->assertSame($entities, $doc->getElementsByTagName('entities')->length, $name);
            $this->assertSame(
                'https://tenant.example.com/ccs/web/usermap?language=ENG',
                $doc->getElementsByTagName('sourceEnvironment')->item(0)?->textContent,
            );
            $this->assertDoesNotMatchRegularExpression('/oracleindustry\.com|oraclecloud\.com|ou-tid=/', $xml);
            preg_match_all('/(?<!\d)\d{9,}(?!\d)/', $xml, $ids);
            foreach ($ids[0] as $id) {
                $this->assertMatchesRegularExpression('/^[1-7]000000\d{3}$/', $id);
            }
        }
    }

    public function test_page_files_are_served_only_when_listed_for_that_page(): void
    {
        $this->get('/docs/cm-myaccounts-acct-contact-details/bundle/files/other.bundle.xml')->assertNotFound();
        $this->get('/docs/cm-myaccounts-acct-contact-details/tuning/files/CmLkdAccConD-v2.bundle.xml')->assertNotFound();
        $this->get('/docs/cm-myaccounts-acct-contact-details/bundle/files/..%2F..%2F.env')->assertNotFound();
        $this->get('/docs/cm-myaccounts-acct-contact-details/missing/files/CmLkdAccConD-v2.bundle.xml')->assertNotFound();

        $library = app(PresentationLibrary::class);
        $this->assertNull($library->pageFilePath('cm-myaccounts-acct-contact-details', 'bundle', '.env'));
        $this->assertNull($library->pageFilePath('cm-myaccounts-acct-contact-details', 'bundle', 'page.html'));
        $this->assertNotNull($library->pageFilePath('cm-myaccounts-acct-contact-details', 'bundle', 'CmLkdAccConD-v2.bundle.xml'));
    }

    public function test_page_files_follow_the_private_switch(): void
    {
        PresentationSetting::create(['slug' => 'cm-myaccounts-acct-contact-details', 'is_public' => false]);
        $url = '/docs/cm-myaccounts-acct-contact-details/bundle/files/CmLkdAccConD-v2.bundle.xml';

        $this->get($url)->assertNotFound();

        $this->actingAs(User::factory()->create())->get($url)->assertOk();
    }

    public function test_acct_contact_details_page_describes_v2_and_links_its_pages(): void
    {
        $this->get('/docs/cm-myaccounts-acct-contact-details')
            ->assertOk()
            ->assertSee('CM-GetPerCDtl2', false)
            ->assertSee('CM-GETPERCD2', false)
            ->assertSee('errorInformation', false)
            ->assertSee('HTH-SCMLkdAcc', false)
            ->assertSee('/docs/cm-myaccounts-acct-contact-details/tuning', false)
            ->assertSee('/docs/cm-myaccounts-acct-contact-details/bundle', false)
            ->assertSee('/docs/cm-myaccounts-acct-contact-details/testing', false);

        $html = (string) file_get_contents(resource_path('presentations/cm-myaccounts-acct-contact-details.html'));
        preg_match_all('/(?<!\d)\d{9,}(?!\d)/', $html, $ids);
        foreach ($ids[0] as $id) {
            $this->assertMatchesRegularExpression('/^[1-7]000000\d{3}$/', $id);
        }
    }

    public function test_acct_contact_details_testing_page_is_served_and_uses_sample_ids(): void
    {
        $this->get('/docs/cm-myaccounts-acct-contact-details/testing')
            ->assertOk()
            ->assertSee('acctContactDetails test plan', false)
            ->assertSee('Find test accounts', false)
            ->assertSee('CONFIG_VALUE_MISSING', false);

        $html = (string) file_get_contents(resource_path('presentations/cm-myaccounts-acct-contact-details--testing.html'));

        preg_match_all('/(?<!\d)\d{9,}(?!\d)/', $html, $ids);
        $this->assertNotEmpty($ids[0]);
        foreach ($ids[0] as $id) {
            $this->assertMatchesRegularExpression('/^[1-7]000000\d{3}$/', $id);
        }
        $this->assertStringNotContainsString('oracleindustry.com', $html);
        $this->assertStringNotContainsString('oraclecloud.com', $html);
    }

    private function assertOnlyExampleData(string $content): void
    {
        // Account (10 digits), premise (10) and service point (12) values must
        // all be from the invented 1000000xxx / 2000000xxx / 300000000xxx ranges;
        // other sample ids (SA, bill segment, person, request) use 4000000xxx to 7000000xxx.
        preg_match_all('/(?<!\d)\d{10}(?:\d{2})?(?!\d)/', $content, $ids);
        $this->assertNotEmpty($ids[0]);

        foreach ($ids[0] as $id) {
            $this->assertMatchesRegularExpression('/^([1-7]000000\d{3}|300000000\d{3})$/', $id);
        }

        // Every street in a sample address is an obviously invented one.
        preg_match_all('/\b\d+ ([A-Z][a-z]+) (?:Ave|Blvd|Ct|Rd|Ln|Way|St)\b/', $content, $streets);
        $this->assertNotEmpty($streets[1]);

        foreach ($streets[1] as $street) {
            $this->assertContains($street, ['Example', 'Sample', 'Demo', 'Placeholder']);
        }
    }

    public function test_pages_of_a_trail_get_the_process_flow_with_their_own_step_current(): void
    {
        $urls = ['/docs/hth-accounts-and-services-config'];
        foreach (config('presentations.trails.0.groups') as $group) {
            $urls = array_merge($urls, array_column($group['steps'] ?? [], 'url'));
        }
        $this->assertCount(7, $urls);

        foreach ($urls as $url) {
            $html = $this->get($url)->assertOk()->getContent();

            $this->assertIsString($html);
            $this->assertSame(1, substr_count($html, 'class="cm-trail"'));
            $this->assertSame(1, substr_count($html, 'aria-current="page"'));
            $this->assertStringContainsString('href="'.$url.'" aria-current="page"', $html);
            foreach ($urls as $other) {
                $this->assertStringContainsString('href="'.$other.'"', $html);
            }
        }

        // A page outside the trail has no trail navigation.
        $this->get('/docs/hth-accounts-and-services-flow')->assertOk()->assertDontSee('cm-trail', false);
    }
}
