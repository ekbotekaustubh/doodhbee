-- Migration: 2026_12_15_001_whatsapp_embedded_signup.sql
-- Date: 2026-12-15
-- Description: Add Meta WhatsApp Embedded Signup, encrypted token metadata,
--              utility template tracking, and delivery/read receipt columns.
-- Safe for already-installed production databases (ALTER TABLE only).

ALTER TABLE tenant_settings
    ADD COLUMN whatsapp_waba_id VARCHAR(100) NULL AFTER whatsapp_phone_number_id,
    ADD COLUMN whatsapp_meta_business_id VARCHAR(100) NULL AFTER whatsapp_waba_id,
    ADD COLUMN whatsapp_display_phone VARCHAR(30) NULL AFTER whatsapp_meta_business_id,
    ADD COLUMN whatsapp_verified_name VARCHAR(150) NULL AFTER whatsapp_display_phone,
    ADD COLUMN whatsapp_quality_rating VARCHAR(20) NULL AFTER whatsapp_verified_name,
    ADD COLUMN whatsapp_connection_type ENUM('manual', 'embedded_signup') DEFAULT 'manual' AFTER whatsapp_quality_rating,
    ADD COLUMN whatsapp_connection_status ENUM('disconnected', 'pending', 'connected', 'error') DEFAULT 'disconnected' AFTER whatsapp_connection_type,
    ADD COLUMN whatsapp_connected_at DATETIME NULL AFTER whatsapp_connection_status,
    ADD COLUMN whatsapp_token_encrypted TINYINT(1) DEFAULT 0 AFTER whatsapp_connected_at,
    ADD COLUMN whatsapp_template_name VARCHAR(100) NULL AFTER whatsapp_token_encrypted,
    ADD COLUMN whatsapp_template_lang VARCHAR(20) DEFAULT 'en' AFTER whatsapp_template_name,
    ADD COLUMN whatsapp_template_status VARCHAR(30) NULL AFTER whatsapp_template_lang,
    ADD COLUMN whatsapp_template_header_type VARCHAR(20) DEFAULT 'document' AFTER whatsapp_template_status,
    ADD INDEX idx_ts_whatsapp_phone (whatsapp_phone_number_id),
    ADD INDEX idx_ts_whatsapp_waba (whatsapp_waba_id);

ALTER TABLE whatsapp_messages
    ADD COLUMN delivered_at DATETIME NULL AFTER sent_at,
    ADD COLUMN read_at DATETIME NULL AFTER delivered_at,
    ADD INDEX idx_provider_message_id (provider_message_id);
