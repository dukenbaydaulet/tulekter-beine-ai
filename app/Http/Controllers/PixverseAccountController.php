<?php

namespace App\Http\Controllers;

use App\Console\Commands\ServerCheck;
use App\Services\CapcutConnection;
use App\Services\CapcutMcp;
use App\Services\PixverseAccounts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class PixverseAccountController extends Controller
{
    public function __construct(private PixverseAccounts $accounts) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user()->role === 'admin', 403);
        $photo = $this->accounts->photoId();
        $video = $this->accounts->videoId();
        $rows = array_map(fn ($account) => [
            'id' => $account['id'],
            'name' => $account['name'],
            'username' => $account['username'],
            'photo' => $account['id'] === $photo,
            'video' => $account['id'] === $video,
        ], $this->accounts->saved());
        $fresh = $request->boolean('fresh');

        return Inertia::render('Accounts', [
            'accounts' => $rows,
            'balances' => Inertia::defer(fn () => collect($rows)->mapWithKeys(fn ($row) => [$row['id'] => $this->accounts->info($row['id'], $fresh)])),
            'capcut' => Inertia::defer(fn () => $this->capcutProfile(), 'capcut'),
            'serverCheck' => is_file(ServerCheck::path()) ? json_decode((string) file_get_contents(ServerCheck::path()), true) : null,
        ]);
    }

    /**
     * Whether the studio is linked to CapCut and, if so, which account answers.
     *
     * @return array{connected: bool, nickname: ?string, error: ?string}
     */
    private function capcutProfile(): array
    {
        if (! app(CapcutConnection::class)->connected()) {
            return ['connected' => false, 'nickname' => null, 'error' => null];
        }
        try {
            $profile = app(CapcutMcp::class)->call('capcut_get_profile');
            $nickname = data_get($profile, 'nickname') ?? data_get($profile, 'user.nickname') ?? data_get($profile, 'name') ?? data_get($profile, 'text');

            return ['connected' => true, 'nickname' => is_string($nickname) ? mb_substr($nickname, 0, 120) : null, 'error' => null];
        } catch (RuntimeException $error) {
            return ['connected' => true, 'nickname' => null, 'error' => $error->getMessage()];
        }
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $data = $request->validate(['name' => 'required|string|max:60', 'token' => 'required|string|max:4000']);
        try {
            $this->accounts->add($data['name'], $data['token']);
        } catch (RuntimeException $error) {
            throw ValidationException::withMessages(['token' => $error->getMessage()]);
        }

        return back();
    }

    public function makeDefault(Request $request, string $id, string $kind): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $this->accounts->makeDefault($id, $kind);

        return back();
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $this->accounts->remove($id);

        return back();
    }
}
