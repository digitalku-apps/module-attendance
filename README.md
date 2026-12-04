# Module Attendance (Presensi mandiri)

Presensi mandiri dengan **kode atau QR** yang dibuka pengajar (host). Generik: modul tidak tahu apa itu
"pertemuan", "kelas" atau "mahasiswa" — aplikasi mendaftarkan **sumber presensi** (`AttendanceSource`)
yang menjawab siapa boleh membuka sesi, siapa boleh presensi, dan menulis catatan kehadirannya sendiri.
Dipakai oleh app-siakad-kampus (pertemuan kuliah) dan nanti app-siakad-sekolah.

## Fitur

- **Host** (komponen Livewire yang ditanam aplikasi di halaman pertemuannya): buka sesi (lama menit),
  kode besar 6 karakter + **QR** (berisi tautan presensi dengan kodenya), hitung mundur, jumlah hadir
  langsung `12 / 30` (poll), daftar nama, perpanjang, tutup, layar penuh untuk proyektor.
- **Kode berganti berkala** (opsional): kode & QR berganti tiap N detik agar foto QR tidak bisa dibagikan;
  kode periode sebelumnya masih diterima (toleransi jaringan / poll).
- **Batas lokasi** (opsional): lokasi browser host saat membuka sesi + radius; peserta di luar radius
  ditolak (haversine). Lokasi peserta hanya diminta bila sesi memerlukannya.
- **Peserta**: halaman **Presensi mandiri** (isi kode) dan tautan QR `…/c/{kode}` (setelah login langsung
  tampil sesi yang dituju, satu ketukan "Saya hadir"). Ramah ponsel, RTL benar.
- Sesi tertutup otomatis saat `closes_at` lewat (diperiksa saat dibaca, tanpa scheduler). Host bisa
  menutup lebih awal. `onClose` opsional dipanggil sekali (mis. tandai yang belum hadir sebagai alpa).
- Keamanan: waktu selalu dari server; host hanya yang lolos `canHost`; presensi hanya pengguna login dengan
  izin; batas 10 percobaan/menit per pengguna+IP; perbandingan kode `hash_equals`; satu presensi per
  pengguna per sesi (unique index, aman terhadap balapan); buka/perpanjang/tutup tercatat di audit log.

## Mendaftarkan sumber (di aplikasi)

```php
use Digitalku\Modules\Attendance\AttendanceRegistry;

public function boot(): void
{
    app(AttendanceRegistry::class)
        ->source('siakad.pertemuan', PertemuanSource::class)
        // opsional: letak menu "Presensi mandiri", atau sembunyikan (visible: false)
        ->menu(group: 'siakad-saya', order: 25, when: fn ($user) => $user->mahasiswa()->exists());
}
```

Contoh sumber untuk model "pertemuan" (meeting):

```php
use Digitalku\Modules\Attendance\Contracts\AttendanceSource;
use Digitalku\Modules\Attendance\Contracts\ClosesAttendance;      // opsional
use Digitalku\Modules\Attendance\Contracts\DescribesParticipants; // opsional
use Digitalku\Modules\Attendance\Models\AttendanceSession;
use Illuminate\Contracts\Auth\Authenticatable;

class PertemuanSource implements AttendanceSource, ClosesAttendance, DescribesParticipants
{
    public function canHost(Authenticatable $user, string $subjectId): bool
    {
        $p = Pertemuan::find($subjectId);

        return $p !== null && app(Akses::class)->canEdit($user, $p->kelas);
    }

    public function label(string $subjectId): string
    {
        $p = Pertemuan::with('kelas')->findOrFail($subjectId);

        return "{$p->kelas->label()} · Pertemuan {$p->ke}";
    }

    public function canCheckIn(Authenticatable $user, string $subjectId): bool|string
    {
        $mhs = Mahasiswa::where('user_id', $user->getAuthIdentifier())->first();
        if ($mhs === null || ! Kehadiran::peserta(Pertemuan::findOrFail($subjectId)->kelas)->contains($mhs)) {
            return false;                       // pesan bawaan "tidak terdaftar"
        }

        return $mhs->status === 'aktif' ?: 'Status Anda tidak aktif.'; // string = alasan untuk pengguna
    }

    public function checkIn(Authenticatable $user, string $subjectId, AttendanceSession $session): void
    {
        $mhs = Mahasiswa::where('user_id', $user->getAuthIdentifier())->firstOrFail();
        Presensi::updateOrCreate(                // idempoten
            ['pertemuan_id' => (int) $subjectId, 'mahasiswa_id' => $mhs->id],
            ['status' => 'hadir', 'keterangan' => 'Presensi mandiri'],
        );
    }

    public function expectedCount(string $subjectId): ?int
    {
        return Kehadiran::peserta(Pertemuan::findOrFail($subjectId)->kelas)->count();
    }

    public function onClose(AttendanceSession $session): void
    {
        // Mis. biarkan, atau tandai yang belum presensi sebagai alpa.
    }

    public function participantLabel(Authenticatable $user, string $subjectId): string
    {
        $mhs = Mahasiswa::where('user_id', $user->getAuthIdentifier())->first();

        return $mhs ? "{$mhs->nim} · {$mhs->nama}" : (string) $user->name;
    }
}
```

