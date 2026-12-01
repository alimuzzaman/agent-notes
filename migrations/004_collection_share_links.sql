-- Share links that open a whole collection (FEATURE_NOTES_LIBRARY with FEATURE_SHARE_LINKS). Additive only:
-- existing links keep their note_id or mockup_version_id, and both new columns stay NULL for them.
-- One statement, so a rerun skips it whole on the duplicate column (1060). Deleting the owner deletes the link.
ALTER TABLE share_links
    ADD COLUMN collection VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD COLUMN collection_user_id INT UNSIGNED NULL,
    ADD CONSTRAINT fk_share_collection_user FOREIGN KEY (collection_user_id) REFERENCES users(id) ON DELETE CASCADE;
