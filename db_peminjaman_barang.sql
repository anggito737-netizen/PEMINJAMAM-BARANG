-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Waktu pembuatan: 07 Des 2026 pada 07.29
-- Versi server: 10.4.32-MariaDB
-- Versi PHP: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `db_peminjaman_barang`
-- Setelah mengimpor dump ini, jalankan migrasi_barcode_unit.sql satu kali
-- untuk membuat barcode unik untuk setiap unit fisik.
--

DELIMITER $$
--
-- Prosedur
--
CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_ajukan_peminjaman` (IN `p_id_user` INT, IN `p_id_barang` INT, IN `p_jumlah` INT, IN `p_tgl_pinjam` DATE, IN `p_tgl_kembali` DATE)   BEGIN
    IF fn_pinjam_aktif(p_id_user) >= 3 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Pengajuan ditolak: peminjam sudah memiliki 3 peminjaman aktif';
    END IF;

    INSERT INTO peminjaman (id_user, id_barang, jumlah, tgl_pinjam, tgl_kembali_rencana)
    VALUES (p_id_user, p_id_barang, p_jumlah, p_tgl_pinjam, p_tgl_kembali);

    SELECT LAST_INSERT_ID() AS id_peminjaman_baru;
END$$

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_proses_pengembalian` (IN `p_id_peminjaman` INT, IN `p_id_petugas` INT, IN `p_tgl_kembali` DATE, IN `p_kondisi` VARCHAR(20))   proc: BEGIN
    DECLARE v_status   VARCHAR(20);
    DECLARE v_rencana  DATE;
    DECLARE v_jumlah   INT;
    DECLARE v_hari     INT;
    DECLARE v_denda    DECIMAL(10,2);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        SELECT 'GAGAL: terjadi kesalahan, transaksi dibatalkan' AS pesan;
    END;

    START TRANSACTION;

    SELECT status, tgl_kembali_rencana, jumlah
      INTO v_status, v_rencana, v_jumlah
    FROM peminjaman
    WHERE id_peminjaman = p_id_peminjaman
    FOR UPDATE;

    IF v_status IS NULL OR v_status <> 'disetujui' THEN
        ROLLBACK;
        SELECT 'GAGAL: peminjaman tidak ditemukan atau status bukan disetujui' AS pesan;
        LEAVE proc;
    END IF;

    SET v_hari  = GREATEST(DATEDIFF(p_tgl_kembali, v_rencana), 0);
    SET v_denda = fn_hitung_denda(v_rencana, p_tgl_kembali, v_jumlah);

    INSERT INTO pengembalian
        (id_peminjaman, id_petugas, tgl_kembali, kondisi_kembali, hari_terlambat, denda)
    VALUES
        (p_id_peminjaman, p_id_petugas, p_tgl_kembali, p_kondisi, v_hari, v_denda);

    COMMIT;

    SELECT v_hari AS hari_terlambat, v_denda AS denda;
