<?php
/**
 * Dashboard Set Soal — icca.ruzman.my.id
 * Satu file untuk semua: login, upload JSON, buat baru, edit, terbitkan/sembunyikan,
 * tampil di halaman depan, duplikat, unduh, ganti alamat (slug), hapus, ganti password.
 *
 * Struktur folder (dibuat otomatis):
 *   data/            -> privat (dikunci .htaccess): config, registry, file sumber semua set
 *   data/sets/*.json -> file sumber (termasuk draft)
 *   sets/*.json      -> salinan publik dari set yang DITERBITKAN (dibaca index.html)
 *   sets/index.json  -> daftar set yang tampil di halaman depan
 */
declare(strict_types=1);

const SITE_NAME   = 'icca.ruzman.my.id';
const DEFAULT_WA  = '6289657721121';
const MAX_BYTES   = 1048576; // 1 MB per file
const DATA_DIR    = __DIR__ . '/data';
const SRC_DIR     = DATA_DIR . '/sets';
const PUB_DIR     = __DIR__ . '/sets';
const CONFIG_FILE = DATA_DIR . '/config.php';
const REG_FILE    = DATA_DIR . '/registry.php';
const GUARD       = "<?php http_response_code(404); exit; ?>\n";
const TIMEZONE    = 'Asia/Jakarta'; // ganti ke 'Asia/Makassar' (WITA) atau 'Asia/Jayapura' (WIT) kalau perlu

date_default_timezone_set(TIMEZONE);

// ---------------------------------------------------------------- session
ini_set('session.use_strict_mode', '1');
session_name('icca_dash');
session_set_cookie_params([
    'lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
    'secure' => is_https(),
]);
session_start();
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

// ---------------------------------------------------------------- helpers
function is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443');
}
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function base_url(): string {
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return (is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? SITE_NAME) . $dir . '/';
}
function set_url(string $slug): string { return base_url() . '?s=' . rawurlencode($slug); }
function self_url(array $q = []): string { return 'dashboard.php' . ($q ? '?' . http_build_query($q) : ''); }
function redirect(array $q = []): void { header('Location: ' . self_url($q)); exit; }
function flash(string $type, string $msg): void { $_SESSION['flash'][] = [$type, $msg]; }
function csrf(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h(csrf()) . '">'; }
function valid_slug(string $s): bool { return (bool)preg_match('/^[a-z0-9](?:[a-z0-9-]{0,58}[a-z0-9])?$/', $s) && $s !== 'index'; }
function slugify(string $s): string {
    $t = function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) : $s;
    $t = strtolower((string)($t ?: $s));
    $t = trim((string)preg_replace('/[^a-z0-9]+/', '-', $t), '-');
    $t = substr($t, 0, 60);
    $t = trim($t, '-');
    if ($t === '' || $t === 'index') $t = 'set-soal';
    return $t;
}
function unique_slug(string $base, array $reg, string $except = ''): string {
    $slug = $base; $i = 2;
    while (isset($reg[$slug]) && $slug !== $except) { $slug = substr($base, 0, 55) . '-' . $i++; }
    return $slug;
}
function fmt_time(int $t): string {
    $bulan = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    return date('j', $t) . ' ' . $bulan[(int)date('n', $t)] . ' ' . date('Y, H:i', $t);
}

