<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

if (!empty($_SESSION['id_user'])) {
    redirect(dashboard_url((string) ($_SESSION['role'] ?? '')));
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error = 'Username dan password wajib diisi.';
    } else {
        $statement = $pdo->prepare(
            'SELECT id_user, nama_lengkap, username, password, role
             FROM users WHERE username = :username LIMIT 1'
        );
        $statement->execute(['username' => $username]);
        $user = $statement->fetch();
        $hash = hash('sha256', $password);

        if ($user && hash_equals((string) $user['password'], $hash)
            && in_array($user['role'], ['admin', 'petugas', 'peminjam'], true)) {
            session_regenerate_id(true);
            $_SESSION['id_user'] = (int) $user['id_user'];
            $_SESSION['nama_lengkap'] = (string) $user['nama_lengkap'];
            $_SESSION['role'] = (string) $user['role'];
            unset($_SESSION['csrf_token']);
            catat_log($pdo, 'LOGIN', 'Masuk sebagai ' . $user['role'], (int) $user['id_user']);
            redirect(dashboard_url((string) $user['role']));
        }

        catat_log($pdo, 'LOGIN GAGAL', 'Percobaan masuk gagal untuk username "' . mb_substr($username, 0, 50) . '"', null);
        $error = 'Username atau password tidak sesuai.';
    }
}
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Masuk | Peminjaman Laboratorium</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-7 col-lg-5">
            <div class="card shadow-sm">
                <div class="card-body p-4">
                    <h1 class="h3 mb-1">Sistem Peminjaman</h1>
                    <p class="text-muted mb-4">Alat dan barang laboratorium</p>
                    <?php if ($error !== ''): ?>
                        <div class="alert alert-danger"><?= h($error) ?></div>
                    <?php endif; ?>
                    <?php show_flash(); ?>
                    <form method="post" autocomplete="on">
                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                        <div class="mb-3">
                            <label for="username" class="form-label">Username</label>
                            <input id="username" name="username" class="form-control" required autofocus
                                   autocomplete="username" value="<?= h($_POST['username'] ?? '') ?>">
                        </div>
                        <div class="mb-3">
                            <label for="password" class="form-label">Password</label>
                            <input id="password" type="password" name="password" class="form-control"
                                   required autocomplete="current-password">
                        </div>
                        <button class="btn btn-primary w-100" type="submit">Masuk</button>
                    </form>
                    <hr>
                    <p class="small text-muted mb-1"><strong>Akun demo (perlu tersedia di database):</strong></p>
                    <ul class="small text-muted mb-0">
                        <li>admin / admin123</li>
                        <li>petugas1 / petugas123</li>
                        <li>siswa1 / siswa123</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</main>
</body>
</html>