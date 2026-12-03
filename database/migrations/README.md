# Versioned migrations

- File names: `NNNN_description.sql`, applied in ascending order. `0001` (schema.sql) and `0002` (seed.sql)
  are reserved for the fresh-install baseline.
- Every migration is recorded in `schema_migrations` with its SHA-256 checksum and status
  (`running`, `applied`, `failed`). Applied migrations are never re-run; editing an applied file is
  reported as a checksum mismatch.
- Migrations must be **additive and data-preserving**: `CREATE TABLE`, `ALTER TABLE ... ADD`,
  `INSERT IGNORE` for new settings. Never overwrite an existing `setting_value`, never `DROP`.
- MySQL DDL commits implicitly, so a migration is not atomic. Keep one logical change per statement.
  The migrator records the failing statement number; fix the cause and re-run the upgrade — completed
  statements whose objects already exist are skipped where detectable (CREATE TABLE/TRIGGER, INSERT IGNORE).
