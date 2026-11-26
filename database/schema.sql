-- Esquema de Base de Datos para PoliBA (PostgreSQL)

-- 1. Tabla de Roles
CREATE TABLE roles (
    id SERIAL PRIMARY KEY,
    nombre VARCHAR(50) NOT NULL UNIQUE
);

-- 2. Tabla de Dias de la semana
CREATE TABLE dias (
    id SERIAL PRIMARY KEY,
    nombre VARCHAR(20) NOT NULL UNIQUE,
    orden INT NOT NULL
);

-- 3. Tabla de Entidades
CREATE TABLE entidades (
    id SERIAL PRIMARY KEY,
    cuit VARCHAR(11) UNIQUE CHECK (cuit ~ '^[0-9]{11}$'),
    nombre VARCHAR(150) NOT NULL,
    direccion VARCHAR(255) NOT NULL,
    horario_apertura TIME NOT NULL,
    horario_cierre TIME NOT NULL,
    coordenadas VARCHAR(100), -- Formato 'lat,lng' para MapLibre
    informacion TEXT,
    imagenURL VARCHAR(255),
    fk_dia_apertura INT REFERENCES dias(id),
    fk_dia_cierre INT REFERENCES dias(id),
    tipo_entidad VARCHAR(7) NOT NULL DEFAULT 'publica'
        CHECK (tipo_entidad IN ('publica', 'privada')),
    estado BOOLEAN DEFAULT TRUE,
    reinscripcion_inicio DATE
);

-- 4. Tabla de Usuarios (Gestores, Administradores, Profesores, Alumnos)
CREATE TABLE usuarios (
    id SERIAL PRIMARY KEY,
    nombre VARCHAR(100) NOT NULL,
    apellido VARCHAR(100) NOT NULL,
    dni VARCHAR(20) UNIQUE NOT NULL,
    direccion VARCHAR(255),
    email VARCHAR(150) UNIQUE NOT NULL,
    contrasena VARCHAR(255) NOT NULL,
    telefono VARCHAR(50),
    fecha_nacimiento DATE,
    fk_entidad INT REFERENCES entidades(id) ON DELETE SET NULL,
    fk_rol INT NOT NULL REFERENCES roles(id),
    estado BOOLEAN NOT NULL DEFAULT TRUE
);

-- 5. Tabla de Menores (asociados a un Usuario Alumno mayor)
CREATE TABLE menores (
    id SERIAL PRIMARY KEY,
    nombre VARCHAR(100) NOT NULL,
    apellido VARCHAR(100) NOT NULL,
    dni VARCHAR(20) UNIQUE NOT NULL,
    direccion VARCHAR(255),
    fecha_nacimiento DATE NOT NULL,
    relacion VARCHAR(50) NOT NULL, -- Ej: 'Hijo/a', 'Nieto/a', 'Tutorado/a'
    fk_usuario INT NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE
);

-- 6. Tabla de Novedades
CREATE TABLE novedades (
    id SERIAL PRIMARY KEY,
    nombre VARCHAR(200) NOT NULL,
    descripcion TEXT NOT NULL,
    fecha_inicio DATE NOT NULL,
    fecha_fin DATE NOT NULL,
    imagenURL VARCHAR(255),
    fk_entidad INT REFERENCES entidades(id) ON DELETE CASCADE,
    estado BOOLEAN DEFAULT TRUE
);

-- 7. Tabla de Actividades
CREATE TABLE actividades (
    id SERIAL PRIMARY KEY,
    nombre VARCHAR(100) NOT NULL,
    texto TEXT,
    imagenURL VARCHAR(255),
    fk_entidad INT REFERENCES entidades(id) ON DELETE CASCADE,
    estado BOOLEAN DEFAULT TRUE
);

-- 8. Tabla de Espacios
CREATE TABLE espacios (
    id SERIAL PRIMARY KEY,
    nombre VARCHAR(100) NOT NULL,
    descripcion TEXT,
    imagenURL VARCHAR(255),
    techado BOOLEAN DEFAULT FALSE,
    fk_entidad INT REFERENCES entidades(id) ON DELETE CASCADE,
    estado BOOLEAN DEFAULT TRUE
);

-- 9. Tabla de Categorias de Edad (Generales)
CREATE TABLE categoria (
    id SERIAL PRIMARY KEY,
    nombre VARCHAR(50) NOT NULL UNIQUE,
    edad_minima INT NOT NULL,
    edad_maxima INT NOT NULL
);

-- 10. Tabla de Subcategorias (Rangos acotados para modulos por actividad/entidad)
CREATE TABLE subcategorias (
    id SERIAL PRIMARY KEY,
    nombre VARCHAR(50) NOT NULL,
    edad_minima INT NOT NULL,
    edad_maxima INT NOT NULL,
    fk_actividad INT NOT NULL REFERENCES actividades(id) ON DELETE CASCADE,
    fk_categoria INT REFERENCES categoria(id) ON DELETE SET NULL,
    fk_entidad INT NOT NULL REFERENCES entidades(id) ON DELETE CASCADE,
    estado BOOLEAN DEFAULT TRUE
);

