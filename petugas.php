<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_role('petugas');

function execute_procedure(PDO $pdo, string $sql, array $params): array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $result = [];
    do {
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (!$result) {
                $result = $row;
            }
        }
    } while ($stmt->nextRowset());
    $stmt->closeCursor();
    return $result;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $notaUrl = '';

    if ($action === 'estimate_fine') {
        header('Content-Type: application/json; charset=utf-8');
        $id = filter_var($_POST['id_peminjaman'] ?? '', FILTER_VALIDATE_INT);
        $returnDate = (string) ($_POST['tgl_kembali'] ?? '');
        $date = DateTime::createFromFormat('Y-m-d', $returnDate);
        if (!$id || !$date || $date->format('Y-m-d') !== $returnDate) {
            http_response_code(422);
            echo json_encode(['error' => 'Tanggal atau transaksi tidak valid.']);
            exit;
        }
        $loan = $pdo->prepare(
            "SELECT tgl_kembali_rencana, jumlah FROM peminjaman
             WHERE id_peminjaman = :id AND status = 'disetujui'"
        );
        $loan->execute(['id' => $id]);
        $loanData = $loan->fetch();
        if (!$loanData) {
            http_response_code(404);
            echo json_encode(['error' => 'Peminjaman aktif tidak ditemukan.']);
            exit;
        }
        $fine = $pdo->prepare('SELECT fn_hitung_denda(:rencana, :kembali, :jumlah)');
        $fine->execute([
            'rencana' => $loanData['tgl_kembali_rencana'],
            'kembali' => $returnDate,
            'jumlah' => $loanData['jumlah'],
        ]);
        echo json_encode(['denda' => (float) $fine->fetchColumn()]);
        exit;
    }

    $id = filter_var($_POST['id_peminjaman'] ?? '', FILTER_VALIDATE_INT);
    if (!$id || $id < 1) {
        set_flash('warning', 'Data peminjaman tidak valid.');
        redirect('petugas.php');
    }

    try {
        if ($action === 'approve') {
            $scannedBarcode = trim((string) ($_POST['barcode_scan'] ?? ''));
            if ($scannedBarcode === '') {
                throw new InvalidArgumentException('Pindai barcode unit sebelum menyetujui peminjaman.');
            }
            $result = execute_procedure(
                $pdo,
                'CALL sp_setujui_peminjaman(:id_peminjaman, :id_petugas, :barcode)',
                ['id_peminjaman' => $id, 'id_petugas' => $_SESSION['id_user'], 'barcode' => $scannedBarcode]
            );
            $message = (string) ($result['pesan'] ?? '');
            if (str_starts_with($message, 'GAGAL:')) {
                set_flash('danger', $message);
            } else {
                $notaUrl = 'nota.php?ids=' . $id . '&jenis=keluar';
            }
        } elseif ($action === 'reject') {
            $reason = trim((string) ($_POST['catatan'] ?? ''));
            if ($reason === '' || strlen($reason) > 255) {
                throw new InvalidArgumentException('Alasan wajib diisi dan maksimal 255 karakter.');
            }
            $result = execute_procedure(
                $pdo,
                'CALL sp_tolak_peminjaman(:id_peminjaman, :id_petugas, :catatan)',
                ['id_peminjaman' => $id, 'id_petugas' => $_SESSION['id_user'], 'catatan' => $reason]
            );
            $message = (string) ($result['pesan'] ?? '');
            set_flash(str_starts_with($message, 'GAGAL:') ? 'danger' : 'success', $message ?: 'Permintaan diproses.');
        } elseif ($action === 'return') {
            $returnDate = (string) ($_POST['tgl_kembali'] ?? '');
            $condition = (string) ($_POST['kondisi'] ?? '');
            $scannedBarcode = trim((string) ($_POST['barcode_scan'] ?? ''));
            $date = DateTime::createFromFormat('Y-m-d', $returnDate);
            if (!$date || $date->format('Y-m-d') !== $returnDate
                || !in_array($condition, ['baik', 'rusak ringan', 'rusak berat'], true)) {
                throw new InvalidArgumentException('Tanggal atau kondisi barang tidak valid.');
            }

            $check = $pdo->prepare(
                "SELECT ub.id_unit, ub.barcode
                 FROM peminjaman p JOIN unit_barang ub ON ub.id_unit=p.id_unit
                 WHERE p.id_peminjaman=:id AND p.status='disetujui'"
            );
            $check->execute(['id' => $id]);
            $loanData = $check->fetch();
            if (!$loanData) {
                throw new InvalidArgumentException('Peminjaman aktif tidak ditemukan.');
            }
            $expectedBarcode = trim((string) $loanData['barcode']);
            if ($expectedBarcode === '') {
                throw new RuntimeException('Barang belum memiliki kode barang.');
            }
            if ($scannedBarcode === '' || strcasecmp($expectedBarcode, $scannedBarcode) !== 0) {
                throw new InvalidArgumentException('Kode barang yang dimasukkan tidak cocok dengan barang pada transaksi.');
            }

            $result = execute_procedure(
                $pdo,
                'CALL sp_proses_pengembalian(:id_peminjaman, :id_petugas, :tgl_kembali, :kondisi, :barcode)',
                [
                    'id_peminjaman' => $id, 'id_petugas' => $_SESSION['id_user'],
                    'tgl_kembali' => $returnDate, 'kondisi' => $condition, 'barcode' => $scannedBarcode,
                ]
            );
            if (isset($result['pesan']) && str_starts_with((string) $result['pesan'], 'GAGAL:')) {
                set_flash('danger', (string) $result['pesan']);
            } elseif (isset($result['denda'])) {
                $statusCheck = $pdo->prepare('SELECT status FROM peminjaman WHERE id_peminjaman = :id');
                $statusCheck->execute(['id' => $id]);
                if ($statusCheck->fetchColumn() !== 'dikembalikan') {
                    throw new RuntimeException('Pengembalian tercatat tetapi status unit belum diperbarui.');
                }
                $notaUrl = 'nota.php?ids=' . $id . '&jenis=kembali';
            } else {
                throw new RuntimeException('Prosedur tidak mengembalikan ringkasan hasil pengembalian.');
            }
        } else {
            throw new InvalidArgumentException('Aksi tidak dikenali.');
        }
    } catch (InvalidArgumentException $exception) {
        set_flash('warning', $exception->getMessage());
    } catch (PDOException $exception) {
        set_flash('danger', 'Transaksi gagal diproses. Periksa stok, status transaksi, dan koneksi database.');
    } catch (RuntimeException $exception) {
        set_flash('danger', $exception->getMessage());
    }
    redirect($notaUrl !== '' ? $notaUrl : 'petugas.php');
}

