-- Migration: 2026_12_21_001_customer_opening_balance.sql
-- Date: 2026-12-21
-- Description: Add customer opening/pending balance columns for pre-existing dues.
-- Safe for already-installed production databases (ALTER TABLE only).

ALTER TABLE customers
    ADD COLUMN opening_balance DECIMAL(10, 2) NOT NULL DEFAULT 0.00 AFTER status,
    ADD COLUMN opening_balance_note VARCHAR(255) NULL AFTER opening_balance;
