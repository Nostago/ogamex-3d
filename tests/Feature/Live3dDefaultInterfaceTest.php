<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Auth;
use OGame\Models\Planet;
use OGame\Models\User;
use OGame\Services\AutonomousBotService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\IsolatedAccountTestCase;

class Live3dDefaultInterfaceTest extends IsolatedAccountTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['live3d.classic_interface' => false]);
    }

    /** @return array<string, array{string, string}> */
    public static function classicPages(): array
    {
        return [
            'overview' => ['/overview', 'planet'], 'resources' => ['/resources', 'buildings'],
            'settings' => ['/resources/settings', 'production'], 'facilities' => ['/facilities', 'buildings'],
            'research' => ['/research', 'research'], 'shipyard' => ['/shipyard', 'ships'], 'defense' => ['/defense', 'defense'],
            'fleet' => ['/fleet', 'fleets'], 'movement' => ['/fleet/movement', 'movement'], 'galaxy' => ['/galaxy', 'galaxy'],
            'messages' => ['/messages', 'messages'], 'chat' => ['/chat', 'messages'], 'merchant' => ['/merchant', 'merchant'],
            'alliance' => ['/alliance', 'alliance'], 'premium' => ['/premium', 'officers'], 'shop' => ['/shop', 'shop'],
            'class' => ['/characterclass', 'characterclass'], 'options' => ['/options', 'options'],
            'highscore' => ['/highscore', 'highscore'], 'buddies' => ['/buddies', 'buddies'], 'rewards' => ['/rewards', 'rewards'],
        ];
    }

    #[DataProvider('classicPages')]
    public function testClassicPageOpenedInATabLeadsToTheMatching3dArea(string $url, string $area): void
    {
        $this->get($url, ['Sec-Fetch-Dest' => 'document'])->assertRedirect('/play-3d#'.$area);
        // Older browsers do not send the header.
        $this->get($url)->assertRedirect('/play-3d#'.$area);
        // The 3D interface itself still shows the original page in its frame.
        $embedded = $this->get($url.'?ui=live3d', ['Sec-Fetch-Dest' => 'iframe']);
        // Without active flights the original movement page continues to the fleet page.
        $area === 'movement' ? $embedded->assertRedirect('/fleet') : $embedded->assertOk();
        // Its frame address does not open the classic page in a tab either.
        $this->get($url.'?ui=live3d', ['Sec-Fetch-Dest' => 'document'])->assertRedirect('/play-3d#'.$area);
    }

    public function testStartPageAndLoginLeadToThe3dInterface(): void
    {
        $this->get('/')->assertRedirect('/play-3d')->assertStatus(302);
        $this->assertSame('/play-3d', config('fortify.home'));
        $this->get('/play-3d')->assertOk()->assertDontSee('Originaloberfläche')->assertSeeHtml('data-live-page="characterclass"');
        $this->post('/logout');
        $this->get('/overview')->assertRedirect('/login');
    }

    public function testLoginPageUsesThe3dStyleAndKeepsBothForms(): void
    {
        $this->post('/logout');
        $page = $this->get('/login')->assertOk()->assertSeeHtml('class="login-page"')->assertSee('ORBITAL COMMAND')
            ->assertSeeHtml('action="'.route('login').'"')->assertSeeHtml('action="'.route('register').'"')
            ->assertSeeHtml('data-login-view="login"')->assertDontSee('youtube')->assertDontSeeHtml('href="#"');
        $this->assertMatchesRegularExpression('/name="csrf-token" content="[^"]+"/', (string)$page->getContent());

        $this->from('/login')->post('/login', ['email' => 'nobody@example.test', 'password' => 'wrong-password'])->assertRedirect('/login');
        $this->get('/login')->assertSeeHtml('class="login-error"')->assertSeeHtml('data-login-view="login"')->assertSeeHtml('value="nobody@example.test"');
        $this->from('/login')->post('/register', ['email' => 'nobody@example.test', 'password' => 'short'])->assertRedirect('/login');
        $this->get('/login')->assertSeeHtml('class="login-error"')->assertSeeHtml('data-login-view="register"');

        $this->from('/login')->get('/lang/de')->assertRedirect('/login');
        $this->get('/login')->assertSeeHtml('<html lang="de">')->assertSee('Erobere das Universum');
        config(['live3d.classic_interface' => true]);
        $this->get('/login')->assertOk()->assertDontSeeHtml('class="login-page"');
    }

    public function testPlanetLinkIsAppliedBeforeRedirectingAndAjaxStaysAvailable(): void
    {
        $second = $this->secondPlanetService;
        $this->assertNotNull($second);
        $this->get('/overview?cp='.$second->getPlanetId(), ['Sec-Fetch-Dest' => 'document'])->assertRedirect('/play-3d#planet');
        $this->assertSame($second->getPlanetId(), (int)User::findOrFail($this->currentUserId)->planet_current);
        $this->get('/ajax/resources?technology=1', ['X-Requested-With' => 'XMLHttpRequest', 'Sec-Fetch-Dest' => 'empty'])->assertOk();
        $this->get('/ajax/fleet/eventbox/fetch', ['Sec-Fetch-Dest' => 'empty'])->assertOk();
    }

    public function testClassicInterfaceCanBeReenabledInTheConfiguration(): void
    {
        config(['live3d.classic_interface' => true]);
        $this->get('/overview', ['Sec-Fetch-Dest' => 'document'])->assertOk();
        $this->get('/play-3d')->assertOk()->assertSee('Originaloberfläche');
    }

    public function testAdministrationPagesOpenInThe3dInterface(): void
    {
        User::findOrFail($this->currentUserId)->assignRole('admin');
        foreach (['/admin/server-settings', '/admin/rules', '/admin/fleet-timing', '/admin/server-administration', '/admin/developer-shortcuts', '/admin/premium-prices'] as $url) {
            $this->get($url, ['Sec-Fetch-Dest' => 'document'])->assertRedirect('/play-3d#admin');
            $this->get($url.'?ui=live3d', ['Sec-Fetch-Dest' => 'iframe'])->assertOk();
        }
    }

    public function testAdministratorCanLeaveAnotherAccountInThe3dInterface(): void
    {
        User::findOrFail($this->currentUserId)->assignRole('admin');
        $other = User::findOrFail(resolve(AutonomousBotService::class)->create('Guest-'.random_int(1000, 9999), ['enabled' => false])->user_id);
        $leave = 'href="'.route('impersonate.leave').'"';
        $this->get('/play-3d')->assertOk()->assertDontSeeHtml($leave);
        $this->post('/admin/developer-shortcuts/impersonate', ['username' => $other->username])->assertRedirect('/overview');
        $this->assertSame($other->id, Auth::id());
        $this->get('/play-3d')->assertOk()->assertSeeHtml($leave);
        $this->get('/impersonate/leave')->assertRedirect('/');
        $this->assertSame($this->currentUserId, Auth::id());
    }

    public function testPlanetCanBeAbandonedOnlyWithPasswordAndNeverHitsAnotherPlanet(): void
    {
        $user = User::findOrFail($this->currentUserId);
        $user->password = bcrypt('Test-only 3D password');
        $user->save();
        $second = $this->secondPlanetService;
        $this->assertNotNull($second);
        $body = ['planet' => $second->getPlanetId(), 'action' => 'abandon-planet', '_token' => csrf_token()];
        $this->postJson('/play-3d/command', $body)->assertUnprocessable();
        $this->postJson('/play-3d/command', [...$body, 'password' => 'wrong'])->assertOk()->assertJsonPath('status', 'error');
        $this->assertSame(0, (int)Planet::findOrFail($second->getPlanetId())->destroyed);
        $token = session()->token();
        $this->postJson('/play-3d/command', [...$body, 'password' => 'Test-only 3D password'])->assertOk()->assertJsonPath('status', 'success');
        $this->assertSame($token, session()->token());
        $remaining = Planet::where('user_id', $this->currentUserId)->where('destroyed', 0)->pluck('id');
        $this->assertFalse($remaining->contains($second->getPlanetId()));
        // Repeating it from an outdated tab must not abandon the next planet.
        $this->postJson('/play-3d/command', [...$body, 'password' => 'Test-only 3D password'])->assertNotFound();
        $this->assertSame($remaining->count(), Planet::where('user_id', $this->currentUserId)->where('destroyed', 0)->count());
    }
}
