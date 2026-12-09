<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

if (empty($_SESSION['id_user']) || !in_array($_SESSION['role'] ?? '', ['petugas', 'admin'], true)) {
    set_flash('danger', 'Silakan masuk sebagai petugas atau admin.');
    redirect(!empty($_SESSION['id_user']) ? dashboard_url((string) $_SESSION['role']) : 'index.php');
}
$role = (string) $_SESSION['role'];

// Tanggal acuan diambil dari database agar zona waktu konsisten
$today = (string) $pdo->query('SELECT CURDATE()')->fetchColumn();
$monthStart = substr($today, 0, 8) . '01';
$nowText = (string) $pdo->query("SELECT DATE_FORMAT(NOW(), '%H:%i')")->fetchColumn();

$validDate = static function (string $value): bool {
    $d = DateTime::createFromFormat('Y-m-d', $value);
    return $d && $d->format('Y-m-d') === $value;
};
$from = (string) ($_GET['dari'] ?? $monthStart);
$to = (string) ($_GET['sampai'] ?? $today);
if (!$validDate($from)) { $from = $monthStart; }
if (!$validDate($to)) { $to = $today; }
if ($to < $from) { [$from, $to] = [$to, $from]; }

$statusOptions = [
    'semua' => 'Semua status',
    'menunggu' => 'Menunggu',
    'disetujui' => 'Sedang dipinjam',
    'dikembalikan' => 'Sudah dikembalikan',
    'ditolak' => 'Ditolak',
    'terlambat' => 'Terlambat',
];
$status = (string) ($_GET['status'] ?? 'semua');
if (!isset($statusOptions[$status])) { $status = 'semua'; }

$sql = "SELECT * FROM (
            SELECT p.id_peminjaman, p.jumlah, p.tgl_pinjam, p.tgl_kembali_rencana,
                   pg.tgl_kembali, pg.kondisi_kembali,
                   b.kode_barang, b.nama_barang,
                   ub.barcode,
                   u.nama_lengkap AS peminjam,
                   CASE WHEN pg.id_pengembalian IS NOT NULL THEN 'dikembalikan' ELSE p.status END AS status_akhir,
                   CASE WHEN pg.id_pengembalian IS NOT NULL THEN pg.hari_terlambat
                        WHEN p.status = 'disetujui' THEN GREATEST(DATEDIFF(CURDATE(), p.tgl_kembali_rencana), 0)
                        ELSE 0 END AS hari_terlambat,
                   COALESCE(pg.denda, 0) AS denda
            FROM peminjaman p
            JOIN barang b ON b.id_barang = p.id_barang
            LEFT JOIN unit_barang ub ON ub.id_unit = p.id_unit
            JOIN users u ON u.id_user = p.id_user
            LEFT JOIN pengembalian pg ON pg.id_peminjaman = p.id_peminjaman
        ) t
        WHERE t.tgl_pinjam BETWEEN :dari AND :sampai";
$params = ['dari' => $from, 'sampai' => $to];
if ($status === 'terlambat') {
    $sql .= ' AND t.hari_terlambat > 0';
} elseif ($status !== 'semua') {
    $sql .= ' AND t.status_akhir = :status';
    $params['status'] = $status;
}
$sql .= ' ORDER BY t.tgl_pinjam, t.id_peminjaman';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$sum = ['total' => count($rows), 'unit' => 0, 'menunggu' => 0, 'disetujui' => 0, 'dikembalikan' => 0,
        'ditolak' => 0, 'terlambat' => 0, 'denda' => 0.0];
foreach ($rows as $r) {
    $sum['unit'] += (int) $r['jumlah'];
    $sum[$r['status_akhir']] = ($sum[$r['status_akhir']] ?? 0) + 1;
    if ((int) $r['hari_terlambat'] > 0) { $sum['terlambat']++; }
    $sum['denda'] += (float) $r['denda'];
}

