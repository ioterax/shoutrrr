<?php

use App\Enums\ConnectedAccountStatus;
use App\Enums\Platform;
use App\Enums\WorkspaceRole;
use App\Exceptions\TokenRefreshException;
use App\Models\ConnectedAccount;
use App\Models\WorkspaceMembership;
use App\Services\Publishing\TokenManager;
use App\Support\InstanceSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    config([
        'services.linkedin-openid.client_id' => 'personal-client',
        'services.linkedin-openid.client_secret' => 'personal-value',
        'services.organization-pages.client_id' => 'page-client',
        'services.organization-pages.client_secret' => 'page-value',
    ]);
    Http::preventStrayRequests();
});

function pageConsentState(?string $account = null): string
{
    $response = test()->get(route('accounts.pages.redirect', $account ? ['account' => $account] : []))->assertRedirect();
    $url = $response->headers->get('Location');
    parse_str(parse_url($url, PHP_URL_QUERY), $params);
    expect(parse_url($url, PHP_URL_HOST))->toBe('www.linkedin.com')
        ->and($params['client_id'])->toBe('page-client')
        ->and($params['redirect_uri'])->toBe(route('accounts.pages.callback'))
        ->and($params['scope'])->toBe('rw_organization_admin r_organization_social w_organization_social')
        ->and($url)->not->toContain('page-value');

    return $params['state'];
}

function fakePageConsent(array $token = [], ?array $acls = null): void
{
    Http::fake([
        'https://www.linkedin.com/oauth/v2/accessToken' => Http::response(array_replace([
            'access_token' => 'page-bearer',
            'refresh_token' => 'page-refresh',
            'expires_in' => 3600,
            'scope' => 'rw_organization_admin,r_organization_social,w_organization_social',
        ], $token)),
        'https://api.linkedin.com/rest/organizationAcls*' => Http::response([
            'elements' => $acls ?? [
                ['organizationTarget' => 'urn:li:organization:103', 'role' => 'ADMINISTRATOR', 'state' => 'APPROVED'],
                ['organization' => 'urn:li:organization:104', 'role' => 'ADMINISTRATOR', 'state' => 'APPROVED'],
            ],
        ]),
        'https://api.linkedin.com/rest/organizations*' => Http::response([
            'results' => [
                '103' => ['id' => 103, 'localizedName' => 'Page A', 'vanityName' => 'a'],
                '104' => ['id' => 104, 'localizedName' => 'Page B', 'vanityName' => 'b'],
            ],
        ]),
    ]);
}

function pagePicker(?string $account = null): string
{
    $state = pageConsentState($account);
    test()->get(route('accounts.pages.callback', ['state' => $state, 'code' => 'short-code']))
        ->assertRedirect(route('accounts.pages.selection'));
    $response = test()->get(route('accounts.pages.selection'))
        ->assertOk()->assertDontSee('short-code')->assertDontSee($state)
        ->assertDontSee('page-bearer')->assertDontSee('page-refresh')
        ->assertInertia(fn (AssertableInertia $page) => $page->component('accounts/connect-linkedin')
            ->where('person', null)->has('organizations', $account ? 1 : 2)
            ->has('pageSelection.nonce')->where('pageSelection.title', __('pages.title')));

    return $response->inertiaProps('pageSelection.nonce');
}

test('deferred sidebar data and reloads leave the original page selection usable', function () {
    ownerActingIn();
    fakePageConsent();
    $callback = route('accounts.pages.callback', ['state' => pageConsentState(), 'code' => 'one-time-code']);
    $this->get($callback)->assertRedirect(route('accounts.pages.selection'));
    $response = $this->get(route('accounts.pages.selection'))->assertOk();
    $nonce = $response->inertiaProps('pageSelection.nonce');
    $response->assertInertia(fn (AssertableInertia $page) => $page
        ->loadDeferredProps('sidebar', fn (AssertableInertia $reload) => $reload
            ->component('accounts/connect-linkedin')->has('billing')->missing('pageSelection'))
        ->reloadOnly(['notifications'], fn (AssertableInertia $reload) => $reload->has('notifications'))
        ->reload(fn (AssertableInertia $reload) => $reload
            ->where('pageSelection.nonce', $nonce)->has('organizations', 2)));
    Http::assertSentCount(3);
    expect(ConnectedAccount::count())->toBe(0);
    $this->post(route('accounts.pages.store'), ['nonce' => $nonce, 'pages' => ['103']])
        ->assertSessionHas('success', __('pages.connected'));
    expect(ConnectedAccount::sole()->remote_account_id)->toBe('103');
    $this->get(route('accounts.pages.selection'))->assertRedirect(route('accounts.index'))
        ->assertSessionHas('error', __('pages.expired'));
    $this->get($callback)->assertSessionHas('error', __('pages.expired'));
    Http::assertSentCount(5);
});

