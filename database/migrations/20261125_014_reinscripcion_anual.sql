-- Campaña de reinscripción configurable por cada entidad pública.
BEGIN;
SET LOCAL lock_timeout='5s';

ALTER TABLE entidades ADD COLUMN IF NOT EXISTS reinscripcion_inicio DATE;
ALTER TABLE inscripcion
    ADD COLUMN IF NOT EXISTS reinscripcion_confirmada_para DATE,
    ADD COLUMN IF NOT EXISTS reinscripcion_confirmada_en TIMESTAMPTZ;

CREATE INDEX IF NOT EXISTS idx_inscripcion_reinscripcion_pendiente
    ON inscripcion (fk_modulo, reinscripcion_confirmada_para, id)
    WHERE estado='activo' AND lista_espera=FALSE;

CREATE INDEX IF NOT EXISTS idx_entidades_reinscripcion_inicio
    ON entidades (reinscripcion_inicio, id)
    WHERE tipo_entidad='publica' AND estado=TRUE AND reinscripcion_inicio IS NOT NULL;

COMMIT;
