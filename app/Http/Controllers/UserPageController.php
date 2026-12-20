<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

class UserPageController extends Controller
{
    public function show(string $name): View
    {
        $user = User::where('name', $name)->firstOrFail();
        $menuGachas = $user->menuGachas()
            ->where('is_published', true)
            ->latest('created_at')
            ->get();

        return view('users.show', ['user' => $user, 'menuGachas' => $menuGachas]);
    }

    public function json(string $name): JsonResponse
    {
        $user = User::where('name', $name)->firstOrFail();
        $totalMenu = $user->menuGachas()
            ->where('is_published', true)
            ->count();

        return response()->json(['username' => $user->name, 'total_menu' => $totalMenu]);
    }
}
