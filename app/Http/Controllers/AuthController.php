<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    /**
     * Menampilkan form/halaman login
     */
    public function showLogin()
    {
        return view('auth.login');
    }

    /**
     * Memproses data dari form login (email atau username)
     */
    public function login(Request $request)
    {
        $request->validate([
            'login'    => ['required', 'string'],
            'password' => ['required'],
        ], [
            'login.required'    => 'Email atau username wajib diisi.',
            'password.required' => 'Password wajib diisi.',
        ]);

        // Kalau formatnya email -> cek kolom email, selain itu -> cek kolom username
        $field = filter_var($request->login, FILTER_VALIDATE_EMAIL) ? 'email' : 'username';

        // Hanya akun berstatus Aktif yang boleh login
        if (Auth::attempt([
            $field     => $request->login,
            'password' => $request->password,
            'status'   => 'Aktif',
        ], $request->boolean('remember'))) {
            $request->session()->regenerate();

            return redirect()->intended('dashboard');
        }

        return back()->withErrors([
            'login' => 'Email/username atau password yang Anda masukkan salah, atau akun tidak aktif.',
        ])->onlyInput('login');
    }

    /**
     * Memproses logout user (logout total, termasuk saat mode impersonate)
     */
    public function logout(Request $request)
    {
        Auth::logout();

        // invalidate() menghapus seluruh session, termasuk 'admin_asli'
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }
}