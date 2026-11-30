-- ── 018 In-app notifications ────────────────────────────────────────────
-- Run once, after 017, as MySQL root. Back up first. Safe to run again.
--
-- The bell in the top bar of every signed-in page lists these. Each row
-- belongs to one user and is written by includes/notifications.php when
-- something happens that concerns them: marks saved, an early warning, a
-- mentoring request or reply, an enrolment, a new subject to teach, a new
-- account or support request (admins), and so on.
--
-- group_key ties a notification to the thing it is about (e.g.
-- 'support:12'). While one with the same key is unread, a newer event
-- updates it instead of adding another, and when an admin handles a
-- request, the other admins' notifications about it are marked read.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS notifications (
    id         INT NOT NULL AUTO_INCREMENT,
    user_id    INT NOT NULL,
    type       ENUM('marks','warning','mentoring','enrolment','teaching','account','support','security','system') NOT NULL,
    title      VARCHAR(150) NOT NULL,
    body       VARCHAR(500) DEFAULT NULL,
    link       VARCHAR(255) DEFAULT NULL,
    group_key  VARCHAR(100) DEFAULT NULL,
    is_read    TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at    DATETIME DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_notifications_user (user_id, is_read, id),
    KEY idx_notifications_group (group_key),
    CONSTRAINT notifications_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
