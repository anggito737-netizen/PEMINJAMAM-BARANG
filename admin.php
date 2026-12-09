<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_role('admin');

function sync_unit_stock(PDO $pdo, int $itemId, string $itemCode, int $targetStock): void
{
    $currentQuery = $pdo->prepare(
        "SELECT COUNT(*) FROM unit_barang WHERE id_barang = :id AND status = 'tersedia'"
    );
    $currentQuery->execute(['id' => $itemId]);
    $currentStock = (int) $currentQuery->fetchColumn();

    if ($targetStock > $currentStock) {
        $sequenceQuery = $pdo->prepare(
            'SELECT COALESCE(MAX(nomor_unit), 0) FROM unit_barang WHERE id_barang = :id'
        );
        $sequenceQuery->execute(['id' => $itemId]);
        $sequence = (int) $sequenceQuery->fetchColumn();
        $insert = $pdo->prepare(
            "INSERT INTO unit_barang (id_barang, nomor_unit, barcode, status)
             VALUES (:id_barang, :nomor_unit, :barcode, 'tersedia')"
        );
        for ($i = $currentStock; $i < $targetStock; $i++) {
            $sequence++;
            $insert->execute([
                'id_barang' => $itemId,
                'nomor_unit' => $sequence,
                'barcode' => $itemCode . '-' . $sequence,
            ]);
        }
    } elseif ($targetStock < $currentStock) {
        $removeCount = $currentStock - $targetStock;
        $removeQuery = $pdo->prepare(
            "SELECT id_unit FROM unit_barang
             WHERE id_barang = :id AND status = 'tersedia'
             ORDER BY nomor_unit DESC LIMIT " . $removeCount
        );
        $removeQuery->execute(['id' => $itemId]);
        $removeIds = $removeQuery->fetchAll(PDO::FETCH_COLUMN);
        if (count($removeIds) !== $removeCount) {
            throw new RuntimeException('Stok unit tersedia tidak konsisten dengan data barcode.');
        }
        $deactivate = $pdo->prepare(
            "UPDATE unit_barang SET status = 'nonaktif' WHERE id_unit = :id AND status = 'tersedia'"
        );
        foreach ($removeIds as $unitId) {
            $deactivate->execute(['id' => $unitId]);
        }
    }

    $updateStock = $pdo->prepare('UPDATE barang SET stok = :stok WHERE id_barang = :id');
    $updateStock->execute(['stok' => $targetStock, 'id' => $itemId]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'save') {
            $id = filter_var($_POST['id_barang'] ?? '', FILTER_VALIDATE_INT);
            $categoryId = filter_var($_POST['id_kategori'] ?? '', FILTER_VALIDATE_INT);
            $name = trim((string) ($_POST['nama_barang'] ?? ''));
            $itemCode = trim((string) ($_POST['kode_barang'] ?? ''));
            $condition = (string) ($_POST['kondisi'] ?? '');
            $stock = filter_var($_POST['stok'] ?? '', FILTER_VALIDATE_INT);
            $description = trim((string) ($_POST['keterangan'] ?? ''));
            $validConditions = ['baik', 'rusak ringan', 'rusak berat'];

            if ($name === '' || $itemCode === '' || strlen($itemCode) > 20 || !$categoryId || $stock === false || $stock < 0
                || !in_array($condition, $validConditions, true)
                || ($id !== false && $id !== null && $id < 1)) {
                throw new InvalidArgumentException('Periksa nama, kategori, stok, dan kondisi barang.');
            }

            $pdo->beginTransaction();
            if ($id) {
                $stmt = $pdo->prepare(
                    'UPDATE barang SET id_kategori=:id_kategori, kode_barang=:kode_barang,
                     nama_barang=:nama_barang, kondisi=:kondisi, keterangan=:keterangan
                     WHERE id_barang=:id_barang'
                );
                $stmt->execute([
                    'id_kategori' => $categoryId, 'kode_barang' => $itemCode,
                    'nama_barang' => $name, 'kondisi' => $condition,
                    'keterangan' => $description, 'id_barang' => $id,
                ]);
                sync_unit_stock($pdo, $id, $itemCode, $stock);
                $pdo->commit();
                set_flash('success', 'Data barang berhasil diperbarui.');
                catat_log($pdo, 'UBAH BARANG', $name . ' (' . $itemCode . '), stok ' . $stock . ', kondisi ' . $condition);
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO barang (id_kategori, kode_barang, barcode, nama_barang, stok, kondisi, keterangan)
                     VALUES (:id_kategori, :kode_barang, :barcode, :nama_barang, 0, :kondisi, :keterangan)'
                );
                $stmt->execute([
                    'id_kategori' => $categoryId, 'kode_barang' => $itemCode,
                    'barcode' => null, 'nama_barang' => $name,
                    'kondisi' => $condition, 'keterangan' => $description,
                ]);
                sync_unit_stock($pdo, (int) $pdo->lastInsertId(), $itemCode, $stock);
                $pdo->commit();
                set_flash('success', 'Barang berhasil ditambahkan.');
                catat_log($pdo, 'TAMBAH BARANG', $name . ' (' . $itemCode . '), stok ' . $stock . ', kondisi ' . $condition);
            }
        } elseif ($action === 'delete') {
            $id = filter_var($_POST['id_barang'] ?? '', FILTER_VALIDATE_INT);
            if (!$id || $id < 1) {
                throw new InvalidArgumentException('Barang yang dipilih tidak valid.');
            }
            $unitCount = $pdo->prepare('SELECT COUNT(*) FROM unit_barang WHERE id_barang = :id');
            $unitCount->execute(['id' => $id]);
            if ((int) $unitCount->fetchColumn() > 0) {
                throw new InvalidArgumentException('Barang yang sudah memiliki barcode unit tidak dapat dihapus. Atur stok tersedia menjadi 0 agar barcode tetap tercatat.');
            }
            $oldStmt = $pdo->prepare('SELECT nama_barang, kode_barang FROM barang WHERE id_barang = :id');
            $oldStmt->execute(['id' => $id]);
            $old = $oldStmt->fetch();
            $stmt = $pdo->prepare('DELETE FROM barang WHERE id_barang = :id');
            $stmt->execute(['id' => $id]);
            set_flash('success', 'Barang berhasil dihapus.');
            catat_log($pdo, 'HAPUS BARANG', $old ? $old['nama_barang'] . ' (' . $old['kode_barang'] . ')' : 'ID barang ' . $id);
        } else {
            throw new InvalidArgumentException('Aksi tidak dikenali.');
        }
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('warning', $exception->getMessage());
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('danger', 'Gagal menyimpan. Periksa kode/barcode dan pastikan barang tidak terikat transaksi.');
    } catch (RuntimeException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('danger', $exception->getMessage());
    }
    redirect('admin.php');
}

