<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_role('admin');

const BACKUP_MARKER = '-- BACKUP peminjaman_barang';
const BACKUP_NAME_PATTERN = '/^backup_\d{8}_\d{6}(_sebelum_restore)?\.sql$/';

// Utamakan folder DI LUAR web root (dua tingkat di atas aplikasi, mis. D:\xamp\backup_peminjaman)
// agar file backup tidak bisa diunduh lewat URL. Jika tidak bisa ditulis, pakai folder 'backup' di aplikasi.
$outside = dirname(__DIR__, 2);
$backupDir = (is_dir($outside) && is_writable($outside))
    ? $outside . DIRECTORY_SEPARATOR . 'backup_peminjaman'
    : __DIR__ . DIRECTORY_SEPARATOR . 'backup';

function siapkan_folder_backup(string $dir): bool
{
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        return false;
    }
    // Cegah file backup diunduh langsung lewat URL
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
    }
    if (!is_file($dir . '/index.html')) {
        @file_put_contents($dir . '/index.html', '');
    }
    return true;
}

function hapus_definer(string $sql): string
{
    return (string) preg_replace('/DEFINER\s*=\s*`[^`]*`@`[^`]*`\s*/i', '', $sql);
}

function buat_dump(PDO $pdo): string
{
    $out = [];
    $out[] = BACKUP_MARKER;
    $out[] = '-- Dibuat: ' . (string) $pdo->query("SELECT DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s')")->fetchColumn();
    $out[] = '-- Database: ' . (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    $out[] = '';
    $out[] = 'SET NAMES utf8mb4;';
    $out[] = 'SET FOREIGN_KEY_CHECKS=0;';
    $out[] = "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';";
    $out[] = '';

    $tables = [];
    $views = [];
    foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as $row) {
        if (strtoupper((string) $row[1]) === 'VIEW') {
            $views[] = (string) $row[0];
        } else {
            $tables[] = (string) $row[0];
        }
    }

    // 1) Struktur tabel
    foreach ($tables as $table) {
        $create = $pdo->query('SHOW CREATE TABLE `' . str_replace('`', '``', $table) . '`')->fetch(PDO::FETCH_NUM);
        $out[] = 'DROP TABLE IF EXISTS `' . $table . '`;';
        $out[] = $create[1] . ';';
        $out[] = '';
    }

    // 2) Data tabel (sebelum trigger dibuat, agar tidak memicu log ganda)
    foreach ($tables as $table) {
        $q = '`' . str_replace('`', '``', $table) . '`';
        $stmt = $pdo->query('SELECT * FROM ' . $q);
        $cols = null;
        $batch = [];
        $flush = static function () use (&$batch, &$cols, $q, &$out): void {
            if ($batch) {
                $out[] = 'INSERT INTO ' . $q . ' (' . $cols . ') VALUES' . "\n" . implode(",\n", $batch) . ';';
                $batch = [];
            }
        };
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if ($cols === null) {
                $cols = implode(', ', array_map(static fn($c): string => '`' . str_replace('`', '``', (string) $c) . '`', array_keys($row)));
            }
            $vals = [];
            foreach ($row as $v) {
                $vals[] = $v === null ? 'NULL' : $pdo->quote((string) $v);
            }
            $batch[] = '(' . implode(', ', $vals) . ')';
            if (count($batch) >= 100) {
                $flush();
            }
        }
        $flush();
        $out[] = '';
    }

    // 3) View
    foreach ($views as $view) {
        $create = $pdo->query('SHOW CREATE VIEW `' . str_replace('`', '``', $view) . '`')->fetch(PDO::FETCH_NUM);
        $out[] = 'DROP VIEW IF EXISTS `' . $view . '`;';
        $out[] = hapus_definer((string) $create[1]) . ';';
        $out[] = '';
    }

    // 4) Function & procedure
    foreach (['FUNCTION' => 2, 'PROCEDURE' => 2] as $type => $col) {
        $list = $pdo->query('SHOW ' . $type . ' STATUS WHERE Db = DATABASE()')->fetchAll();
        foreach ($list as $item) {
            $name = (string) $item['Name'];
            $create = $pdo->query('SHOW CREATE ' . $type . ' `' . str_replace('`', '``', $name) . '`')->fetch(PDO::FETCH_NUM);
            $out[] = 'DROP ' . $type . ' IF EXISTS `' . $name . '`;';
            $out[] = 'DELIMITER $$';
            $out[] = hapus_definer((string) $create[2]) . ' $$';
            $out[] = 'DELIMITER ;';
            $out[] = '';
        }
    }

    // 5) Trigger
    foreach ($pdo->query('SHOW TRIGGERS')->fetchAll() as $trigger) {
        $name = (string) $trigger['Trigger'];
        $create = $pdo->query('SHOW CREATE TRIGGER `' . str_replace('`', '``', $name) . '`')->fetch();
        $out[] = 'DROP TRIGGER IF EXISTS `' . $name . '`;';
        $out[] = 'DELIMITER $$';
        $out[] = hapus_definer((string) $create['SQL Original Statement']) . ' $$';
        $out[] = 'DELIMITER ;';
        $out[] = '';
    }

    $out[] = 'SET FOREIGN_KEY_CHECKS=1;';
    $out[] = '-- Selesai';
    return implode("\n", $out) . "\n";
}

