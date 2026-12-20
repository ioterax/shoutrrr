<?php

declare(strict_types=1);

namespace App\Http\Controllers\ConnectedAccounts;

use App\Exceptions\PageConnectionException;
use App\Http\Controllers\Controller;
use App\Models\ConnectedAccount;
use App\Services\ConnectedAccounts\AccountConnectionService;
use App\Services\ConnectedAccounts\LinkedIn\PageAuthorization;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

final class OrganizationPageController extends Controller
{
    private const string STATE = 'accounts.pages.state';

    private const string PICKER = 'accounts.pages.selection';

    public function __construct(
        private readonly PageAuthorization $authorization,
        private readonly AccountConnectionService $connections,
    ) {}

    private function authorizeManager(Request $request): void
    {
        abort_unless($this->authorization->available(), 404);
        abort_unless(Context::get('workspace_id') && $request->user()->can('create', ConnectedAccount::class), 403);
    }

    public function redirect(Request $request): RedirectResponse
    {
        $this->authorizeManager($request);
        $target = null;
        if ($request->has('account')) {
            $id = $request->query('account');
            abort_unless(is_string($id) && Str::isUuid($id), 404);
            $account = ConnectedAccount::query()->findOrFail($id);
            abort_unless($account->usesOrganizationClient() && $request->user()->can('update', $account), 403);
            $target = $account->remote_account_id;
        }

        $request->session()->forget(self::PICKER);
        $nonce = $this->remember($request, self::STATE, ['target' => $target]);

        return redirect()->away($this->authorization->url($nonce));
    }

    public function callback(Request $request): Response
    {
        $this->authorizeManager($request);

        $context = $this->consume($request, self::STATE, $request->query('state'));
        $code = $request->query('code');
        if ($request->has('error') || ! is_string($code) || blank($code)) {
            throw new PageConnectionException('denied', 'authorization');
        }

        $grant = $this->authorization->exchange($code);
        $pages = $this->authorization->pages($grant['token'], $context['target']);
        $nonce = $this->remember($request, self::PICKER, [
            'grant' => $grant,
            'ids' => array_column($pages, 'id'),
            'target' => $context['target'],
        ]);

        return Inertia::render('accounts/connect-linkedin', [
            'organizations' => $pages,
            'person' => null,
            'pageSelection' => [
                'nonce' => $nonce,
                'title' => __('pages.title'),
                'hint' => __('pages.hint'),
                'submit' => __('pages.submit'),
                'cancel' => __('pages.cancel'),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManager($request);

        $context = $this->consume($request, self::PICKER, $request->input('nonce'));
        $grant = $context['grant'];
        $ids = $request->input('pages');
        if (! is_array($ids) || ! array_is_list($ids) || $ids === [] || count($ids) > count($context['ids'])) {
            throw new PageConnectionException('invalid');
        }
        foreach ($ids as $id) {
            if (! is_string($id) || ! in_array($id, $context['ids'], true)) {
                throw new PageConnectionException('invalid');
            }
        }
        if (count(array_unique($ids)) !== count($ids)) {
            throw new PageConnectionException('invalid');
        }
        if ($grant['expires'] <= now()->getTimestamp()) {
            throw new PageConnectionException('expired');
        }

        $pages = collect($this->authorization->pages($grant['token'], $context['target']))->keyBy('id');
        DB::transaction(function () use ($pages, $ids, $grant, $request): void {
            foreach ($ids as $id) {
                $page = $pages->get($id);
                if ($page === null) {
                    throw new PageConnectionException('denied', 'authorization');
                }
                $this->connections->store($this->authorization->account($page, $grant), $request->user());
            }
        });

        return redirect()->route('accounts.index')->with('success', __('pages.connected'));
    }

    /** @param array<string, mixed> $data */
    private function remember(Request $request, string $key, array $data): string
    {
        $nonce = Str::random(48);
        $request->session()->put($key, Crypt::encrypt([
            'nonce' => $nonce,
            'actor' => $request->user()->getKey(),
            'workspace' => Context::get('workspace_id'),
            'client' => config('services.organization-pages.client_id'),
            'until' => now()->addMinutes(10)->getTimestamp(),
            'data' => $data,
        ]));

        return $nonce;
    }

    /** @return array<string, mixed> */
    private function consume(Request $request, string $key, mixed $nonce): array
    {
        $sealed = $request->session()->pull($key);
        try {
            $context = is_string($sealed) ? Crypt::decrypt($sealed) : null;
        } catch (DecryptException) {
            $context = null;
        }
        if (! is_array($context) || ! is_string($nonce) || ! hash_equals($context['nonce'], $nonce)
            || $context['until'] <= now()->getTimestamp()
            || $context['actor'] !== $request->user()->getKey()
            || $context['workspace'] !== Context::get('workspace_id')
            || $context['client'] !== config('services.organization-pages.client_id')) {
            throw new PageConnectionException('expired');
        }

        return $context['data'];
    }
}
