<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Cabang;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserManagementController extends Controller
{
    // Role bawaan: tidak pernah dihapus otomatis dan selalu boleh melihat SEMUA cabang (id_cabang kosong)
    private const ROLE_SEMUA_CABANG = ['Super Administrator', 'Digital Marketing'];

    // Role yang tidak ikut terhapus otomatis walaupun sudah tidak ada penggunanya
    // (Admin Cabang dijaga supaya pengaturan menunya tidak hilang)
    private const ROLE_DIJAGA = ['Super Administrator', 'Digital Marketing', 'Admin Cabang'];

    /**
     * Akun yang sedang login (saat impersonate, ini adalah akun yang ditiru).
     */
    private function saya(): User
    {
        return Auth::user();
    }

    /**
     * Hanya Super Administrator yang mengelola semua cabang, semua role, dan tab Hak Akses.
     */
    private function sayaSuper(): bool
    {
        $peran = $this->saya()->peran;

        return $peran && strcasecmp(trim($peran->nama_role), 'Super Administrator') === 0;
    }

    /**
     * Non-Superadmin wajib punya cabang. Tanpa cabang, filter cabang tidak bisa dipasang
     * dan akun itu bisa mengelola semua pengguna, jadi ditolak saja.
     */
    private function pastikanBolehKelola(): void
    {
        if (!$this->sayaSuper() && !$this->saya()->id_cabang) {
            abort(403, 'Akun Anda belum memiliki cabang, hubungi Super Administrator.');
        }
    }

    /**
     * Pengguna yang boleh diubah/dihapus akun ini.
     * Superadmin: semua. Non-Superadmin: hanya pengguna di cabangnya sendiri.
     */
    private function queryPengguna()
    {
        $q = User::query();

        if (!$this->sayaSuper()) {
            $q->where('id_cabang', $this->saya()->id_cabang);
        }

        return $q;
    }

    public function index()
    {
        $this->pastikanBolehKelola();

        $isSuper = $this->sayaSuper();
        $me      = $this->saya();

        // Daftar cabang untuk dropdown "Cabang" di form tambah/ubah pengguna
        // (non-Superadmin hanya melihat cabangnya sendiri)
        $cabang = Cabang::orderBy('id_cabang')
            ->when(!$isSuper, fn ($q) => $q->where('id_cabang', $me->id_cabang))
            ->get();
        $namaCabang = $cabang->pluck('nama_cabang', 'id_cabang');

        // 1. Mengambil data pengguna beserta role-nya
        //    Tiap pengguna diberi atribut nama_cabang ("Semua Cabang" bila id_cabang kosong)
        $users = $this->queryPengguna()->with('peran')->get();
        $users->each(function ($u) use ($namaCabang) {
            $u->setAttribute('nama_cabang', $u->id_cabang ? ($namaCabang[$u->id_cabang] ?? '-') : 'Semua Cabang');
        });

        // 2. Role tambahan untuk dropdown modal create/edit.
        //    Non-Superadmin hanya boleh memakai rolenya sendiri (tidak bisa menaikkan hak akses).
        $customRoles = Role::whereNotIn('nama_role', ['Super Administrator', 'Digital Marketing'])
            ->when(!$isSuper, fn ($q) => $q->where('id_role', $me->id_role))
            ->orderBy('id_role')
            ->get()
            ->map(fn($role) => [
                'id'          => $role->id_role,
                'name'        => $role->nama_role,
                'description' => $role->deskripsi,
            ])
            ->all();

        // Tab Hak Akses hanya untuk Superadmin
        $rolesData   = [];
        $totalGroups = 0;
        $permissions = [];

        if ($isSuper) {
            // 3. Jumlah user per role
            $jumlahPerRole = User::select('id_role', DB::raw('COUNT(*) as total'))
                ->groupBy('id_role')
                ->pluck('total', 'id_role');

            // 4. Daftar seluruh role dari ms_role
            $rolesData = Role::orderBy('id_role')->get()->map(function ($role) use ($jumlahPerRole) {
                return [
                    'id'          => $role->id_role,
                    'name'        => $role->nama_role,
                    'description' => $role->deskripsi,
                    'users'       => (int) ($jumlahPerRole[$role->id_role] ?? 0),
                    'status'      => 'Active',
                ];
            })->all();

            $totalGroups = count($rolesData);

            // 5. Matriks perizinan dari ms_hak_akses (aksi 'lihat'), bentuk: [nama_role][menu] = 1
            $hakAkses = DB::table('ms_hak_akses')
                ->join('ms_role', 'ms_role.id_role', '=', 'ms_hak_akses.id_role')
                ->where('ms_hak_akses.aksi', 'lihat')
                ->select('ms_role.nama_role', 'ms_hak_akses.modul')
                ->get();

            foreach ($hakAkses as $row) {
                $permissions[$row->nama_role][$row->modul] = 1;
            }
        }

        // true = tab "Hak Akses" (matriks & tambah/hapus role) boleh ditampilkan
        $bolehKelolaRole = $isSuper;

        // 6. Kirim semua variabel ke view gabungan
        return view('user-management.index', compact(
            'users',
            'customRoles',
            'rolesData',
            'totalGroups',
            'permissions',
            'cabang',
            'bolehKelolaRole'
        ));
    }

    public function store(Request $request)
    {
        $this->pastikanBolehKelola();

        // Non-Superadmin: role dipaksa sama dengan rolenya sendiri, cabang dipaksa ke cabangnya
        if (!$this->sayaSuper()) {
            $request->merge([
                'role'      => $this->saya()->peran->nama_role,
                'id_cabang' => $this->saya()->id_cabang,
            ]);
        }

        // 1. Validasi data yang masuk dari form modal
        //    (username boleh dikosongkan, nanti dibuat otomatis dari email)
        //    Cabang wajib dipilih untuk role selain Super Administrator dan Digital Marketing
        $request->validate([
            'name'        => 'required|string|max:45',
            'username'    => 'nullable|string|max:45|alpha_dash|unique:ms_pengguna,username',
            'email'       => 'required|string|email|max:45|unique:ms_pengguna,email',
            'role'        => 'required|string|exists:ms_role,nama_role',
            'id_cabang'   => [
                Rule::requiredIf(fn () => !in_array($request->role, self::ROLE_SEMUA_CABANG, true)),
                'nullable',
                'exists:ms_cabang,id_cabang',
            ],
            'status'      => 'nullable|string',
            'no_whatsapp' => 'nullable|string|max:15',
            'password'    => 'required|string|min:8|confirmed',
        ], $this->pesanCabang());

        // 2. Ubah nama role dari form menjadi id_role
        $role = Role::where('nama_role', $request->role)->firstOrFail();

        // 3. Memasukkan data ke dalam database
        User::create([
            'id_role'     => $role->id_role,
            'id_cabang'   => $this->tentukanCabang($request->role, $request->id_cabang),
            'username'    => $request->filled('username') ? $request->username : $this->buatUsername($request->email),
            'nama'        => $request->name,
            'email'       => $request->email,
            'no_whatsapp' => $request->no_whatsapp,
            'status'      => $this->normalisasiStatus($request->status),
            'password'    => Hash::make($request->password),
        ]);

        // 4. Kembalikan ke halaman manajemen dengan pesan sukses
        return redirect()->route('hak-akses')->with('success', 'Data pengguna baru berhasil ditambahkan!');
    }

    public function update(Request $request, $id)
    {
        $this->pastikanBolehKelola();

        // Non-Superadmin hanya bisa mengubah pengguna di cabangnya sendiri (selain itu 404)
        $user = $this->queryPengguna()->where('id_pengguna', $id)->firstOrFail();

        if (!$this->sayaSuper()) {
            $request->merge([
                'role'      => $this->saya()->peran->nama_role,
                'id_cabang' => $this->saya()->id_cabang,
            ]);
        }

        $request->validate([
            'name'        => 'required|string|max:45',
            'username'    => 'nullable|string|max:45|alpha_dash|unique:ms_pengguna,username,' . $id . ',id_pengguna',
            'email'       => 'required|string|email|max:45|unique:ms_pengguna,email,' . $id . ',id_pengguna',
            'role'        => 'required|string|exists:ms_role,nama_role',
            'id_cabang'   => [
                Rule::requiredIf(fn () => !in_array($request->role, self::ROLE_SEMUA_CABANG, true)),
                'nullable',
                'exists:ms_cabang,id_cabang',
            ],
            'status'      => 'nullable|string',
            'no_whatsapp' => 'nullable|string|max:15',
            'password'    => 'nullable|string|min:8|confirmed',
        ], $this->pesanCabang());

        $role = Role::where('nama_role', $request->role)->firstOrFail();

        $user->nama      = $request->name;
        $user->email     = $request->email;
        $user->id_role   = $role->id_role;
        $user->id_cabang = $this->tentukanCabang($request->role, $request->id_cabang);

        if ($request->filled('username')) {
            $user->username = $request->username;
        }

        if ($request->has('status')) {
            $user->status = $this->normalisasiStatus($request->status);
        }

        if ($request->has('no_whatsapp')) {
            $user->no_whatsapp = $request->no_whatsapp;
        }

        if ($request->filled('password')) {
            $user->password = Hash::make($request->password);
        }

        $user->save();

        return redirect()->route('hak-akses')->with('success', 'Data pengguna berhasil diperbarui!');
    }

    public function destroy($id)
    {
        $this->pastikanBolehKelola();

        // Non-Superadmin hanya bisa menghapus pengguna di cabangnya sendiri (selain itu 404)
        $user = $this->queryPengguna()->where('id_pengguna', $id)->firstOrFail();

        if (auth()->id() == $user->id_pengguna) {
            return redirect()->route('hak-akses')->with('error', 'Gagal! Anda tidak dapat menghapus akun Anda sendiri yang sedang aktif.');
        }

        // Simpan id_role dulu sebelum pengguna dihapus
        $idRole = $user->id_role;

        try {
            $user->delete();
        } catch (QueryException $e) {
            // Akun yang sudah punya riwayat (log audit / follow up) ditolak oleh database
            return redirect()->route('hak-akses')->with('error', 'Akun ini sudah memiliki riwayat aktivitas sehingga tidak bisa dihapus. Ubah statusnya menjadi Tidak Aktif saja.');
        }

        // Hapus role dari ms_role jika sudah tidak dipakai pengguna mana pun,
        // supaya card role tersebut ikut hilang dari halaman manajemen pengguna.
        // Role bawaan dan Admin Cabang tidak pernah dihapus.
        $role = Role::find($idRole);

        if (
            $role
            && !in_array($role->nama_role, self::ROLE_DIJAGA, true)
            && !User::where('id_role', $idRole)->exists()
        ) {
            try {
                DB::transaction(function () use ($role) {
                    // ms_hak_akses punya foreign key ke ms_role (ON DELETE NO ACTION),
                    // jadi hak akses milik role ini harus dihapus dulu
                    DB::table('ms_hak_akses')->where('id_role', $role->id_role)->delete();
                    $role->delete();
                });
            } catch (QueryException $e) {
                // Role masih dipakai tabel lain, biarkan saja tetap ada
            }
        }

        return redirect()->route('hak-akses')->with('success', 'Data pengguna berhasil dihapus permanen!');
    }

    /**
     * Cabang yang disimpan untuk akun:
     * Super Administrator & Digital Marketing selalu kosong (melihat semua cabang),
     * role lain memakai cabang yang dipilih di form.
     */
    private function tentukanCabang(string $namaRole, $idCabang): ?int
    {
        if (in_array($namaRole, self::ROLE_SEMUA_CABANG, true)) {
            return null;
        }

        return $idCabang ? (int) $idCabang : null;
    }

    private function pesanCabang(): array
    {
        return [
            'id_cabang.required' => 'Cabang wajib dipilih untuk role ini.',
            'id_cabang.exists'   => 'Cabang yang dipilih tidak valid.',
        ];
    }

    /**
     * Ubah nilai status dari form menjadi nilai enum di ms_pengguna: 'Aktif' atau 'Tidak Aktif'
     */
    private function normalisasiStatus($status)
    {
        $status = strtolower(trim($status ?? ''));

        return in_array($status, ['nonaktif', 'non aktif', 'tidak aktif', 'inactive']) ? 'Tidak Aktif' : 'Aktif';
    }

    /**
     * Buat username otomatis dari bagian depan email (dijamin unik)
     */
    private function buatUsername(string $email): string
    {
        $dasar = Str::limit(preg_replace('/[^A-Za-z0-9_.-]/', '', Str::before($email, '@')), 40, '');
        $dasar = $dasar !== '' ? $dasar : 'user';
        $username = $dasar;
        $i = 1;

        while (User::where('username', $username)->exists()) {
            $username = $dasar . $i++;
        }

        return $username;
    }
}