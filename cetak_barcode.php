<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_role('admin');

$singleId = isset($_GET['id']) ? (int) $_GET['id'] : 0;

$sql = "SELECT ub.id_barang, b.kode_barang, ub.barcode, ub.status,
               b.nama_barang, k.nama_kategori
        FROM unit_barang ub
        JOIN barang b ON b.id_barang = ub.id_barang
        JOIN kategori k ON k.id_kategori = b.id_kategori
        WHERE ub.status <> 'nonaktif'";
if ($singleId > 0) {
    $stmt = $pdo->prepare($sql . ' AND ub.id_barang = :id');
    $stmt->execute(['id' => $singleId]);
} else {
    $stmt = $pdo->query($sql . ' ORDER BY b.nama_barang, ub.nomor_unit');
}
$items = $stmt->fetchAll();

page_header($singleId > 0 ? 'Barcode Barang' : 'Cetak Barcode Barang');
?>
<style>
    .label-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:1rem}
    .label-card{background:#fff;border:1px dashed #94a3b8;border-radius:.5rem;padding:.75rem;text-align:center;break-inside:avoid}
    .label-card .nm{font-weight:600;font-size:.9rem;line-height:1.2}
    .label-card .kt{font-size:.7rem;color:#64748b}
    .label-card svg{max-width:100%;height:auto}
    @media print{
        body{background:#fff!important}
        nav,.no-print,h1{display:none!important}
        main{padding:0!important;max-width:100%!important}
        .label-grid{grid-template-columns:repeat(3,1fr);gap:.4cm}
        .label-card{border:1px solid #000;border-radius:0}
    }
</style>
<div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-3 no-print">
    <div class="d-flex gap-2">
        <a class="btn btn-outline-secondary btn-sm" href="admin.php">&larr; Kembali</a>
        <?php if ($singleId > 0): ?><a class="btn btn-outline-primary btn-sm" href="cetak_barcode.php">Lihat semua</a><?php endif; ?>
    </div>
    <div class="d-flex gap-2">
        <input id="labelSearch" class="form-control form-control-sm" style="width:220px" placeholder="Cari barang / barcode...">
        <button class="btn btn-primary btn-sm" type="button" onclick="window.print()">Cetak</button>
    </div>
</div>
<div class="label-grid" id="labelGrid">
<?php foreach ($items as $item): ?>
    <div class="label-card">
        <div class="nm"><?= h($item['nama_barang']) ?></div>
        <div class="kt"><?= h($item['nama_kategori']) ?> · <?= h($item['status']) ?></div>
        <svg class="barcode" data-value="<?= h($item['barcode']) ?>"></svg>
    </div>
<?php endforeach; ?>
<?php if (!$items): ?><div class="text-muted">Barang tidak ditemukan.</div><?php endif; ?>
</div>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jsbarcode/3.11.6/JsBarcode.all.min.js"></script>
<script>
document.querySelectorAll('svg.barcode').forEach(svg => {
    try {
        JsBarcode(svg, svg.dataset.value, {format: 'CODE128', width: 2, height: 60, fontSize: 14, margin: 4});
    } catch (e) {
        const fallback = document.createElement('div');
        fallback.className = 'text-danger small';
        fallback.textContent = 'Barcode tidak dapat dibuat: ' + svg.dataset.value;
        svg.replaceWith(fallback);
    }
});
document.getElementById('labelSearch').addEventListener('input', function () {
    const q = this.value.toLocaleLowerCase();
    document.querySelectorAll('.label-card').forEach(c => {
        c.hidden = !(c.textContent + ' ' + (c.querySelector('svg')?.dataset.value || '')).toLocaleLowerCase().includes(q);
    });
});
</script>
<?php page_footer(); ?>
