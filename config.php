<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$dbHost = 'localhost';
$dbName = 'db_peminjaman_barang';
$dbUser = 'root';
$dbPass = '';

try {
    $pdo = new PDO(
        "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4",
        $dbUser,
        $dbPass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (PDOException $exception) {
    http_response_code(500);
    exit('Koneksi database gagal. Periksa konfigurasi MySQL pada config.php.');
}

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** @return never */
function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function dashboard_url(string $role): string
{
    $pages = [
        'admin' => 'admin.php',
        'petugas' => 'petugas.php',
        'peminjam' => 'peminjam.php',
    ];

    return $pages[$role] ?? 'index.php';
}

function require_role(string $role): void
{
    if (empty($_SESSION['id_user']) || ($_SESSION['role'] ?? '') !== $role) {
        if (!empty($_SESSION['id_user'])) {
            redirect(dashboard_url((string) ($_SESSION['role'] ?? '')));
        }
        set_flash('danger', 'Silakan masuk terlebih dahulu.');
        redirect('index.php');
    }
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function verify_csrf(): void
{
    $submitted = $_POST['csrf_token'] ?? '';
    if (!is_string($submitted) || !hash_equals(csrf_token(), $submitted)) {
        http_response_code(400);
        exit('Permintaan tidak valid. Muat ulang halaman dan coba kembali.');
    }
}

function set_flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function show_flash(): void
{
    if (empty($_SESSION['flash'])) {
        return;
    }

    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    $allowedTypes = ['success', 'danger', 'warning', 'info'];
    $type = in_array($flash['type'] ?? '', $allowedTypes, true) ? $flash['type'] : 'info';
    echo '<div class="alert alert-' . h($type) . ' alert-dismissible fade show" role="alert">'
        . h($flash['message'] ?? '')
        . '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup"></button>'
        . '</div>';
}

function page_header(string $title): void
{
    $role = (string) ($_SESSION['role'] ?? '');
    $dashboard = dashboard_url($role);
    ?>
    <!doctype html>
    <html lang="id">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?= h($title) ?> | Peminjaman Laboratorium</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    </head>
    <body class="bg-light">
    <nav class="navbar navbar-expand-lg navbar-dark bg-primary mb-4">
        <div class="container">
            <a class="navbar-brand" href="<?= h($dashboard) ?>">Peminjaman Laboratorium</a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav"
                    aria-controls="mainNav" aria-expanded="false" aria-label="Buka navigasi">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="mainNav">
                <div class="navbar-nav me-auto">
                    <span class="nav-link"><?= h($_SESSION['nama_lengkap'] ?? '') ?> (<?= h($role) ?>)</span>
                </div>
                <a class="btn btn-outline-light btn-sm" href="logout.php">Keluar</a>
            </div>
        </div>
    </nav>
    <main class="container pb-5">
        <h1 class="h3 mb-4"><?= h($title) ?></h1>
        <?php show_flash(); ?>
    <?php
}

function page_footer(): void
{
    ?>
    </main>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    </body>
    </html>
    <?php
}


// ---------------------------------------------------------------
// LOG AKTIVITAS (memakai tabel log_aktivitas yang sudah ada)
// ---------------------------------------------------------------
function catat_log(PDO $pdo, string $aktivitas, string $keterangan = '', ?int $idUser = null): void
{
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO log_aktivitas (id_user, aktivitas, keterangan) VALUES (:u, :a, :k)'
        );
        $stmt->execute([
            'u' => $idUser ?? (isset($_SESSION['id_user']) ? (int) $_SESSION['id_user'] : null),
            'a' => mb_substr($aktivitas, 0, 100),
            'k' => $keterangan,
        ]);
    } catch (Throwable $exception) {
        // Pencatatan log tidak boleh mengganggu proses utama.
    }
}

function perkaya_log(PDO $pdo, array $rows): array
{
    $ids = [];
    foreach ($rows as $i => $row) {
        if (preg_match('/(?:ID peminjaman|Peminjaman ID) (\d+)/i', (string) $row['keterangan'], $m)) {
            $rows[$i]['id_pinjam'] = (int) $m[1];
            $ids[(int) $m[1]] = true;
        }
    }
    $info = [];
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare(
            "SELECT p.id_peminjaman, p.id_user, p.jumlah, b.nama_barang, u.nama_lengkap AS peminjam
             FROM peminjaman p
             JOIN barang b ON b.id_barang = p.id_barang
             JOIN users u ON u.id_user = p.id_user
             WHERE p.id_peminjaman IN ($in)"
        );
        $stmt->execute(array_keys($ids));
        foreach ($stmt->fetchAll() as $r) {
            $info[(int) $r['id_peminjaman']] = $r;
        }
    }
    foreach ($rows as $i => $row) {
        $rows[$i]['pemilik'] = 0;
        $pid = $row['id_pinjam'] ?? 0;
        if (!$pid || !isset($info[$pid])) {
            continue;
        }
        $d = $info[$pid];
        $rows[$i]['pemilik'] = (int) $d['id_user'];
        $teks = 'Peminjaman #' . $pid . ': ' . $d['nama_barang'] . ' ×' . $d['jumlah'] . ' (' . $d['peminjam'] . ')';
        if (preg_match('/dari (\w+) menjadi (\w+)/i', (string) $row['keterangan'], $m)) {
            $teks .= ' — ' . $m[1] . ' → ' . $m[2];
        }
        $rows[$i]['keterangan'] = $teks;
    }
    return $rows;
}

