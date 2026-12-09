<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_role('peminjam');
$userId = (int) $_SESSION['id_user'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $borrowDate = (string) ($_POST['tgl_pinjam'] ?? '');
    $dueDate = (string) ($_POST['tgl_kembali'] ?? '');
    $borrow = DateTime::createFromFormat('Y-m-d', $borrowDate);
    $due = DateTime::createFromFormat('Y-m-d', $dueDate);

    $rawUnits = $_POST['id_unit'] ?? [];
    $unitIds = [];
    $cartValid = is_array($rawUnits) && count($rawUnits) > 0;
    if ($cartValid) {
        foreach ($rawUnits as $rawUnitId) {
            $unitId = filter_var($rawUnitId, FILTER_VALIDATE_INT);
            if (!$unitId || $unitId < 1 || isset($unitIds[$unitId])) {
                $cartValid = false;
                break;
            }
            $unitIds[$unitId] = true;
        }
    }

    if (!$cartValid || !$unitIds
        || !$borrow || $borrow->format('Y-m-d') !== $borrowDate
        || !$due || $due->format('Y-m-d') !== $dueDate || $due < $borrow) {
        set_flash('warning', 'Pilih unit barcode yang unik dan isi tanggal dengan benar.');
        redirect('peminjam.php');
    }

    try {
        $pdo->beginTransaction();
        $lockUser = $pdo->prepare('SELECT id_user FROM users WHERE id_user = :id FOR UPDATE');
        $lockUser->execute(['id' => $userId]);
        if (!$lockUser->fetchColumn()) {
            throw new InvalidArgumentException('Akun peminjam tidak ditemukan.');
        }
        $getUnit = $pdo->prepare(
            "SELECT id_barang, barcode FROM unit_barang
             WHERE id_unit = :id AND status = 'tersedia' FOR UPDATE"
        );
        $currentItems = $pdo->prepare(
            "SELECT DISTINCT id_barang FROM peminjaman
             WHERE id_user = :id_user AND status IN ('menunggu', 'disetujui')"
        );
        $currentItems->execute(['id_user' => $userId]);
        $activeItemIds = array_fill_keys(array_map('intval', $currentItems->fetchAll(PDO::FETCH_COLUMN)), true);
        $selectedUnits = [];
        $selectedItemIds = [];
        foreach (array_keys($unitIds) as $unitId) {
            $getUnit->execute(['id' => $unitId]);
            $unit = $getUnit->fetch();
            if (!$unit) {
                throw new InvalidArgumentException('Salah satu barcode sudah tidak tersedia. Muat ulang daftar unit.');
            }
            $selectedUnits[] = ['id_unit' => $unitId, 'id_barang' => (int) $unit['id_barang']];
            $selectedItemIds[(int) $unit['id_barang']] = true;
        }
        $combinedItems = $activeItemIds + $selectedItemIds;
        if (count($combinedItems) > 3) {
            throw new InvalidArgumentException('Maksimal 3 jenis barang dapat dipinjam secara bersamaan.');
        }

        $reserveUnit = $pdo->prepare(
            "UPDATE unit_barang SET status = 'menunggu'
             WHERE id_unit = :id_unit AND status = 'tersedia'"
        );
        $decreaseStock = $pdo->prepare(
            'UPDATE barang SET stok = stok - 1 WHERE id_barang = :id_barang AND stok > 0'
        );
        $insertLoan = $pdo->prepare(
            "INSERT INTO peminjaman
             (id_user, id_barang, id_unit, jumlah, tgl_pinjam, tgl_kembali_rencana)
             VALUES (:id_user, :id_barang, :id_unit, 1, :tgl_pinjam, :tgl_kembali)"
        );
        foreach ($selectedUnits as $unit) {
            $reserveUnit->execute(['id_unit' => $unit['id_unit']]);
            $decreaseStock->execute(['id_barang' => $unit['id_barang']]);
            if ($reserveUnit->rowCount() !== 1 || $decreaseStock->rowCount() !== 1) {
                throw new InvalidArgumentException('Unit barang berubah saat diajukan. Muat ulang daftar unit.');
            }
            $insertLoan->execute([
                'id_user' => $userId,
                'id_barang' => $unit['id_barang'],
                'id_unit' => $unit['id_unit'],
                'tgl_pinjam' => $borrowDate,
                'tgl_kembali' => $dueDate,
            ]);
        }
        $pdo->commit();
        set_flash('success', 'Pengajuan ' . count($selectedUnits) . ' unit barang berhasil dikirim.');
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('warning', $exception->getMessage());
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('danger', 'Pengajuan gagal. Periksa unit/barcode, stok tersedia, dan kuota maksimal 3 jenis barang.');
    }
    redirect('peminjam.php');
}

