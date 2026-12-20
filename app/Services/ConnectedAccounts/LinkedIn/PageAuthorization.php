<?php

declare(strict_types=1);

namespace App\Services\ConnectedAccounts\LinkedIn;

use App\Dto\ConnectedAccount\ConnectedAccountData;
use App\Dto\ConnectedAccount\LinkedInOrganization;
use App\Enums\Platform;
use App\Exceptions\PageConnectionException;
use App\Support\InstanceSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;

final readonly class PageAuthorization
{
    private const array SCOPES = ['rw_organization_admin', 'r_organization_social', 'w_organization_social'];

    public function __construct(
        private Factory $http,
        private LinkedInOrganizationDiscovery $discovery,
        private InstanceSettings $settings,
    ) {}

    public function available(): bool
    {
        $client = config('services.organization-pages.client_id');

        return filled($client)
            && filled(config('services.organization-pages.client_secret'))
            && $client !== config('services.linkedin-openid.client_id')
            && $this->settings->platformAvailable(Platform::LinkedIn);
    }

    private function callback(): string
    {
        return rtrim((string) config('app.url'), '/').route('accounts.pages.callback', absolute: false);
    }

    public function url(string $state): string
    {
        return 'https://www.linkedin.com/oauth/v2/authorization?'.http_build_query([
            'client_id' => config('services.organization-pages.client_id'),
            'response_type' => 'code',
            'redirect_uri' => $this->callback(),
            'state' => $state,
            'scope' => implode(' ', self::SCOPES),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{token: string, refresh: ?string, expires: int} */
    public function exchange(string $code): array
    {
        try {
            $response = $this->http->asForm()->acceptJson()->withoutRedirecting()
                ->connectTimeout(4)->timeout(12)->post('https://www.linkedin.com/oauth/v2/accessToken', [
                    'grant_type' => 'authorization_code',
                    'client_id' => config('services.organization-pages.client_id'),
                    'client_secret' => config('services.organization-pages.client_secret'),
                    'redirect_uri' => $this->callback(),
                    'code' => $code,
                ]);
        } catch (ConnectionException) {
            throw new PageConnectionException('provider', 'infrastructure');
        }

        $token = $response->json('access_token');
        $expires = filter_var($response->json('expires_in'), FILTER_VALIDATE_INT);
        $scope = $response->json('scope');
        if (! $response->successful() || ! is_string($token) || blank($token)
            || ! is_int($expires) || $expires <= 0 || $expires > 31536000) {
            throw new PageConnectionException('provider', 'infrastructure');
        }

        if (! is_string($scope) || array_diff(self::SCOPES, preg_split('/[,\s]+/', $scope) ?: [])) {
            throw new PageConnectionException('denied', 'authorization');
        }

        $refresh = $response->json('refresh_token');

        return [
            'token' => $token,
            'refresh' => is_string($refresh) && filled($refresh) ? $refresh : null,
            'expires' => now()->getTimestamp() + $expires,
        ];
    }

    /** @return list<LinkedInOrganization> */
    public function pages(string $token, ?string $target): array
    {
        $pages = array_filter(
            $this->discovery->administeredOrganizations($token),
            fn (LinkedInOrganization $page): bool => ($target === null || $target === $page->id)
                && preg_match('/^[1-9][0-9]*$/D', $page->id) === 1,
        );
        if ($pages === []) {
            throw new PageConnectionException('empty', 'authorization');
        }

        return array_values($pages);
    }

    /** @param array{token: string, refresh: ?string, expires: int} $grant */
    public function account(LinkedInOrganization $page, array $grant): ConnectedAccountData
    {
        return new ConnectedAccountData(
            platform: Platform::LinkedIn,
            remoteAccountId: $page->id,
            handle: $page->vanityName,
            displayName: $page->name,
            avatarUrl: null,
            authMethod: 'oauth',
            accessToken: $grant['token'],
            refreshToken: $grant['refresh'],
            tokenExpiresAt: CarbonImmutable::createFromTimestamp($grant['expires']),
            capabilities: [
                'linkedin_account_type' => 'organization',
                'linkedin_engagement' => true,
                'organization_client' => true,
            ],
        );
    }
}