END$$

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_setujui_peminjaman` (IN `p_id_peminjaman` INT, IN `p_id_petugas` INT)   proc: BEGIN
    DECLARE v_status    VARCHAR(20);
    DECLARE v_id_barang INT;
    DECLARE v_jumlah    INT;
    DECLARE v_stok      INT;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        SELECT 'GAGAL: terjadi kesalahan, transaksi dibatalkan' AS pesan;
    END;

    START TRANSACTION;

    SELECT status, id_barang, jumlah
      INTO v_status, v_id_barang, v_jumlah
    FROM peminjaman
    WHERE id_peminjaman = p_id_peminjaman
    FOR UPDATE;

    IF v_status IS NULL OR v_status <> 'menunggu' THEN
        ROLLBACK;
        SELECT 'GAGAL: peminjaman tidak ditemukan atau status bukan menunggu' AS pesan;
        LEAVE proc;
    END IF;

    SELECT stok INTO v_stok
    FROM barang
    WHERE id_barang = v_id_barang
    FOR UPDATE;

    IF v_stok < v_jumlah THEN
        ROLLBACK;
        SELECT 'GAGAL: stok tidak mencukupi' AS pesan;
        LEAVE proc;
    END IF;

    UPDATE barang SET stok = stok - v_jumlah WHERE id_barang = v_id_barang;

    UPDATE peminjaman
    SET status = 'disetujui', id_petugas = p_id_petugas
    WHERE id_peminjaman = p_id_peminjaman;

    COMMIT;
    SELECT 'BERHASIL: peminjaman disetujui' AS pesan;
END$$

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_tolak_peminjaman` (IN `p_id_peminjaman` INT, IN `p_id_petugas` INT, IN `p_catatan` VARCHAR(255))   BEGIN
    DECLARE v_baris INT;

    UPDATE peminjaman
    SET status = 'ditolak', id_petugas = p_id_petugas, catatan = p_catatan
    WHERE id_peminjaman = p_id_peminjaman
      AND status = 'menunggu';

    SET v_baris = ROW_COUNT();

    IF v_baris = 0 THEN
        SELECT 'GAGAL: peminjaman tidak ditemukan atau status bukan menunggu' AS pesan;
    ELSE
        SELECT 'BERHASIL: peminjaman ditolak' AS pesan;
    END IF;
END$$

--
-- Fungsi
--
CREATE DEFINER=`root`@`localhost` FUNCTION `fn_hitung_denda` (`p_rencana` DATE, `p_kembali` DATE, `p_jumlah` INT) RETURNS DECIMAL(10,2) DETERMINISTIC BEGIN
    DECLARE v_hari INT;
    SET v_hari = DATEDIFF(p_kembali, p_rencana);
    IF v_hari > 0 THEN
        RETURN v_hari * p_jumlah * 2000;
    END IF;
    RETURN 0;
END$$

CREATE DEFINER=`root`@`localhost` FUNCTION `fn_pinjam_aktif` (`p_id_user` INT) RETURNS INT(11) READS SQL DATA BEGIN
    DECLARE v_total INT;
    SELECT COUNT(*) INTO v_total
    FROM peminjaman
    WHERE id_user = p_id_user
      AND status IN ('menunggu','disetujui');
    RETURN v_total;
END$$

DELIMITER ;

-- --------------------------------------------------------

--
-- Struktur dari tabel `barang`
--