$editItem = null;
$editId = filter_var($_GET['edit'] ?? '', FILTER_VALIDATE_INT);
if ($editId) {
    $editStmt = $pdo->prepare('SELECT * FROM barang WHERE id_barang = :id');
    $editStmt->execute(['id' => $editId]);
    $editItem = $editStmt->fetch();
    if (!$editItem) {
        set_flash('warning', 'Barang yang akan diedit tidak ditemukan.');
        redirect('admin.php');
    }
}
$totalBarang = (int) $pdo->query('SELECT COUNT(*) FROM barang')->fetchColumn();
$totalUser = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$totalAktif = (int) $pdo->query(
    "SELECT COUNT(*) FROM peminjaman p
     WHERE p.status IN ('menunggu','disetujui')
       AND NOT EXISTS (SELECT 1 FROM pengembalian pg WHERE pg.id_peminjaman=p.id_peminjaman)"
)->fetchColumn();
$categories = $pdo->query('SELECT id_kategori, nama_kategori FROM kategori ORDER BY nama_kategori')->fetchAll();
$items = $pdo->query(
    "SELECT b.id_barang, b.kode_barang, b.nama_barang, b.stok, b.kondisi, b.keterangan,
            k.nama_kategori,
            (SELECT COUNT(*) FROM unit_barang ub WHERE ub.id_barang=b.id_barang AND ub.status <> 'nonaktif') AS total_unit
     FROM barang b JOIN kategori k ON k.id_kategori=b.id_kategori ORDER BY b.nama_barang"
)->fetchAll();
$logs = ambil_log($pdo, 'semua', 0, 30);
$stat = statistik_log($pdo);
$maxHarian = max(array_merge([1], array_column($stat['harian'], 'jumlah')));
$maxAksi = max(array_merge([1], array_map('intval', array_column($stat['aksi'], 'jumlah'))));

