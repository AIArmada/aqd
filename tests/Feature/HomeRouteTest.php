<?php

use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

pest()->use(RefreshDatabase::class);

test('guest root shows the product front page', function () {
    $this->get(route('home'))
        ->assertOk()
        ->assertSee('<span>iPromise</span>', false)
        ->assertSee('images/promise-logo.png', false)
        ->assertSee('images/debt-notebook.png', false)
        ->assertSee('images/personal-record.png', false)
        ->assertSee('Because every promise matters.')
        ->assertSee('<meta property="og:site_name" content="iPromise">', false)
        ->assertSee('<meta property="og:locale" content="en_MY">', false)
        ->assertSee('<meta name="twitter:card" content="summary">', false)
        ->assertSee('Never forget what you owe')
        ->assertSee('including the secret ones')
        ->assertSee('Attach the proof')
        ->assertSee('The most important debts exist only in memory.')
        ->assertSee('Log secret debts')
        ->assertSee('Record acknowledgements and disputes')
        ->assertSee('Link holders are not identity-verified; acknowledgement is not verified agreement.')
        ->assertDontSee('Debts both sides accept')
        ->assertSee('Endings for real life')
        ->assertSee('What if they cannot pay?')
        ->assertSee('2 receipts attached')
        ->assertSee('If something happened to you tomorrow')
        ->assertSee('Export anytime')
        ->assertSee('Straight answers to common questions.')
        ->assertSee('There is no automatic family or emergency access.')
        ->assertSee('Private record details and private counterparties are restricted to their creator within the profile.')
        ->assertDontSee('Only you can see your records.')
        ->assertDontSee('welcome.');
});

test('guest root renders Malay copy after changing the locale', function () {
    $this->from(route('home'))
        ->get(route('locale.switch', ['locale' => 'ms']))
        ->assertRedirect(route('home'));

    $this->get(route('home'))
        ->assertOk()
        ->assertSee('Kerana setiap janji bermakna.')
        ->assertSee('<meta property="og:locale" content="ms_MY">', false)
        ->assertSee('Hutang diingati, bukti disimpan · iPromise')
        ->assertSee('Jangan lupa apa yang anda hutang')
        ->assertSee('termasuk yang rahsia')
        ->assertSee('tidak memerlukan akaun')
        ->assertSee('Rekod pengakuan dan pertikaian')
        ->assertSee('Identiti pemegang pautan tidak disahkan; pengakuan bukan persetujuan yang disahkan.')
        ->assertSee('Tiada akses keluarga atau kecemasan automatik')
        ->assertSee('Jika sesuatu terjadi kepada anda esok')
        ->assertSee('Eksport bila-bila')
        ->assertDontSee('welcome.');
});

test('authenticated user is sent to their today dashboard', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();

    $this->actingAs($user)
        ->get(route('home'))
        ->assertRedirect(route('today.index', ['profile' => $profile]));
});

test('deletion policy explains the actual safety boundary in both locales', function () {
    $this->get(route('legal.deletion'))
        ->assertOk()
        ->assertSee('only when the safety checks pass')
        ->assertSee('Other people’s private notes are not deleted with your workspace.')
        ->assertSee('explicit retention consent')
        ->assertSee('historical actor identifiers preserved but account credentials removed')
        ->assertSee('can still prevent deletion');

    $this->from(route('legal.deletion'))
        ->get(route('locale.switch', ['locale' => 'ms']))
        ->assertRedirect(route('legal.deletion'));

    $this->get(route('legal.deletion'))
        ->assertOk()
        ->assertSee('hanya apabila semakan keselamatan lulus')
        ->assertSee('Nota peribadi orang lain tidak dipadamkan bersama ruang kerja anda.')
        ->assertSee('persetujuan penyimpanan yang jelas')
        ->assertSee('pengecam pelaku sejarah dikekalkan tetapi kelayakan log masuk dibuang')
        ->assertSee('masih boleh menghalang pemadaman');
});

test('all legal pages use the current brand in both locales', function (string $page) {
    $this->get(route('legal.'.$page))->assertOk()->assertSee('iPromise')->assertDontSee('Promise Tracker');
    $this->from(route('legal.'.$page))->get(route('locale.switch', ['locale' => 'ms']))->assertRedirect();
    $this->get(route('legal.'.$page))->assertOk()->assertSee('iPromise')->assertDontSee('Promise Tracker');
})->with(['privacy', 'terms', 'retention', 'deletion']);
