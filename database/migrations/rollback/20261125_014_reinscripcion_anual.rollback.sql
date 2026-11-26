-- Conserva fechas y confirmaciones; retira únicamente los índices auxiliares.
BEGIN;
SET LOCAL lock_timeout='5s';
DROP INDEX IF EXISTS idx_inscripcion_reinscripcion_pendiente;
DROP INDEX IF EXISTS idx_entidades_reinscripcion_inicio;
COMMIT;