$quotaQuery = $pdo->prepare('SELECT fn_pinjam_aktif(:id_user)');
$quotaQuery->execute(['id_user' => $userId]);
$activeLoans = (int) $quotaQuery->fetchColumn();
$remaining = max(0, 3 - $activeLoans);
$items = $pdo->query(
    "SELECT b.id_barang, b.kode_barang, b.nama_barang, b.stok, b.kondisi, b.keterangan,
            k.nama_kategori,
            (SELECT COUNT(*) FROM unit_barang ub WHERE ub.id_barang=b.id_barang AND ub.status='tersedia') AS unit_tersedia
     FROM barang b JOIN kategori k ON k.id_kategori=b.id_kategori
     ORDER BY b.nama_barang"
)->fetchAll();
$availableUnits = $pdo->query(
    "SELECT ub.id_unit, ub.id_barang, ub.barcode, b.nama_barang, b.kode_barang
     FROM unit_barang ub JOIN barang b ON b.id_barang = ub.id_barang
     WHERE ub.status = 'tersedia' ORDER BY b.nama_barang, ub.nomor_unit"
)->fetchAll();
$historyQuery = $pdo->prepare(
    "SELECT p.id_peminjaman, b.nama_barang, p.jumlah, p.tgl_pinjam, p.tgl_kembali_rencana,
            ub.barcode,
            CASE WHEN pg.id_pengembalian IS NOT NULL THEN 'dikembalikan' ELSE p.status END AS status,
            COALESCE(pg.denda, 0) AS denda, pg.hari_terlambat
     FROM peminjaman p JOIN barang b ON b.id_barang=p.id_barang
     LEFT JOIN unit_barang ub ON ub.id_unit = p.id_unit
     LEFT JOIN pengembalian pg ON pg.id_peminjaman=p.id_peminjaman
     WHERE p.id_user=:id_user ORDER BY p.id_peminjaman DESC"
);
$historyQuery->execute(['id_user' => $userId]);
$history = $historyQuery->fetchAll();
$statusStyles = [
    'menunggu' => 'warning',
    'disetujui' => 'primary',
    'ditolak' => 'danger',
    'dikembalikan' => 'success',
];

$myLogs = ambil_log($pdo, 'peminjam', $userId, 15);

