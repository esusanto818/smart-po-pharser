-- =====================================================================
-- init_approval_wa.sql — Skema & migrasi WA Approval DINAMIS (1/2 level)
-- Database: ai_integrator_test (sesuai php/config.php)
-- Idempoten: aman dijalankan berkali-kali (CREATE ... IF NOT EXISTS +
-- ALTER ... ADD COLUMN IF NOT EXISTS + ON CONFLICT DO NOTHING).
-- Migrasi data lama (role APPROVER + approval_level) dipertahankan.
-- =====================================================================

BEGIN;

-- ---------------------------------------------------------------------
-- 1. wa_users : tambah is_active, migrasi role lama ke skema baru
--    Role baru: REQUESTER | SUPERVISOR | DIREKTUR
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS wa_users (
    phone_number VARCHAR(20) PRIMARY KEY,          -- format 628...
    full_name    VARCHAR(100) NOT NULL,
    role         VARCHAR(20)  NOT NULL CHECK (role IN ('REQUESTER', 'SUPERVISOR', 'DIREKTUR')),
    is_active    BOOLEAN NOT NULL DEFAULT TRUE,
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Migrasi dari skema lama (bila kolom approval_level masih ada)
DO $$
BEGIN
    IF EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'wa_users' AND column_name = 'approval_level'
    ) THEN
        UPDATE wa_users SET role = 'SUPERVISOR' WHERE role = 'APPROVER' AND approval_level = 1;
        UPDATE wa_users SET role = 'DIREKTUR'   WHERE role = 'APPROVER' AND approval_level >= 2;
        UPDATE wa_users SET role = 'REQUESTER'  WHERE role NOT IN ('REQUESTER', 'SUPERVISOR', 'DIREKTUR');
        ALTER TABLE wa_users DROP COLUMN approval_level;
    END IF;
END $$;

ALTER TABLE wa_users ADD COLUMN IF NOT EXISTS is_active  BOOLEAN NOT NULL DEFAULT TRUE;
ALTER TABLE wa_users ADD COLUMN IF NOT EXISTS created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP;

-- Seed default (ON CONFLICT DO NOTHING — tidak menimpa data existing)
INSERT INTO wa_users (phone_number, full_name, role, is_active) VALUES
    ('6281234567890', 'Mandor Lapangan',   'REQUESTER',  TRUE),
    ('6281231788177', 'Manajer Operasional','SUPERVISOR', TRUE),
    ('6283857082289', 'Direktur',          'DIREKTUR',   TRUE)
ON CONFLICT (phone_number) DO NOTHING;

-- ---------------------------------------------------------------------
-- 2. wa_approval_rules : matriks aturan approval per tipe transaksi
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS wa_approval_rules (
    id                  SERIAL PRIMARY KEY,
    request_type        VARCHAR(30) UNIQUE NOT NULL,   -- ALOKASI, GRN, PO, ISSUE, FINANCE
    description         VARCHAR(150),
    approval_levels     SMALLINT NOT NULL CHECK (approval_levels IN (1, 2)),
    min_amount_for_l2   NUMERIC(15,2) DEFAULT 0,       -- >0: nominal di atas ini otomatis naik ke 2 level
    level1_role         VARCHAR(20) NOT NULL DEFAULT 'SUPERVISOR',
    level2_role         VARCHAR(20) DEFAULT 'DIREKTUR',
    is_active           BOOLEAN NOT NULL DEFAULT TRUE
);

INSERT INTO wa_approval_rules (request_type, description, approval_levels, min_amount_for_l2, level1_role, level2_role, is_active) VALUES
    ('ALOKASI', 'Alokasi stok gudang ke proyek',                 1, 0,            'SUPERVISOR', 'DIREKTUR', TRUE),
    ('GRN',     'Penerimaan barang (Goods Receipt / SJ)',       1, 0,            'SUPERVISOR', 'DIREKTUR', TRUE),
    ('PO',      'Purchase Order / Pembelian ke vendor',         2, 0,            'SUPERVISOR', 'DIREKTUR', TRUE),
    ('ISSUE',   'Pengeluaran material ke lapangan (Issue)',     1, 0,            'SUPERVISOR', 'DIREKTUR', TRUE),
    ('FINANCE', 'Pembayaran / Kas Keluar',                      2, 0,            'SUPERVISOR', 'DIREKTUR', TRUE)
ON CONFLICT (request_type) DO NOTHING;