$bulan = [1=>'Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
$tgl = static function (?string $date) use ($bulan): string {
    if (!$date) { return '-'; }
    $t = strtotime($date);
    return $t ? date('j', $t) . ' ' . $bulan[(int) date('n', $t)] . ' ' . date('Y', $t) : '-';
};
$rp = static fn(float $n): string => 'Rp ' . number_format($n, 0, ',', '.');
$statusLabel = [
    'menunggu' => 'Menunggu', 'disetujui' => 'Dipinjam', 'dikembalikan' => 'Dikembalikan', 'ditolak' => 'Ditolak',
];
$fileName = 'laporan-peminjaman-' . $from . '_sd_' . $to . '.pdf';
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Laporan Peminjaman Barang</title>
<style>
    *{box-sizing:border-box}
    body{margin:0;background:#e2e8f0;font-family:Arial,Helvetica,sans-serif;color:#0f172a;font-size:12px}
    .toolbar{max-width:1100px;margin:14px auto 0;padding:12px 14px;background:#fff;border:1px solid #cbd5e1;border-radius:8px;
             display:flex;flex-wrap:wrap;gap:10px;align-items:end;justify-content:space-between}
    .toolbar form{display:flex;flex-wrap:wrap;gap:10px;align-items:end}
    .toolbar label{display:block;font-size:11px;color:#475569;margin-bottom:3px}
    .toolbar input,.toolbar select{padding:7px 9px;border:1px solid #94a3b8;border-radius:6px;font-size:13px}
    .btn{display:inline-block;padding:8px 14px;border-radius:6px;border:1px solid #334155;background:#fff;color:#0f172a;text-decoration:none;font-size:13px;cursor:pointer}
    .btn.primary{background:#2563eb;border-color:#2563eb;color:#fff}
    .btn.danger{background:#dc2626;border-color:#dc2626;color:#fff}
    .btn[disabled]{opacity:.6;cursor:wait}
    .actions{display:flex;gap:8px;flex-wrap:wrap}
    .paper{max-width:1100px;margin:12px auto 32px;background:#fff;padding:26px 30px;border:1px solid #cbd5e1}
    .kop{text-align:center;border-bottom:3px double #0f172a;padding-bottom:9px;margin-bottom:12px}
    .kop h1{margin:0;font-size:19px;letter-spacing:.5px}
    .kop p{margin:3px 0 0;font-size:11.5px;color:#334155}
    .judul{text-align:center;margin:0 0 3px;font-size:15px;font-weight:700;text-decoration:underline}
    .periode{text-align:center;margin:0 0 12px;color:#334155}
    .ringkas{width:100%;border-collapse:collapse;margin-bottom:12px}
    .ringkas td{border:1px solid #0f172a;padding:6px 8px;text-align:center;width:12.5%}
    .ringkas .n{font-size:16px;font-weight:700;display:block}
    .ringkas .l{font-size:10px;color:#475569;text-transform:uppercase}
    table.list{width:100%;border-collapse:collapse}
    table.list th,table.list td{border:1px solid #0f172a;padding:5px 6px;text-align:left;vertical-align:top}
    table.list th{background:#f1f5f9;font-size:11px}
    table.list td.c,table.list th.c{text-align:center}
    table.list td.r,table.list th.r{text-align:right}
    table.list tr{page-break-inside:avoid}
    .sub{font-size:10px;color:#64748b}
    .ttd{display:flex;justify-content:space-between;margin-top:26px;text-align:center;page-break-inside:avoid}
    .ttd div{width:36%}
    .ttd .sp{height:62px}
    .meta{margin-top:10px;font-size:11px;color:#475569}
    @media print{
        body{background:#fff}
        .toolbar{display:none}
        .paper{margin:0;border:0;max-width:100%;padding:0}
        @page{size:A4 landscape;margin:12mm}
    }
</style>
</head>
<body>
<div class="toolbar">
    <form method="get">
        <div><label for="dari">Dari tanggal</label><input type="date" id="dari" name="dari" value="<?= h($from) ?>"></div>
        <div><label for="sampai">Sampai tanggal</label><input type="date" id="sampai" name="sampai" value="<?= h($to) ?>"></div>
        <div><label for="status">Status</label>
            <select id="status" name="status">
                <?php foreach ($statusOptions as $k => $v): ?>
                    <option value="<?= h($k) ?>" <?= $k === $status ? 'selected' : '' ?>><?= h($v) ?></option>
                <?php endforeach; ?>
            </select></div>
        <button class="btn" type="submit">Tampilkan</button>
    </form>
    <div class="actions">
        <a class="btn" href="<?= h(dashboard_url($role)) ?>">&larr; Kembali</a>
        <button class="btn" type="button" onclick="window.print()">Cetak</button>
        <button class="btn danger" type="button" id="btnPdf">Unduh PDF</button>
    </div>
</div>

<div class="paper" id="reportDoc">
    <div class="kop">
        <h1>SMK PGRI 2 PONOROGO</h1>
        <p>Jl. Soekarno-Hatta, Kertosari, Kec. Babadan, Kabupaten Ponorogo, Jawa Timur</p>
    </div>
    <p class="judul">LAPORAN PEMINJAMAN BARANG</p>
    <p class="periode">Periode <?= h($tgl($from)) ?> s.d. <?= h($tgl($to)) ?> &middot; <?= h($statusOptions[$status]) ?></p>

    <table class="ringkas"><tr>
        <td><span class="n"><?= h($sum['total']) ?></span><span class="l">Peminjaman</span></td>
        <td><span class="n"><?= h($sum['unit']) ?></span><span class="l">Total unit</span></td>
        <td><span class="n"><?= h($sum['menunggu']) ?></span><span class="l">Menunggu</span></td>
        <td><span class="n"><?= h($sum['disetujui']) ?></span><span class="l">Dipinjam</span></td>
        <td><span class="n"><?= h($sum['dikembalikan']) ?></span><span class="l">Dikembalikan</span></td>
        <td><span class="n"><?= h($sum['ditolak']) ?></span><span class="l">Ditolak</span></td>
        <td><span class="n"><?= h($sum['terlambat']) ?></span><span class="l">Terlambat</span></td>
        <td><span class="n"><?= h($rp($sum['denda'])) ?></span><span class="l">Total denda</span></td>
    </tr></table>

    <table class="list">
        <thead><tr>
            <th class="c" style="width:30px">No</th><th>Peminjam</th><th>Barang</th><th>Kode</th><th>Barcode unit</th><th class="c">Jml</th>
            <th>Tgl pinjam</th><th>Rencana kembali</th><th>Tgl kembali</th><th>Status</th>
            <th class="c">Terlambat</th><th class="r">Denda</th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $i => $r): ?>
            <tr>
                <td class="c"><?= $i + 1 ?></td>
                <td><?= h($r['peminjam']) ?></td>
                <td><?= h($r['nama_barang']) ?></td>
                <td><?= h($r['kode_barang']) ?></td>
                <td><?= h($r['barcode'] ?: '-') ?></td>
                <td class="c"><?= h($r['jumlah']) ?></td>
                <td><?= h($tgl($r['tgl_pinjam'])) ?></td>
                <td><?= h($tgl($r['tgl_kembali_rencana'])) ?></td>
                <td><?= $r['tgl_kembali'] ? h($tgl($r['tgl_kembali'])) . '<div class="sub">' . h($r['kondisi_kembali']) . '</div>' : '-' ?></td>
                <td><?= h($statusLabel[$r['status_akhir']] ?? ucfirst($r['status_akhir'])) ?></td>
                <td class="c"><?= (int) $r['hari_terlambat'] > 0 ? h($r['hari_terlambat']) . ' hari' : '-' ?></td>
                <td class="r"><?= (float) $r['denda'] > 0 ? h($rp((float) $r['denda'])) : '-' ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?>
            <tr><td colspan="12" class="c" style="padding:18px">Tidak ada data peminjaman pada periode dan status yang dipilih.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>

    <div class="meta">Dicetak oleh <?= h($_SESSION['nama_lengkap'] ?? '') ?> pada <?= h($tgl($today)) ?>, pukul <?= h($nowText) ?>.
        Hari terlambat pada barang yang masih dipinjam dihitung sampai hari ini; denda hanya dihitung dari pengembalian yang sudah diproses.</div>

    <div class="ttd">
        <div>Petugas<div class="sp"></div>( <?= h($_SESSION['nama_lengkap'] ?? '') ?> )</div>
        <div>Mengetahui,<br>Kepala Sekolah<div class="sp"></div>( ................................ )</div>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
<script>
document.getElementById('btnPdf').addEventListener('click', function () {
    const button = this;
    if (!window.html2pdf) {
        alert('Library PDF tidak berhasil dimuat. Periksa koneksi internet, atau gunakan tombol Cetak lalu pilih "Simpan sebagai PDF".');
        return;
    }
    button.disabled = true;
    button.textContent = 'Membuat PDF...';
    html2pdf().set({
        margin: [10, 8, 10, 8],
        filename: <?= json_encode($fileName) ?>,
        image: {type: 'jpeg', quality: 0.98},
        html2canvas: {scale: 2, useCORS: true},
        jsPDF: {unit: 'mm', format: 'a4', orientation: 'landscape'},
        pagebreak: {mode: ['css', 'legacy'], avoid: ['tr', '.ttd', '.ringkas']}
    }).from(document.getElementById('reportDoc')).save().then(function () {
        button.disabled = false;
        button.textContent = 'Unduh PDF';
    }).catch(function () {
        button.disabled = false;
        button.textContent = 'Unduh PDF';
        alert('Gagal membuat PDF. Gunakan tombol Cetak lalu pilih "Simpan sebagai PDF".');
    });
});
</script>
</body>
</html>