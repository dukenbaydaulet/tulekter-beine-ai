<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class SessionController extends Controller
{
    public function index(Request $request)
    {
        return $request->user() ? redirect()->route('projects') : Inertia::render('Home', [
            'projectName' => $request->session()->has('invite')
                ? DB::table('projects')->where('invite', $request->session()->get('invite'))->value('name')
                : null,
        ]);
    }

    public function invite(Request $request, string $invite)
    {
        abort_unless(DB::table('projects')->where('invite', $invite)->exists(), 404);
        $request->session()->put('invite', $invite);

        return $request->user() ? $this->enter($request) : redirect()->route('login');
    }

    private function credentials(Request $request): array
    {
        $phone = preg_replace('/[\s()\-]/', '', (string) $request->input('phone'));
        $request->merge(['phone' => preg_replace('/^\+/', '', $phone)]);
        $rules = ['phone' => ['required', 'regex:/^[1-9][0-9]{7,14}$/'], 'password' => ['required', 'string', 'min:4', 'max:72']];

        return $request->validate($rules);
    }

    public function login(Request $request)
    {
        if (! Auth::attempt($this->credentials($request))) {
            throw ValidationException::withMessages(['phone' => 'Телефон нөмірі немесе пароль қате.']);
        }

        return $this->enter($request);
    }

    private function enter(Request $request)
    {
        $request->session()->regenerate();
        $invite = $request->session()->pull('invite');
        if ($invite) {
            $project = DB::table('projects')->where('invite', $invite)->firstOrFail();
            DB::table('project_user')->insertOrIgnore(['project_id' => $project->id, 'user_id' => $request->user()->id]);

            return redirect('/projects/'.$project->id);
        }

        return redirect()->route('projects');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