// ---------------------------------------------------------------- storage
function ensure_dirs(): void {
    foreach ([DATA_DIR, SRC_DIR, PUB_DIR] as $d) if (!is_dir($d)) @mkdir($d, 0755, true);
    if (!file_exists(DATA_DIR . '/.htaccess')) @file_put_contents(DATA_DIR . '/.htaccess', "Require all denied\nDeny from all\n");
    if (!file_exists(DATA_DIR . '/index.html')) @file_put_contents(DATA_DIR . '/index.html', '');
    if (!file_exists(SRC_DIR . '/index.html')) @file_put_contents(SRC_DIR . '/index.html', '');
}
function atomic_write(string $file, string $content): bool {
    $tmp = $file . '.tmp' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $content, LOCK_EX) === false) return false;
    return @rename($tmp, $file);
}
function read_guarded(string $file): array {
    if (!is_file($file)) return [];
    $raw = (string)file_get_contents($file);
    if (strpos($raw, GUARD) === 0) $raw = substr($raw, strlen(GUARD));
    $d = json_decode($raw, true);
    return is_array($d) ? $d : [];
}
function write_guarded(string $file, array $data): bool {
    return atomic_write($file, GUARD . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
}
function config(): array { return read_guarded(CONFIG_FILE); }
function registry(): array { return read_guarded(REG_FILE); }
function save_registry(array $reg): void { ksort($reg); write_guarded(REG_FILE, $reg); }
function src_file(string $slug): string { return SRC_DIR . '/' . $slug . '.json'; }
function pub_file(string $slug): string { return PUB_DIR . '/' . $slug . '.json'; }
function pretty_json($data): string {
    return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
}

/** Samakan registry dengan file yang ada (mis. file yang di-upload lewat FTP). */
function sync_registry(): array {
    $reg = registry();
    $changed = false;
    foreach (glob(PUB_DIR . '/*.json') ?: [] as $f) {
        $slug = basename($f, '.json');
        if ($slug === 'index' || !valid_slug($slug) || isset($reg[$slug])) continue;
        @copy($f, src_file($slug));
        $reg[$slug] = ['published' => true, 'listed' => true, 'created' => filemtime($f), 'updated' => filemtime($f)];
        $changed = true;
    }
    foreach (glob(SRC_DIR . '/*.json') ?: [] as $f) {
        $slug = basename($f, '.json');
        if (!valid_slug($slug) || isset($reg[$slug])) continue;
        $reg[$slug] = ['published' => false, 'listed' => false, 'created' => filemtime($f), 'updated' => filemtime($f)];
        $changed = true;
    }
    foreach ($reg as $slug => $m) {
        if (!is_file(src_file($slug))) { unset($reg[$slug]); $changed = true; }
    }
    if ($changed) { save_registry($reg); rebuild_public($reg); }
    return $reg;
}

/** Tulis ulang salinan publik + sets/index.json sesuai status. */
function rebuild_public(array $reg): void {
    $list = [];
    foreach ($reg as $slug => $m) {
        $src = src_file($slug);
        if (!is_file($src)) continue;
        if (!empty($m['published'])) {
            $content = (string)file_get_contents($src);
            if (!is_file(pub_file($slug)) || file_get_contents(pub_file($slug)) !== $content) atomic_write(pub_file($slug), $content);
            if (!empty($m['listed'])) {
                $info = summarize(json_decode($content, true) ?: []);
                $list[] = ['slug' => $slug, 'title' => $info['title'], 'footer' => $info['footer'],
                    'sets' => $info['sets'], 'mc' => $info['mc'], 'essay' => $info['essay'], 'updated' => $m['updated'] ?? 0];
            }
        } elseif (is_file(pub_file($slug))) {
            @unlink(pub_file($slug));
        }
    }
    // hapus salinan publik yang sudah tidak terdaftar
    foreach (glob(PUB_DIR . '/*.json') ?: [] as $f) {
        $slug = basename($f, '.json');
        if ($slug !== 'index' && !isset($reg[$slug])) @unlink($f);
    }
    usort($list, fn($a, $b) => strcmp($a['title'], $b['title']));
    atomic_write(PUB_DIR . '/index.json', json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
}

// ---------------------------------------------------------------- validasi soal
function pick(array $a, array $keys) { foreach ($keys as $k) if (array_key_exists($k, $a)) return $a[$k]; return null; }
function quiz_sets(array $q): array {
    if (isset($q['sets']) && is_array($q['sets'])) return $q['sets'];
    if (isset($q['mc']) || isset($q['essay'])) return [$q];
    return [];
}
function summarize(array $q): array {
    $sets = quiz_sets($q); $mc = 0; $es = 0; $per = [];
    foreach ($sets as $i => $s) {
        if (!is_array($s)) continue;
        $m = pick($s, ['mc', 'pilihan_ganda']); $e = pick($s, ['essay', 'uraian']);
        $cm = is_array($m) ? count($m) : 0; $ce = is_array($e) ? count($e) : 0;
        $mc += $cm; $es += $ce;
        $per[] = ['name' => (string)($s['name'] ?? 'Set ' . ($i + 1)), 'mc' => $cm, 'essay' => $ce];
    }
    return ['title' => is_string($q['title'] ?? null) && $q['title'] !== '' ? strip_tags($q['title']) : 'Tanpa judul',
        'footer' => is_string($q['footer'] ?? null) ? strip_tags($q['footer']) : '',
        'student' => is_string($q['student'] ?? null) ? $q['student'] : 'Icca',
        'sets' => count($per), 'mc' => $mc, 'essay' => $es, 'per' => $per];
}
/** @return string[] daftar kesalahan (kosong = valid) */
function validate_quiz($q): array {
    $err = [];
    if (!is_array($q) || array_is_list_compat($q)) return ['Isi JSON harus berupa objek { ... }, bukan daftar atau teks.'];
    if (isset($q['title']) && !is_string($q['title'])) $err[] = '"title" harus berupa teks.';
    foreach (['subtitle', 'student', 'footer'] as $f) if (isset($q[$f]) && !is_string($q[$f])) $err[] = "\"$f\" harus berupa teks.";
    $wa = $q['whatsapp'] ?? $q['wa'] ?? null;
    if ($wa !== null && !preg_match('/^\+?[\d\s-]{8,20}$/', (string)$wa)) $err[] = '"whatsapp" harus nomor seperti 6289657721121.';
    $sets = quiz_sets($q);
    if (!$sets) return array_merge($err, ['Tidak ada "sets". Minimal harus ada 1 set soal.']);
    foreach ($sets as $si => $s) {
        $sn = 'Set ' . ($si + 1);
        if (!is_array($s)) { $err[] = "$sn: harus berupa objek."; continue; }
        if (isset($s['name'])) { if (!is_string($s['name'])) $err[] = "$sn: \"name\" harus teks."; else $sn = '“' . $s['name'] . '”'; }
        $mc = pick($s, ['mc', 'pilihan_ganda']) ?? [];
        $es = pick($s, ['essay', 'uraian']) ?? [];
        if (!is_array($mc)) { $err[] = "$sn: \"mc\" harus berupa daftar [ ... ]."; $mc = []; }
        if (!is_array($es)) { $err[] = "$sn: \"essay\" harus berupa daftar [ ... ]."; $es = []; }
        if (!count($mc) && !count($es)) $err[] = "$sn: belum ada soal (mc dan essay kosong).";
        foreach (array_values($mc) as $i => $m) {
            $p = "$sn › PG no. " . ($i + 1);
            if (!is_array($m)) { $err[] = "$p: harus berupa objek."; continue; }
            $qq = pick($m, ['question', 'q', 'soal']);
            if (!is_string($qq) || trim($qq) === '') $err[] = "$p: \"question\" (teks soal) kosong.";
            $o = pick($m, ['options', 'o', 'pilihan']);
            if (!is_array($o) || count($o) < 2 || count($o) > 6) { $err[] = "$p: \"options\" harus berisi 2–6 pilihan."; $o = []; }
            else foreach (array_values($o) as $j => $opt) if ((!is_string($opt) && !is_numeric($opt)) || trim((string)$opt) === '') $err[] = "$p: pilihan ke-" . ($j + 1) . ' kosong.';
            $a = pick($m, ['answer', 'ans', 'jawaban']);
            $n = count($o);
            if ($a === null) $err[] = "$p: \"answer\" belum diisi (contoh: \"B\").";
            elseif ($n) {
                if (is_int($a)) $idx = $a;
                elseif (is_string($a) && preg_match('/^[A-Fa-f]$/', trim($a))) $idx = ord(strtoupper(trim($a))) - 65;
                elseif (is_string($a) && ctype_digit($a)) $idx = (int)$a;
                else $idx = -1;
                if ($idx < 0 || $idx >= $n) $err[] = "$p: jawaban \"" . (is_scalar($a) ? $a : '?') . '" tidak ada di pilihan (A–' . chr(64 + $n) . ').';
            }
            $pc = pick($m, ['passage_count', 'span']);
            if ($pc !== null && (!is_int($pc) || $pc < 1)) $err[] = "$p: \"passage_count\" harus angka ≥ 1.";
        }
        foreach (array_values($es) as $i => $e) {
            $p = "$sn › Essay no. " . (count($mc) + $i + 1);
            if (!is_array($e)) { $err[] = "$p: harus berupa objek."; continue; }
            $qq = pick($e, ['question', 'q', 'soal']);
            if (!is_string($qq) || trim($qq) === '') $err[] = "$p: \"question\" (teks soal) kosong.";
            $k = pick($e, ['key', 'answer_key', 'kunci']);
            if ($k !== null && !is_string($k)) $err[] = "$p: \"key\" harus berupa teks.";
        }
    }
    return $err;
}
function array_is_list_compat(array $a): bool {
    if (function_exists('array_is_list')) return array_is_list($a) && $a !== [];
    return $a !== [] && array_keys($a) === range(0, count($a) - 1);
}
/** Ubah teks mentah jadi array + daftar error. */
function parse_json_text(string $raw, ?array &$data): array {
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
    if (trim((string)$raw) === '') return ['File/teks JSON kosong.'];
    if (strlen($raw) > MAX_BYTES) return ['Ukuran JSON terlalu besar (maks 1 MB).'];
    $data = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return ['JSON tidak bisa dibaca: ' . json_last_error_msg() . '. Cek koma, tanda kutip, dan kurung { } [ ]. Tombol “Rapikan & cek” di editor bisa menunjukkan barisnya.'];
    }
    return validate_quiz($data);
}

function template_quiz(): array {
    return [
        'title' => 'Latihan Bahasa Indonesia',
        'student' => 'Icca',
        'subtitle' => 'Semangat belajar, Icca! Kamu pasti bisa! 💪✨',
        'footer' => 'Kelas 3 SD · SAS Semester I · Dibuat dengan 💖 oleh Mommy',
        'whatsapp' => DEFAULT_WA,
        'sets' => [[
            'name' => 'Set 1',
            'mc' => [
                ['question' => 'Benda yang berbentuk bulat adalah ....', 'options' => ['Buku', 'Bola', 'Pensil', 'Penggaris'], 'answer' => 'B'],
                ['passage' => '<b>📖 Bacaan untuk nomor 2 dan 3:</b><br>Rina senang membantu ibu. Setiap pagi ia menyapu halaman.', 'passage_count' => 2,
                    'question' => 'Ide pokok bacaan di atas adalah ....', 'options' => ['Rina anak yang rajin membantu ibu.', 'Rina pergi ke sekolah.', 'Ibu pergi ke pasar.', 'Rina suka makan.'], 'answer' => 'A'],
                ['question' => 'Kalimat "Setiap pagi ia menyapu halaman" berfungsi sebagai ....', 'options' => ['Ide pokok', 'Ide pendukung', 'Kesimpulan', 'Judul'], 'answer' => 'B'],
            ],
            'essay' => [
                ['question' => 'Tuliskan tiga benda di sekitar rumahmu yang berbentuk bulat.', 'key' => 'Contoh: bola, kelereng, jeruk.'],
                ['question' => 'Baca paragraf berikut, lalu tuliskan ide pokoknya.', 'passage' => 'Sungai di desa kami sangat bersih. Warga selalu menjaga kebersihan sungai.', 'key' => 'Warga desa menjaga kebersihan sungai.'],
            ],
        ]],
    ];
}

/** Simpan satu set (file sumber + registry + salinan publik). */
function store_set(string $slug, string $json, array $meta, ?string $oldSlug = null): void {
    $reg = registry();
    $now = time();
    if ($oldSlug && $oldSlug !== $slug && isset($reg[$oldSlug])) {
        $meta['created'] = $reg[$oldSlug]['created'] ?? $now;
        @unlink(src_file($oldSlug));
        @unlink(pub_file($oldSlug));
        unset($reg[$oldSlug]);
    }
    atomic_write(src_file($slug), $json);
    $reg[$slug] = [
        'published' => (bool)($meta['published'] ?? false),
        'listed' => (bool)($meta['listed'] ?? false),
        'created' => $meta['created'] ?? ($reg[$slug]['created'] ?? $now),
        'updated' => $now,
    ];
    save_registry($reg);
    rebuild_public($reg);
}

// ---------------------------------------------------------------- routing
ensure_dirs();
$cfg = config();
$authed = !empty($_SESSION['auth']) && !empty($cfg['hash']) && hash_equals((string)($cfg['ver'] ?? ''), (string)($_SESSION['ver'] ?? ''));
$errors = [];
$editState = null; // untuk menampilkan ulang editor saat ada error
$writable = is_writable(DATA_DIR) && is_writable(PUB_DIR);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals(csrf(), (string)($_POST['csrf'] ?? ''))) {
        flash('err', 'Sesi kedaluwarsa. Silakan coba lagi.');
        redirect();
    }
    $action = (string)($_POST['action'] ?? '');

    // ---------- setup & login (tanpa auth)
    if ($action === 'setup' && empty($cfg['hash'])) {
        $p1 = (string)($_POST['password'] ?? ''); $p2 = (string)($_POST['password2'] ?? '');
        if (strlen($p1) < 8) $errors[] = 'Password minimal 8 karakter.';
        elseif ($p1 !== $p2) $errors[] = 'Kedua password tidak sama.';
        else {
            $cfg = ['hash' => password_hash($p1, PASSWORD_DEFAULT), 'ver' => bin2hex(random_bytes(8)), 'created' => time()];
            write_guarded(CONFIG_FILE, $cfg);
            session_regenerate_id(true);
            $_SESSION['auth'] = true; $_SESSION['ver'] = $cfg['ver'];
            flash('ok', 'Password dibuat. Selamat datang di Dashboard Set Soal! 🎉');
            redirect();
        }
    } elseif ($action === 'login') {
        if (!empty($cfg['hash']) && password_verify((string)($_POST['password'] ?? ''), $cfg['hash'])) {
            session_regenerate_id(true);
            $_SESSION['auth'] = true; $_SESSION['ver'] = $cfg['ver'] ?? '';
            redirect();
        }
        sleep(1);
        $errors[] = 'Password salah.';
    } elseif (!$authed) {
        redirect();
    } else {
        // ---------- aksi yang butuh login
        $reg = sync_registry();
        $slug = (string)($_POST['slug'] ?? '');
        $exists = valid_slug($slug) && isset($reg[$slug]);

        switch ($action) {
            case 'logout':
                $_SESSION = []; session_destroy();
                header('Location: dashboard.php'); exit;

            case 'upload': {
                $raw = ''; $fromName = '';
                if (!empty($_FILES['file']['name']) && ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $f = $_FILES['file'];
                    if ($f['error'] !== UPLOAD_ERR_OK) { $errors[] = 'Upload gagal (kode ' . (int)$f['error'] . '). Coba lagi, atau file terlalu besar.'; break; }
                    if ($f['size'] > MAX_BYTES) { $errors[] = 'File terlalu besar (maks 1 MB).'; break; }
                    if (!preg_match('/\.json$/i', (string)$f['name'])) { $errors[] = 'File harus berakhiran .json'; break; }
                    $raw = (string)file_get_contents($f['tmp_name']);
                    $fromName = preg_replace('/\.json$/i', '', (string)$f['name']);
                } else {
                    $raw = (string)($_POST['json'] ?? '');
                }
                $data = null;
                $errs = parse_json_text($raw, $data);
                if ($errs) { $errors = array_merge(['Set soal belum disimpan karena ada yang perlu diperbaiki:'], $errs); $_POST['_keep_json'] = $raw; break; }
                $want = trim((string)($_POST['new_slug'] ?? ''));
                $base = $want !== '' ? slugify($want) : slugify($fromName !== '' ? $fromName : summarize($data)['title']);
                $overwrite = !empty($_POST['overwrite']);
                if (isset($reg[$base]) && !$overwrite) $base = unique_slug($base, $reg);
                $pub = !empty($_POST['published']);
                store_set($base, pretty_json($data), [
                    'published' => $pub, 'listed' => $pub && !empty($_POST['listed']),
                    'created' => $reg[$base]['created'] ?? null,
                ]);
                flash('ok', '✅ “' . summarize($data)['title'] . '” tersimpan' . ($pub ? ' dan sudah bisa dibuka di: ' . set_url($base) : ' sebagai draft (belum bisa dibuka murid).'));
                redirect(['hl' => $base]);
            }

            case 'create': {
                $slug = unique_slug('set-baru', $reg);
                store_set($slug, pretty_json(template_quiz()), ['published' => false, 'listed' => false]);
                flash('ok', 'Set baru dibuat dari template. Silakan ubah isinya, lalu simpan.');
                redirect(['edit' => $slug]);
            }

            case 'save': {
                if (!$exists) { flash('err', 'Set soal tidak ditemukan.'); redirect(); }
                $raw = (string)($_POST['json'] ?? '');
                $newSlug = trim((string)($_POST['new_slug'] ?? $slug));
                $pub = !empty($_POST['published']);
                $listed = $pub && !empty($_POST['listed']);
                $data = null;
                $errs = parse_json_text($raw, $data);
                if (!valid_slug($newSlug)) $errs[] = 'Alamat (slug) hanya boleh huruf kecil, angka, dan tanda minus, maks 60 karakter. Contoh: bindo-kelas3-sas';
                elseif ($newSlug !== $slug && isset($reg[$newSlug])) $errs[] = "Alamat “{$newSlug}” sudah dipakai set lain.";
                if ($errs) {
                    $errors = array_merge(['Perubahan belum disimpan:'], $errs);
                    $editState = ['slug' => $slug, 'new_slug' => $newSlug, 'json' => $raw, 'published' => $pub, 'listed' => $listed];
                    break;
                }
                store_set($newSlug, pretty_json($data), ['published' => $pub, 'listed' => $listed, 'created' => $reg[$slug]['created'] ?? null], $slug);
                flash('ok', '💾 Tersimpan.' . ($newSlug !== $slug ? ' Alamat berubah — link lama tidak berlaku lagi.' : ''));
                redirect(['edit' => $newSlug]);
            }

            case 'toggle_publish':
            case 'toggle_listed': {
                if (!$exists) { flash('err', 'Set soal tidak ditemukan.'); redirect(); }
                if ($action === 'toggle_publish') {
                    $reg[$slug]['published'] = empty($reg[$slug]['published']);
                    if (!$reg[$slug]['published']) $reg[$slug]['listed'] = false;
                    flash('ok', $reg[$slug]['published'] ? "🌍 “{$slug}” diterbitkan. Link sudah aktif." : "🙈 “{$slug}” disembunyikan. Link tidak bisa dibuka sampai diterbitkan lagi.");
                } else {
                    if (empty($reg[$slug]['published'])) { flash('err', 'Terbitkan dulu sebelum ditampilkan di halaman depan.'); redirect(); }
                    $reg[$slug]['listed'] = empty($reg[$slug]['listed']);
                    flash('ok', $reg[$slug]['listed'] ? '🏠 Ditampilkan di halaman depan.' : 'Tidak ditampilkan di halaman depan (link tetap bisa dibuka).');
                }
                save_registry($reg); rebuild_public($reg);
                redirect(['hl' => $slug]);
            }

            case 'duplicate': {
                if (!$exists) { flash('err', 'Set soal tidak ditemukan.'); redirect(); }
                $new = unique_slug(substr($slug, 0, 52) . '-salinan', $reg);
                store_set($new, (string)file_get_contents(src_file($slug)), ['published' => false, 'listed' => false]);
                flash('ok', "📄 Salinan dibuat: “{$new}” (draft).");
                redirect(['hl' => $new]);
            }

            case 'delete': {
                if (!$exists) { flash('err', 'Set soal tidak ditemukan.'); redirect(); }
                @unlink(src_file($slug)); @unlink(pub_file($slug));
                unset($reg[$slug]);
                save_registry($reg); rebuild_public($reg);
                flash('ok', "🗑️ “{$slug}” dihapus.");
                redirect();
            }

            case 'password': {
                if (!password_verify((string)($_POST['current'] ?? ''), $cfg['hash'])) { $errors[] = 'Password lama salah.'; break; }
                $p1 = (string)($_POST['password'] ?? '');
                if (strlen($p1) < 8) { $errors[] = 'Password baru minimal 8 karakter.'; break; }
                if ($p1 !== (string)($_POST['password2'] ?? '')) { $errors[] = 'Konfirmasi password baru tidak sama.'; break; }
                $cfg['hash'] = password_hash($p1, PASSWORD_DEFAULT);
                $cfg['ver'] = bin2hex(random_bytes(8)); // perangkat lain otomatis keluar
                write_guarded(CONFIG_FILE, $cfg);
                $_SESSION['ver'] = $cfg['ver'];
                flash('ok', '🔐 Password diganti. Perangkat lain otomatis keluar.');
                redirect();
            }

            default:
                flash('err', 'Aksi tidak dikenal.');
                redirect();
        }
    }
}

