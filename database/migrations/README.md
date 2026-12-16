# DoodhBee Database Migrations

Production databases are already installed, so **never** modify production structure using `database/schema.sql` (`DROP TABLE`).

## Rules for Every Schema Change
1. Create a new date-versioned `.sql` file in `database/migrations/` using:
   `YYYY_MM_DD_NNN_short_description.sql` (for example: `2026_12_15_001_whatsapp_embedded_signup.sql`).
2. Use incremental `ALTER TABLE`, `CREATE TABLE IF NOT EXISTS`, or `CREATE INDEX` statements only.
3. Also keep `database/schema.sql` up to date for brand-new installations (`--fresh`).

## Running Migrations
- Check pending vs. applied migrations:
  ```bash
  php8.4 scripts/migrate.php --status
  ```
- Apply all pending migrations:
  ```bash
  php8.4 scripts/migrate.php
  ```
- If you imported a migration `.sql` file manually via **phpMyAdmin**, mark existing migration files as applied without re-running them:
  ```bash
  php8.4 scripts/migrate.php --baseline
  ```