test('reading the picker cannot renew a grant or expose a stale selection', function (string $change) {
    ownerActingIn();
    fakePageConsent(['expires_in' => $change === 'grant' ? 120 : 3600]);
    $nonce = pagePicker();
    $this->travel(1)->minute();
    $this->get(route('accounts.pages.selection'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('pageSelection.nonce', $nonce));

    match ($change) {
        'window' => $this->travel(9)->minutes(),
        'grant' => $this->travel(1)->minute(),
        'client' => config(['services.organization-pages.client_id' => 'different-client']),
        'actor' => ownerActingIn(),
        'replacement' => pageConsentState(),
        'invalid' => $this->withSession(['accounts.pages.selection' => 'corrupt']),
    };

    $this->get(route('accounts.pages.selection'))->assertRedirect(route('accounts.index'))
        ->assertSessionMissing('accounts.pages.selection')->assertSessionHas('error', __('pages.expired'));
    $this->post(route('accounts.pages.store'), ['nonce' => $nonce, 'pages' => ['103']])
        ->assertSessionHas('error', __('pages.expired'));
    Http::assertSentCount(3);
    expect(ConnectedAccount::withoutGlobalScopes()->count())->toBe(0);
})->with(['window', 'grant', 'client', 'actor', 'replacement', 'invalid']);

test('incomplete selections from an earlier release fail closed', function (string $field) {
    ownerActingIn();
    fakePageConsent();
    pagePicker();
    $context = Crypt::decrypt(session('accounts.pages.selection'));
    data_forget($context, $field);
    $this->withSession(['accounts.pages.selection' => Crypt::encrypt($context)])
        ->get(route('accounts.pages.selection'))
        ->assertRedirect(route('accounts.index'))
        ->assertSessionMissing('accounts.pages.selection')
        ->assertSessionHas('error', __('pages.expired'));
    Http::assertSentCount(3);
})->with(['nonce', 'data', 'data.pages', 'data.grant.expires']);

test('a separate grant connects only chosen pages and never replaces the personal client', function () {
    [$user, $workspace] = ownerActingIn();
    $person = ConnectedAccount::factory()->create(['workspace_id' => $workspace->id, 'platform' => Platform::LinkedIn, 'remote_account_id' => '11']);
    $person->secret()->create(['access_token' => 'unchanged']);
    fakePageConsent();
    $this->get(route('accounts.index'))->assertInertia(fn (AssertableInertia $page) => $page->where('pageConnection', __('pages.connect')));
    $nonce = pagePicker();
    expect(ConnectedAccount::count())->toBe(1);
    $selection = ['nonce' => $nonce, 'pages' => ['103']];
    $this->post(route('accounts.pages.store'), $selection)->assertRedirect(route('accounts.index'))->assertSessionHas('success', __('pages.connected'));
    $page = ConnectedAccount::where('remote_account_id', '103')->sole();
    expect($page->usesOrganizationClient())->toBeTrue()
        ->and($page->linkedInAuthorUrn())->toBe('urn:li:organization:103')
        ->and($page->secret->access_token)->toBe('page-bearer')
        ->and($page->secret->refresh_token)->toBe('page-refresh')
        ->and($person->fresh()->secret->access_token)->toBe('unchanged')
        ->and($person->fresh()->usesOrganizationClient())->toBeFalse()
        ->and(ConnectedAccount::count())->toBe(2);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request['client_id'] === 'page-client' && $request['client_secret'] === 'page-value'
        && $request['redirect_uri'] === route('accounts.pages.callback') && $request['code'] === 'short-code');
    $this->post(route('accounts.pages.store'), $selection)->assertSessionHas('error', __('pages.expired'));
    $this->post(route('accounts.reconnect', $page))->assertRedirect(route('accounts.pages.redirect', ['account' => $page->id]));
    $this->get(route('accounts.pages.redirect', ['account' => $person->id]))->assertForbidden();
    $nonce = pagePicker($page->id);
    $this->post(route('accounts.pages.store'), ['nonce' => $nonce, 'pages' => ['104']])->assertSessionHas('error');
    expect(ConnectedAccount::count())->toBe(2);
});

