<?php

namespace Tests\Feature;

use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HelpPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_help_page_requires_authentication_and_shows_malaysian_support_contacts(): void
    {
        $this->get(route('help.promise-support'))->assertRedirect(route('login'));

        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($user)
            ->get(route('help.promise-support'))
            ->assertOk()
            ->assertSee('iPromise help and support')
            ->assertSee('Agensi Kaunseling dan Pengurusan Kredit')
            ->assertSee('Talian Kasih')
            ->assertSee('15999')
            ->assertSee('Befrienders KL')
            ->assertSee('find local help in your area')
            ->assertSee('not financial or legal advice');

        $malayUser = User::factory()->create(['email_verified_at' => now(), 'locale' => 'ms']);
        $this->actingAs($malayUser)
            ->get(route('help.promise-support'))
            ->assertOk()
            ->assertSee('Bantuan dan sokongan iPromise')
            ->assertSee('cari bantuan setempat di kawasan anda');
    }

    public function test_help_page_hides_malaysian_resources_from_non_malaysian_profiles(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->financialProfiles()->update(['country_code' => 'NZ']);

        $this->actingAs($user)
            ->get(route('help.promise-support'))
            ->assertOk()
            ->assertSee('iPromise help and support')
            ->assertSee('find local help in your area')
            ->assertDontSee('Agensi Kaunseling dan Pengurusan Kredit')
            ->assertDontSee('Talian Kasih')
            ->assertDontSee('15999')
            ->assertDontSee('Befrienders KL');
    }
}