-- 11. Tabla de Modulos
CREATE TABLE modulos (
    id SERIAL PRIMARY KEY,
    nombre VARCHAR(150) NOT NULL,
    descripcion TEXT,
    horario_inicio TIME NOT NULL,
    horario_cierre TIME NOT NULL,
    cupo_maximo INT NOT NULL,
    fk_usuario_profesor INT REFERENCES usuarios(id) ON DELETE SET NULL,
    fk_actividad INT NOT NULL REFERENCES actividades(id) ON DELETE CASCADE,
    fk_espacio INT REFERENCES espacios(id) ON DELETE SET NULL,
    fk_categoria INT REFERENCES categoria(id) ON DELETE SET NULL,
    fk_subcategoria INT REFERENCES subcategorias(id) ON DELETE SET NULL,
    fk_entidad INT NOT NULL REFERENCES entidades(id) ON DELETE CASCADE,
    estado BOOLEAN DEFAULT TRUE
);

-- 12. Tabla de Relación Modulos y Dias (Muchos a Muchos)
CREATE TABLE dias_modulos (
    id SERIAL PRIMARY KEY,
    fk_modulo INT NOT NULL REFERENCES modulos(id) ON DELETE CASCADE,
    fk_dia INT NOT NULL REFERENCES dias(id) ON DELETE CASCADE,
    CONSTRAINT uq_clase_dia UNIQUE (fk_modulo, fk_dia)
);

-- 13. Tabla de Inscripciones a Modulos
CREATE TABLE inscripcion (
    id SERIAL PRIMARY KEY,
    fk_modulo INT NOT NULL REFERENCES modulos(id) ON DELETE CASCADE,
    fk_usuario INT REFERENCES usuarios(id) ON DELETE CASCADE, -- Alumno Mayor
    fk_menor INT REFERENCES menores(id) ON DELETE CASCADE,     -- O Alumno Menor (uno de los dos debe ser no nulo)
    fecha TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    lista_espera BOOLEAN DEFAULT FALSE, -- TRUE si no alcanzó cupo
    fecha_le TIMESTAMP, -- Fecha del último ingreso a lista de espera
    estado VARCHAR(20) DEFAULT 'activo', -- 'activo', 'cancelado' (por el alumno)
    reinscripcion_confirmada_para DATE,
    reinscripcion_confirmada_en TIMESTAMPTZ,
    CONSTRAINT chk_inscrito CHECK (
        (fk_usuario IS NOT NULL AND fk_menor IS NULL) OR 
        (fk_usuario IS NULL AND fk_menor IS NOT NULL)
    ),
    CONSTRAINT chk_inscripcion_fecha_le CHECK (lista_espera IS NOT TRUE OR fecha_le IS NOT NULL)
);

CREATE OR REPLACE FUNCTION multipro_registrar_fecha_lista_espera()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    IF NEW.lista_espera IS TRUE
       AND (TG_OP = 'INSERT' OR OLD.lista_espera IS DISTINCT FROM TRUE) THEN
        NEW.fecha_le := clock_timestamp();
    ELSIF NEW.lista_espera IS TRUE AND NEW.fecha_le IS NULL THEN
        NEW.fecha_le := COALESCE(NEW.fecha, clock_timestamp());
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER trg_inscripcion_fecha_lista_espera
BEFORE INSERT OR UPDATE OF lista_espera, fecha_le ON inscripcion
FOR EACH ROW
EXECUTE FUNCTION multipro_registrar_fecha_lista_espera();

CREATE INDEX idx_inscripcion_lista_espera_orden
    ON inscripcion (fk_modulo, fecha_le, id)
    WHERE lista_espera IS TRUE AND estado = 'activo';

CREATE INDEX idx_inscripcion_reinscripcion_pendiente
    ON inscripcion (fk_modulo, reinscripcion_confirmada_para, id)
    WHERE estado='activo' AND lista_espera=FALSE;

CREATE INDEX idx_entidades_reinscripcion_inicio
    ON entidades (reinscripcion_inicio, id)
    WHERE tipo_entidad='publica' AND estado=TRUE AND reinscripcion_inicio IS NOT NULL;

-- 14. Tabla de Asistencias (Toma de asistencia por modulo)
CREATE TABLE asistencia (
    id SERIAL PRIMARY KEY,
    fk_inscripcion INT NOT NULL REFERENCES inscripcion(id) ON DELETE CASCADE,
    fk_modulo INT NOT NULL REFERENCES modulos(id) ON DELETE CASCADE,
    asistencia VARCHAR(20) NOT NULL, -- 'presente', 'ausente', 'lluvia'
    fecha DATE NOT NULL,
    registrado_por INT REFERENCES usuarios(id) ON DELETE SET NULL,
    creado_en TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    actualizado_en TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT uq_asistencia_inscripcion_fecha UNIQUE (fk_inscripcion, fecha)
);

-- 15. Tabla de Reset de Contraseña
CREATE TABLE password_resets (
    id SERIAL PRIMARY KEY,
    email VARCHAR(150) NOT NULL,
    token VARCHAR(64) NOT NULL UNIQUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    usado BOOLEAN DEFAULT FALSE
);

-- 16. Tabla de Reservas de Espacios
CREATE TABLE reservas (
    id SERIAL PRIMARY KEY,
    fk_espacio INT NOT NULL REFERENCES espacios(id) ON DELETE CASCADE,
    fk_usuario INT NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE, -- Alumno reservante
    fecha_de_asistencia DATE NOT NULL,
    horario TIME NOT NULL,
    estado VARCHAR(20) DEFAULT 'reservado', -- 'reservado', 'cancelado'
    token_compartir VARCHAR(32) NOT NULL UNIQUE DEFAULT replace(gen_random_uuid()::text, '-', ''), -- Token secreto para compartir la reserva por link
    CONSTRAINT uq_reserva_cancha_fecha_hora UNIQUE (fk_espacio, fecha_de_asistencia, horario)
);