function pecah_sql(string $sql): array
{
    $statements = [];
    $delimiter = ';';
    $buffer = '';
    foreach (preg_split('/\R/', $sql) as $line) {
        $trim = trim($line);
        if ($buffer === '' && ($trim === '' || str_starts_with($trim, '--'))) {
            continue;
        }
        if ($buffer === '' && stripos($trim, 'DELIMITER ') === 0) {
            $delimiter = trim(substr($trim, 10));
            continue;
        }
        $buffer .= $line . "\n";
        if (str_ends_with(rtrim($line), $delimiter)) {
            $statement = rtrim($buffer);
            $statements[] = trim(substr($statement, 0, -strlen($delimiter)));
            $buffer = '';
        }
    }
    if (trim($buffer) !== '') {
        $statements[] = trim($buffer);
    }
    return $statements;
}

function sql_diizinkan(string $statement): bool
{
    return (bool) preg_match(
        '/^(SET\s+(NAMES|FOREIGN_KEY_CHECKS|SQL_MODE|UNIQUE_CHECKS)\b'
        . '|DROP\s+(TABLE|VIEW|TRIGGER|FUNCTION|PROCEDURE)\s+IF\s+EXISTS\b'
        . '|CREATE\s+(TABLE|VIEW|TRIGGER|FUNCTION|PROCEDURE|ALGORITHM|OR\s+REPLACE)\b'
        . '|INSERT\s+INTO\b)/i',
        $statement
    );
}

/** Validasi file backup. Mengembalikan [daftar_statement, pesan_error|null]. */
function validasi_backup(string $content): array
{
    if (!str_contains(substr($content, 0, 400), BACKUP_MARKER)) {
        return [[], 'File ini bukan backup yang dibuat oleh aplikasi ini.'];
    }
    foreach (['users', 'barang', 'peminjaman', 'pengembalian'] as $table) {
        if (stripos($content, 'CREATE TABLE `' . $table . '`') === false) {
            return [[], 'File backup tidak lengkap (tabel ' . $table . ' tidak ditemukan).'];
        }
    }
    $statements = pecah_sql($content);
    foreach ($statements as $i => $statement) {
        if (!sql_diizinkan($statement)) {
            return [[], 'File backup berisi perintah yang tidak diizinkan (perintah ke-' . ($i + 1) . ').'];
        }
    }
    return [$statements, null];
}

function jalankan_restore(PDO $pdo, array $statements): void
{
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    $pendingViews = [];
    $last = null;
    try {
        foreach ($statements as $statement) {
            try {
                $pdo->exec($statement);
            } catch (PDOException $exception) {
                // View bisa bergantung pada view lain; coba lagi setelah yang lain selesai
                if (preg_match('/^CREATE\s+(ALGORITHM|OR\s+REPLACE|VIEW)/i', $statement)) {
                    $pendingViews[] = $statement;
                    continue;
                }
                throw $exception;
            }
        }
        for ($round = 0; $round < 5 && $pendingViews; $round++) {
            $still = [];
            foreach ($pendingViews as $statement) {
                try {
                    $pdo->exec($statement);
                } catch (PDOException $exception) {
                    $still[] = $statement;
                    $last = $exception;
                }
            }
            $pendingViews = $still;
        }
        if ($pendingViews) {
            throw $last ?? new RuntimeException('Gagal membuat view saat restore.');
        }
    } finally {
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }
}

function format_ukuran(int $bytes): string
{
    return $bytes >= 1048576 ? number_format($bytes / 1048576, 2, ',', '.') . ' MB'
        : number_format(max($bytes, 1) / 1024, 1, ',', '.') . ' KB';
}

function daftar_backup(string $dir): array
{
    $list = [];
    foreach (glob($dir . '/backup_*.sql') ?: [] as $path) {
        $name = basename($path);
        if (preg_match(BACKUP_NAME_PATTERN, $name)) {
            $list[] = [
                'name' => $name,
                'size' => (int) filesize($path),
                'time' => (int) filemtime($path),
                'auto' => str_contains($name, '_sebelum_restore'),
            ];
        }
    }
    usort($list, static fn(array $a, array $b): int => $b['time'] <=> $a['time'] ?: strcmp($b['name'], $a['name']));
    return $list;
}

