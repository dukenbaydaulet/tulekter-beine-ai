<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()->role === 'admin', 403);
        $projects = DB::table('project_user')->join('projects', 'projects.id', '=', 'project_user.project_id')
            ->orderBy('projects.name')->get(['project_user.user_id', 'projects.id', 'projects.name'])->groupBy('user_id');

        return Inertia::render('Users', [
            'users' => User::query()->orderByRaw("role = 'admin' desc")->orderBy('name')->get(['id', 'name', 'phone', 'email', 'role', 'created_at'])
                ->map(fn (User $user) => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'phone' => $user->phone,
                    'email' => $user->email,
                    'role' => $user->role,
                    'created_at' => $user->created_at?->toDateString(),
                    'projects' => ($projects[$user->id] ?? collect())->map(fn ($project) => ['id' => $project->id, 'name' => $project->name])->values(),
                ]),
            'me' => $request->user()->id,
        ]);
    }

    public function updateRole(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $data = $request->validate(['role' => 'required|in:admin,user']);
        if ($user->is($request->user())) {
            throw ValidationException::withMessages(['role' => 'Өз рөліңізді өзгерте алмайсыз.']);
        }
        $user->role = $data['role'];
        $user->save();

        return back();
    }
}
