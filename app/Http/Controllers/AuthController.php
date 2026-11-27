<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function login()
    {
        return view('auth.login');
    }

    public function authenticate(Request $request)
    {
        $credentials = $request->validate(['username' => ['required'], 'password' => ['required']]);

        if (! Auth::attempt([...$credentials, 'is_active' => true])) {
            return back()->withErrors(['username' => 'Username atau password tidak sesuai.'])->onlyInput('username');
        }

        $request->session()->regenerate();
        app(AuditLogger::class)->log('login', ['module' => 'auth', 'description' => 'Masuk ke sistem']);

        if (Auth::user()->must_change_password) {
            return redirect()->route('password.change');
        }

        return redirect()->route(Auth::user()->role.'.dashboard');
    }

    public function logout(Request $request)
    {
        app(AuditLogger::class)->log('logout', ['module' => 'auth', 'description' => 'Keluar dari sistem']);
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    public function changePassword()
    {
        return view('auth.change-password');
    }

    public function updatePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', 'min:8'],
        ]);

        $request->user()->update(['password' => Hash::make($data['password']), 'must_change_password' => false]);
        app(AuditLogger::class)->log('password_changed', ['module' => 'auth', 'description' => 'Mengubah kata sandi']);

        return redirect()->route($request->user()->role.'.dashboard')->with('status', 'Password berhasil diubah.');
    }
}