test('missing or shared credentials hide the pages option and reject direct access', function (?string $value) {
    ownerActingIn();
    config(['services.organization-pages.client_id' => $value]);
    $this->get(route('accounts.index'))->assertInertia(fn (AssertableInertia $page) => $page->where('pageConnection', null));
    $this->get(route('accounts.pages.redirect'))->assertNotFound();
    $this->get(route('accounts.pages.callback'))->assertNotFound();
    $this->get(route('accounts.pages.selection'))->assertNotFound();
    $this->post(route('accounts.pages.store'))->assertNotFound();
    Http::assertNothingSent();
})->with([null, 'personal-client', '']);

test('page authorization is unavailable when the platform is disabled', function () {
    ownerActingIn();
    app(InstanceSettings::class)->update(['platforms_enabled' => ['linkedin' => false]]);
    $this->get(route('accounts.pages.redirect'))->assertNotFound();
    Http::assertNothingSent();
});

test('invalid, denied, reused and expired states never exchange a code', function () {
    ownerActingIn();
    $state = pageConsentState();
    $this->get(route('accounts.pages.callback', ['state' => 'invalid', 'code' => 'blocked']))->assertSessionHas('error', __('pages.expired'));
    $this->get(route('accounts.pages.callback', ['state' => $state, 'code' => 'blocked']))->assertSessionHas('error', __('pages.expired'));
    $this->get(route('accounts.pages.callback', ['state' => pageConsentState(), 'error' => 'denied']))->assertSessionHas('error', __('pages.denied'));
    $state = pageConsentState();
    $this->travel(11)->minutes();
    $this->get(route('accounts.pages.callback', ['state' => $state, 'code' => 'blocked']))->assertSessionHas('error', __('pages.expired'));
    Http::assertNothingSent();
});

test('provider rejection, incomplete permissions and absent admin grants never create a personal connection', function (array $token, ?array $acls, string $reason) {
    ownerActingIn();
    fakePageConsent($token, $acls);
    $this->get(route('accounts.pages.callback', ['state' => pageConsentState(), 'code' => 'code']))
        ->assertRedirect(route('accounts.index'))->assertSessionHas('error', __('pages.'.$reason));
    expect(ConnectedAccount::count())->toBe(0);
})->with([
    [['access_token' => ''], null, 'provider'],
    [['expires_in' => 0], null, 'provider'],
    [['scope' => 'rw_organization_admin'], null, 'denied'],
    [[], [], 'empty'],
    [[], [['organization' => 'urn:li:organization:103', 'state' => 'PENDING', 'role' => 'ADMINISTRATOR']], 'empty'],
    [[], [['organization' => 'urn:li:organization:104', 'role' => 'MEMBER', 'state' => 'APPROVED']], 'empty'],
    [[], [['organization' => 'urn:li:organization:103', 'role' => 'ADMINISTRATOR']], 'empty'],
    [[], [['organization' => 'urn:li:organization:104', 'state' => 'APPROVED']], 'empty'],
]);

test('picker rejects arbitrary, duplicate or unselected ids', function (array $ids) {
    ownerActingIn();
    fakePageConsent();
    $this->post(route('accounts.pages.store'), ['nonce' => pagePicker(), 'pages' => $ids])->assertSessionHas('error');
    expect(ConnectedAccount::count())->toBe(0);
})->with([[['101']], [['103', '103']], [[103]], [[]], [[['type' => 'person']]]]);

test('changing the workspace or exceeding the selection lifetime cannot complete a grant', function (bool $expire) {
    ownerActingIn();
    fakePageConsent();
    $nonce = pagePicker();
    if ($expire) {
        $this->travel(11)->minutes();
    } else {
        ownerActingIn();
    }
    $this->post(route('accounts.pages.store'), ['nonce' => $nonce, 'pages' => ['103']])->assertSessionHas('error', __('pages.expired'));
    expect(ConnectedAccount::withoutGlobalScopes()->count())->toBe(0);
})->with([true, false]);

test('the entire selection rolls back on a personal id collision', function () {
    [, $workspace] = ownerActingIn();
    $person = ConnectedAccount::factory()->create(['workspace_id' => $workspace->id, 'platform' => Platform::LinkedIn, 'remote_account_id' => '104']);
    $person->secret()->create(['access_token' => 'protected']);
    fakePageConsent();
    $this->post(route('accounts.pages.store'), ['nonce' => pagePicker(), 'pages' => ['103', '104']])->assertSessionHas('error', __('pages.conflict'));
    expect(ConnectedAccount::count())->toBe(1)->and($person->fresh()->secret->access_token)->toBe('protected');
});

