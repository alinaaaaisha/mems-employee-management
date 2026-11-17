USE memss_db;
ALTER TABLE users
ADD COLUMN IF NOT EXISTS profile_photo VARCHAR(255) NULL AFTER ic_number;
