-- Migración aditiva y explícita. No se inventan fechas de acceso anteriores.
SET @sigae_has_last_access = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='usuarios' AND COLUMN_NAME='ultimo_acceso_en');
SET @sigae_access_ddl = IF(@sigae_has_last_access=0,'ALTER TABLE usuarios ADD COLUMN ultimo_acceso_en DATETIME NULL DEFAULT NULL','SET @sigae_access_noop = 1');
PREPARE sigae_access_stmt FROM @sigae_access_ddl;
EXECUTE sigae_access_stmt;
DEALLOCATE PREPARE sigae_access_stmt;