// ---------- unduhan (GET, butuh login)
if ($authed && isset($_GET['download'])) {
    $slug = (string)$_GET['download'];
    if (valid_slug($slug) && is_file(src_file($slug))) {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $slug . '.json"');
        readfile(src_file($slug)); exit;
    }
    flash('err', 'File tidak ditemukan.'); redirect();
}
if ($authed && isset($_GET['template'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="template-set-soal.json"');
    echo pretty_json(template_quiz()); exit;
}

$reg = $authed ? sync_registry() : [];
$editSlug = $authed ? (string)($_GET['edit'] ?? ($editState['slug'] ?? '')) : '';
if ($editSlug !== '' && !isset($reg[$editSlug])) { flash('err', 'Set soal tidak ditemukan.'); redirect(); }
$flashes = $_SESSION['flash'] ?? []; unset($_SESSION['flash']);
$hl = (string)($_GET['hl'] ?? '');

// ================================================================ TAMPILAN
?><!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Dashboard Set Soal · <?= h(SITE_NAME) ?></title>
<link href="https://fonts.googleapis.com/css2?family=Baloo+2:wght@500;700;800&display=swap" rel="stylesheet">
<style>
  :root { --pink:#ff7eb6; --purple:#a78bfa; --purple-d:#7c3aed; --blue:#60a5fa; --yellow:#fde047; --green:#22c55e; --red:#ef4444; --text:#3b2f5c; --muted:#6b6185; --line:#ede9fe; }
  * { box-sizing: border-box; }
  body { margin:0; font-family:"Baloo 2","Trebuchet MS",sans-serif; font-size:17px; color:var(--text); background:#fff7fb; }
  .wrap { max-width: 980px; margin: 0 auto; padding: 16px; }
  a { color: var(--purple-d); }
  .top { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; background:linear-gradient(135deg,var(--pink),var(--purple)); color:#fff; border-radius:24px; padding:14px 20px; box-shadow:0 6px 0 #c084fc; margin-bottom:20px; }
  .top h1 { margin:0; font-size:1.5rem; line-height:1.2; }
  .top small { display:block; opacity:.9; font-weight:500; }
  .top nav { display:flex; gap:8px; flex-wrap:wrap; }
  .top nav a, .top nav button { font:inherit; font-weight:700; font-size:.95rem; color:#fff; text-decoration:none; background:rgba(255,255,255,.2); border:2px solid rgba(255,255,255,.6); border-radius:999px; padding:4px 14px; cursor:pointer; }
  .card { background:#fff; border-radius:20px; padding:18px; margin-bottom:16px; box-shadow:0 4px 0 #f3d1e6; }
  .card h2 { margin:0 0 10px; font-size:1.3rem; }
  .stats { display:flex; gap:10px; flex-wrap:wrap; margin-bottom:16px; }
  .stat { background:#fff; border-radius:16px; padding:8px 16px; box-shadow:0 3px 0 #e9d5ff; font-weight:700; }
  .stat b { font-size:1.4rem; color:var(--purple-d); margin-right:4px; }
  .msg { border-radius:14px; padding:10px 14px; margin-bottom:12px; font-weight:600; word-break:break-word; }
  .msg.ok { background:#dcfce7; color:#166534; }
  .msg.err { background:#fee2e2; color:#991b1b; }
  .msg ul { margin:6px 0 0; padding-left:20px; font-weight:500; }
  .btn { font:inherit; font-weight:800; font-size:.95rem; border:2px solid var(--purple); background:#fff; color:var(--purple-d); border-radius:999px; padding:6px 14px; cursor:pointer; text-decoration:none; display:inline-flex; align-items:center; gap:4px; white-space:nowrap; }
  .btn:hover { background:#faf5ff; }
  .btn.primary { background:var(--purple); color:#fff; box-shadow:0 4px 0 var(--purple-d); }
  .btn.pink { background:var(--pink); border-color:var(--pink); color:#fff; box-shadow:0 4px 0 #db2777; }
  .btn.green { border-color:var(--green); color:#15803d; }
  .btn.danger { border-color:#fca5a5; color:#dc2626; }
  .btn.danger:hover { background:#fee2e2; }
  .btn:active { transform:translateY(2px); }
  label.f { display:block; font-weight:700; margin:10px 0 4px; }
  input[type=text], input[type=password], textarea { width:100%; font:inherit; color:var(--text); border:2px solid #ddd6fe; border-radius:12px; padding:8px 12px; background:#fdfcff; }
  input:focus, textarea:focus { outline:none; border-color:var(--purple); }
  textarea.code { font-family: ui-monospace, "SFMono-Regular", Menlo, Consolas, monospace; font-size:14px; line-height:1.45; min-height:420px; tab-size:2; white-space:pre; }
  .row { display:flex; gap:10px; flex-wrap:wrap; align-items:center; }
  .check { display:flex; align-items:center; gap:8px; margin:8px 0; font-weight:600; }
  .check input { width:20px; height:20px; accent-color:var(--purple); }
  .hint { font-size:.88rem; color:var(--muted); }
  .tabs { display:flex; gap:6px; margin-bottom:10px; flex-wrap:wrap; }
  .tabs button { font:inherit; font-weight:700; border:2px solid var(--line); background:#fff; border-radius:999px; padding:4px 14px; cursor:pointer; color:var(--muted); }
  .tabs button.on { border-color:var(--purple); background:var(--purple); color:#fff; }
  .pane { display:none; } .pane.on { display:block; }
  .drop { border:3px dashed #ddd6fe; border-radius:16px; padding:18px; text-align:center; background:#fdfcff; }
  .drop.over { border-color:var(--purple); background:#f5f3ff; }
  .item { border:2px solid var(--line); border-radius:18px; padding:14px; margin-bottom:12px; background:#fff; transition: box-shadow .3s; }
  .item.hl { border-color:var(--pink); box-shadow:0 0 0 4px #ffe4f1; }
  .item-head { display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; align-items:flex-start; }
  .item h3 { margin:0; font-size:1.15rem; }
  .meta { font-size:.88rem; color:var(--muted); }
  .badges { display:flex; gap:6px; flex-wrap:wrap; }
  .badge { font-size:.8rem; font-weight:800; border-radius:999px; padding:2px 10px; }
  .badge.pub { background:#dcfce7; color:#166534; }
  .badge.draft { background:#f4f4f5; color:#52525b; }
  .badge.list { background:#e0f2fe; color:#075985; }
  .link { display:flex; gap:6px; margin:10px 0; }
  .link input { font-size:.9rem; background:#f5f3ff; }
  .link.off input { background:#f4f4f5; color:#a1a1aa; text-decoration:line-through; }
  .actions { display:flex; gap:6px; flex-wrap:wrap; }
  .actions form { display:inline; margin:0; }
  .empty { text-align:center; padding:30px; color:var(--muted); }
  details { margin-top:6px; }
  summary { cursor:pointer; font-weight:800; }
  pre.ex { background:#1e1b2e; color:#f5f3ff; border-radius:12px; padding:12px; overflow:auto; font-size:13px; }
  table.sum { border-collapse:collapse; width:100%; font-size:.95rem; }
  table.sum td, table.sum th { border-bottom:1px solid var(--line); padding:4px 8px; text-align:left; }
  .jsonstatus { font-weight:700; font-size:.92rem; }
  .jsonstatus.ok { color:#15803d; } .jsonstatus.bad { color:#dc2626; }
  .login { max-width:420px; margin:60px auto; }
  .warnbox { background:#fef3c7; color:#92400e; border-radius:14px; padding:10px 14px; margin-bottom:14px; font-weight:600; }
  @media (max-width:600px){ .top h1{font-size:1.25rem;} .link{flex-wrap:wrap;} textarea.code{min-height:320px;font-size:13px;} }
</style>
</head>
<body>
<div class="wrap">
<?php foreach ($flashes as [$t, $m]): ?>
  <div class="msg <?= $t === 'ok' ? 'ok' : 'err' ?>"><?= h($m) ?></div>
<?php endforeach; ?>

<?php if (!$authed): /* ================= LOGIN / SETUP ================= */ ?>
  <div class="card login">
    <h2><?= empty($cfg['hash']) ? '🔐 Buat Password Dashboard' : '🔐 Masuk Dashboard' ?></h2>
    <p class="hint"><?= h(SITE_NAME) ?> · Dashboard Set Soal</p>
    <?php if (!$writable): ?><div class="warnbox">⚠️ Folder <code>data/</code> atau <code>sets/</code> tidak bisa ditulis. Atur permission folder (755/775) di hosting dulu.</div><?php endif; ?>
    <?php if ($errors): ?><div class="msg err"><?= h(implode(' ', $errors)) ?></div><?php endif; ?>
    <form method="post">
      <?= csrf_field() ?>
      <?php if (empty($cfg['hash'])): ?>
        <input type="hidden" name="action" value="setup">
        <p class="hint">Ini pertama kali dashboard dibuka. Buat password untuk mengelola set soal.</p>
        <label class="f">Password baru (min. 8 karakter)</label>
        <input type="password" name="password" required minlength="8" autocomplete="new-password">
        <label class="f">Ulangi password</label>
        <input type="password" name="password2" required minlength="8" autocomplete="new-password">
        <p><button class="btn primary">Simpan & Masuk</button></p>
      <?php else: ?>
        <input type="hidden" name="action" value="login">
        <label class="f">Password</label>
        <input type="password" name="password" required autofocus autocomplete="current-password">
        <p><button class="btn primary">Masuk</button></p>
      <?php endif; ?>
    </form>
  </div>

<?php else: /* ================= SUDAH LOGIN ================= */ ?>
  <div class="top">
    <div><h1>🗂️ Dashboard Set Soal</h1><small><?= h(SITE_NAME) ?></small></div>
    <nav>
      <?php if ($editSlug): ?><a href="dashboard.php">← Semua set</a><?php endif; ?>
      <a href="<?= h(base_url()) ?>" target="_blank" rel="noopener">🏠 Lihat situs</a>
      <a href="#akun" onclick="document.getElementById('akun').open=true">⚙️ Akun</a>
      <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button>Keluar</button></form>
    </nav>
  </div>

  <?php if (!$writable): ?><div class="warnbox">⚠️ Folder <code>data/</code> atau <code>sets/</code> tidak bisa ditulis oleh PHP. Set soal tidak akan tersimpan sampai permission diperbaiki.</div><?php endif; ?>

  <?php if ($errors): ?>
    <div class="msg err"><?= h($errors[0]) ?><?php if (count($errors) > 1): ?><ul><?php foreach (array_slice($errors, 1, 25) as $e): ?><li><?= h($e) ?></li><?php endforeach; ?><?php if (count($errors) > 26): ?><li>…dan <?= count($errors) - 26 ?> lainnya</li><?php endif; ?></ul><?php endif; ?></div>
  <?php endif; ?>

  <?php if ($editSlug):  /* ================= EDITOR ================= */
      $m = $reg[$editSlug];
      $json = $editState['json'] ?? (string)file_get_contents(src_file($editSlug));
      $pub = $editState ? $editState['published'] : !empty($m['published']);
      $listed = $editState ? $editState['listed'] : !empty($m['listed']);
      $info = summarize(json_decode($json, true) ?: []);
  ?>
    <div class="card">
      <div class="item-head">
        <div>
          <h2>✏️ Edit: <?= h($info['title']) ?></h2>
          <div class="meta">Dibuat <?= fmt_time((int)($m['created'] ?? time())) ?> · Diubah <?= fmt_time((int)($m['updated'] ?? time())) ?></div>
        </div>
        <div class="badges">
          <span class="badge <?= !empty($m['published']) ? 'pub' : 'draft' ?>"><?= !empty($m['published']) ? '🌍 Diterbitkan' : '📝 Draft' ?></span>
          <?php if (!empty($m['listed'])): ?><span class="badge list">🏠 Di halaman depan</span><?php endif; ?>
        </div>
      </div>

      <div class="link <?= !empty($m['published']) ? '' : 'off' ?>">
        <input type="text" readonly value="<?= h(set_url($editSlug)) ?>" id="u-edit">
        <button class="btn" type="button" data-copy="u-edit">📋 Salin</button>
        <a class="btn" href="<?= h(set_url($editSlug)) ?>" target="_blank" rel="noopener">▶️ Buka</a>
      </div>
      <?php if (empty($m['published'])): ?><p class="hint">Link belum aktif karena masih draft. Centang “Terbitkan” lalu simpan.</p><?php endif; ?>

      <form method="post" id="editForm">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="slug" value="<?= h($editSlug) ?>">

        <label class="f">Alamat (slug)</label>
        <div class="row">
          <span class="hint"><?= h(base_url()) ?>?s=</span>
          <input type="text" name="new_slug" value="<?= h($editState['new_slug'] ?? $editSlug) ?>" pattern="[a-z0-9](?:[a-z0-9\-]{0,58}[a-z0-9])?" style="flex:1;min-width:180px" required>
        </div>
        <p class="hint">Huruf kecil, angka, dan tanda minus. Kalau diganti, link lama tidak berlaku.</p>

        <label class="check"><input type="checkbox" name="published" value="1" id="pubBox" <?= $pub ? 'checked' : '' ?>> 🌍 Terbitkan (link bisa dibuka)</label>
        <label class="check"><input type="checkbox" name="listed" value="1" id="listBox" <?= $listed ? 'checked' : '' ?>> 🏠 Tampilkan di halaman depan</label>

        <label class="f">Isi set soal (JSON)</label>
        <textarea class="code" name="json" id="jsonArea" spellcheck="false"><?= h($json) ?></textarea>
        <div class="row" style="justify-content:space-between;margin-top:8px">
          <span class="jsonstatus" id="jsonStatus"></span>
          <div class="row">
            <button class="btn" type="button" id="fmtBtn">✨ Rapikan & cek</button>
            <a class="btn" href="<?= h(self_url(['download' => $editSlug])) ?>">⬇️ Unduh</a>
            <a class="btn" href="dashboard.php">Batal</a>
            <button class="btn primary" type="submit">💾 Simpan</button>
          </div>
        </div>
      </form>
    </div>

    <div class="card">
      <h2>📊 Ringkasan isi (versi tersimpan)</h2>
      <table class="sum">
        <tr><th>Set</th><th>Pilihan ganda</th><th>Essay</th></tr>
        <?php foreach ($info['per'] as $p): ?><tr><td><?= h($p['name']) ?></td><td><?= $p['mc'] ?></td><td><?= $p['essay'] ?></td></tr><?php endforeach; ?>
        <tr><th>Total</th><th><?= $info['mc'] ?></th><th><?= $info['essay'] ?></th></tr>
      </table>
      <p class="hint">Nama murid: <b><?= h($info['student']) ?></b> · Kalau isi soal diubah (jumlah/urutan), jawaban yang sudah tersimpan di HP murid akan dimulai ulang.</p>
    </div>

  <?php else: /* ================= DAFTAR + TAMBAH ================= */
      $total = count($reg);
      $nPub = count(array_filter($reg, fn($m) => !empty($m['published'])));
      $nList = count(array_filter($reg, fn($m) => !empty($m['listed'])));
      uasort($reg, fn($a, $b) => ($b['updated'] ?? 0) <=> ($a['updated'] ?? 0));
  ?>
    <div class="stats">
      <div class="stat"><b><?= $total ?></b> set soal</div>
      <div class="stat"><b><?= $nPub ?></b> diterbitkan</div>
      <div class="stat"><b><?= $total - $nPub ?></b> draft</div>
      <div class="stat"><b><?= $nList ?></b> di halaman depan</div>
    </div>

    <div class="card">
      <h2>➕ Tambah Set Soal</h2>
      <div class="tabs">
        <button type="button" class="on" data-pane="p-file">📁 Upload file</button>
        <button type="button" data-pane="p-paste">📋 Tempel JSON</button>
        <button type="button" data-pane="p-new">✨ Buat dari template</button>
      </div>
      <form method="post" enctype="multipart/form-data" id="upForm">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="upload">
        <div class="pane on" id="p-file">
          <div class="drop" id="drop">
            <p style="margin:0 0 8px"><b>Pilih atau seret file .json ke sini</b></p>
            <input type="file" name="file" accept=".json,application/json" id="fileInput">
            <p class="hint" id="fileName" style="margin:8px 0 0">Maks 1 MB.</p>
          </div>
        </div>
        <div class="pane" id="p-paste">
          <textarea class="code" name="json" style="min-height:220px" placeholder='{ "title": "...", "sets": [ ... ] }' spellcheck="false"><?= h($_POST['_keep_json'] ?? '') ?></textarea>
        </div>
        <div class="pane" id="p-new">
          <p>Buat set baru berisi contoh soal, lalu langsung buka editornya.</p>
        </div>
        <div id="upOptions">
          <label class="f">Alamat (slug) — opsional</label>
          <input type="text" name="new_slug" placeholder="otomatis dari nama file / judul, contoh: bindo-kelas3-sas">
          <label class="check"><input type="checkbox" name="published" value="1" checked> 🌍 Langsung terbitkan (link aktif)</label>
          <label class="check"><input type="checkbox" name="listed" value="1" checked> 🏠 Tampilkan di halaman depan</label>
          <label class="check"><input type="checkbox" name="overwrite" value="1"> ♻️ Timpa kalau alamatnya sudah ada</label>
          <p><button class="btn pink">⬆️ Upload & Simpan</button></p>
        </div>
      </form>
      <form method="post" id="newForm" style="display:none"><?= csrf_field() ?><input type="hidden" name="action" value="create"><p><button class="btn pink">✨ Buat Set Baru</button></p></form>

      <details>
        <summary>📖 Format JSON set soal</summary>
        <p>Satu file = satu latihan, boleh berisi beberapa set (muncul sebagai tab). Unduh <a href="<?= h(self_url(['template' => 1])) ?>">template contoh</a>.</p>
        <pre class="ex">{
  "title": "Latihan Bahasa Indonesia",      // judul di atas halaman
  "student": "Icca",                         // nama murid di pesan & hasil
  "subtitle": "Semangat belajar, Icca!",     // opsional
  "footer": "Kelas 3 SD · SAS Semester I",   // opsional
  "whatsapp": "6289657721121",               // nomor tujuan hasil (opsional)
  "sets": [
    {
      "name": "Set 1",
      "mc": [
        { "question": "Benda yang berbentuk bulat adalah ....",
          "options": ["Buku", "Bola", "Pensil", "Penggaris"],
          "answer": "B" },
        { "passage": "&lt;b&gt;Bacaan untuk nomor 2–4:&lt;/b&gt;&lt;br&gt;Rina senang ...",
          "passage_count": 3,                // bacaan dipakai 3 soal berturut-turut
          "question": "Ide pokok bacaan di atas adalah ....",
          "sub": "(keterangan tambahan, opsional)",
          "options": ["...", "...", "...", "..."], "answer": "A" }
      ],
      "essay": [
        { "question": "Tuliskan tiga benda berbentuk bulat.",
          "passage": "(bacaan, opsional)",
          "key": "Contoh: bola, kelereng, jeruk." }   // kunci untuk Mommy
      ]
    }
  ]
}</pre>
        <p class="hint">Komentar <code>// ...</code> di atas hanya penjelasan — jangan ikut ditulis. Tag yang boleh dipakai di teks: &lt;b&gt;, &lt;i&gt;, &lt;u&gt;, &lt;br&gt;. Pilihan 2–6 (A–F). Nama field lama (<code>q</code>, <code>o</code>, <code>ans</code>, <code>before</code>, <code>span</code>, <code>text</code>) juga diterima.</p>
      </details>
    </div>

    <div class="card">
      <h2>📚 Semua Set Soal</h2>
      <?php if (!$reg): ?>
        <div class="empty">Belum ada set soal. Upload file JSON pertama di atas 👆</div>
      <?php endif; ?>
      <?php foreach ($reg as $slug => $m):
          $info = summarize(json_decode((string)@file_get_contents(src_file($slug)), true) ?: []);
          $pubd = !empty($m['published']); $lst = !empty($m['listed']); $uid = 'u-' . $slug;
      ?>
        <div class="item <?= $hl === $slug ? 'hl' : '' ?>" id="it-<?= h($slug) ?>">
          <div class="item-head">
            <div>
              <h3><?= h($info['title']) ?></h3>
              <div class="meta">
                <?= $info['sets'] ?> set · <?= $info['mc'] ?> PG · <?= $info['essay'] ?> essay · 👧 <?= h($info['student']) ?> · diubah <?= fmt_time((int)($m['updated'] ?? 0)) ?>
              </div>
            </div>
            <div class="badges">
              <span class="badge <?= $pubd ? 'pub' : 'draft' ?>"><?= $pubd ? '🌍 Diterbitkan' : '📝 Draft' ?></span>
              <?php if ($lst): ?><span class="badge list">🏠 Halaman depan</span><?php endif; ?>
            </div>
          </div>
          <div class="link <?= $pubd ? '' : 'off' ?>">
            <input type="text" readonly value="<?= h(set_url($slug)) ?>" id="<?= h($uid) ?>" title="<?= $pubd ? '' : 'Belum aktif (draft)' ?>">
            <button class="btn" type="button" data-copy="<?= h($uid) ?>">📋 Salin</button>
            <?php if ($pubd): ?><a class="btn" href="<?= h(set_url($slug)) ?>" target="_blank" rel="noopener">▶️ Buka</a>
            <a class="btn green" href="https://wa.me/?text=<?= rawurlencode('Yuk latihan soal: ' . $info['title'] . ' 👉 ' . set_url($slug)) ?>" target="_blank" rel="noopener">💬 Bagikan</a><?php endif; ?>
          </div>
          <div class="actions">
            <a class="btn primary" href="<?= h(self_url(['edit' => $slug])) ?>">✏️ Edit</a>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_publish"><input type="hidden" name="slug" value="<?= h($slug) ?>"><button class="btn"><?= $pubd ? '🙈 Sembunyikan' : '🌍 Terbitkan' ?></button></form>
            <?php if ($pubd): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_listed"><input type="hidden" name="slug" value="<?= h($slug) ?>"><button class="btn"><?= $lst ? '🏠 Hapus dari depan' : '🏠 Tampilkan di depan' ?></button></form><?php endif; ?>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="duplicate"><input type="hidden" name="slug" value="<?= h($slug) ?>"><button class="btn">📄 Duplikat</button></form>
            <a class="btn" href="<?= h(self_url(['download' => $slug])) ?>">⬇️ Unduh</a>
            <form method="post" onsubmit="return confirm('Hapus “<?= h(addslashes($info['title'])) ?>” (<?= h($slug) ?>)? Link-nya akan mati dan tidak bisa dikembalikan.')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="slug" value="<?= h($slug) ?>"><button class="btn danger">🗑️ Hapus</button></form>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <details class="card" id="akun">
    <summary>⚙️ Akun: ganti password</summary>
    <form method="post" style="max-width:420px">
      <?= csrf_field() ?><input type="hidden" name="action" value="password">
      <label class="f">Password lama</label><input type="password" name="current" required autocomplete="current-password">
      <label class="f">Password baru (min. 8)</label><input type="password" name="password" required minlength="8" autocomplete="new-password">
      <label class="f">Ulangi password baru</label><input type="password" name="password2" required minlength="8" autocomplete="new-password">
      <p><button class="btn primary">🔐 Ganti Password</button></p>
    </form>
  </details>
<?php endif; ?>
</div>

<script>
// Salin link
document.querySelectorAll("[data-copy]").forEach(b => b.addEventListener("click", async () => {
  const inp = document.getElementById(b.dataset.copy);
  try { await navigator.clipboard.writeText(inp.value); } catch (e) { inp.select(); document.execCommand("copy"); }
  const t = b.textContent; b.textContent = "✅ Tersalin"; setTimeout(() => b.textContent = t, 1500);
}));

// Tab tambah set
const tabBtns = document.querySelectorAll(".tabs [data-pane]");
tabBtns.forEach(b => b.addEventListener("click", () => {
  tabBtns.forEach(x => x.classList.toggle("on", x === b));
  document.querySelectorAll(".pane").forEach(p => p.classList.toggle("on", p.id === b.dataset.pane));
  const isNew = b.dataset.pane === "p-new";
  document.getElementById("upOptions").style.display = isNew ? "none" : "";
  document.getElementById("newForm").style.display = isNew ? "" : "none";
  if (b.dataset.pane === "p-paste") { const fi = document.getElementById("fileInput"); if (fi) fi.value = ""; }
}));
<?php if (!empty($_POST['_keep_json'])): ?>document.querySelector('[data-pane="p-paste"]')?.click();<?php endif; ?>

// Seret & lepas file
const drop = document.getElementById("drop"), fileInput = document.getElementById("fileInput");
if (drop && fileInput) {
  ["dragenter", "dragover"].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.add("over"); }));
  ["dragleave", "drop"].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.remove("over"); }));
  drop.addEventListener("drop", e => { if (e.dataTransfer.files.length) { fileInput.files = e.dataTransfer.files; fileInput.dispatchEvent(new Event("change")); } });
  fileInput.addEventListener("change", () => {
    const f = fileInput.files[0];
    document.getElementById("fileName").textContent = f ? "📄 " + f.name + " (" + Math.ceil(f.size / 1024) + " KB)" : "Maks 1 MB.";
  });
}

// Editor JSON: rapikan, cek, simpan dengan Ctrl/Cmd+S
const area = document.getElementById("jsonArea");
if (area) {
  const status = document.getElementById("jsonStatus");
  const check = () => {
    try {
      const d = JSON.parse(area.value);
      const sets = Array.isArray(d.sets) ? d.sets : [d];
      const mc = sets.reduce((a, s) => a + ((s.mc || s.pilihan_ganda || []).length), 0);
      const es = sets.reduce((a, s) => a + ((s.essay || s.uraian || []).length), 0);
      status.className = "jsonstatus ok"; status.textContent = `✔ JSON terbaca · ${sets.length} set · ${mc} PG · ${es} essay`;
      return d;
    } catch (e) {
      let msg = e.message;
      const m = msg.match(/position (\d+)/);
      if (m) { const pos = +m[1]; const line = area.value.slice(0, pos).split("\n").length; msg = `baris ${line}: ` + msg; area.focus(); area.setSelectionRange(pos, pos + 1); }
      status.className = "jsonstatus bad"; status.textContent = "✘ " + msg;
      return null;
    }
  };
  let t; area.addEventListener("input", () => { clearTimeout(t); t = setTimeout(check, 400); });
  area.addEventListener("keydown", e => {
    if (e.key === "Tab") { e.preventDefault(); const s = area.selectionStart; area.setRangeText("  ", s, area.selectionEnd, "end"); }
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "s") { e.preventDefault(); document.getElementById("editForm").requestSubmit(); }
  });
  document.getElementById("fmtBtn").addEventListener("click", () => { const d = check(); if (d) { area.value = JSON.stringify(d, null, 2); check(); } });
  const pub = document.getElementById("pubBox"), lst = document.getElementById("listBox");
  const sync = () => { lst.disabled = !pub.checked; if (!pub.checked) lst.checked = false; };
  pub.addEventListener("change", sync); sync();
  let dirty = false; area.addEventListener("input", () => dirty = true);
  document.getElementById("editForm").addEventListener("submit", () => dirty = false);
  window.addEventListener("beforeunload", e => { if (dirty) { e.preventDefault(); e.returnValue = ""; } });
  check();
}
const hl = document.querySelector(".item.hl"); if (hl) hl.scrollIntoView({ block: "center" });
</script>
</body>
</html>
