<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class RegisterController extends Controller
{
    public function showRegistrationForm()
    {
        return view('auth.register');
    }

    public function register(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:users,name', 'not_regex:/\./'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'name.not_regex' => 'ユーザー名に「.」は使用できません。',
        ]);

        // User model has a hashed cast on password, so plain password will be hashed.
        $user = User::create([
            'name' => $data['name'],
            'email' => null,
            'password' => $data['password'],
        ]);

        Auth::login($user);

        return redirect()->route('dashboard')->with('message', '登録が完了しました。');
    }
}