page_header('Ringkasan Admin');
?>
<style>
    .admin-hero{background:linear-gradient(120deg,#172554,#1d4ed8);border:0;color:#fff}
    .metric-card{border:0;border-radius:1rem;box-shadow:0 10px 28px rgba(15,23,42,.07);transition:transform .2s,box-shadow .2s}
    .metric-card:hover{transform:translateY(-3px);box-shadow:0 16px 34px rgba(15,23,42,.12)}
    .section-card{border:0;border-radius:1rem;box-shadow:0 8px 26px rgba(15,23,42,.06)}
    .table thead th{background:#f8fafc;color:#64748b;font-size:.75rem;text-transform:uppercase;letter-spacing:.04em;white-space:nowrap}
</style>
<div class="card admin-hero rounded-4 mb-4"><div class="card-body p-4 p-lg-5">
    <div class="text-white-50 small text-uppercase fw-semibold">Panel administrasi</div>
    <h2 class="h3 mt-2 mb-1">Kelola inventaris laboratorium</h2>
    <p class="mb-0 text-white-50">Pantau stok, barcode, dan aktivitas sistem dari satu tempat.</p>
</div></div>
<div class="row g-3 mb-4">
    <?php foreach ([
        ['Total Barang', $totalBarang, 'unit inventaris'],
        ['Total Pengguna', $totalUser, 'akun terdaftar'],
        ['Peminjaman Aktif', $totalAktif, 'menunggu / disetujui'],
    ] as $metric): ?>
        <div class="col-md-4"><div class="card metric-card h-100"><div class="card-body p-4">
            <div class="text-secondary small"><?= h($metric[0]) ?></div>
            <div class="display-6 fw-bold text-primary my-2"><?= h($metric[1]) ?></div>
            <div class="small text-muted"><?= h($metric[2]) ?></div>
        </div></div></div>
    <?php endforeach; ?>
</div>
<section class="card section-card mb-4" id="form-barang">
    <div class="card-header bg-white border-0 px-4 pt-4 fw-semibold">
        <?= $editItem ? 'Perbarui barang' : 'Tambah barang baru' ?>
    </div>
    <div class="card-body px-4 pb-4">
        <?php if (!$categories): ?>
            <div class="alert alert-warning mb-0">Belum ada kategori pada tabel kategori.</div>
        <?php else: ?>
        <form method="post" class="row g-3">
            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id_barang" value="<?= h($editItem['id_barang'] ?? '') ?>">
            <div class="col-md-4"><label class="form-label">Nama barang</label>
                <input class="form-control" name="nama_barang" maxlength="100" required value="<?= h($editItem['nama_barang'] ?? '') ?>"></div>
            <div class="col-md-4"><label class="form-label">Kategori</label>
                <select class="form-select" name="id_kategori" required>
                    <option value="">Pilih kategori</option>
                    <?php foreach ($categories as $category): ?>
                        <option value="<?= h($category['id_kategori']) ?>" <?= (int) ($editItem['id_kategori'] ?? 0) === (int) $category['id_kategori'] ? 'selected' : '' ?>>
                            <?= h($category['nama_kategori']) ?>
                        </option>
                    <?php endforeach; ?>
                </select></div>
            <div class="col-md-4"><label class="form-label">Kode barang</label>
                <input class="form-control" name="kode_barang" maxlength="20" required value="<?= h($editItem['kode_barang'] ?? '') ?>">
                <div class="form-text">Barcode unit dibuat otomatis, misalnya BRG-001-1.</div></div>
            <div class="col-md-4"><label class="form-label">Stok</label>
                <input class="form-control" type="number" min="0" name="stok" required value="<?= h($editItem['stok'] ?? '0') ?>">
                <div class="form-text">Jumlah unit tersedia. Setiap unit mendapat barcode unik otomatis.</div></div>
            <div class="col-md-4"><label class="form-label">Kondisi</label>
                <select class="form-select" name="kondisi" required>
                    <?php foreach (['baik', 'rusak ringan', 'rusak berat'] as $condition): ?>
                        <option value="<?= h($condition) ?>" <?= ($editItem['kondisi'] ?? 'baik') === $condition ? 'selected' : '' ?>>
                            <?= h(ucwords($condition)) ?>
                        </option>
                    <?php endforeach; ?>
                </select></div>
            <div class="col-12"><label class="form-label">Keterangan</label>
                <input class="form-control" name="keterangan" maxlength="255" value="<?= h($editItem['keterangan'] ?? '') ?>"></div>
            <div class="col-12 d-flex gap-2">
                <button class="btn btn-primary px-4"><?= $editItem ? 'Simpan perubahan' : 'Tambah barang' ?></button>
                <?php if ($editItem): ?><a href="admin.php#form-barang" class="btn btn-light">Batal</a><?php endif; ?>
            </div>
        </form>
        <?php endif; ?>
    </div>
</section>
<section class="card section-card mb-4">
    <div class="card-header bg-white border-0 px-4 pt-4 d-flex flex-wrap justify-content-between gap-2 align-items-center">
        <h2 class="h6 mb-0 fw-semibold">Inventaris barang</h2>
        <div class="d-flex gap-2"><a class="btn btn-sm btn-outline-dark" href="cetak_barcode.php">Cetak semua barcode</a><a class="btn btn-sm btn-outline-dark" href="laporan.php">Laporan</a><a class="btn btn-sm btn-outline-dark" href="backup.php">Backup &amp; Restore</a><input id="itemSearch" class="form-control form-control-sm" style="max-width:280px" placeholder="Cari nama, kategori, barcode..."></div>
    </div>
    <div class="table-responsive"><table class="table align-middle table-hover mb-0" id="itemsTable">
        <thead><tr><th>Barang</th><th>Kategori</th><th>Kode barang</th><th>Stok tersedia</th><th>Total barcode unit</th><th>Kondisi</th><th class="text-end">Aksi</th></tr></thead>
        <tbody>
        <?php foreach ($items as $item): ?>
            <?php $conditionClass = $item['kondisi'] === 'baik' ? 'success' : ($item['kondisi'] === 'rusak ringan' ? 'warning' : 'danger'); ?>
            <tr>
                <td><div class="fw-semibold"><?= h($item['nama_barang']) ?></div><small class="text-muted"><?= h($item['keterangan']) ?></small></td>
                <td><?= h($item['nama_kategori']) ?></td>
                <td><?= h($item['kode_barang']) ?></td>
                <td><span class="badge rounded-pill text-bg-light"><?= h($item['stok']) ?> unit</span></td>
                <td><?= h($item['total_unit']) ?> unit</td>
                <td><span class="badge text-bg-<?= h($conditionClass) ?>"><?= h(ucwords($item['kondisi'])) ?></span></td>
                <td class="text-end text-nowrap">
                    <a class="btn btn-sm btn-outline-dark" href="cetak_barcode.php?id=<?= h($item['id_barang']) ?>">Barcode</a>
                    <a class="btn btn-sm btn-outline-primary" href="admin.php?edit=<?= h($item['id_barang']) ?>#form-barang">Edit</a>
                    <form method="post" class="d-inline" onsubmit="return confirm('Hapus barang ini?')">
                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id_barang" value="<?= h($item['id_barang']) ?>">
                        <button class="btn btn-sm btn-outline-danger">Hapus</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$items): ?><tr><td colspan="7" class="text-center text-muted py-4">Belum ada barang.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</section>
<style>
    .vchart{display:flex;gap:.6rem;align-items:stretch;height:220px}
    .vcol{flex:1;display:flex;flex-direction:column;align-items:center;min-width:0}
    .vval{font-size:.8rem;font-weight:700;color:#1e3a8a;height:1.2rem}
    .vbar-wrap{flex:1;width:100%;display:flex;align-items:flex-end;border-bottom:2px solid #e2e8f0}
    .vbar{width:100%;min-height:0;border-radius:.6rem .6rem 0 0;background:linear-gradient(180deg,#60a5fa,#1d4ed8);
          transform-origin:bottom;animation:growY .7s ease-out both;box-shadow:0 6px 14px rgba(37,99,235,.25)}
    .vcol:hover .vbar{filter:brightness(1.12)}
    .vlab{font-size:.75rem;color:#475569;text-align:center;line-height:1.1;margin-top:.35rem}
    .vlab small{display:block;color:#94a3b8;font-size:.65rem}
    .hrow{display:flex;align-items:center;gap:.6rem;margin-bottom:.65rem}
    .hlab{width:38%;font-size:.78rem;color:#334155;text-align:right;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .htrack{flex:1;background:#f1f5f9;border-radius:1rem;height:1.15rem;overflow:hidden}
    .hbar{height:100%;border-radius:1rem;background-image:linear-gradient(90deg,rgba(255,255,255,.28),rgba(255,255,255,0));
          transform-origin:left;animation:growX .7s ease-out both}
    .hval{width:2rem;font-size:.8rem;font-weight:700;color:#334155}
    @keyframes growY{from{transform:scaleY(0)}to{transform:scaleY(1)}}
    @keyframes growX{from{transform:scaleX(0)}to{transform:scaleX(1)}}
</style>
<div class="row g-3 mb-4">
    <div class="col-lg-6"><section class="card section-card h-100">
        <div class="card-header bg-white border-0 px-4 pt-4 d-flex justify-content-between align-items-start">
            <div><h2 class="h6 fw-semibold mb-1">Aktivitas 7 hari terakhir</h2><p class="small text-muted mb-0">Jumlah aktivitas per hari.</p></div>
            <div class="text-end"><div class="h4 fw-bold text-primary mb-0"><?= h($stat['hari_ini']) ?></div><div class="small text-muted">hari ini</div></div>
        </div>
        <div class="card-body px-4 pb-4">
            <div class="vchart">
            <?php foreach ($stat['harian'] as $d): ?>
                <div class="vcol" title="<?= h($d['tanggal']) ?>: <?= h($d['jumlah']) ?> aktivitas">
                    <div class="vval"><?= h($d['jumlah']) ?></div>
                    <div class="vbar-wrap"><div class="vbar" style="height:<?= $d['jumlah'] > 0 ? max(4, round($d['jumlah'] / $maxHarian * 100)) : 0 ?>%"></div></div>
                    <div class="vlab"><?= h($d['label']) ?><small><?= h($d['tanggal']) ?></small></div>
                </div>
            <?php endforeach; ?>
            </div>
        </div>
    </section></div>
    <div class="col-lg-6"><section class="card section-card h-100">
        <div class="card-header bg-white border-0 px-4 pt-4 d-flex justify-content-between align-items-start">
            <div><h2 class="h6 fw-semibold mb-1">Jenis aktivitas</h2><p class="small text-muted mb-0">Berdasarkan seluruh log.</p></div>
            <div class="text-end"><div class="h4 fw-bold text-primary mb-0"><?= h($stat['total']) ?></div><div class="small text-muted">total log</div></div>
        </div>
        <div class="card-body px-4 pb-4">
            <?php foreach ($stat['aksi'] as $a): ?>
                <div class="hrow">
                    <div class="hlab" title="<?= h($a['aktivitas']) ?>"><?= h(label_log((string) $a['aktivitas'])) ?></div>
                    <div class="htrack"><div class="hbar" style="width:<?= max(4, round((int) $a['jumlah'] / $maxAksi * 100)) ?>%;background-color:var(--bs-<?= h(kelas_log((string) $a['aktivitas'])) ?>)"></div></div>
                    <div class="hval"><?= h($a['jumlah']) ?></div>
                </div>
            <?php endforeach; ?>
            <?php if (!$stat['aksi']): ?><div class="text-muted text-center py-4">Belum ada data aktivitas.</div><?php endif; ?>
        </div>
    </section></div>
</div>
<section class="card section-card">
    <div class="card-header bg-white border-0 px-4 pt-4"><h2 class="h6 fw-semibold mb-1">Log aktivitas</h2>
        <p class="small text-muted mb-0">30 aktivitas terbaru dari semua pengguna.</p></div>
    <?php tampil_log($logs, true); ?>
</section>
<script>
document.getElementById('itemSearch').addEventListener('input', function () {
    const query = this.value.toLocaleLowerCase();
    document.querySelectorAll('#itemsTable tbody tr').forEach(row => {
        row.hidden = !row.textContent.toLocaleLowerCase().includes(query);
    });
});
</script>
<?php page_footer(); ?>