page_header('Ruang Peminjam');
?>
<style>
    .borrow-hero{background:linear-gradient(120deg,#172554,#2563eb);border:0;color:#fff}
    .panel{border:0;border-radius:1rem;box-shadow:0 8px 26px rgba(15,23,42,.06)}
    .quota-track{height:.65rem;background:rgba(255,255,255,.25);border-radius:1rem;overflow:hidden}
    .quota-track span{height:100%;display:block;background:#fff;border-radius:inherit;transition:width .25s}
    .table thead th{background:#f8fafc;color:#64748b;font-size:.75rem;text-transform:uppercase;white-space:nowrap}
</style>
<div class="row g-3 mb-4">
    <div class="col-lg-8"><div class="card borrow-hero rounded-4 h-100"><div class="card-body p-4 p-lg-5">
        <div class="small text-white-50 text-uppercase fw-semibold">Selamat datang</div>
        <h2 class="h3 mt-2"><?= h($_SESSION['nama_lengkap'] ?? '') ?></h2>
        <p class="text-white-50 mb-4">Temukan alat laboratorium dan ajukan peminjaman dengan mudah.</p>
        <div class="d-flex justify-content-between small mb-2">
            <span>Kuota peminjaman aktif</span><strong><?= h($activeLoans) ?> / 3</strong>
        </div>
        <div class="quota-track"><span style="width:<?= min(100, ($activeLoans / 3) * 100) ?>%"></span></div>
        <div class="small text-white-50 mt-2">Sisa kuota: <?= h($remaining) ?> transaksi aktif</div>
    </div></div></div>
    <div class="col-lg-4"><div class="card panel h-100"><div class="card-body p-4 d-flex flex-column justify-content-center">
        <div class="text-muted small">Barang tersedia</div>
        <div class="display-5 fw-bold text-primary"><?= h(count(array_filter($items, static function ($item) { return (int) $item['stok'] > 0; }))) ?></div>
        <div class="text-muted">jenis inventaris dapat dipinjam</div>
        <a class="btn btn-primary mt-3" href="#form-peminjaman">Ajukan peminjaman</a>
    </div></div></div>
</div>
<section class="card panel mb-4" id="form-peminjaman">
    <div class="card-header bg-white border-0 px-4 pt-4">
        <h2 class="h6 fw-semibold mb-1">Buat pengajuan</h2>
        <p class="small text-muted mb-0">Pilih satu atau beberapa barang dari katalog, atau pindai barcode dengan kamera.</p>
    </div>
    <div class="card-body p-4">
        <form method="post" class="row g-3" id="borrowForm">
            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
            <div class="col-12">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <label class="form-label mb-0">Unit yang dipinjam <span class="text-muted small">(maksimal 3 jenis barang aktif)</span></label>
                    <div class="d-flex gap-2">
                        <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="modal" data-bs-target="#scanModal">Scan barcode</button>
                        <button class="btn btn-sm btn-outline-dark" type="button" id="addRow">+ Tambah barang</button>
                    </div>
                </div>
                <div id="itemRows" class="d-grid gap-2"></div>
                <div id="scanFeedback" class="form-text">Pilih unit berdasarkan barcode, atau pindai barcode unik setiap unit.</div>
            </div>
            <div class="col-sm-6 col-lg-3"><label for="tgl_pinjam" class="form-label">Tanggal pinjam</label>
                <input id="tgl_pinjam" name="tgl_pinjam" type="date" class="form-control" value="<?= h(date('Y-m-d')) ?>" required></div>
            <div class="col-sm-6 col-lg-3"><label for="tgl_kembali" class="form-label">Rencana kembali</label>
                <input id="tgl_kembali" name="tgl_kembali" type="date" class="form-control" min="<?= h(date('Y-m-d')) ?>" required></div>
            <div class="col-12 d-flex flex-wrap gap-2 align-items-center">
                <button class="btn btn-primary px-4" <?= !$availableUnits ? 'disabled' : '' ?>>Kirim pengajuan</button>
                <?php if (!$availableUnits): ?><span class="small text-danger">Tidak ada barcode unit yang tersedia untuk diajukan.</span><?php endif; ?>
            </div>
        </form>
        <template id="rowTpl">
            <div class="row g-2 item-row align-items-center">
                <div class="col-11 col-md-11">
                    <select name="id_unit[]" class="form-select" required>
                        <option value="">Pilih barcode unit tersedia</option>
                        <?php foreach ($availableUnits as $unit): ?>
                            <option value="<?= h($unit['id_unit']) ?>" data-barcode="<?= h($unit['barcode']) ?>" data-item-id="<?= h($unit['id_barang']) ?>">
                                <?= h($unit['nama_barang']) ?> — <?= h($unit['barcode']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-1 text-end"><button class="btn btn-sm btn-outline-danger remove-row" type="button" aria-label="Hapus barang">&times;</button></div>
            </div>
        </template>
    </div>
</section>
<section class="card panel mb-4">
    <div class="card-header bg-white border-0 px-4 pt-4 d-flex flex-wrap justify-content-between gap-2 align-items-center">
        <div><h2 class="h6 fw-semibold mb-1">Katalog laboratorium</h2><p class="small text-muted mb-0">Stok dan kondisi inventaris saat ini.</p></div>
        <input id="catalogSearch" class="form-control form-control-sm" style="max-width:260px" placeholder="Cari barang atau barcode...">
    </div>
    <div class="table-responsive"><table class="table align-middle table-hover mb-0" id="catalogTable">
        <thead><tr><th>Nama barang</th><th>Kategori</th><th>Kode barang</th><th>Stok tersedia / barcode unit</th><th>Kondisi</th></tr></thead>
        <tbody>
        <?php foreach ($items as $item): ?>
            <?php $conditionClass = $item['kondisi'] === 'baik' ? 'success' : ($item['kondisi'] === 'rusak ringan' ? 'warning' : 'danger'); ?>
            <tr>
                <td><div class="fw-semibold"><?= h($item['nama_barang']) ?></div><small class="text-muted"><?= h($item['keterangan']) ?></small></td>
                <td><?= h($item['nama_kategori']) ?></td>
                <td><?= h($item['kode_barang']) ?></td>
                <td><span class="badge rounded-pill text-bg-light"><?= h($item['stok']) ?> tersedia</span>
                    <div class="small text-muted"><?= h($item['unit_tersedia']) ?> barcode tersedia</div></td>
                <td><span class="badge text-bg-<?= h($conditionClass) ?>"><?= h(ucwords($item['kondisi'])) ?></span></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$items): ?><tr><td colspan="5" class="text-center text-muted py-4">Katalog belum memiliki barang.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</section>
<section class="card panel">
    <div class="card-header bg-white border-0 px-4 pt-4 d-flex justify-content-between align-items-center">
        <span class="fw-semibold">Riwayat peminjaman</span>
        <a class="btn btn-sm btn-outline-primary" href="nota.php" target="_blank">Cetak nota (yang sedang dipinjam)</a>
    </div>
    <div class="table-responsive"><table class="table align-middle table-hover mb-0">
        <thead><tr><th>Barang</th><th>Barcode unit</th><th>Tanggal pinjam</th><th>Rencana kembali</th><th>Status</th><th>Terlambat</th><th>Denda</th><th>Nota</th></tr></thead>
        <tbody>
        <?php foreach ($history as $row): ?>
            <tr>
                <td class="fw-semibold"><?= h($row['nama_barang']) ?></td><td><code><?= h($row['barcode'] ?: '-') ?></code></td>
                <td><?= h($row['tgl_pinjam']) ?></td><td><?= h($row['tgl_kembali_rencana']) ?></td>
                <td><span class="badge text-bg-<?= h($statusStyles[$row['status']] ?? 'secondary') ?>"><?= h(ucfirst($row['status'])) ?></span></td>
                <td><?= h($row['hari_terlambat'] ?? 0) ?> hari</td>
                <td>Rp <?= h(number_format((float) $row['denda'], 0, ',', '.')) ?></td>
                <td>
                    <?php if (in_array($row['status'], ['disetujui', 'dikembalikan'], true)): ?>
                        <a class="btn btn-sm btn-outline-dark" href="nota.php?ids=<?= h($row['id_peminjaman']) ?>&amp;jenis=<?= $row['status'] === 'dikembalikan' ? 'kembali' : 'keluar' ?>" target="_blank">
                            <?= $row['status'] === 'dikembalikan' ? 'Nota kembali' : 'Nota keluar' ?>
                        </a>
                    <?php else: ?>-<?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$history): ?><tr><td colspan="8" class="text-center text-muted py-4">Belum ada riwayat peminjaman.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</section>
<section class="card panel mb-4">
    <div class="card-header bg-white border-0 px-4 pt-4"><h2 class="h6 fw-semibold mb-1">Log aktivitas saya</h2>
        <p class="small text-muted mb-0">15 aktivitas terakhir: pengajuan, persetujuan, dan pengembalian.</p></div>
    <?php tampil_log($myLogs, false); ?>
</section>
<div class="modal fade" id="scanModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content border-0 shadow">
        <div class="modal-header"><div><h2 class="modal-title fs-5">Pindai barcode barang</h2>
            <div class="small text-muted">Arahkan kamera ke barcode inventaris.</div></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button></div>
        <div class="modal-body">
            <div id="borrowReader"></div>
            <div id="borrowScanMessage" class="small text-muted mt-3">Tekan tombol mulai untuk meminta akses kamera.</div>
        </div>
        <div class="modal-footer"><button class="btn btn-primary" type="button" id="startBorrowScanner">Mulai kamera</button></div>
    </div></div>
</div>
<script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script>
document.getElementById('catalogSearch').addEventListener('input', function () {
    const query = this.value.toLocaleLowerCase();
    document.querySelectorAll('#catalogTable tbody tr').forEach(row => {
        row.hidden = !row.textContent.toLocaleLowerCase().includes(query);
    });
});
const itemRows = document.getElementById('itemRows');
const rowTpl = document.getElementById('rowTpl');
const maxRows = <?= count($availableUnits) ?>;
function rowSelects() { return Array.from(itemRows.querySelectorAll('select')); }
function refreshRows() {
    const chosen = rowSelects().map(sel => sel.value).filter(Boolean);
    rowSelects().forEach(sel => {
        Array.from(sel.options).forEach(opt => {
            opt.disabled = opt.value !== '' && opt.value !== sel.value && chosen.includes(opt.value);
        });
    });
    const rows = itemRows.querySelectorAll('.item-row');
    rows.forEach(row => {
        row.querySelector('.remove-row').hidden = rows.length === 1;
    });
    document.getElementById('addRow').disabled = rows.length >= maxRows;
}
function addRow() {
    if (itemRows.children.length >= maxRows) return null;
    const row = rowTpl.content.firstElementChild.cloneNode(true);
    itemRows.appendChild(row);
    refreshRows();
    return row;
}
itemRows.addEventListener('change', refreshRows);
itemRows.addEventListener('click', event => {
    const button = event.target.closest('.remove-row');
    if (button) { button.closest('.item-row').remove(); refreshRows(); }
});
document.getElementById('addRow').addEventListener('click', addRow);
function addItemByBarcode(code) {
    const probe = rowSelects()[0];
    if (!probe) return {ok: false, message: 'Tidak ada unit tersedia untuk dipilih.'};
    const match = Array.from(probe.options).find(option =>
        option.value && option.dataset.barcode.toLowerCase() === code.toLowerCase()
    );
    if (!match) return {ok: false, message: 'Barcode tidak ditemukan atau barang tidak tersedia. Coba pindai ulang.'};
    const name = match.textContent.trim();
    if (rowSelects().some(sel => sel.value === match.value)) return {ok: false, message: name + ' sudah ada di daftar.'};
    let target = rowSelects().find(sel => !sel.value);
    if (!target) {
        const row = addRow();
        if (!row) return {ok: false, message: 'Batas ' + maxRows + ' barang sudah tercapai.'};
        target = row.querySelector('select');
    }
    target.value = match.value;
    refreshRows();
    return {ok: true, message: 'Unit ditambahkan: ' + name};
}
if (maxRows > 0) addRow();
const scanModal = document.getElementById('scanModal');
const scanMessage = document.getElementById('borrowScanMessage');
let borrowScanner = null;
let borrowScannerRunning = false;
document.getElementById('startBorrowScanner').addEventListener('click', async () => {
    if (!window.Html5Qrcode) {
        scanMessage.textContent = 'Library scanner gagal dimuat. Pilih barang dari daftar.';
        return;
    }
    try {
        if (!borrowScanner) borrowScanner = new Html5Qrcode('borrowReader', {
    formatsToSupport: [Html5QrcodeSupportedFormats.CODE_128],
    experimentalFeatures: {useBarCodeDetectorIfSupported: true},
    verbose: false
});
        if (!borrowScannerRunning) {
            await borrowScanner.start({facingMode: 'environment'}, {fps: 15, qrbox: {width: 320, height: 120},
                videoConstraints: {facingMode: 'environment', width: {ideal: 1280}, height: {ideal: 720}}},
                async decoded => {
                    const result = addItemByBarcode(decoded.trim());
                    scanMessage.textContent = result.message;
                    scanMessage.className = 'small mt-3 ' + (result.ok ? 'text-success' : 'text-danger');
                    if (!result.ok) return;
                    if (borrowScannerRunning) {
                        await borrowScanner.stop();
                        borrowScannerRunning = false;
                    }
                    bootstrap.Modal.getOrCreateInstance(scanModal).hide();
                }, () => {});
            borrowScannerRunning = true;
            scanMessage.textContent = 'Kamera aktif. Arahkan ke barcode barang.';
        }
    } catch (error) {
        scanMessage.textContent = 'Kamera tidak dapat dibuka. Izinkan akses kamera atau pilih barang secara manual.';
        scanMessage.className = 'small text-danger mt-3';
    }
});
scanModal.addEventListener('hidden.bs.modal', async () => {
    if (borrowScanner && borrowScannerRunning) {
        await borrowScanner.stop();
        borrowScannerRunning = false;
    }
    if (borrowScanner) {
        await borrowScanner.clear();
        borrowScanner = null;
    }
});
</script>
<?php page_footer(); ?>