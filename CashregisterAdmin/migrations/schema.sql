CREATE TABLE IF NOT EXISTS admin_users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    display_name TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'admin',
    active INTEGER NOT NULL DEFAULT 1,
    must_change_password INTEGER NOT NULL DEFAULT 1,
    last_login_at TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS admin_installations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    installation_id TEXT NOT NULL UNIQUE,
    license_no TEXT NOT NULL UNIQUE,
    customer_name TEXT NOT NULL,
    contact_phone TEXT,
    shop_code TEXT,
    machine_guid TEXT NOT NULL,
    system_volume TEXT NOT NULL,
    baseboard_uuid TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'active',
    notes TEXT,
    created_by INTEGER,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(created_by) REFERENCES admin_users(id)
);

CREATE TABLE IF NOT EXISTS admin_licenses (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    installation_pk INTEGER NOT NULL,
    license_no TEXT NOT NULL,
    sequence INTEGER NOT NULL,
    key_id TEXT NOT NULL,
    entitlements_json TEXT NOT NULL,
    license_json TEXT NOT NULL,
    file_path TEXT NOT NULL,
    sha256 TEXT NOT NULL,
    issued_by INTEGER,
    issued_at TEXT NOT NULL,
    revoked_at TEXT,
    UNIQUE(installation_pk, sequence),
    FOREIGN KEY(installation_pk) REFERENCES admin_installations(id),
    FOREIGN KEY(issued_by) REFERENCES admin_users(id)
);

CREATE TABLE IF NOT EXISTS admin_download_tokens (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    token_hash TEXT NOT NULL UNIQUE,
    file_name TEXT NOT NULL,
    display_name TEXT NOT NULL,
    created_by INTEGER NOT NULL,
    expires_at TEXT NOT NULL,
    max_uses INTEGER NOT NULL DEFAULT 20,
    used_count INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    FOREIGN KEY(created_by) REFERENCES admin_users(id)
);

CREATE TABLE IF NOT EXISTS admin_login_attempts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL,
    ip TEXT NOT NULL,
    success INTEGER NOT NULL,
    attempted_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_login_attempts_lookup
ON admin_login_attempts(username, ip, attempted_at);

CREATE TABLE IF NOT EXISTS admin_audit (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    actor_id INTEGER,
    action TEXT NOT NULL,
    target_type TEXT,
    target_id TEXT,
    details_json TEXT,
    ip TEXT,
    user_agent TEXT,
    created_at TEXT NOT NULL,
    FOREIGN KEY(actor_id) REFERENCES admin_users(id)
);