function path_backup(string $dir, string $name): ?string
{
    if (!preg_match(BACKUP_NAME_PATTERN, $name)) {
        return null;
    }
    $path = $dir . '/' . $name;
    return is_file($path) ? $path : null;
}

function restore_dari_konten(PDO $pdo, string $dir, string $content, string $sumber): void
{
    [$statements, $error] = validasi_backup($content);
    if ($error !== null) {
        set_flash('danger', $error);
        redirect('backup.php');
    }

    // Cadangan otomatis kondisi saat ini, supaya restore bisa dibatalkan
    $autoName = 'backup_' . date('Ymd_His') . '_sebelum_restore.sql';
    if (!siapkan_folder_backup($dir) || @file_put_contents($dir . '/' . $autoName, buat_dump($pdo)) === false) {
        set_flash('danger', 'Restore dibatalkan: gagal membuat cadangan otomatis sebelum restore (folder backup tidak bisa ditulis).');
        redirect('backup.php');
    }

    $adminId = (int) $_SESSION['id_user'];
    try {
        jalankan_restore($pdo, $statements);
    } catch (PDOException $exception) {
        set_flash('danger', 'Restore gagal di tengah proses: ' . $exception->getMessage()
            . ' Data kemungkinan belum utuh. Pulihkan dari cadangan otomatis "' . $autoName . '" pada daftar di bawah.');
        redirect('backup.php');
    }

    catat_log($pdo, 'RESTORE DATABASE', 'Restore dari ' . $sumber . ' (cadangan otomatis: ' . $autoName . ')', $adminId);

    // Pastikan akun yang sedang login masih ada di data hasil restore
    $check = $pdo->prepare("SELECT COUNT(*) FROM users WHERE id_user = :id AND role = 'admin'");
    $check->execute(['id' => $adminId]);
    if ((int) $check->fetchColumn() === 0) {
        $_SESSION = [];
        session_destroy();
        redirect('index.php');
    }
    set_flash('success', 'Restore berhasil dari ' . $sumber . '. Cadangan kondisi sebelumnya disimpan sebagai ' . $autoName . '.');
    redirect('backup.php');
}

// ---------------------------------------------------------------
// Unduh file backup (GET)
// ---------------------------------------------------------------
if (isset($_GET['unduh'])) {
    $path = path_backup($backupDir, (string) $_GET['unduh']);
    if ($path === null) {
        set_flash('danger', 'File backup tidak ditemukan.');
        redirect('backup.php');
    }
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . basename($path) . '"');
    header('Content-Length: ' . (string) filesize($path));
    readfile($path);
    exit;
}

// ---------------------------------------------------------------
// Aksi (POST)
// ---------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'buat') {
        if (!siapkan_folder_backup($backupDir)) {
            set_flash('danger', 'Folder backup tidak dapat dibuat. Periksa izin tulis folder aplikasi.');
            redirect('backup.php');
        }
        $name = 'backup_' . date('Ymd_His') . '.sql';
        $dump = '';
        try {
            $dump = buat_dump($pdo);
        } catch (Throwable $exception) {
            set_flash('danger', 'Backup gagal: ' . $exception->getMessage());
            redirect('backup.php');
            exit;
        }
        if (@file_put_contents($backupDir . '/' . $name, $dump) === false) {
            set_flash('danger', 'Backup gagal disimpan ke folder backup.');
            redirect('backup.php');
        }
        catat_log($pdo, 'BACKUP DATABASE', 'Membuat ' . $name . ' (' . format_ukuran(strlen($dump)) . ')');
        set_flash('success', 'Backup berhasil dibuat: ' . $name . '. Unduh agar tersimpan juga di komputer Anda.');
        redirect('backup.php');
    }

    if ($action === 'hapus') {
        $path = path_backup($backupDir, (string) ($_POST['file'] ?? ''));
        if ($path !== null && @unlink($path)) {
            catat_log($pdo, 'HAPUS BACKUP', basename($path));
            set_flash('success', 'File backup dihapus.');
        } else {
            set_flash('danger', 'File backup tidak ditemukan.');
        }
        redirect('backup.php');
    }

    if (($_POST['konfirmasi'] ?? '') !== 'ya') {
        set_flash('warning', 'Centang konfirmasi terlebih dahulu sebelum melakukan restore.');
        redirect('backup.php');
    }

    if ($action === 'restore_server') {
        $path = path_backup($backupDir, (string) ($_POST['file'] ?? ''));
        if ($path === null) {
            set_flash('danger', 'File backup tidak ditemukan.');
            redirect('backup.php');
        }
        restore_dari_konten($pdo, $backupDir, (string) file_get_contents($path), basename($path));
    }

    if ($action === 'restore_upload') {
        $file = $_FILES['berkas'] ?? null;
        if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
            set_flash('danger', 'Upload gagal. Pilih file .sql hasil backup (batas upload server: '
                . ini_get('upload_max_filesize') . ').');
            redirect('backup.php');
        }
        if (strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)) !== 'sql') {
            set_flash('danger', 'File harus berekstensi .sql.');
            redirect('backup.php');
        }
        restore_dari_konten($pdo, $backupDir, (string) file_get_contents($file['tmp_name']), 'file upload ' . basename((string) $file['name']));
    }

    redirect('backup.php');
}