CREATE TABLE `barang` (
  `id_barang` int(11) NOT NULL,
  `id_kategori` int(11) NOT NULL,
  `kode_barang` varchar(20) NOT NULL,
  `barcode` varchar(30) DEFAULT NULL,
  `nama_barang` varchar(100) NOT NULL,
  `stok` int(11) NOT NULL DEFAULT 0,
  `kondisi` enum('baik','rusak ringan','rusak berat') NOT NULL DEFAULT 'baik',
  `keterangan` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data untuk tabel `barang`
--

INSERT INTO `barang` (`id_barang`, `id_kategori`, `kode_barang`, `barcode`, `nama_barang`, `stok`, `kondisi`, `keterangan`) VALUES
(1, 1, 'BRG-001', 'BRG-001', 'Laptop Praktik', 10, 'baik', NULL),
(2, 1, 'BRG-002', 'BRG-002', 'Mouse USB', 15, 'baik', NULL),
(3, 2, 'BRG-003', 'BRG-003', 'Router MikroTik', 5, 'baik', NULL),
(4, 2, 'BRG-004', 'BRG-004', 'Switch 8 Port', 6, 'baik', NULL),
(5, 2, 'BRG-005', 'BRG-005', 'Crimping Tool', 8, 'baik', NULL),
(6, 3, 'BRG-006', 'BRG-006', 'Multimeter Digital', 6, 'baik', NULL),
(7, 3, 'BRG-007', 'BRG-007', 'Solder Set', 5, 'rusak ringan', NULL),
(8, 4, 'BRG-008', 'BRG-008', 'Proyektor', 3, 'baik', NULL);

--
-- Trigger `barang`
--
DELIMITER $$
CREATE TRIGGER `trg_alat_bu_cek_stok` BEFORE UPDATE ON `barang` FOR EACH ROW BEGIN
    IF NEW.stok < 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Stok alat tidak boleh negatif';
    END IF;
END
$$
DELIMITER ;
DELIMITER $$
CREATE TRIGGER `trg_barang_bi_barcode` BEFORE INSERT ON `barang` FOR EACH ROW BEGIN IF NEW.barcode IS NULL OR TRIM(NEW.barcode) = '' THEN SET NEW.barcode = NEW.kode_barang; END IF; END
$$
DELIMITER ;
UPDATE `barang`
SET `barcode` = `kode_barang`
WHERE `barcode` IS NULL OR TRIM(`barcode`) = '';
DELIMITER $$
CREATE TRIGGER `trg_barang_bu_barcode` BEFORE UPDATE ON `barang` FOR EACH ROW
BEGIN
    IF NEW.barcode IS NULL OR TRIM(NEW.barcode) = '' THEN
        SET NEW.barcode = NEW.kode_barang;
    END IF;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Struktur dari tabel `kategori`
--

CREATE TABLE `kategori` (
  `id_kategori` int(11) NOT NULL,
  `nama_kategori` varchar(50) NOT NULL,
  `deskripsi` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data untuk tabel `kategori`
--

INSERT INTO `kategori` (`id_kategori`, `nama_kategori`, `deskripsi`) VALUES
(1, 'Komputer', NULL),
(2, 'Jaringan', NULL),
(3, 'Elektronika', NULL),
(4, 'Presentasi', NULL);

-- --------------------------------------------------------

--
-- Struktur dari tabel `log_aktivitas`
--

CREATE TABLE `log_aktivitas` (
  `id_log` int(11) NOT NULL,
  `id_user` int(11) DEFAULT NULL,
  `aktivitas` varchar(100) NOT NULL,
  `keterangan` text DEFAULT NULL,
  `waktu` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data untuk tabel `log_aktivitas`
--

INSERT INTO `log_aktivitas` (`id_log`, `id_user`, `aktivitas`, `keterangan`, `waktu`) VALUES
(1, 3, 'PENGAJUAN PEMINJAMAN', 'ID peminjaman 1, id barang 1, jumlah 1', '2026-12-07 05:53:59'),
(2, 3, 'PENGAJUAN PEMINJAMAN', 'ID peminjaman 2, id barang 2, jumlah 1', '2026-12-07 05:54:09'),
(3, 3, 'PENGAJUAN PEMINJAMAN', 'ID peminjaman 3, id barang 4, jumlah 1', '2026-12-07 05:54:19'),
(4, 4, 'PENGAJUAN PEMINJAMAN', 'ID peminjaman 4, id barang 6, jumlah 1', '2026-12-07 06:01:39');

-- --------------------------------------------------------

--
-- Struktur dari tabel `peminjaman`
--

CREATE TABLE `peminjaman` (
  `id_peminjaman` int(11) NOT NULL,
  `id_user` int(11) NOT NULL,
  `id_barang` int(11) NOT NULL,
  `id_petugas` int(11) DEFAULT NULL,
  `jumlah` int(11) NOT NULL DEFAULT 1,
  `tgl_pengajuan` datetime NOT NULL DEFAULT current_timestamp(),
  `tgl_pinjam` date NOT NULL,
  `tgl_kembali_rencana` date NOT NULL,
  `status` enum('menunggu','disetujui','ditolak','dikembalikan') NOT NULL DEFAULT 'menunggu',
  `catatan` varchar(255) DEFAULT NULL
) ;

--
-- Dumping data untuk tabel `peminjaman`
--

INSERT INTO `peminjaman` (`id_peminjaman`, `id_user`, `id_barang`, `id_petugas`, `jumlah`, `tgl_pengajuan`, `tgl_pinjam`, `tgl_kembali_rencana`, `status`, `catatan`) VALUES
(1, 3, 1, NULL, 1, '2026-12-07 12:53:59', '2026-12-07', '2026-12-10', 'menunggu', NULL),
(2, 3, 2, NULL, 1, '2026-12-07 12:54:09', '2026-12-07', '2026-12-10', 'menunggu', NULL),
(3, 3, 4, NULL, 1, '2026-12-07 12:54:19', '2026-12-07', '2026-12-10', 'menunggu', NULL),
(4, 4, 6, 2, 1, '2026-12-07 13:01:39', '2026-11-27', '2026-12-02', 'disetujui', NULL);

--
-- Trigger `peminjaman`
--
DELIMITER $$
CREATE TRIGGER `trg_peminjaman_ai_log` AFTER INSERT ON `peminjaman` FOR EACH ROW BEGIN
    INSERT INTO log_aktivitas (id_user, aktivitas, keterangan)
    VALUES (NEW.id_user,
            'PENGAJUAN PEMINJAMAN',
            CONCAT('ID peminjaman ', NEW.id_peminjaman,
                   ', id barang ', NEW.id_barang,
                   ', jumlah ', NEW.jumlah));
END
$$
DELIMITER ;
DELIMITER $$
CREATE TRIGGER `trg_peminjaman_au_log` AFTER UPDATE ON `peminjaman` FOR EACH ROW BEGIN
    IF OLD.status <> NEW.status THEN
        INSERT INTO log_aktivitas (id_user, aktivitas, keterangan)
        VALUES (COALESCE(NEW.id_petugas, NEW.id_user),
                CONCAT('STATUS ', UPPER(NEW.status)),
                CONCAT('Peminjaman ID ', NEW.id_peminjaman,
                       ' berubah status dari ', OLD.status,
                       ' menjadi ', NEW.status));
    END IF;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Struktur dari tabel `pengembalian`
--

CREATE TABLE `pengembalian` (
  `id_pengembalian` int(11) NOT NULL,
  `id_peminjaman` int(11) NOT NULL,
  `id_petugas` int(11) NOT NULL,
  `tgl_kembali` date NOT NULL,
  `kondisi_kembali` enum('baik','rusak ringan','rusak berat') NOT NULL DEFAULT 'baik',
  `hari_terlambat` int(11) NOT NULL DEFAULT 0,
  `denda` decimal(10,2) NOT NULL DEFAULT 0.00,
  `catatan` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Trigger `pengembalian`
--
DELIMITER $$
CREATE TRIGGER `trg_pengembalian_ai` AFTER INSERT ON `pengembalian` FOR EACH ROW BEGIN
    DECLARE v_id_barang INT;
    DECLARE v_jumlah INT;

    SELECT id_barang, jumlah INTO v_id_barang, v_jumlah
    FROM peminjaman
    WHERE id_peminjaman = NEW.id_peminjaman;

    UPDATE barang SET stok = stok + v_jumlah WHERE id_barang = v_id_barang;

    UPDATE peminjaman SET status = 'dikembalikan'
    WHERE id_peminjaman = NEW.id_peminjaman;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Struktur dari tabel `users`
--

CREATE TABLE `users` (
  `id_user` int(11) NOT NULL,
  `nama_lengkap` varchar(100) NOT NULL,
  `username` varchar(50) NOT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('admin','petugas','peminjam') NOT NULL DEFAULT 'peminjam',
  `no_telp` varchar(15) DEFAULT NULL,
  `status` enum('aktif','nonaktif') NOT NULL DEFAULT 'aktif',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data untuk tabel `users`
--

INSERT INTO `users` (`id_user`, `nama_lengkap`, `username`, `password`, `role`, `no_telp`, `status`, `created_at`) VALUES
(1, 'Administrator', 'admin', '240be518fabd2724ddb6f04eeb1da5967448d7e831c08c8fa822809f74c720a9', 'admin', '081200000001', 'aktif', '2026-12-07 05:52:22'),
(2, 'Budi Petugas', 'petugas1', '2dad904f71aa0dcf6ea1addaa084a5865ffe448e4d3f900668e1cc7e7b6153d7', 'petugas', '081200000002', 'aktif', '2026-12-07 05:52:22'),
(3, 'Siti Aminah', 'siswa1', 'ca82d8a67832679fdc39c9156f087e31236b833ee7371eb3d6e081aeb90016c9', 'peminjam', '081200000003', 'aktif', '2026-12-07 05:52:22'),
(4, 'Andi Pratama', 'siswa2', 'ca82d8a67832679fdc39c9156f087e31236b833ee7371eb3d6e081aeb90016c9', 'peminjam', '081200000004', 'aktif', '2026-12-07 05:52:22');

-- --------------------------------------------------------

--
-- Stand-in struktur untuk tampilan `v_inventaris_alat`
-- (Lihat di bawah untuk tampilan aktual)
--
CREATE TABLE `v_inventaris_alat` (
`id_barang` int(11)
,`kode_barang` varchar(20)
,`barcode` varchar(30)
,`nama_barang` varchar(100)
,`nama_kategori` varchar(50)
,`kondisi` enum('baik','rusak ringan','rusak berat')
,`stok_tersedia` int(11)
,`sedang_dipinjam` bigint(21)
,`total_aset` bigint(22)
);

-- --------------------------------------------------------

--
-- Stand-in struktur untuk tampilan `v_inventaris_barang`
-- (Lihat di bawah untuk tampilan aktual)
--
CREATE TABLE `v_inventaris_barang` (
`id_barang` int(11)
,`kode_barang` varchar(20)
,`barcode` varchar(30)
,`nama_barang` varchar(100)
,`nama_kategori` varchar(50)
,`kondisi` enum('baik','rusak ringan','rusak berat')
,`stok_tersedia` int(11)
,`sedang_dipinjam` bigint(21)
,`total_aset` bigint(22)
);

-- --------------------------------------------------------

--
-- Struktur untuk view `v_inventaris_alat`
--
DROP TABLE IF EXISTS `v_inventaris_alat`;

CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `v_inventaris_alat`  AS SELECT `v_inventaris_barang`.`id_barang` AS `id_barang`, `v_inventaris_barang`.`kode_barang` AS `kode_barang`, `v_inventaris_barang`.`barcode` AS `barcode`, `v_inventaris_barang`.`nama_barang` AS `nama_barang`, `v_inventaris_barang`.`nama_kategori` AS `nama_kategori`, `v_inventaris_barang`.`kondisi` AS `kondisi`, `v_inventaris_barang`.`stok_tersedia` AS `stok_tersedia`, `v_inventaris_barang`.`sedang_dipinjam` AS `sedang_dipinjam`, `v_inventaris_barang`.`total_aset` AS `total_aset` FROM `v_inventaris_barang` ;

-- --------------------------------------------------------

--
-- Struktur untuk view `v_inventaris_barang`
--
DROP TABLE IF EXISTS `v_inventaris_barang`;

CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `v_inventaris_barang`  AS SELECT `b`.`id_barang` AS `id_barang`, `b`.`kode_barang` AS `kode_barang`, `b`.`barcode` AS `barcode`, `b`.`nama_barang` AS `nama_barang`, `k`.`nama_kategori` AS `nama_kategori`, `b`.`kondisi` AS `kondisi`, `b`.`stok` AS `stok_tersedia`, coalesce(`d`.`dipinjam`,0) AS `sedang_dipinjam`, `b`.`stok`+ coalesce(`d`.`dipinjam`,0) AS `total_aset` FROM ((`barang` `b` join `kategori` `k` on(`k`.`id_kategori` = `b`.`id_kategori`)) left join (select `peminjaman`.`id_barang` AS `id_barang`,cast(sum(`peminjaman`.`jumlah`) as signed) AS `dipinjam` from `peminjaman` where `peminjaman`.`status` = 'disetujui' group by `peminjaman`.`id_barang`) `d` on(`d`.`id_barang` = `b`.`id_barang`)) ;

--
-- Indexes for dumped tables
--

--
-- Indeks untuk tabel `barang`
--
ALTER TABLE `barang`
  ADD PRIMARY KEY (`id_barang`),
  ADD UNIQUE KEY `uq_barang_kode` (`kode_barang`),
  ADD UNIQUE KEY `uq_barang_barcode` (`barcode`),
  ADD KEY `fk_barang_kategori` (`id_kategori`),
  ADD KEY `idx_barang_nama` (`nama_barang`);

--
-- Indeks untuk tabel `kategori`
--
ALTER TABLE `kategori`
  ADD PRIMARY KEY (`id_kategori`),
  ADD UNIQUE KEY `uq_kategori_nama` (`nama_kategori`);

--
-- Indeks untuk tabel `log_aktivitas`
--
ALTER TABLE `log_aktivitas`
  ADD PRIMARY KEY (`id_log`),
  ADD KEY `fk_log_user` (`id_user`),
  ADD KEY `idx_log_waktu` (`waktu`);

--
-- Indeks untuk tabel `peminjaman`
--
ALTER TABLE `peminjaman`
  ADD PRIMARY KEY (`id_peminjaman`),
  ADD KEY `fk_peminjaman_user` (`id_user`),
  ADD KEY `fk_peminjaman_barang` (`id_barang`),
  ADD KEY `fk_peminjaman_petugas` (`id_petugas`),
  ADD KEY `idx_peminjaman_status` (`status`);

--
-- Indeks untuk tabel `pengembalian`
--
ALTER TABLE `pengembalian`
  ADD PRIMARY KEY (`id_pengembalian`),
  ADD UNIQUE KEY `uq_pengembalian_peminjaman` (`id_peminjaman`),
  ADD KEY `fk_pengembalian_petugas` (`id_petugas`);

--
-- Indeks untuk tabel `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id_user`),
  ADD UNIQUE KEY `uq_users_username` (`username`);

--
-- AUTO_INCREMENT untuk tabel yang dibuang
--

--
-- AUTO_INCREMENT untuk tabel `barang`
--
ALTER TABLE `barang`
  MODIFY `id_barang` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- AUTO_INCREMENT untuk tabel `kategori`
--
ALTER TABLE `kategori`
  MODIFY `id_kategori` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT untuk tabel `log_aktivitas`
--
ALTER TABLE `log_aktivitas`
  MODIFY `id_log` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT untuk tabel `peminjaman`
--
ALTER TABLE `peminjaman`
  MODIFY `id_peminjaman` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT untuk tabel `pengembalian`
--
ALTER TABLE `pengembalian`
  MODIFY `id_pengembalian` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT untuk tabel `users`
--
ALTER TABLE `users`
  MODIFY `id_user` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- Ketidakleluasaan untuk tabel pelimpahan (Dumped Tables)
--

--
-- Ketidakleluasaan untuk tabel `barang`
--
ALTER TABLE `barang`
  ADD CONSTRAINT `fk_barang_kategori` FOREIGN KEY (`id_kategori`) REFERENCES `kategori` (`id_kategori`) ON UPDATE CASCADE;

--
-- Ketidakleluasaan untuk tabel `log_aktivitas`
--
ALTER TABLE `log_aktivitas`
  ADD CONSTRAINT `fk_log_user` FOREIGN KEY (`id_user`) REFERENCES `users` (`id_user`) ON DELETE SET NULL ON UPDATE CASCADE;

--
-- Ketidakleluasaan untuk tabel `peminjaman`
--
ALTER TABLE `peminjaman`
  ADD CONSTRAINT `fk_peminjaman_barang` FOREIGN KEY (`id_barang`) REFERENCES `barang` (`id_barang`) ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_peminjaman_petugas` FOREIGN KEY (`id_petugas`) REFERENCES `users` (`id_user`) ON DELETE SET NULL ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_peminjaman_user` FOREIGN KEY (`id_user`) REFERENCES `users` (`id_user`) ON UPDATE CASCADE;

--
-- Ketidakleluasaan untuk tabel `pengembalian`
--
ALTER TABLE `pengembalian`
  ADD CONSTRAINT `fk_pengembalian_peminjaman` FOREIGN KEY (`id_peminjaman`) REFERENCES `peminjaman` (`id_peminjaman`) ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_pengembalian_petugas` FOREIGN KEY (`id_petugas`) REFERENCES `users` (`id_user`) ON UPDATE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