-- ---------------------------------------------------------------------
-- 3. wa_pending_approvals : antrean approval dengan alur 1/2 level
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS wa_pending_approvals (
    draft_code         VARCHAR(25) PRIMARY KEY,
    requester_phone    VARCHAR(20) NOT NULL,
    request_type       VARCHAR(30) NOT NULL,
    total_amount       NUMERIC(15,2) DEFAULT 0,
    payload_json       JSONB NOT NULL,
    required_levels    SMALLINT NOT NULL DEFAULT 1,
    current_level      SMALLINT NOT NULL DEFAULT 0,
    status             VARCHAR(20) NOT NULL DEFAULT 'PENDING_L1',  -- PENDING_L1 | PENDING_L2 | APPROVED | REJECTED
    level1_approved_by VARCHAR(20),
    level1_approved_at TIMESTAMP,
    level2_approved_by VARCHAR(20),
    level2_approved_at TIMESTAMP,
    reject_reason      TEXT,
    created_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Migrasi dari skema lama (bila kolom lama masih ada)
DO $$
BEGIN
    IF EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'wa_pending_approvals' AND column_name = 'max_level'
    ) THEN
        ALTER TABLE wa_pending_approvals ADD COLUMN IF NOT EXISTS required_levels SMALLINT NOT NULL DEFAULT 1;
        UPDATE wa_pending_approvals
           SET required_levels = LEAST(GREATEST(max_level, 1), 2)
         WHERE required_levels = 1 AND max_level IS NOT NULL;
        ALTER TABLE wa_pending_approvals DROP COLUMN max_level;
    END IF;
    IF EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'wa_pending_approvals' AND column_name = 'approved_l1_by'
    ) THEN
        ALTER TABLE wa_pending_approvals ADD COLUMN IF NOT EXISTS level1_approved_by VARCHAR(20);
        ALTER TABLE wa_pending_approvals ADD COLUMN IF NOT EXISTS level1_approved_at TIMESTAMP;
        UPDATE wa_pending_approvals SET level1_approved_by = approved_l1_by, level1_approved_at = approved_l1_at
         WHERE level1_approved_by IS NULL AND approved_l1_by IS NOT NULL;
        ALTER TABLE wa_pending_approvals DROP COLUMN approved_l1_by;
        ALTER TABLE wa_pending_approvals DROP COLUMN approved_l1_at;
    END IF;
    IF EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'wa_pending_approvals' AND column_name = 'approved_by'
    ) THEN
        ALTER TABLE wa_pending_approvals ADD COLUMN IF NOT EXISTS level1_approved_by VARCHAR(20);
        UPDATE wa_pending_approvals SET level1_approved_by = approved_by
         WHERE level1_approved_by IS NULL AND approved_by IS NOT NULL;
        ALTER TABLE wa_pending_approvals DROP COLUMN approved_by;
    END IF;
    IF EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'wa_pending_approvals' AND column_name = 'approved_at'
    ) THEN
        ALTER TABLE wa_pending_approvals ADD COLUMN IF NOT EXISTS level1_approved_at TIMESTAMP;
        UPDATE wa_pending_approvals SET level1_approved_at = approved_at
         WHERE level1_approved_at IS NULL AND approved_at IS NOT NULL;
        ALTER TABLE wa_pending_approvals DROP COLUMN approved_at;
    END IF;
END $$;

ALTER TABLE wa_pending_approvals ALTER COLUMN draft_code      TYPE VARCHAR(25);
ALTER TABLE wa_pending_approvals ALTER COLUMN request_type    TYPE VARCHAR(30);
ALTER TABLE wa_pending_approvals ADD COLUMN IF NOT EXISTS total_amount       NUMERIC(15,2) DEFAULT 0;
ALTER TABLE wa_pending_approvals ADD COLUMN IF NOT EXISTS required_levels    SMALLINT NOT NULL DEFAULT 1;
ALTER TABLE wa_pending_approvals ADD COLUMN IF NOT EXISTS level2_approved_by VARCHAR(20);
ALTER TABLE wa_pending_approvals ADD COLUMN IF NOT EXISTS level2_approved_at TIMESTAMP;
ALTER TABLE wa_pending_approvals ADD COLUMN IF NOT EXISTS reject_reason      TEXT;
ALTER TABLE wa_pending_approvals ADD COLUMN IF NOT EXISTS created_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP;

-- Normalisasi status & level untuk data lama
UPDATE wa_pending_approvals SET status = 'PENDING_L1' WHERE status = 'PENDING';
UPDATE wa_pending_approvals SET current_level = 0 WHERE status IN ('PENDING_L1', 'PENDING_L2') AND current_level > 0;
UPDATE wa_pending_approvals SET required_levels = 1 WHERE required_levels IS NULL OR required_levels < 1;

COMMIT;

-- Verifikasi akhir
SELECT 'wa_users' AS tabel, COUNT(*) AS baris FROM wa_users
UNION ALL SELECT 'wa_approval_rules', COUNT(*) FROM wa_approval_rules
UNION ALL SELECT 'wa_pending_approvals', COUNT(*) FROM wa_pending_approvals;