$backups = daftar_backup($backupDir);
page_header('Backup & Restore Database');
?>
<div class="alert alert-warning">
    <strong>Perhatian:</strong> restore akan <strong>mengganti seluruh data</strong> (pengguna, barang, peminjaman, log) dengan isi file backup.
    Sebelum restore berjalan, sistem otomatis membuat cadangan kondisi saat ini, sehingga bisa dibatalkan.
</div>

<div class="row g-4 mb-4">
    <div class="col-lg-5">
        <section class="card border-0 shadow-sm h-100"><div class="card-body p-4">
            <h2 class="h6 fw-semibold">Buat backup</h2>
            <p class="small text-muted">Menyimpan seluruh struktur dan data database ke satu file .sql di server (folder: <code><?= h($backupDir) ?></code>). Setelah dibuat, unduh filenya dari daftar di bawah.</p>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="buat">
                <button class="btn btn-primary">Buat backup sekarang</button>
            </form>
        </div></section>
    </div>
    <div class="col-lg-7">
        <section class="card border-0 shadow-sm h-100"><div class="card-body p-4">
            <h2 class="h6 fw-semibold">Restore dari file di komputer</h2>
            <p class="small text-muted">Pilih file .sql hasil backup dari aplikasi ini.</p>
            <form method="post" enctype="multipart/form-data" onsubmit="return confirm('Seluruh data saat ini akan diganti dengan isi file backup. Lanjutkan?');">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="restore_upload">
                <input class="form-control mb-2" type="file" name="berkas" accept=".sql" required>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="konfirmasi" value="ya" id="konfUpload" required>
                    <label class="form-check-label small" for="konfUpload">Saya paham data saat ini akan diganti.</label>
                </div>
                <button class="btn btn-danger">Restore dari file</button>
            </form>
        </div></section>
    </div>
</div>

<section class="card border-0 shadow-sm">
    <div class="card-header bg-white border-0 px-4 pt-4"><h2 class="h6 fw-semibold mb-1">Backup tersimpan di server</h2>
        <p class="small text-muted mb-0">Terbaru di atas. Cadangan "sebelum restore" dibuat otomatis.</p></div>
    <div class="table-responsive"><table class="table align-middle mb-0">
        <thead><tr><th>File</th><th>Ukuran</th><th>Dibuat</th><th class="text-end">Tindakan</th></tr></thead>
        <tbody>
        <?php foreach ($backups as $b): ?>
            <tr>
                <td><code><?= h($b['name']) ?></code>
                    <?php if ($b['auto']): ?><span class="badge text-bg-secondary ms-1">otomatis</span><?php endif; ?></td>
                <td><?= h(format_ukuran($b['size'])) ?></td>
                <td class="small"><?= h(date('d/m/Y H:i', $b['time'])) ?></td>
                <td class="text-end">
                    <div class="d-inline-flex flex-wrap gap-1 justify-content-end">
                        <a class="btn btn-sm btn-outline-primary" href="backup.php?unduh=<?= h(rawurlencode($b['name'])) ?>">Unduh</a>
                        <form method="post" class="d-inline" onsubmit="return confirm('Restore dari <?= h($b['name']) ?>? Seluruh data saat ini akan diganti.');">
                            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                            <input type="hidden" name="action" value="restore_server">
                            <input type="hidden" name="file" value="<?= h($b['name']) ?>">
                            <input type="hidden" name="konfirmasi" value="ya">
                            <button class="btn btn-sm btn-outline-danger">Restore</button>
                        </form>
                        <form method="post" class="d-inline" onsubmit="return confirm('Hapus file backup ini?');">
                            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                            <input type="hidden" name="action" value="hapus">
                            <input type="hidden" name="file" value="<?= h($b['name']) ?>">
                            <button class="btn btn-sm btn-outline-secondary">Hapus</button>
                        </form>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$backups): ?><tr><td colspan="4" class="text-center text-muted py-4">Belum ada backup. Klik "Buat backup sekarang".</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</section>
<?php page_footer(); ?>