$pending = $pdo->query(
    "SELECT p.id_peminjaman, p.jumlah, p.tgl_pinjam, p.tgl_kembali_rencana, u.nama_lengkap,
            b.nama_barang, ub.barcode
     FROM peminjaman p JOIN users u ON u.id_user=p.id_user
     JOIN barang b ON b.id_barang=p.id_barang
     LEFT JOIN unit_barang ub ON ub.id_unit=p.id_unit
     WHERE p.status='menunggu' ORDER BY p.tgl_pengajuan DESC"
)->fetchAll();
$onLoan = $pdo->query(
    "SELECT p.id_peminjaman, p.id_user, p.jumlah, p.tgl_pinjam, p.tgl_kembali_rencana, u.nama_lengkap,
            b.nama_barang, ub.barcode
     FROM peminjaman p JOIN users u ON u.id_user=p.id_user
     JOIN barang b ON b.id_barang=p.id_barang
     JOIN unit_barang ub ON ub.id_unit=p.id_unit
     WHERE p.status='disetujui'
       AND NOT EXISTS (SELECT 1 FROM pengembalian pg WHERE pg.id_peminjaman=p.id_peminjaman)
     ORDER BY p.tgl_kembali_rencana, p.id_peminjaman"
)->fetchAll();

$recentReturns = $pdo->query(
    "SELECT p.id_peminjaman, u.nama_lengkap, b.nama_barang, p.jumlah, pg.tgl_kembali, pg.kondisi_kembali, pg.denda
     FROM pengembalian pg
     JOIN peminjaman p ON p.id_peminjaman = pg.id_peminjaman
     JOIN users u ON u.id_user = p.id_user
     JOIN barang b ON b.id_barang = p.id_barang
     ORDER BY pg.id_pengembalian DESC LIMIT 5"
)->fetchAll();
$myLogs = ambil_log($pdo, 'petugas', (int) $_SESSION['id_user'], 15);

