<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

if (empty($_SESSION['id_user'])) {
    set_flash('danger', 'Silakan masuk terlebih dahulu.');
    redirect('index.php');
}

$role   = (string) ($_SESSION['role'] ?? '');
$userId = (int) $_SESSION['id_user'];
$requestedType = (string) ($_GET['jenis'] ?? '');
if ($requestedType !== '' && !in_array($requestedType, ['keluar', 'kembali'], true)) {
    set_flash('warning', 'Jenis nota tidak valid.');
    redirect(dashboard_url($role));
}

// ?ids=1,2,3  -> nota untuk peminjaman tertentu
// tanpa ids   -> (peminjam) semua barang yang masih dipinjam
$ids = [];
if (isset($_GET['ids'])) {
    foreach (explode(',', (string) $_GET['ids']) as $part) {
        $n = (int) trim($part);
        if ($n > 0) {
            $ids[] = $n;
        }
    }
    $ids = array_values(array_unique($ids));
}

$baseSql = "SELECT p.id_peminjaman, p.id_user, p.jumlah, p.tgl_pinjam, p.tgl_kembali_rencana,
                   pg.tgl_kembali, pg.kondisi_kembali,
                   b.kode_barang, b.nama_barang,
                   ub.barcode,
                   u.nama_lengkap, u.username,
                   pt.nama_lengkap AS nama_petugas
            FROM peminjaman p
            JOIN barang b ON b.id_barang = p.id_barang
            LEFT JOIN unit_barang ub ON ub.id_unit = p.id_unit
            JOIN users u ON u.id_user = p.id_user
            LEFT JOIN users pt ON pt.id_user = p.id_petugas
            LEFT JOIN pengembalian pg ON pg.id_peminjaman = p.id_peminjaman
            WHERE (p.status = 'disetujui' OR pg.id_pengembalian IS NOT NULL)";

if ($ids) {
    $in = implode(',', array_fill(0, count($ids), '?'));
    $sql = $baseSql . " AND p.id_peminjaman IN ($in)";
    $params = $ids;
    if ($role === 'peminjam') {
        $sql .= ' AND p.id_user = ?';
        $params[] = $userId;
    }
    if ($requestedType === 'keluar') {
        $sql .= " AND p.status = 'disetujui' AND pg.id_pengembalian IS NULL";
    } elseif ($requestedType === 'kembali') {
        $sql .= ' AND pg.id_pengembalian IS NOT NULL';
    }
    $sql .= ' ORDER BY p.id_peminjaman';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
} elseif ($role === 'peminjam') {
    $stmt = $pdo->prepare($baseSql . ' AND p.id_user = ? AND pg.id_pengembalian IS NULL ORDER BY p.id_peminjaman');
    $stmt->execute([$userId]);
} elseif (in_array($role, ['petugas', 'admin'], true)) {
    set_flash('danger', 'Pilih peminjaman yang akan dicetak notanya.');
    redirect(dashboard_url($role));
    exit;
} else {
    set_flash('danger', 'Akses nota tidak diizinkan.');
    redirect('index.php');
    exit;
}

$rows = $stmt->fetchAll();
if (!$rows) {
    set_flash('warning', 'Data peminjaman tidak ditemukan untuk jenis nota tersebut.');
    redirect(dashboard_url($role));
}

// Satu nota hanya untuk satu peminjam
$ownerId = (int) $rows[0]['id_user'];
$rows = array_values(array_filter($rows, static fn(array $r): bool => (int) $r['id_user'] === $ownerId));
$owner = $rows[0];
$noteType = $requestedType;
if ($noteType === '') {
    $noteType = count(array_filter($rows, static fn(array $r): bool => !empty($r['tgl_kembali']))) === count($rows)
        ? 'kembali'
        : 'keluar';
}