test('an organization refresh is routed to its own client and never sends an empty refresh token', function (bool $withRefresh) {
    ownerActingIn();
    fakePageConsent(['refresh_token' => $withRefresh ? 'renew' : null]);
    $this->post(route('accounts.pages.store'), ['nonce' => pagePicker(), 'pages' => ['103']])->assertSessionHas('success');
    $account = ConnectedAccount::sole();
    $tokens = app(TokenManager::class);
    $tokens->fresh($account, force: true);
    if ($withRefresh) {
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request['grant_type'] === 'refresh_token' && $request['client_id'] === 'page-client'
            && $request['client_secret'] === 'page-value' && $request['refresh_token'] === 'renew');
    } else {
        $this->travel(2)->hours();
        expect(fn () => $tokens->fresh($account, force: true))->toThrow(TokenRefreshException::class);
        expect($account->fresh()->status)->toBe(ConnectedAccountStatus::NeedsAttention);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && $request['grant_type'] === 'refresh_token');
    }
})->with([true, false]);

test('page connection translations are complete and localized', function () {
    $english = trans('pages', [], 'en');
    $portuguese = trans('pages', [], 'pt_BR');
    expect(array_keys($english))->toBe(array_keys($portuguese));
    foreach ($english as $key => $message) {
        expect($portuguese[$key])->not->toBe($message)->not->toBeEmpty();
    }
});

test('members without account management cannot begin, finish or submit a page grant', function () {
    [$user, $workspace] = ownerActingIn();
    WorkspaceMembership::where('workspace_id', $workspace->id)
        ->where('user_id', $user->id)->update(['role' => WorkspaceRole::Member->value]);
    $this->actingAs($user->fresh());
    $this->get(route('accounts.pages.redirect'))->assertForbidden();
    $this->get(route('accounts.pages.callback'))->assertForbidden();
    $this->get(route('accounts.pages.selection'))->assertForbidden();
    $this->post(route('accounts.pages.store'))->assertForbidden();
    Http::assertNothingSent();
});

test('the callback cannot use a different client or actor', function (bool $changeClient) {
    ownerActingIn();
    $state = pageConsentState();
    if ($changeClient) {
        config(['services.organization-pages.client_id' => 'replacement']);
    } else {
        ownerActingIn();
    }
    $this->get(route('accounts.pages.callback', ['state' => $state, 'code' => 'stale']))->assertSessionHas('error', __('pages.expired'));
    Http::assertNothingSent();
})->with([true, false]);

test('a provider timeout is localized and does not expose authorization material', function () {
    ownerActingIn();
    Http::fake(['https://www.linkedin.com/oauth/v2/accessToken' => Http::failedConnection()]);
    $this->get(route('accounts.pages.callback', ['state' => pageConsentState(), 'code' => 'sensitive']))
        ->assertSessionHas('error', __('pages.provider'))->assertDontSee('sensitive');
});

test('an authorization can select multiple administered pages with no personal account', function () {
    ownerActingIn();
    fakePageConsent();
    $this->post(route('accounts.pages.store'), ['nonce' => pagePicker(), 'pages' => ['103', '104']])
        ->assertSessionHas('success', __('pages.connected'));
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.linkedin.com/rest/organizations?ids=List(103,104)'
        && $request->hasHeader('X-Restli-Protocol-Version', '2.0.0'));
    expect(ConnectedAccount::count())->toBe(2)
        ->and(ConnectedAccount::all()->every(fn ($page) => $page->usesOrganizationClient()))->toBeTrue();
});

test('admin access is checked again after the page picker', function () {
    ownerActingIn();
    Http::fake([
        'https://www.linkedin.com/oauth/v2/accessToken' => Http::response([
            'access_token' => 'temporary',
            'expires_in' => 1000,
            'scope' => 'rw_organization_admin r_organization_social w_organization_social',
        ]),
        'https://api.linkedin.com/rest/organizationAcls*' => Http::sequence()
            ->push(['elements' => [
                ['organization' => 'urn:li:organization:103', 'role' => 'ADMINISTRATOR', 'state' => 'APPROVED'],
                ['organization' => 'urn:li:organization:104', 'role' => 'ADMINISTRATOR', 'state' => 'APPROVED'],
            ]])
            ->push(['elements' => [['organization' => 'urn:li:organization:104', 'role' => 'ADMINISTRATOR', 'state' => 'APPROVED']]]),
        'https://api.linkedin.com/rest/organizations*' => Http::response([
            'results' => ['103' => ['id' => 103], '104' => ['id' => 104]],
        ]),
    ]);
    $this->post(route('accounts.pages.store'), ['nonce' => pagePicker(), 'pages' => ['103']])
        ->assertSessionHas('error', __('pages.denied'));
    expect(ConnectedAccount::count())->toBe(0);
});
