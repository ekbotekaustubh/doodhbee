-- Migration: Add password_reset_tokens table for Forgot / Reset Password flow
-- Date: 2026-12-19

CREATE TABLE IF NOT EXISTS password_reset_tokens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_type ENUM('tenant', 'staff', 'admin') NOT NULL DEFAULT 'tenant',
    user_id INT NOT NULL,
    email VARCHAR(150) NOT NULL,
    token_hash VARCHAR(64) NOT NULL,
    code_hash VARCHAR(64) NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_prt_token (token_hash),
    INDEX idx_prt_email_code (email, code_hash),
    INDEX idx_prt_user (user_type, user_id, used_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
