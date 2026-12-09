-- Migrasi satu barcode per unit fisik untuk db_peminjaman_barang.
-- Backup database sebelum menjalankan. Jalankan migrasi ini satu kali setelah memilih database.

DROP TEMPORARY TABLE IF EXISTS tmp_peminjaman_multi;
CREATE TEMPORARY TABLE tmp_peminjaman_multi AS
    SELECT id_peminjaman, id_user, id_barang, id_petugas, jumlah,
           tgl_pengajuan, tgl_pinjam, tgl_kembali_rencana, status, catatan
    FROM peminjaman
    WHERE status IN ('menunggu','disetujui') AND jumlah > 1;

CREATE TABLE unit_barang (
    id_unit INT NOT NULL AUTO_INCREMENT,
    id_barang INT NOT NULL,
    nomor_unit INT NOT NULL,
    barcode VARCHAR(50) NOT NULL,
    status ENUM('tersedia','menunggu','dipinjam','nonaktif') NOT NULL DEFAULT 'tersedia',
    PRIMARY KEY (id_unit),
    UNIQUE KEY uq_unit_barcode (barcode),
    UNIQUE KEY uq_unit_nomor (id_barang, nomor_unit),
    KEY idx_unit_barang_status (id_barang, status),
    CONSTRAINT fk_unit_barang_barang FOREIGN KEY (id_barang)
        REFERENCES barang (id_barang) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Barcode lama pada tabel barang mewakili jenis barang, bukan unit fisik.
DROP TRIGGER IF EXISTS trg_barang_bi_barcode;
DROP TRIGGER IF EXISTS trg_barang_bu_barcode;
UPDATE barang SET barcode = NULL;

ALTER TABLE peminjaman
    ADD COLUMN id_unit INT DEFAULT NULL AFTER id_barang,
    ADD KEY idx_peminjaman_unit (id_unit);

-- Pecah transaksi aktif/menunggu lama yang meminjam lebih dari satu unit.
-- Riwayat yang sudah selesai tetap dipertahankan dalam bentuk aslinya.
DELIMITER $$
DROP PROCEDURE IF EXISTS migrasi_pecah_peminjaman_unit$$
CREATE PROCEDURE migrasi_pecah_peminjaman_unit()
BEGIN
    DECLARE v_done TINYINT DEFAULT 0;
    DECLARE v_id INT;
    DECLARE v_user INT;
    DECLARE v_barang INT;
    DECLARE v_petugas INT;
    DECLARE v_jumlah INT;
    DECLARE v_pengajuan DATETIME;
    DECLARE v_pinjam DATE;
    DECLARE v_rencana DATE;
    DECLARE v_status VARCHAR(20);
    DECLARE v_catatan VARCHAR(255);
    DECLARE v_n INT;
    DECLARE c CURSOR FOR
        SELECT id_peminjaman, id_user, id_barang, id_petugas, jumlah,
               tgl_pengajuan, tgl_pinjam, tgl_kembali_rencana, status, catatan
        FROM tmp_peminjaman_multi
        ORDER BY id_peminjaman;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_done = 1;

    OPEN c;
    read_loop: LOOP
        FETCH c INTO v_id, v_user, v_barang, v_petugas, v_jumlah,
                     v_pengajuan, v_pinjam, v_rencana, v_status, v_catatan;
        IF v_done = 1 THEN
            LEAVE read_loop;
        END IF;

        UPDATE peminjaman SET jumlah = 1 WHERE id_peminjaman = v_id;
        SET v_n = 2;
        WHILE v_n <= v_jumlah DO
            INSERT INTO peminjaman
                (id_user, id_barang, id_petugas, jumlah, tgl_pengajuan,
                 tgl_pinjam, tgl_kembali_rencana, status, catatan)
            VALUES
                (v_user, v_barang, v_petugas, 1, v_pengajuan,
                 v_pinjam, v_rencana, v_status, v_catatan);
            SET v_n = v_n + 1;
        END WHILE;
    END LOOP;
    CLOSE c;
END$$
CALL migrasi_pecah_peminjaman_unit()$$
DROP PROCEDURE migrasi_pecah_peminjaman_unit$$
DELIMITER ;
DROP TEMPORARY TABLE IF EXISTS tmp_peminjaman_multi;

-- Buat barcode tersedia sesuai stok yang tersisa, lalu satu unit barcode
-- untuk setiap peminjaman yang masih disetujui.
DELIMITER $$
DROP PROCEDURE IF EXISTS migrasi_buat_unit_barcode$$
CREATE PROCEDURE migrasi_buat_unit_barcode()
BEGIN
    DECLARE v_done TINYINT DEFAULT 0;
    DECLARE v_barang INT;
    DECLARE v_kode VARCHAR(20);
    DECLARE v_stok INT;
    DECLARE v_seq INT;
    DECLARE v_unit INT;
    DECLARE v_loan INT;
    DECLARE v_loan_barang INT;
    DECLARE v_loan_kode VARCHAR(20);
    DECLARE c_barang CURSOR FOR SELECT id_barang, kode_barang, stok FROM barang ORDER BY id_barang;
    DECLARE c_loan CURSOR FOR
        SELECT p.id_peminjaman, p.id_barang, b.kode_barang
        FROM peminjaman p JOIN barang b ON b.id_barang=p.id_barang
        WHERE p.status='disetujui'
          AND NOT EXISTS (SELECT 1 FROM pengembalian pg WHERE pg.id_peminjaman=p.id_peminjaman)
        ORDER BY p.id_barang, p.id_peminjaman;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_done = 1;

    OPEN c_barang;
    item_loop: LOOP
        FETCH c_barang INTO v_barang, v_kode, v_stok;
        IF v_done = 1 THEN
            LEAVE item_loop;
        END IF;
        SET v_seq = 1;
        WHILE v_seq <= v_stok DO
            INSERT INTO unit_barang (id_barang, nomor_unit, barcode, status)
            VALUES (v_barang, v_seq, CONCAT(v_kode, '-', v_seq), 'tersedia');
            SET v_seq = v_seq + 1;
        END WHILE;
    END LOOP;
    CLOSE c_barang;

    SET v_done = 0;
    OPEN c_loan;
    loan_loop: LOOP
        FETCH c_loan INTO v_loan, v_loan_barang, v_loan_kode;
        IF v_done = 1 THEN
            LEAVE loan_loop;
        END IF;
        SELECT COALESCE(MAX(nomor_unit), 0) + 1 INTO v_seq
        FROM unit_barang WHERE id_barang = v_loan_barang;
        INSERT INTO unit_barang (id_barang, nomor_unit, barcode, status)
        VALUES (v_loan_barang, v_seq, CONCAT(v_loan_kode, '-', v_seq), 'dipinjam');
        SET v_unit = LAST_INSERT_ID();
        UPDATE peminjaman SET id_unit = v_unit WHERE id_peminjaman = v_loan;
    END LOOP;
    CLOSE c_loan;
END$$
CALL migrasi_buat_unit_barcode()$$
DROP PROCEDURE migrasi_buat_unit_barcode$$
DELIMITER ;

ALTER TABLE peminjaman
    ADD CONSTRAINT fk_peminjaman_unit FOREIGN KEY (id_unit)
        REFERENCES unit_barang (id_unit) ON UPDATE CASCADE ON DELETE RESTRICT;

DROP FUNCTION IF EXISTS fn_pinjam_aktif;
DELIMITER $$
CREATE FUNCTION fn_pinjam_aktif(p_id_user INT) RETURNS INT
READS SQL DATA
BEGIN
    DECLARE v_total INT DEFAULT 0;
    SELECT COUNT(DISTINCT id_barang) INTO v_total
    FROM peminjaman
    WHERE id_user = p_id_user AND status IN ('menunggu','disetujui');
    RETURN v_total;
END$$
DELIMITER ;

DROP PROCEDURE IF EXISTS sp_ajukan_peminjaman;
DELIMITER $$
CREATE PROCEDURE sp_ajukan_peminjaman(
    IN p_id_user INT,
    IN p_id_unit INT,
    IN p_tgl_pinjam DATE,
    IN p_tgl_kembali DATE
)
proc: BEGIN
    DECLARE v_id_barang INT;
    DECLARE v_status VARCHAR(20);
    DECLARE v_jumlah_jenis INT DEFAULT 0;
    DECLARE v_sudah_ada INT DEFAULT 0;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        SELECT 'GAGAL: pengajuan unit tidak dapat diproses' AS pesan;
    END;

    START TRANSACTION;
    SELECT COUNT(*) INTO v_jumlah_jenis FROM unit_barang WHERE id_unit=p_id_unit;
    IF v_jumlah_jenis = 0 THEN
        ROLLBACK;
        SELECT 'GAGAL: barcode unit tidak ditemukan' AS pesan;
        LEAVE proc;
    END IF;
    SELECT id_barang, status INTO v_id_barang, v_status
    FROM unit_barang WHERE id_unit=p_id_unit FOR UPDATE;
    IF v_status <> 'tersedia' THEN
        ROLLBACK;
        SELECT 'GAGAL: unit tidak tersedia' AS pesan;
        LEAVE proc;
    END IF;

    SELECT COUNT(DISTINCT id_barang) INTO v_jumlah_jenis
    FROM peminjaman WHERE id_user=p_id_user AND status IN ('menunggu','disetujui');
    SELECT COUNT(*) INTO v_sudah_ada FROM peminjaman
    WHERE id_user=p_id_user AND id_barang=v_id_barang AND status IN ('menunggu','disetujui');
    IF v_jumlah_jenis >= 3 AND v_sudah_ada = 0 THEN
        ROLLBACK;
        SELECT 'GAGAL: kuota maksimal 3 jenis barang aktif' AS pesan;
        LEAVE proc;
    END IF;

    UPDATE unit_barang SET status='menunggu'
    WHERE id_unit=p_id_unit AND status='tersedia';
    UPDATE barang SET stok=stok-1 WHERE id_barang=v_id_barang AND stok>0;
    IF ROW_COUNT() <> 1 THEN
        ROLLBACK;
        SELECT 'GAGAL: stok unit tidak tersedia' AS pesan;
        LEAVE proc;
    END IF;
    INSERT INTO peminjaman
        (id_user,id_barang,id_unit,jumlah,tgl_pinjam,tgl_kembali_rencana)
    VALUES (p_id_user,v_id_barang,p_id_unit,1,p_tgl_pinjam,p_tgl_kembali);
    COMMIT;
    SELECT 'BERHASIL: pengajuan unit berhasil dikirim' AS pesan;
END$$
DELIMITER ;

DROP PROCEDURE IF EXISTS sp_setujui_peminjaman;
DELIMITER $$
CREATE PROCEDURE sp_setujui_peminjaman(
    IN p_id_peminjaman INT,
    IN p_id_petugas INT,
    IN p_barcode VARCHAR(50)
)
proc: BEGIN
    DECLARE v_status VARCHAR(20);
    DECLARE v_id_barang INT;
    DECLARE v_id_unit INT;
    DECLARE v_jumlah INT;
    DECLARE v_unit_status VARCHAR(20);
    DECLARE v_barcode VARCHAR(50);
    DECLARE v_match INT DEFAULT 0;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        SELECT 'GAGAL: terjadi kesalahan, transaksi dibatalkan' AS pesan;
    END;

    START TRANSACTION;
    SELECT COUNT(*) INTO v_match FROM peminjaman WHERE id_peminjaman=p_id_peminjaman;
    IF v_match = 0 THEN
        ROLLBACK;
        SELECT 'GAGAL: peminjaman tidak ditemukan' AS pesan;
        LEAVE proc;
    END IF;
    SELECT status,id_barang,id_unit,jumlah
    INTO v_status,v_id_barang,v_id_unit,v_jumlah
    FROM peminjaman WHERE id_peminjaman=p_id_peminjaman FOR UPDATE;
    IF v_status <> 'menunggu' OR v_jumlah <> 1 THEN
        ROLLBACK;
        SELECT 'GAGAL: status peminjaman tidak valid untuk satu unit' AS pesan;
        LEAVE proc;
    END IF;

    IF v_id_unit IS NULL THEN
        SELECT COUNT(*) INTO v_match FROM unit_barang
        WHERE barcode=p_barcode AND id_barang=v_id_barang;
        IF v_match = 0 THEN
            ROLLBACK;
            SELECT 'GAGAL: barcode tidak cocok dengan jenis barang' AS pesan;
            LEAVE proc;
        END IF;
        SELECT id_unit,status INTO v_id_unit,v_unit_status
        FROM unit_barang
        WHERE barcode=p_barcode AND id_barang=v_id_barang FOR UPDATE;
        IF v_unit_status <> 'tersedia' THEN
            ROLLBACK;
            SELECT 'GAGAL: barcode unit tidak tersedia' AS pesan;
            LEAVE proc;
        END IF;
        UPDATE barang SET stok=stok-1 WHERE id_barang=v_id_barang AND stok>0;
        IF ROW_COUNT() <> 1 THEN
            ROLLBACK;
            SELECT 'GAGAL: stok barang tidak mencukupi' AS pesan;
            LEAVE proc;
        END IF;
    ELSE
        SELECT barcode,status INTO v_barcode,v_unit_status
        FROM unit_barang WHERE id_unit=v_id_unit FOR UPDATE;
        IF v_barcode <> p_barcode OR v_unit_status <> 'menunggu' THEN
            ROLLBACK;
            SELECT 'GAGAL: barcode tidak cocok dengan unit yang diajukan' AS pesan;
            LEAVE proc;
        END IF;
    END IF;

    UPDATE unit_barang SET status='dipinjam' WHERE id_unit=v_id_unit;
    UPDATE peminjaman SET id_unit=v_id_unit,status='disetujui',id_petugas=p_id_petugas
    WHERE id_peminjaman=p_id_peminjaman AND status='menunggu';
    COMMIT;
    SELECT 'BERHASIL: peminjaman disetujui' AS pesan;
END$$
DELIMITER ;

DROP PROCEDURE IF EXISTS sp_tolak_peminjaman;
DELIMITER $$
CREATE PROCEDURE sp_tolak_peminjaman(
    IN p_id_peminjaman INT,
    IN p_id_petugas INT,
    IN p_catatan VARCHAR(255)
)
proc: BEGIN
    DECLARE v_status VARCHAR(20);
    DECLARE v_id_unit INT;
    DECLARE v_id_barang INT;
    DECLARE v_unit_status VARCHAR(20);
    DECLARE v_match INT DEFAULT 0;

    START TRANSACTION;
    SELECT COUNT(*) INTO v_match FROM peminjaman WHERE id_peminjaman=p_id_peminjaman;
    IF v_match = 0 THEN
        ROLLBACK;
        SELECT 'GAGAL: peminjaman tidak ditemukan' AS pesan;
        LEAVE proc;
    END IF;
    SELECT status,id_unit,id_barang INTO v_status,v_id_unit,v_id_barang
    FROM peminjaman WHERE id_peminjaman=p_id_peminjaman FOR UPDATE;
    IF v_status <> 'menunggu' THEN
        ROLLBACK;
        SELECT 'GAGAL: status bukan menunggu' AS pesan;
        LEAVE proc;
    END IF;

    IF v_id_unit IS NOT NULL THEN
        SELECT status INTO v_unit_status FROM unit_barang WHERE id_unit=v_id_unit FOR UPDATE;
        IF v_unit_status <> 'menunggu' THEN
            ROLLBACK;
            SELECT 'GAGAL: status unit tidak valid untuk pembatalan' AS pesan;
            LEAVE proc;
        END IF;
        UPDATE unit_barang SET status='tersedia' WHERE id_unit=v_id_unit;
        UPDATE barang SET stok=stok+1 WHERE id_barang=v_id_barang;
    END IF;
    UPDATE peminjaman SET status='ditolak',id_petugas=p_id_petugas,catatan=p_catatan
    WHERE id_peminjaman=p_id_peminjaman;
    COMMIT;
    SELECT 'BERHASIL: peminjaman ditolak' AS pesan;
END$$
DELIMITER ;

DROP PROCEDURE IF EXISTS sp_proses_pengembalian;
DELIMITER $$
CREATE PROCEDURE sp_proses_pengembalian(
    IN p_id_peminjaman INT,
    IN p_id_petugas INT,
    IN p_tgl_kembali DATE,
    IN p_kondisi VARCHAR(20),
    IN p_barcode VARCHAR(50)
)
proc: BEGIN
    DECLARE v_status VARCHAR(20);
    DECLARE v_rencana DATE;
    DECLARE v_jumlah INT;
    DECLARE v_id_unit INT;
    DECLARE v_unit_status VARCHAR(20);
    DECLARE v_barcode VARCHAR(50);
    DECLARE v_hari INT;
    DECLARE v_denda DECIMAL(10,2);
    DECLARE v_match INT DEFAULT 0;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        SELECT 'GAGAL: terjadi kesalahan, transaksi dibatalkan' AS pesan;
    END;

    START TRANSACTION;
    SELECT COUNT(*) INTO v_match FROM peminjaman WHERE id_peminjaman=p_id_peminjaman;
    IF v_match = 0 THEN
        ROLLBACK;
        SELECT 'GAGAL: peminjaman tidak ditemukan' AS pesan;
        LEAVE proc;
    END IF;
    SELECT status,tgl_kembali_rencana,jumlah,id_unit
    INTO v_status,v_rencana,v_jumlah,v_id_unit
    FROM peminjaman WHERE id_peminjaman=p_id_peminjaman FOR UPDATE;
    IF v_status <> 'disetujui' OR v_jumlah <> 1 OR v_id_unit IS NULL THEN
        ROLLBACK;
        SELECT 'GAGAL: peminjaman tidak memiliki unit aktif yang valid' AS pesan;
        LEAVE proc;
    END IF;

    SELECT barcode,status INTO v_barcode,v_unit_status
    FROM unit_barang WHERE id_unit=v_id_unit FOR UPDATE;
    IF v_barcode <> p_barcode OR v_unit_status <> 'dipinjam' THEN
        ROLLBACK;
        SELECT 'GAGAL: barcode tidak cocok dengan unit yang dipinjam' AS pesan;
        LEAVE proc;
    END IF;

    SET v_hari=GREATEST(DATEDIFF(p_tgl_kembali,v_rencana),0);
    SET v_denda=fn_hitung_denda(v_rencana,p_tgl_kembali,1);
    UPDATE unit_barang SET status='tersedia' WHERE id_unit=v_id_unit;
    INSERT INTO pengembalian
        (id_peminjaman,id_petugas,tgl_kembali,kondisi_kembali,hari_terlambat,denda)
    VALUES
        (p_id_peminjaman,p_id_petugas,p_tgl_kembali,p_kondisi,v_hari,v_denda);
    COMMIT;
    SELECT v_hari AS hari_terlambat,v_denda AS denda;
END$$
DELIMITER ;

CREATE OR REPLACE VIEW v_inventaris_barang AS
SELECT b.id_barang, b.kode_barang, b.barcode, b.nama_barang, k.nama_kategori,
       b.kondisi, b.stok AS stok_tersedia,
       COALESCE(d.dipinjam, 0) AS sedang_dipinjam,
       b.stok + COALESCE(d.dipinjam, 0) AS total_aset
FROM barang b
JOIN kategori k ON k.id_kategori=b.id_kategori
LEFT JOIN (
    SELECT id_barang, CAST(SUM(jumlah) AS SIGNED) AS dipinjam
    FROM peminjaman
    WHERE status='disetujui' OR (status='menunggu' AND id_unit IS NOT NULL)
    GROUP BY id_barang
) d ON d.id_barang=b.id_barang;

