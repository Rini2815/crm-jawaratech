<nav class="sb-topnav navbar navbar-expand navbar-dark" style="background: linear-gradient(135deg, #12161f 0%, #0d1b2a 40%, #450a10 100%) !important; border-bottom: 4px solid #525363bc !important; box-shadow: 0 4px 6px rgba(0, 0, 0, 0.4);">
    <!-- Logo & Brand di Pojok Kiri Atas (ke Dashboard, terbuka untuk semua role) -->
    <a class="navbar-brand ps-3 fw-bold d-flex align-items-center" href="{{ route('dashboard') }}">
        <img src="{{ asset('image/logo.png') }}" alt="Logo" style="width: 32px; height: 32px; object-fit: contain; background: #fff; border-radius: 4px; padding: 2px; margin-right: 10px;">
        <span>CRM Jawaratech</span>
    </a>
    
    <!-- Tombol Toggle Sidebar -->
    <button class="btn btn-link btn-sm order-1 order-lg-0 me-4 me-lg-0 text-white" id="sidebarToggle" href="#!"><i class="fas fa-bars fa-lg"></i></button>
    
    <!-- Spacer Pengisi Jarak -->
    <div class="d-none d-md-inline-block form-inline ms-auto me-0 me-md-3 my-2 my-md-0"></div>
    
    <!-- Menu Navbar Kanan (Notifikasi & User Superadmin) -->
    <ul class="navbar-nav ms-auto ms-md-0 me-3 me-lg-4 align-items-center">
        
        <!-- 1. ICON LONCENG NOTIFIKASI CRM (SUDAH DINAMIS) -->
        @php
            $nbU = auth()->user();
            $nbRoleNama = trim((string) ($nbU->role ?? ''));
            $nbIsSuper = strcasecmp($nbRoleNama, 'Super Administrator') === 0;

            // Cabang akun (kosong = Owner / Digital Marketing, melihat semua cabang)
            $nbCabang = $nbU->id_cabang ?? null;

            // Antrean follow-up yang belum dihubungi.
            // Admin cabang: hanya konsumen cabangnya (tr_follow_up -> ms_unit -> ms_konsumen.id_cabang)
            $nbBase = \Illuminate\Support\Facades\DB::table('tr_follow_up')
                ->join('ms_unit', 'tr_follow_up.id_unit', '=', 'ms_unit.id_unit')
                ->join('ms_konsumen', 'ms_unit.id_konsumen', '=', 'ms_konsumen.id_konsumen')
                ->where('tr_follow_up.status', 'Belum Dihubungi');

            if ($nbCabang) {
                $nbBase->where('ms_konsumen.id_cabang', $nbCabang);
            }

            $notifList = (clone $nbBase)
                ->select('ms_konsumen.nama', 'ms_unit.jenis_unit', 'ms_unit.merek', 'tr_follow_up.tanggal_jadwal', 'ms_konsumen.no_whatsapp')
                ->orderBy('tr_follow_up.tanggal_jadwal', 'asc')
                ->take(4) // Tampilkan maksimal 4 notif terbaru di dropdown
                ->get();

            $globalNotifCount = (clone $nbBase)->count();

            // Apakah role ini boleh membuka menu Pengingat Perawatan (Superadmin selalu boleh)
            $nbBolehPengingat = $nbIsSuper;
            if (!$nbIsSuper) {
                try {
                    $nbBolehPengingat = \Illuminate\Support\Facades\DB::table('ms_hak_akses')
                        ->where('id_role', $nbU->id_role)
                        ->where('modul', 'pengingat-perawatan')
                        ->where('aksi', 'lihat')
                        ->exists();
                } catch (\Throwable $e) {
                    $nbBolehPengingat = false;
                }
            }

            // Tujuan klik notifikasi: halaman Pengingat Perawatan (jika role berizin), selain itu halaman Notifikasi
            $nbUrlPengingat = $nbBolehPengingat
                ? route('schedules.index')
                : route('notifications.index');
        @endphp

        <li class="nav-item dropdown me-3 position-relative">
            <a class="nav-link text-white position-relative px-2" id="navbarDropdownNotif" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                <i class="fas fa-bell fa-lg"></i>
                <!-- Badge Jumlah Notifikasi Muncul Hanya Jika Ada Notif -->
                @if($globalNotifCount > 0)
                <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size: 0.65rem; padding: 0.25em 0.45em;">
                    {{ $globalNotifCount }}
                    <span class="visually-hidden">Notifikasi Perawatan</span>
                </span>
                @endif
            </a>

            <!-- Pop-up Dropdown Notifikasi -->
            <ul class="dropdown-menu dropdown-menu-end shadow-lg py-0" aria-labelledby="navbarDropdownNotif" style="background-color: #0f172a; border: 1px solid #334155; min-width: 330px; border-radius: 12px; overflow: hidden;">
                <!-- Header Pop-Up -->
                <li class="dropdown-header d-flex justify-content-between align-items-center py-2 px-3" style="background-color: #1e293b; color: #f8fafc; border-bottom: 1px solid #334155;">
                    <span class="fw-bold"><i class="fas fa-tools text-primary me-2"></i> Pengingat Perawatan</span>
                    <span class="badge bg-primary rounded-pill">{{ $globalNotifCount }} Pelanggan</span>
                </li>

                <!-- Isi Daftar Notifikasi Dinamis dari Database -->
                <div style="max-height: 300px; overflow-y: auto;">
                    @forelse($notifList as $notif)
                        @php
                            $jenis = strtolower($notif->jenis_unit ?? '');
                            $icon = 'fa-tools'; $icon_color = 'text-primary'; $bg_color = 'bg-primary';
                            if (str_contains($jenis, 'ac')) { $icon = 'fa-snowflake'; $icon_color = 'text-info'; $bg_color = 'bg-info'; } 
                            elseif (str_contains($jenis, 'dispenser')) { $icon = 'fa-tint'; $icon_color = 'text-warning'; $bg_color = 'bg-warning'; } 
                            elseif (str_contains($jenis, 'cuci')) { $icon = 'fa-tshirt'; $icon_color = 'text-success'; $bg_color = 'bg-success'; } 
                            elseif (str_contains($jenis, 'heater')) { $icon = 'fa-fire'; $icon_color = 'text-danger'; $bg_color = 'bg-danger'; }

                            // Nomor WhatsApp format internasional (08xxx -> 628xxx) untuk link wa.me
                            $noWa = preg_replace('/[^0-9]/', '', (string) $notif->no_whatsapp);
                            if (str_starts_with($noWa, '0')) { $noWa = '62' . substr($noWa, 1); }
                        @endphp
                        <li>
                            <a class="dropdown-item d-flex align-items-start gap-3 py-2 px-3 border-bottom border-secondary border-opacity-25" href="{{ $nbUrlPengingat }}" style="color: #f8fafc; white-space: normal;">
                                <div class="{{ $bg_color }} bg-opacity-25 {{ $icon_color }} p-2 rounded-circle mt-1">
                                    <i class="fas {{ $icon }} fa-fw"></i>
                                </div>
                                <div class="flex-grow-1">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <!-- Nama Asli dari Database -->
                                        <strong class="small text-white">{{ $notif->nama }}</strong>
                                        <span class="text-warning extra-small" style="font-size: 0.7rem;"><i class="fas fa-clock me-1"></i>Jatuh Tempo</span>
                                    </div>
                                    <p class="mb-1 small text-light opacity-75">Perawatan {{ $notif->jenis_unit }} - {{ $notif->merek }}</p>
                                    <div class="d-flex gap-2 mt-1">
                                        <button type="button" class="btn btn-sm btn-success py-0 px-2 rounded-pill" style="font-size: 0.75rem;" onclick="window.open('https://wa.me/{{ $noWa }}', '_blank'); event.preventDefault();">
                                            <i class="fab fa-whatsapp me-1"></i> Chat
                                        </button>
                                    </div>
                                </div>
                            </a>
                        </li>
                    @empty
                        <li>
                            <div class="p-4 text-center text-muted small">
                                Belum ada pelanggan yang masuk jadwal perawatan.
                            </div>
                        </li>
                    @endforelse
                </div>

                <!-- Footer Pop-up -->
                <li style="border-top: 1px solid #334155;">
                    <a class="dropdown-item text-center fw-bold text-info py-2 small" href="{{ $nbUrlPengingat }}">
                        Lihat Semua Pengingat <i class="fas fa-arrow-right ms-1"></i>
                    </a>
                </li>
            </ul>
        </li>

        <!-- PENANDA MODE IMPERSONATE (hanya muncul saat Superadmin sedang masuk sebagai akun lain) -->
        @if(session('admin_asli'))
            <li class="nav-item me-3">
                <span class="badge bg-warning text-dark rounded-pill px-3 py-2">
                    <i class="fas fa-user-secret me-1"></i> Mode Impersonate
                </span>
            </li>
        @endif

        <!-- 2. DROPDOWN USER (badge role) -->
        @php
            $nbRoleRaw = (string) (auth()->user()->role ?? '');
            $nbRoleLabel = $nbRoleRaw !== '' ? ucwords(str_replace(['_', '-'], ' ', $nbRoleRaw)) : 'Pengguna';
            $nbIsAdmin = str_contains(strtolower($nbRoleRaw), 'admin');
        @endphp
        <li class="nav-item dropdown">
            <a class="nav-link dropdown-toggle nb-role-pill {{ $nbIsAdmin ? 'is-admin' : 'is-marketing' }}" id="navbarDropdown" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                <i class="fas {{ $nbIsAdmin ? 'fa-user-shield' : 'fa-bullhorn' }} me-1"></i> {{ $nbRoleLabel }}
            </a>
            <ul class="dropdown-menu dropdown-menu-end shadow border-0" aria-labelledby="navbarDropdown" style="background: #0d1b2a; border-radius: 8px;">
                <!-- Menu 1: Profil Saya -->
                <li><a class="dropdown-item text-white py-2" href="{{ route('profile.edit') ?? '#' }}" style="transition: 0.2s;"><i class="fas fa-user me-2 text-info"></i> Profil Saya</a></li>

                <!-- Menu 2: Kembali ke Administrator (hanya saat mode impersonate) -->
                @if(session('admin_asli'))
                    <li>
                        <form method="POST" action="{{ route('users.leave-impersonate') }}">
                            @csrf
                            <button type="submit" class="dropdown-item text-white py-2" style="transition: 0.2s;">
                                <i class="fas fa-user-shield me-2 text-warning"></i> Kembali ke Administrator
                            </button>
                        </form>
                    </li>
                @endif

                <li><hr class="dropdown-divider my-1" style="border-color: rgba(255, 255, 255, 0.15);" /></li>

                <!-- Menu 3: Keluar (logout total, selalu tampil) -->
                <li>
                    <a class="dropdown-item text-white py-2" href="#" style="transition: 0.2s;" data-bs-toggle="modal" data-bs-target="#modalLogoutConfirm">
                        <i class="fas fa-sign-out-alt me-2 text-danger"></i> Keluar
                    </a>
                </li>
            </ul>
        </li>
    </ul>
