<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UiLocalizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'legatus.widget_country_server_key' => 'GEOIP_COUNTRY_CODE',
            'legatus.widget_country_header' => null,
            'legatus.widget_country_lookup_url' => null,
        ]);
        Http::preventStrayRequests();
    }

    public function test_georgian_visitor_gets_georgian_by_default_and_can_choose_english(): void
    {
        $server = ['GEOIP_COUNTRY_CODE' => 'GE'];

        $response = $this->withServerVariables($server)->get(route('landing'))
            ->assertOk()
            ->assertHeader('Content-Language', 'ka')
            ->assertSee('გჭირდებათ დახმარება?')
            ->assertSee('მოგვწერეთ და დაგეხმარებით ინტეგრაციაში.')
            ->assertSee('<html lang="ka">', false)
            ->assertSee('შენი ბიზნესი აქტიურია — მაშინაც, როცა შენ ისვენებ.')
            ->assertSee('ბიზნესის AI ასისტენტი')
            ->assertSee('წლიურ პაკეტს უფასო მცირე ონლაინ მაღაზია მოჰყვება.')
            ->assertSee('აირჩიე წლიური პაკეტი — მიიღე მაღაზია უფასოდ')
            ->assertSee('ინტერფეისის ენა')
            ->assertSee('value="en"', false)
            ->assertSee('$30')
            ->assertSee('$576')
            ->assertSee('href="#pricing"', false)
            ->assertSee('ვებსაიტზე ჩასართავად მხოლოდ ერთი პატარა სკრიპტია საჭირო.')
            ->assertSee('Facebook Messenger, Instagram, WhatsApp, Gmail და ვებსაიტის ჩატი')
            ->assertSee('შენი AI ასისტენტი Gmail-შიც.')
            ->assertSee('შენი დაკავშირებული ელფოსტიდან, იმავე მიმოწერაში.')
            ->assertSee('<li>Gmail</li>', false)
            ->assertSee('id="gmail-channel"', false)
            ->assertSee('საჯარო კომენტარებსაც პასუხობს.')
            ->assertSee('პროდუქტის შესახებ უსაფრთხო კითხვებს პირდაპირ პოსტის ქვეშ')
            ->assertSee('Facebook კომენტარები')
            ->assertSee('Instagram კომენტარები')
            ->assertSee('უსაფრთხო კომენტარებს გადამოწმებული ინფორმაციით პასუხობს.')
            ->assertSee('გამოიყენე პროდუქტის ფოტო უცვლელად — ან გააფორმე AI Photo Editor-ით.')
            ->assertSee('პოსტში პირდაპირ გამოიყენებს კატალოგის ფოტოს, ყოველგვარი ვიზუალური ცვლილების გარეშე.')
            ->assertDontSee('მოურავი');

        $response->assertSee('Legatus შენი ბიზნესის AI ასისტენტია');
        $response->assertSee('.landing-hero h1', false)
            ->assertSee('fonts/archyedt-bold-webfont.ttf', false)
            ->assertSee('fonts/dachi-the-lynx.otf', false)
            ->assertSee("font-family:'Legatus Dachi'", false)
            ->assertSee('@media(max-width:700px)', false);
        $this->assertMatchesRegularExpression('/class="landing-nav-primary".*class="landing-nav-actions".*class="ui-locale"/s', $response->getContent());

        $this->withServerVariables($server)->post(route('ui-locale.update'), ['locale' => 'en'])
            ->assertRedirect();

        $this->withServerVariables($server)->get(route('landing'))
            ->assertOk()
            ->assertSee('<html lang="en">', false)
            ->assertSee('family=Plus+Jakarta+Sans', false)
            ->assertSee('family=Sora', false)
            ->assertSee("html[lang=\"en\"] .landing-wrap,html[lang=\"en\"] .landing-wrap button", false)
            ->assertSee("font-family:'Plus Jakarta Sans'", false)
            ->assertSee('font-family:Sora,Manrope,sans-serif', false)
            ->assertSee('Your business stays active — even while you rest.')
            ->assertSee('Your AI assistant in Gmail, too.')
            ->assertSee('from your connected address, in the same email thread.')
            ->assertSee('AI assistant for your business')
            ->assertSee('Pricing')
            ->assertSee('$324')
            ->assertDontSee('მოურავი');
    }

    public function test_georgian_locale_applies_to_the_authenticated_admin(): void
    {
        $this->seed();
        $user = User::firstOrFail();

        $response = $this->actingAs($user)
            ->withServerVariables(['GEOIP_COUNTRY_CODE' => 'GE'])
            ->get(route('onboarding'))
            ->assertOk()
            ->assertHeader('Content-Language', 'ka')
            ->assertSee('<html lang="ka">', false)
            ->assertSee('ბიზნესის გამართვა')
            ->assertSee('ინბოქსი')
            ->assertSee('პარამეტრები');
        $this->assertMatchesRegularExpression('/class="menu app-primary-nav".*class="ui-locale is-sidebar"/s', $response->getContent());
    }

    public function test_foreign_and_unknown_visitors_are_forced_to_english_without_a_switcher(): void
    {
        foreach (['US', 'XX'] as $country) {
            $this->withSession(['ui_locale' => 'ka'])
                ->withServerVariables(['GEOIP_COUNTRY_CODE' => $country])
                ->get(route('landing'))
                ->assertOk()
                ->assertSee('<html lang="en">', false)
                ->assertSee('Your business stays active — even while you rest.')
                ->assertSee('AI assistant for your business')
                ->assertDontSee('Interface language')
                ->assertDontSee('გაყიდე მეტი');
        }
    }

    public function test_foreign_visitor_cannot_enable_georgian_by_posting_the_locale_route(): void
    {
        $server = ['GEOIP_COUNTRY_CODE' => 'DE'];

        $this->withServerVariables($server)->post(route('ui-locale.update'), ['locale' => 'ka'])
            ->assertRedirect();

        $this->withServerVariables($server)->get(route('landing'))
            ->assertOk()
            ->assertSee('<html lang="en">', false)
            ->assertDontSee('გაყიდე მეტი');
    }
}