/**
 * mode: 'semua' (admin), 'petugas' (aktivitas milik sendiri),
 *       'peminjam' (aktivitas sendiri + perubahan status peminjamannya)
 */
function ambil_log(PDO $pdo, string $mode, int $userId = 0, int $limit = 20): array
{
    $limit = max(1, min(200, $limit));
    $base = 'SELECT l.id_log, l.id_user, u.nama_lengkap, u.role, l.aktivitas, l.keterangan, l.waktu
             FROM log_aktivitas l LEFT JOIN users u ON u.id_user = l.id_user';
    try {
        if ($mode === 'petugas') {
            $stmt = $pdo->prepare($base . ' WHERE l.id_user = :u ORDER BY l.id_log DESC LIMIT ' . $limit);
            $stmt->execute(['u' => $userId]);
            $rows = $stmt->fetchAll();
        } elseif ($mode === 'peminjam') {
            $stmt = $pdo->prepare(
                $base . " WHERE l.id_user = :u OR l.aktivitas LIKE 'STATUS %' ORDER BY l.id_log DESC LIMIT 300"
            );
            $stmt->execute(['u' => $userId]);
            $rows = $stmt->fetchAll();
        } else {
            $rows = $pdo->query($base . ' ORDER BY l.id_log DESC LIMIT ' . $limit)->fetchAll();
        }
        $rows = perkaya_log($pdo, $rows);
    } catch (Throwable $exception) {
        return [];
    }
    if ($mode === 'peminjam') {
        $rows = array_values(array_filter(
            $rows,
            static fn(array $r): bool => (int) $r['id_user'] === $userId || (int) ($r['pemilik'] ?? 0) === $userId
        ));
        $rows = array_slice($rows, 0, $limit);
    }
    return $rows;
}

function statistik_log(PDO $pdo): array
{
    $out = ['harian' => [], 'aksi' => [], 'total' => 0, 'hari_ini' => 0];
    try {
        $today = (string) $pdo->query('SELECT CURDATE()')->fetchColumn();
        $counts = [];
        $q = $pdo->query(
            'SELECT DATE(waktu) AS d, COUNT(*) AS c FROM log_aktivitas
             WHERE waktu >= (CURDATE() - INTERVAL 6 DAY) GROUP BY DATE(waktu)'
        );
        foreach ($q->fetchAll() as $r) {
            $counts[(string) $r['d']] = (int) $r['c'];
        }
        $hari = ['', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'];
        for ($i = 6; $i >= 0; $i--) {
            $d = (new DateTime($today))->modify("-$i day");
            $out['harian'][] = [
                'label' => $hari[(int) $d->format('N')],
                'tanggal' => $d->format('d/m'),
                'jumlah' => $counts[$d->format('Y-m-d')] ?? 0,
            ];
        }
        $out['aksi'] = $pdo->query(
            'SELECT aktivitas, COUNT(*) AS jumlah FROM log_aktivitas
             GROUP BY aktivitas ORDER BY jumlah DESC LIMIT 8'
        )->fetchAll();
        $out['total'] = (int) $pdo->query('SELECT COUNT(*) FROM log_aktivitas')->fetchColumn();
        $out['hari_ini'] = $counts[$today] ?? 0;
    } catch (Throwable $exception) {
    }
    return $out;
}

function kelas_log(string $aktivitas): string
{
    $a = strtoupper($aktivitas);
    if (str_contains($a, 'GAGAL') || str_contains($a, 'DITOLAK') || str_contains($a, 'HAPUS')) {
        return 'danger';
    }
    if (str_contains($a, 'DISETUJUI') || str_contains($a, 'TAMBAH')) {
        return 'success';
    }
    if (str_contains($a, 'DIKEMBALIKAN') || str_contains($a, 'UBAH')) {
        return 'info';
    }
    if (str_contains($a, 'PENGAJUAN')) {
        return 'primary';
    }
    return 'secondary';
}

function label_log(string $aktivitas): string
{
    $map = [
        'PENGAJUAN PEMINJAMAN' => 'Pengajuan peminjaman',
        'STATUS MENUNGGU' => 'Menunggu',
        'STATUS DISETUJUI' => 'Disetujui',
        'STATUS DITOLAK' => 'Ditolak',
        'STATUS DIKEMBALIKAN' => 'Dikembalikan',
    ];
    $key = strtoupper($aktivitas);
    return $map[$key] ?? ucfirst(strtolower($aktivitas));
}

function tampil_log(array $rows, bool $tampilUser = false): void
{
    ?>
    <div class="table-responsive"><table class="table align-middle table-hover mb-0">
        <thead><tr>
            <th>Waktu</th><?php if ($tampilUser): ?><th>Pengguna</th><?php endif; ?><th>Aktivitas</th><th>Keterangan</th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $log): ?>
            <tr>
                <td class="text-nowrap small"><?= h($log['waktu']) ?></td>
                <?php if ($tampilUser): ?>
                    <td><?= h($log['nama_lengkap'] ?? 'Sistem') ?>
                        <?php if (!empty($log['role'])): ?><div class="small text-muted"><?= h($log['role']) ?></div><?php endif; ?></td>
                <?php endif; ?>
                <td><span class="badge text-bg-<?= h(kelas_log((string) $log['aktivitas'])) ?>"><?= h(label_log((string) $log['aktivitas'])) ?></span></td>
                <td class="small"><?= h($log['keterangan']) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?>
            <tr><td colspan="<?= $tampilUser ? 4 : 3 ?>" class="text-center text-muted py-4">Belum ada aktivitas.</td></tr>
        <?php endif; ?>
        </tbody>
    </table></div>
    <?php
}