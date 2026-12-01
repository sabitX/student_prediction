-- 022: admin tools.
-- 1. users: is_suspended (an admin can stop an account signing in without
--    deleting it) and last_login_at (set at every successful sign-in).
-- 2. site_announcements: notices an admin posts to everyone, all students
--    or all lecturers, shown on their dashboards until they expire.
-- Safe to run again.

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS is_suspended tinyint(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS last_login_at datetime DEFAULT NULL;

CREATE TABLE IF NOT EXISTS site_announcements (
    id int(11) NOT NULL AUTO_INCREMENT,
    audience enum('all','student','lecturer') NOT NULL DEFAULT 'all',
    title varchar(120) NOT NULL,
    body varchar(1000) NOT NULL,
    author_id int(11) DEFAULT NULL,
    author_name varchar(100) NOT NULL,
    expires_on date DEFAULT NULL,
    created_at timestamp NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (id),
    KEY idx_site_ann_audience (audience, expires_on),
    CONSTRAINT fk_site_ann_author FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
