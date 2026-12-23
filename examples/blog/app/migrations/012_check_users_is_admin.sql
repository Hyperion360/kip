-- up
ALTER TABLE users ADD COLUMN is_admin_checked INTEGER NOT NULL DEFAULT 0
    CHECK (typeof(is_admin_checked) = 'integer' AND is_admin_checked IN (0, 1));
UPDATE users SET is_admin_checked = 1
    WHERE (typeof(is_admin) = 'integer' AND is_admin = 1)
       OR (typeof(is_admin) = 'text' AND is_admin = '1');
ALTER TABLE users DROP COLUMN is_admin;
ALTER TABLE users RENAME COLUMN is_admin_checked TO is_admin;
-- down
ALTER TABLE users ADD COLUMN is_admin_unchecked INTEGER NOT NULL DEFAULT 0;
UPDATE users SET is_admin_unchecked = is_admin;
ALTER TABLE users DROP COLUMN is_admin;
ALTER TABLE users RENAME COLUMN is_admin_unchecked TO is_admin;
