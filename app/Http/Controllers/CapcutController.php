<?php

namespace App\Http\Controllers;

use App\Services\CapcutConnection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

class CapcutController extends Controller
{
    public function __construct(private CapcutConnection $connection) {}

    /**
     * Send the admin to CapCut's sign-in page.
     */
    public function connect(Request $request): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        try {
            $login = $this->connection->begin(url('/capcut/callback'));
        } catch (RuntimeException $error) {
            return redirect('/accounts')->withErrors(['capcut' => $error->getMessage()]);
        }
        $request->session()->put('capcut_login', $login);

        return redirect()->away($login['url']);
    }

    public function callback(Request $request): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $pending = $request->session()->pull('capcut_login');
        if (! $pending || ! hash_equals($pending['state'], (string) $request->query('state'))) {
            return redirect('/accounts')->withErrors(['capcut' => 'CapCut-тан келген жауап бұл кіруге сәйкес емес. Қайта көріңіз.']);
        }
        if ($request->filled('error') || ! $request->filled('code')) {
            return redirect('/accounts')->withErrors(['capcut' => 'CapCut-қа кіру тоқтатылды: '.($request->query('error_description') ?? $request->query('error') ?? 'код келмеді')]);
        }
        try {
            $this->connection->complete((string) $request->query('code'), $pending);
        } catch (RuntimeException $error) {
            return redirect('/accounts')->withErrors(['capcut' => $error->getMessage()]);
        }

        return redirect('/accounts')->with('status', 'capcut-connected');
    }

    public function disconnect(Request $request): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $this->connection->disconnect();

        return back();
    }
}