page_header('Pusat Operasional Petugas');
?>
<style>
    .staff-hero{background:linear-gradient(120deg,#0f172a,#334155);color:#fff;border:0}
    .panel{border:0;border-radius:1rem;box-shadow:0 8px 26px rgba(15,23,42,.06)}
    .table thead th{background:#f8fafc;color:#64748b;font-size:.75rem;text-transform:uppercase;white-space:nowrap}
    .queue-count{width:2rem;height:2rem;display:inline-grid;place-items:center;border-radius:50%;background:#dbeafe;color:#1d4ed8}
</style>
<div class="card staff-hero rounded-4 mb-4"><div class="card-body p-4 d-flex flex-wrap justify-content-between align-items-center gap-3">
    <div><div class="small text-white-50 text-uppercase fw-semibold">Meja layanan</div>
        <h2 class="h4 mt-2 mb-1">Antrean & pengembalian</h2>
        <p class="mb-0 text-white-50">Verifikasi permintaan dan cocokkan kode barang sebelum menerima barang.</p></div>
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <a class="btn btn-light btn-sm fw-semibold" href="laporan.php">Laporan &amp; PDF</a><span class="badge rounded-pill text-bg-light px-3 py-2"><?= count($pending) ?> menunggu</span>
        <span class="badge rounded-pill text-bg-success px-3 py-2"><?= count($onLoan) ?> dipinjam</span></div>
</div></div>
<section class="card panel mb-4">
    <div class="card-header bg-white border-0 px-4 pt-4 d-flex align-items-center gap-2">
        <span class="queue-count"><?= count($pending) ?></span><h2 class="h6 mb-0 fw-semibold">Pengajuan menunggu</h2>
    </div>
    <div class="table-responsive"><table class="table align-middle table-hover mb-0">
        <thead><tr><th>Peminjam / Barang</th><th>Jumlah</th><th>Jadwal</th><th>Barcode</th><th class="text-end">Tindakan</th></tr></thead>
        <tbody>
        <?php foreach ($pending as $row): ?>
            <tr>
                <td><div class="fw-semibold"><?= h($row['nama_lengkap']) ?></div><small class="text-muted"><?= h($row['nama_barang']) ?></small></td>
                <td><span class="badge text-bg-light"><?= h($row['jumlah']) ?> unit</span></td>
                <td><div><?= h($row['tgl_pinjam']) ?></div><small class="text-muted">Kembali <?= h($row['tgl_kembali_rencana']) ?></small></td>
                <td><code><?= h($row['barcode'] ?: 'Belum terdaftar') ?></code></td>
                <td class="text-end text-nowrap">
                    <button class="btn btn-sm btn-success" type="button" data-bs-toggle="modal"
                            data-bs-target="#approveModal" data-loan-id="<?= h($row['id_peminjaman']) ?>"
                            data-item-name="<?= h($row['nama_barang']) ?>"
                            data-barcode="<?= h($row['barcode'] ?? '') ?>">Scan &amp; setujui</button>
                    <button class="btn btn-sm btn-outline-danger" data-bs-toggle="modal"
                            data-bs-target="#rejectModal" data-loan-id="<?= h($row['id_peminjaman']) ?>"
                            data-item-name="<?= h($row['nama_barang']) ?>">Tolak</button>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$pending): ?><tr><td colspan="5" class="text-center text-muted py-4">Tidak ada pengajuan baru.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</section>
<section class="card panel">
    <div class="card-header bg-white border-0 px-4 pt-4 fw-semibold">Barang sedang dipinjam</div>
    <div class="table-responsive"><table class="table align-middle table-hover mb-0">
        <thead><tr><th>Peminjam / Barang</th><th>Jumlah</th><th>Rencana kembali</th><th>Kode barang</th><th class="text-end">Tindakan</th></tr></thead>
        <tbody>
        <?php
        $notaIds = [];
        foreach ($onLoan as $r) {
            $notaIds[(int) $r['id_user']][] = (int) $r['id_peminjaman'];
        }
        foreach ($onLoan as $row): ?>
            <tr>
                <td><div class="fw-semibold"><?= h($row['nama_lengkap']) ?></div><small class="text-muted"><?= h($row['nama_barang']) ?></small></td>
                <td><?= h($row['jumlah']) ?> unit</td><td><?= h($row['tgl_kembali_rencana']) ?></td>
                <td><code><?= h($row['barcode'] ?: 'Belum terdaftar') ?></code></td>
                <td class="text-end"><a class="btn btn-sm btn-outline-dark me-1" target="_blank"
                    href="nota.php?ids=<?= h(implode(',', $notaIds[(int) $row['id_user']])) ?>&amp;jenis=keluar">Nota keluar</a><button class="btn btn-sm btn-primary" data-bs-toggle="modal"
                    data-bs-target="#returnModal" data-loan-id="<?= h($row['id_peminjaman']) ?>"
                    data-item-name="<?= h($row['nama_barang']) ?>" data-barcode="<?= h($row['barcode'] ?? '') ?>"
                    data-due="<?= h($row['tgl_kembali_rencana']) ?>">Terima pengembalian</button></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$onLoan): ?><tr><td colspan="5" class="text-center text-muted py-4">Tidak ada barang yang sedang dipinjam.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</section>
<section class="card panel mb-4">
    <div class="card-header bg-white border-0 px-4 pt-4"><h2 class="h6 fw-semibold mb-1">Pengembalian terakhir</h2>
        <p class="small text-muted mb-0">Cetak nota kembali sebagai bukti pengembalian.</p></div>
    <div class="table-responsive"><table class="table align-middle table-hover mb-0">
        <thead><tr><th>Peminjam / Barang</th><th>Jumlah</th><th>Tgl kembali</th><th>Kondisi</th><th>Denda</th><th class="text-end">Nota</th></tr></thead>
        <tbody>
        <?php foreach ($recentReturns as $ret): ?>
            <tr>
                <td><div class="fw-semibold"><?= h($ret['nama_lengkap']) ?></div><small class="text-muted"><?= h($ret['nama_barang']) ?></small></td>
                <td><?= h($ret['jumlah']) ?> unit</td><td><?= h($ret['tgl_kembali']) ?></td><td><?= h($ret['kondisi_kembali']) ?></td>
                <td>Rp <?= h(number_format((float) $ret['denda'], 0, ',', '.')) ?></td>
                <td class="text-end"><a class="btn btn-sm btn-outline-dark" target="_blank" href="nota.php?ids=<?= h($ret['id_peminjaman']) ?>&amp;jenis=kembali">Nota kembali</a></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$recentReturns): ?><tr><td colspan="6" class="text-center text-muted py-4">Belum ada pengembalian.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</section>
<section class="card panel mb-4">
    <div class="card-header bg-white border-0 px-4 pt-4"><h2 class="h6 fw-semibold mb-1">Log aktivitas saya</h2>
        <p class="small text-muted mb-0">15 aktivitas terakhir yang Anda lakukan.</p></div>
    <?php tampil_log($myLogs, false); ?>
</section>
<div class="modal fade" id="approveModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog"><div class="modal-content border-0 shadow">
        <form method="post" id="approveForm">
            <div class="modal-header"><h2 class="modal-title fs-5">Verifikasi barang keluar</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button></div>
            <div class="modal-body">
                <p class="text-muted mb-2">Peminjaman: <strong id="approveItemName"></strong></p>
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="approve">
                <input type="hidden" name="id_peminjaman" id="approveLoanId">
                <label class="form-label" for="approveBarcode">Pindai barcode unik unit</label>
                <input class="form-control" id="approveBarcode" name="barcode_scan" autocomplete="off" required>
                <div id="approveBarcodeHelp" class="form-text">Barcode harus cocok dengan unit yang dipilih peminjam.</div>
            </div>
            <div class="modal-footer"><button class="btn btn-success">Setujui dan keluarkan barang</button></div>
        </form>
    </div></div>
</div>
<div class="modal fade" id="rejectModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog"><div class="modal-content border-0 shadow">
        <form method="post">
            <div class="modal-header"><h2 class="modal-title fs-5">Tolak pengajuan</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button></div>
            <div class="modal-body">
                <p id="rejectItemName" class="text-muted"></p>
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="reject">
                <input type="hidden" name="id_peminjaman" id="rejectLoanId">
                <label class="form-label" for="rejectReason">Alasan penolakan</label>
                <textarea class="form-control" id="rejectReason" name="catatan" rows="3" maxlength="255" required></textarea>
            </div>
            <div class="modal-footer"><button class="btn btn-danger">Konfirmasi penolakan</button></div>
        </form>
    </div></div>
</div>
<div class="modal fade" id="returnModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog"><div class="modal-content border-0 shadow">
        <form method="post" id="returnForm">
            <div class="modal-header"><h2 class="modal-title fs-5">Verifikasi pengembalian</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button></div>
            <div class="modal-body">
                <div class="alert alert-light border"><span class="text-muted">Barang:</span> <strong id="returnItemName"></strong></div>
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="return">
                <input type="hidden" name="id_peminjaman" id="returnLoanId">
                <label class="form-label" for="expectedBarcodeDisplay">Barcode unit pada transaksi</label>
                <input class="form-control bg-light mb-3" id="expectedBarcodeDisplay" type="text" readonly
                       aria-describedby="expectedBarcodeHelp">
                <div id="expectedBarcodeHelp" class="form-text mb-3">Cocokkan dengan kode yang tertulis pada barang / nota.</div>
                <label class="form-label" for="barcodeScan">Masukkan kode barang</label>
                <input class="form-control mb-2" id="barcodeScan" name="barcode_scan" autocomplete="off" placeholder="Contoh: BRG-001">
                <div id="barcodeFeedback" class="small text-muted mb-3">Ketik kode barang agar cocok dengan barang pada transaksi.</div>
                <label class="form-label" for="returnDate">Tanggal kembali</label>
                <input class="form-control mb-3" type="date" id="returnDate" name="tgl_kembali"
                       value="<?= h(date('Y-m-d')) ?>" required>
                <div class="rounded-3 bg-light p-3 mb-3">
                    <div class="small text-muted">Estimasi denda (dari fn_hitung_denda)</div>
                    <div class="h4 mb-0" id="fineEstimate">Rp 0</div>
                    <div class="small text-muted" id="fineMessage">Nilai diperbarui saat tanggal kembali diubah.</div>
                </div>
                <label class="form-label" for="returnCondition">Kondisi barang saat kembali</label>
                <select class="form-select" id="returnCondition" name="kondisi" required>
                    <option value="baik">Baik</option><option value="rusak ringan">Rusak ringan</option>
                    <option value="rusak berat">Rusak berat</option>
                </select>
            </div>
            <div class="modal-footer"><button class="btn btn-primary" id="returnSubmit">Proses pengembalian</button></div>
        </form>
    </div></div>
</div>
<script>
const csrfToken = <?= json_encode(csrf_token()) ?>;
const approveModal = document.getElementById('approveModal');
const approveForm = document.getElementById('approveForm');
const approveBarcode = document.getElementById('approveBarcode');
let expectedApproveBarcode = '';
approveModal.addEventListener('show.bs.modal', event => {
    const button = event.relatedTarget;
    expectedApproveBarcode = (button.dataset.barcode || '').trim();
    document.getElementById('approveLoanId').value = button.dataset.loanId;
    document.getElementById('approveItemName').textContent = button.dataset.itemName;
    approveBarcode.value = '';
    document.getElementById('approveBarcodeHelp').textContent = expectedApproveBarcode
        ? 'Pindai barcode yang ditetapkan pada pengajuan: ' + expectedApproveBarcode
        : 'Pindai barcode unit tersedia untuk menetapkan unit pada pengajuan lama.';
});
approveForm.addEventListener('submit', event => {
    const scanned = approveBarcode.value.trim();
    if (!scanned || (expectedApproveBarcode && scanned.toLowerCase() !== expectedApproveBarcode.toLowerCase())) {
        event.preventDefault();
        document.getElementById('approveBarcodeHelp').textContent = expectedApproveBarcode
            ? 'Barcode tidak cocok dengan unit yang dipilih.'
            : 'Barcode wajib dipindai sebelum menyetujui.';
        approveBarcode.focus();
    }
});
const rejectModal = document.getElementById('rejectModal');
rejectModal.addEventListener('show.bs.modal', event => {
    const button = event.relatedTarget;
    document.getElementById('rejectLoanId').value = button.dataset.loanId;
    document.getElementById('rejectItemName').textContent = button.dataset.itemName;
});

const returnModal = document.getElementById('returnModal');
const returnForm = document.getElementById('returnForm');
const barcodeInput = document.getElementById('barcodeScan');
const barcodeFeedback = document.getElementById('barcodeFeedback');
let expectedBarcode = '';
let scanner = null;
let scannerRunning = false;

function checkBarcode() {
    const matched = expectedBarcode !== '' && barcodeInput.value.trim().toLowerCase() === expectedBarcode.toLowerCase();
    barcodeInput.required = true;
    barcodeFeedback.textContent = matched
        ? 'Kode barang cocok dengan transaksi.'
        : 'Kode barang belum cocok. Cocokkan dengan kode di atas.';
    barcodeFeedback.className = matched ? 'small text-success mb-2' : 'small text-danger mb-2';
    return matched;
}

returnModal.addEventListener('show.bs.modal', event => {
    const button = event.relatedTarget;
    expectedBarcode = (button.dataset.barcode || '').trim();
    document.getElementById('returnLoanId').value = button.dataset.loanId;
    document.getElementById('returnItemName').textContent = button.dataset.itemName;
    document.getElementById('expectedBarcodeDisplay').value = expectedBarcode || 'Kode barang belum tersedia';
    barcodeInput.value = '';
    const now = new Date();
    document.getElementById('returnDate').value = [
        now.getFullYear(), String(now.getMonth() + 1).padStart(2, '0'),
        String(now.getDate()).padStart(2, '0')
    ].join('-');
    checkBarcode();
    updateFine();
});
barcodeInput.addEventListener('input', checkBarcode);
returnForm.addEventListener('submit', event => {
    if (!checkBarcode()) {
        event.preventDefault();
        barcodeInput.focus();
    }
});

async function updateFine() {
    const body = new FormData();
    body.append('csrf_token', csrfToken);
    body.append('action', 'estimate_fine');
    body.append('id_peminjaman', document.getElementById('returnLoanId').value);
    body.append('tgl_kembali', document.getElementById('returnDate').value);
    const amount = document.getElementById('fineEstimate');
    const message = document.getElementById('fineMessage');
    amount.textContent = 'Menghitung...';
    try {
        const response = await fetch(window.location.href, {method: 'POST', body});
        const result = await response.json();
        if (!response.ok) throw new Error(result.error || 'Perhitungan gagal.');
        amount.textContent = new Intl.NumberFormat('id-ID', {style: 'currency', currency: 'IDR', maximumFractionDigits: 0}).format(result.denda);
        message.textContent = 'Estimasi server berdasarkan tanggal rencana dan jumlah barang.';
    } catch (error) {
        amount.textContent = 'Tidak tersedia';
        message.textContent = error.message;
    }
}
document.getElementById('returnDate').addEventListener('change', updateFine);
</script>
<?php page_footer(); ?>