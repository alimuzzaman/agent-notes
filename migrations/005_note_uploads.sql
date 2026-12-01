CREATE TABLE IF NOT EXISTS note_uploads (
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    api_token_id INT UNSIGNED NOT NULL,
    note_id INT UNSIGNED NULL,
    options JSON NOT NULL,
    expires_at DATETIME NOT NULL,
    INDEX idx_note_upload_expiry (expires_at),
    FOREIGN KEY (api_token_id) REFERENCES api_tokens(id) ON DELETE CASCADE,
    FOREIGN KEY (note_id) REFERENCES notes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