Tanam panel host di halaman pertemuan (hanya tampil untuk yang lolos `canHost` + izin host):

```blade
<livewire:dk-attendance-host source="siakad.pertemuan" :subject="$pertemuan->id" />
```

Berikan izin ke peran aplikasi (Super Admin otomatis dapat `attendance.*`):

```php
$permissions->grant('dosen', ['attendance.sessions.host'])
    ->grant('mahasiswa', ['attendance.sessions.checkin'])
    ->grant('baak', ['attendance.sessions.settings']);
```

## API

| | |
|---|---|
| Kontrak | `Contracts\AttendanceSource` (wajib), `Contracts\ClosesAttendance`, `Contracts\DescribesParticipants` (opsional) |
| Registry | `AttendanceRegistry::source(string $key, class-string\|AttendanceSource)`, `menu(?group, ?order, ?when, visible)` |
| Layanan | `Attendance`: `open()`, `extend()`, `close()`, `current()`, `codeFor()`, `match()`, `checkIn()`, `participants()`, `count()` |
| Livewire | `dk-attendance-host` — props `source` (string), `subject` (string\|int) |
| Rute | `dk.attendance.admin.index` (GET `/admin/attendance`), `dk.attendance.admin.code` (GET `/admin/attendance/c/{code}`), `dk.attendance.admin.store` (POST, throttle `dk-attendance-checkin`) |
| Izin | `attendance.sessions.checkin`, `attendance.sessions.host`, `attendance.sessions.settings` |
| Pengaturan | `attendance.defaults.duration` (15), `.rotate_seconds` (0 = mati, min 10), `.geofence` (false), `.radius` (100) |
| Tabel | `dk_attendance_sessions`, `dk_attendance_checkins` |

## Catatan desain

- Rute peserta ada di `routes/admin.php` (panel `/admin`, layout admin core), karena mahasiswa/siswa di
  aplikasi Digitalku memakai panel yang sama (menu "Saya"); otomatis mendapat `auth`, locale dan gerbang 2FA.
  Dari QR tanpa login → halaman login → kembali ke tautan QR.
- Izin memakai format core `{grup}.{resource}.{aksi}`, maka `attendance.sessions.*` (bukan `attendance.checkin`).
- Sesi memakai `id` bigint + kolom `ulid` publik: audit log core memakai morph bigint.
- Kode tetap: unik di antara sesi yang masih terbuka (boleh dipakai ulang setelah tutup). Kode berganti:
  HMAC(rahasia sesi + APP_KEY, periode) → tidak disimpan, kolom `code` null.
- Modul mencatat log presensinya sendiri (`dk_attendance_checkins`: waktu, IP, hash user agent, lokasi &
  jarak bila geofence) untuk hitungan host; catatan kehadiran resmi tetap ditulis aplikasi lewat `checkIn()`.

## Pengembangan

```bash
composer install
vendor/bin/pest
vendor/bin/phpstan analyse
vendor/bin/pint --test
```
