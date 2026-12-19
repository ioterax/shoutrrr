<?php

declare(strict_types=1);

use App\Models\ConnectedAccount;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    ConnectedAccount::factory()->linkedin()->create();
});

it('resolves numeric organization references without contacting LinkedIn', function (string|int $reference): void {
    $this->artisan('linkedin:org-lookup', ['reference' => $reference])
        ->expectsOutputToContain('urn:li:organization:12345')
        ->assertSuccessful();
})->with([12345, '12345', 'https://www.linkedin.com/company/12345/']);

it('rejects a boolean reference instead of treating it as an organization ID', function (): void {
    $this->artisan('linkedin:org-lookup', ['reference' => true])
        ->expectsOutput('Provide a LinkedIn organization reference or numeric ID.')
        ->assertFailed();
});