$bulan = [1=>'Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
$tgl = static function (?string $date) use ($bulan): string {
    if (!$date) {
        return '-';
    }
    $t = strtotime($date);
    return $t ? date('j', $t) . ' ' . $bulan[(int) date('n', $t)] . ' ' . date('Y', $t) : '-';
};

$noNota = ($noteType === 'kembali' ? 'NK' : 'NKL') . '-' . date('Ymd') . '-' . str_pad((string) $rows[0]['id_peminjaman'], 4, '0', STR_PAD_LEFT);
$totalBarang = array_sum(array_map(static fn(array $r): int => (int) $r['jumlah'], $rows));
$petugas = '';
foreach ($rows as $r) {
    if (!empty($r['nama_petugas'])) { $petugas = (string) $r['nama_petugas']; break; }
}
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Nota <?= $noteType === 'kembali' ? 'Pengembalian' : 'Keluar' ?> <?= h($noNota) ?></title>
<style>
    *{box-sizing:border-box}
    body{margin:0;background:#e2e8f0;font-family:Arial,Helvetica,sans-serif;color:#0f172a;font-size:13px}
    .toolbar{max-width:820px;margin:16px auto 0;display:flex;gap:8px;justify-content:space-between;padding:0 8px}
    .btn{display:inline-block;padding:8px 14px;border-radius:6px;border:1px solid #334155;background:#fff;color:#0f172a;text-decoration:none;font-size:13px;cursor:pointer}
    .btn.primary{background:#2563eb;border-color:#2563eb;color:#fff}
    .nota{max-width:820px;margin:12px auto 32px;background:#fff;padding:28px 32px;border:1px solid #cbd5e1}
    .kop{text-align:center;border-bottom:3px double #0f172a;padding-bottom:10px;margin-bottom:14px}
    .kop h1{margin:0;font-size:20px;letter-spacing:.5px}
    .kop p{margin:3px 0 0;font-size:12px;color:#334155}
    .judul{text-align:center;margin:0 0 12px;font-size:15px;font-weight:700;text-decoration:underline}
    .info{width:100%;margin-bottom:12px;border-collapse:collapse}
    .info td{padding:2px 0;vertical-align:top}
    .info td.k{width:130px}
    table.list{width:100%;border-collapse:collapse}
    table.list th,table.list td{border:1px solid #0f172a;padding:6px 8px;text-align:left;vertical-align:middle}
    table.list th{background:#f1f5f9;font-size:12px}
    table.list td.c,table.list th.c{text-align:center}
    .bc svg{max-width:100%;height:auto;display:block;margin:0 auto}
    .kode{font-size:11px;color:#475569}
    .catatan{margin-top:12px;font-size:12px;color:#334155}
    .ttd{display:flex;justify-content:space-between;margin-top:28px;text-align:center}
    .ttd div{width:40%}
    .ttd .sp{height:64px}
    @media print{
        body{background:#fff}
        .toolbar{display:none}
        .nota{margin:0;border:0;max-width:100%;padding:0}
        @page{size:A4;margin:14mm}
    }
</style>
</head>
<body>
<div class="toolbar">
    <a class="btn" href="<?= h(dashboard_url($role)) ?>">&larr; Kembali</a>
    <button class="btn primary" type="button" onclick="window.print()">Cetak nota</button>
</div>

<div class="nota">
    <div class="kop">
        <h1>SMK PGRI 2 PONOROGO</h1>
        <p>Jl. Soekarno-Hatta, Kertosari, Kec. Babadan, Kabupaten Ponorogo, Jawa Timur</p>
    </div>

    <p class="judul"><?= $noteType === 'kembali' ? 'NOTA PENGEMBALIAN BARANG' : 'NOTA KELUAR BARANG' ?></p>

    <table class="info">
        <tr><td class="k">No. Nota</td><td>: <?= h($noNota) ?></td></tr>
        <tr><td class="k">Nama peminjam</td><td>: <?= h($owner['nama_lengkap']) ?> (<?= h($owner['username']) ?>)</td></tr>
        <tr><td class="k">Tanggal cetak</td><td>: <?= h($tgl(date('Y-m-d'))) ?></td></tr>
    </table>

    <table class="list">
        <thead>
            <tr>
                <th class="c" style="width:32px">No</th>
                <th>Nama barang</th>
                <th class="c" style="width:170px">Barcode</th>
                <th class="c" style="width:44px">Jml</th>
                <th>Tanggal pinjam</th>
                <th>Rencana kembali</th>
                <th>Tanggal dikembalikan</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $i => $r): ?>
            <tr>
                <td class="c"><?= $i + 1 ?></td>
                <td><strong><?= h($r['nama_barang']) ?></strong><div class="kode"><?= h($r['kode_barang']) ?></div></td>
                <td class="bc">
                    <?php if (!empty($r['barcode'])): ?>
                        <svg class="barcode" data-value="<?= h($r['barcode']) ?>"></svg>
                    <?php else: ?>
                        -
                    <?php endif; ?>
                </td>
                <td class="c"><?= h($r['jumlah']) ?></td>
                <td><?= h($tgl($r['tgl_pinjam'])) ?></td>
                <td>
                    <?= h($tgl($r['tgl_kembali_rencana'])) ?>
                </td>
                <td>
                    <?php if (!empty($r['tgl_kembali'])): ?>
                        <?= h($tgl($r['tgl_kembali'])) ?><div class="kode">Kondisi: <?= h($r['kondisi_kembali']) ?></div>
                    <?php else: ?>
                        -
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <div class="catatan">
        Total: <?= count($rows) ?> jenis barang, <?= h($totalBarang) ?> unit.<br>
        <?= $noteType === 'kembali'
            ? 'Pengembalian barang telah dicatat. Simpan nota ini sebagai bukti pengembalian.'
            : 'Mohon barang dikembalikan tepat waktu dan dalam kondisi baik. Tunjukkan nota ini beserta barcode barang kepada petugas saat pengembalian.' ?>
    </div>

    <div class="ttd">
        <div>Peminjam<div class="sp"></div>( <?= h($owner['nama_lengkap']) ?> )</div>
        <div>Petugas<div class="sp"></div>( <?= h($petugas !== '' ? $petugas : '................................') ?> )</div>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/jsbarcode/3.11.6/JsBarcode.all.min.js"></script>
<script>
document.querySelectorAll('svg.barcode').forEach(function (svg) {
    try {
        JsBarcode(svg, svg.dataset.value, {format: 'CODE128', width: 1.6, height: 42, fontSize: 12, margin: 2});
    } catch (e) {
        const fallback = document.createElement('span');
        fallback.textContent = svg.dataset.value;
        svg.replaceWith(fallback);
    }
});
</script>
</body>
</html>