</nav>

<!-- Form Logout (dipakai tombol "Ya, Keluar" di modal) -->
<form id="nbLogoutForm" method="POST" action="{{ route('logout') }}" class="d-none">
    @csrf
</form>

<!-- Modal Konfirmasi Logout -->
<div class="modal fade" id="modalLogoutConfirm" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 420px;">
        <div class="modal-content nb-logout-modal rounded-4 border-0 shadow-lg overflow-hidden">
            <div class="nb-logout-bar"></div>
            <div class="modal-body text-center p-4 pt-4">
                <div class="mb-3">
                    <div class="nb-logout-icon mx-auto rounded-circle d-flex align-items-center justify-content-center">
                        <i class="fas fa-sign-out-alt fa-lg text-danger"></i>
                    </div>
                </div>
                <h5 class="fw-bold mb-2">Yakin ingin keluar?</h5>

                @if(session('admin_asli'))
                    <p class="text-light opacity-75 small mb-2">
                        Anda sedang masuk sebagai <strong class="text-white">{{ $nbRoleLabel }}</strong> (Mode Impersonate).
                    </p>
                    <p class="text-light opacity-75 small mb-4">
                        Keluar akan mengakhiri sesi sepenuhnya. Untuk masuk lagi, Anda harus login dengan <strong class="text-white">email &amp; password</strong>.
                        Ingin kembali ke Administrator tanpa password? Pilih <strong class="text-warning">Kembali ke Administrator</strong> di menu profil.
                    </p>
                @else
                    <p class="text-light opacity-75 small mb-4">
                        Anda akan keluar dari sesi CRM Jawaratech dan diarahkan kembali ke halaman login.
                    </p>
                @endif

                <div class="d-flex justify-content-center gap-2">
                    <button type="button" class="btn btn-outline-light rounded-pill px-4" data-bs-dismiss="modal">
                        <i class="fas fa-times me-1"></i> Batal
                    </button>
                    <button type="button" class="btn btn-danger rounded-pill px-4 fw-bold" onclick="document.getElementById('nbLogoutForm').submit();">
                        <i class="fas fa-sign-out-alt me-1"></i> Ya, Keluar
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<style>
    /* Badge role di pojok kanan atas */
    .nb-role-pill {
        display: inline-flex;
        align-items: center;
        padding: 6px 14px !important;
        border-radius: 999px;
        font-size: 13px;
        font-weight: 700;
        letter-spacing: 0.2px;
        transition: all 0.2s ease;
    }

    .nb-role-pill.is-admin {
        color: #fecaca !important;
        background: rgba(239, 68, 68, 0.22);
        border: 1px solid rgba(248, 113, 113, 0.55);
        box-shadow: 0 0 12px rgba(239, 68, 68, 0.25);
    }

    .nb-role-pill.is-marketing {
        color: #bae6fd !important;
        background: rgba(56, 189, 248, 0.2);
        border: 1px solid rgba(56, 189, 248, 0.55);
        box-shadow: 0 0 12px rgba(56, 189, 248, 0.25);
    }

    .nb-role-pill.is-admin:hover,
    .nb-role-pill.is-admin:focus,
    .nb-role-pill.is-admin.show {
        color: #ffffff !important;
        background: rgba(239, 68, 68, 0.38);
        box-shadow: 0 0 16px rgba(239, 68, 68, 0.45);
    }

    .nb-role-pill.is-marketing:hover,
    .nb-role-pill.is-marketing:focus,
    .nb-role-pill.is-marketing.show {
        color: #ffffff !important;
        background: rgba(56, 189, 248, 0.35);
        box-shadow: 0 0 16px rgba(56, 189, 248, 0.45);
    }

    /* Modal logout */
    .nb-logout-modal {
        background: linear-gradient(160deg, #0f172a 0%, #1e293b 100%);
        color: #fff;
        border: 1px solid rgba(239, 68, 68, 0.25) !important;
    }

    .nb-logout-bar {
        height: 5px;
        background: linear-gradient(90deg, #ef4444, #f97316, #ef4444);
    }

    .nb-logout-icon {
        width: 64px;
        height: 64px;
        background: rgba(239, 68, 68, 0.15);
        border: 1px solid rgba(239, 68, 68, 0.4);
        animation: nbPulse 1.8s ease-in-out infinite;
    }

    @keyframes nbPulse {
        0%   { box-shadow: 0 0 0 0 rgba(239, 68, 68, 0.45); }
        70%  { box-shadow: 0 0 0 14px rgba(239, 68, 68, 0); }
        100% { box-shadow: 0 0 0 0 rgba(239, 68, 68, 0); }
    }

    #modalLogoutConfirm.fade .modal-dialog {
        transform: scale(0.85) translateY(20px);
        transition: transform 0.25s ease-out, opacity 0.25s ease-out;
    }

    #modalLogoutConfirm.show .modal-dialog {
        transform: scale(1) translateY(0);
    }
</style>