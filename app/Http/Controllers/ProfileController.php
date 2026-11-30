<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class ProfileController extends Controller
{
    /**
     * Menampilkan halaman edit profil (Manajemen Profil)
     */
    public function edit()
    {
        $user = Auth::user();
        return view('profile.edit', compact('user'));
    }

    /**
     * Menyimpan perubahan profil (username & email)
     */
    public function update(Request $request)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'username' => ['required', 'string', 'max:45', 'alpha_dash', 'unique:ms_pengguna,username,' . $user->id_pengguna . ',id_pengguna'],
            'email'    => ['required', 'email', 'max:45', 'unique:ms_pengguna,email,' . $user->id_pengguna . ',id_pengguna'],
        ], [
            'username.required'   => 'Username wajib diisi.',
            'username.alpha_dash' => 'Username hanya boleh berisi huruf, angka, strip (-), dan garis bawah (_), tanpa spasi.',
            'username.unique'     => 'Username ini sudah dipakai akun lain.',
            'username.max'        => 'Username maksimal 45 karakter.',
            'email.required'      => 'Email wajib diisi.',
            'email.email'         => 'Format email tidak valid.',
            'email.unique'        => 'Email ini sudah dipakai akun lain.',
        ]);

        $user->username = $validated['username'];
        $user->email    = $validated['email'];
        $user->save();

        return redirect()->route('profile.edit')->with('success', 'Profil berhasil diperbarui.');
    }

    /**
     * Halaman /ubah-password lama: sekarang dialihkan ke Manajemen Profil Akses
     * dan pop-up ubah kata sandi langsung dibuka.
     */
    public function editPassword()
    {
        return redirect()->route('profile.edit')->with('open_pw_modal', true);
    }

    /**
     * Menyimpan password baru (selalu kembali ke halaman Manajemen Profil Akses).
     * - Berhasil: notifikasi hijau di halaman profil.
     * - Gagal: pop-up terbuka lagi dengan pesan error di dalamnya.
     */
    public function updatePassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'current_password' => ['required', 'current_password'],
            'password'         => ['required', 'confirmed', 'min:8'],
        ], [
            'current_password.required'         => 'Kata sandi saat ini wajib diisi.',
            'current_password.current_password' => 'Kata sandi saat ini salah.',
            'password.required'                 => 'Kata sandi baru wajib diisi.',
            'password.confirmed'                => 'Konfirmasi kata sandi baru tidak cocok.',
            'password.min'                      => 'Kata sandi baru minimal 8 karakter.',
        ]);

        if ($validator->fails()) {
            return redirect()->route('profile.edit')
                ->withErrors($validator, 'updatePassword');
        }

        Auth::user()->update([
            'password' => Hash::make($request->password),
        ]);

        return redirect()->route('profile.edit')
            ->with('success', 'Kata sandi berhasil diubah. Gunakan kata sandi baru pada login berikutnya.');
    }

    /**
     * Rute lama /notifikasi (dulu data dummy): dialihkan ke halaman notifikasi asli.
     */
    public function notifications()
    {
        return redirect('/notifications');
    }

    /**
     * Rute lama /kelola-akun-tim (dulu data dummy): dialihkan ke halaman akun tim asli.
     */
    public function manageUsers()
    {
        return redirect()->route('users.profile-auth');
    }
}