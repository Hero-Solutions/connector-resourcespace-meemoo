ALTER TABLE file_checksums
    ADD COLUMN tiff_image_md5_v1 CHAR(32) NULL,
    ADD COLUMN uploaded_at BIGINT NULL,
    ADD COLUMN file_state VARCHAR(16) NULL,
    ADD INDEX idx_resource_image_md5 (resource_id, tiff_image_md5_v1);
