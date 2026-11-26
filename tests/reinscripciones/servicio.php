<?php
declare(strict_types=1);
require dirname(__DIR__, 2).'/web/includes/ServicioReinscripciones.php';

function ri(bool $condicion, string $mensaje): void
{
    if (!$condicion) throw new RuntimeException('FALLO_REINSCRIPCION: '.$mensaje);
}

$base = getenv('MULTIPRO_TEST_DB');
if (!is_string($base) || !preg_match('/^multipro_test_pagos_[0-9]{14}$/D', $base)) {
    throw new RuntimeException('La prueba sólo admite una base temporal de MultiPro.');
}
$pdo = new PDO(
    'pgsql:host=127.0.0.1;port=5433;dbname='.$base.';sslmode=disable',
    (string) getenv('MULTIPRO_TEST_USER'),
    (string) getenv('MULTIPRO_TEST_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$q = static function (string $sql, array $datos = []) use ($pdo): PDOStatement {
    $stmt = $pdo->prepare($sql); $stmt->execute($datos); return $stmt;
};

$publica = (int) $q("INSERT INTO entidades(nombre,direccion,horario_apertura,horario_cierre,tipo_entidad) VALUES('Entidad reinscripción','Prueba','00:00','23:59','publica') RETURNING id")->fetchColumn();
$privada = (int) $q("INSERT INTO entidades(nombre,direccion,horario_apertura,horario_cierre,tipo_entidad) VALUES('Entidad privada reinscripción','Prueba','00:00','23:59','privada') RETURNING id")->fetchColumn();
$actividad = (int) $q("INSERT INTO actividades(nombre,fk_entidad) VALUES('Actividad reinscripción',?) RETURNING id", [$publica])->fetchColumn();
$rolAlumno = (int) $q("SELECT id FROM roles WHERE lower(nombre)='alumno' LIMIT 1")->fetchColumn();
$rolProfesor = (int) $q("SELECT id FROM roles WHERE lower(nombre)='profesor' LIMIT 1")->fetchColumn();
$rolAdmin = (int) $q("SELECT id FROM roles WHERE lower(nombre)='administrador' LIMIT 1")->fetchColumn();
$crearUsuario = static function (string $nombre, string $dni, string $email, int $entidad, int $rol) use ($q): int {
    return (int) $q("INSERT INTO usuarios(nombre,apellido,dni,email,contrasena,fecha_nacimiento,fk_entidad,fk_rol) VALUES(?,'Prueba',?,?,'x','2000-01-01',?,?) RETURNING id", [$nombre,$dni,$email,$entidad,$rol])->fetchColumn();
};
$admin = $crearUsuario('Admin público','98110001','admin-reinscribe@example.invalid',$publica,$rolAdmin);
$adminPrivado = $crearUsuario('Admin privado','98110002','admin-privado-reinscribe@example.invalid',$privada,$rolAdmin);
$usuario = $crearUsuario('Alumno','98110003','reinscribe@example.invalid',$publica,$rolAlumno);
$ajeno = $crearUsuario('Alumno ajeno','98110004','ajeno-reinscribe@example.invalid',$publica,$rolAlumno);
$profesor = $crearUsuario('Profesor','98110005','profesor-reinscribe@example.invalid',$publica,$rolProfesor);
$nuevoUsuario = $crearUsuario('Alumno nuevo','98110006','nuevo-reinscribe@example.invalid',$publica,$rolAlumno);
$menor = (int) $q("INSERT INTO menores(nombre,apellido,dni,fecha_nacimiento,relacion,fk_usuario) VALUES('Menor','Reinscribe','98110007','2015-01-01','Hijo/a',?) RETURNING id", [$usuario])->fetchColumn();
$modulo = (int) $q("INSERT INTO modulos(nombre,descripcion,horario_inicio,horario_cierre,cupo_maximo,fk_usuario_profesor,fk_actividad,fk_entidad) VALUES('Módulo reinscripción','Prueba','10:00','11:00',3,?,?,?) RETURNING id", [$profesor,$actividad,$publica])->fetchColumn();
$adulto = (int) $q("INSERT INTO inscripcion(fk_modulo,fk_usuario,fecha,lista_espera,estado) VALUES(?,?,'2027-02-01',FALSE,'activo') RETURNING id", [$modulo,$usuario])->fetchColumn();
$infante = (int) $q("INSERT INTO inscripcion(fk_modulo,fk_menor,fecha,lista_espera,estado) VALUES(?,?,'2027-02-01',FALSE,'activo') RETURNING id", [$modulo,$menor])->fetchColumn();
$espera = (int) $q("INSERT INTO inscripcion(fk_modulo,fk_usuario,fecha,lista_espera,fecha_le,estado) VALUES(?,?,'2027-02-01',TRUE,'2027-02-01','activo') RETURNING id", [$modulo,$ajeno])->fetchColumn();

$servicio = new ServicioReinscripciones($pdo);
$antes = new DateTimeImmutable('2027-03-09 23:59:59', new DateTimeZone('America/Argentina/Buenos_Aires'));
$inicio = new DateTimeImmutable('2027-03-10 00:00:00', new DateTimeZone('America/Argentina/Buenos_Aires'));
$ultimo = new DateTimeImmutable('2027-03-29 23:59:59', new DateTimeZone('America/Argentina/Buenos_Aires'));
$vencida = new DateTimeImmutable('2027-03-30 00:00:00', new DateTimeZone('America/Argentina/Buenos_Aires'));

$servicio->configurarFecha($publica, $admin, '2027-03-10', $antes);
ri($q('SELECT reinscripcion_inicio FROM entidades WHERE id=?', [$publica])->fetchColumn() === '2027-03-10', 'administrador público configura su entidad');
$denegado = false; try { $servicio->configurarFecha($privada, $adminPrivado, '2027-03-10', $antes); } catch (RuntimeException) { $denegado = true; }
ri($denegado, 'administrador privado no puede configurar campaña');
ri(!$servicio->ventana('2027-03-10', $antes)['abierta'], 'no habilita antes de la fecha elegida');
ri($servicio->ventana('2027-03-10', $inicio)['abierta'], 'habilita al comenzar la fecha elegida');
ri($servicio->ventana('2027-03-10', $ultimo)['abierta'], 'mantiene veinte días completos');
ri(!$servicio->ventana('2027-03-10', $vencida)['abierta'], 'cierra al comenzar el día veintiuno');

$cambioBloqueado = false; try { $servicio->configurarFecha($publica, $admin, '2027-04-01', $inicio); } catch (RuntimeException) { $cambioBloqueado = true; }
ri($cambioBloqueado, 'fecha bloqueada una vez iniciada la campaña');
ri(!$servicio->confirmar($adulto, $ajeno, $inicio), 'rechaza inscripción ajena');
ri($servicio->confirmar($adulto, $usuario, $inicio), 'confirma adulto durante la ventana');
ri($servicio->confirmar($infante, $usuario, $ultimo), 'responsable confirma menor');
ri($q('SELECT reinscripcion_confirmada_para FROM inscripcion WHERE id=?', [$adulto])->fetchColumn() === '2027-03-10', 'registra la campaña confirmada');
$nuevo = (int) $q("INSERT INTO inscripcion(fk_modulo,fk_usuario,fecha,lista_espera,estado) VALUES(?,?,'2027-03-15',FALSE,'activo') RETURNING id", [$modulo,$nuevoUsuario])->fetchColumn();

$q('UPDATE inscripcion SET reinscripcion_confirmada_para=NULL WHERE id=?', [$infante]);
ri($servicio->darBajaVencidas($ultimo) === 0, 'no da de baja antes del vencimiento');
ri($servicio->darBajaVencidas($vencida) === 1, 'da de baja pendiente al vencer');
ri($q('SELECT estado FROM inscripcion WHERE id=?', [$infante])->fetchColumn() === 'baja', 'menor vencido queda de baja');
ri($q('SELECT estado FROM inscripcion WHERE id=?', [$espera])->fetchColumn() === 'activo', 'lista de espera no participa');
ri($q('SELECT estado FROM inscripcion WHERE id=?', [$nuevo])->fetchColumn() === 'activo', 'inscripción nueva durante campaña no reconfirma');
ri($servicio->darBaja($adulto, $usuario), 'alumno solicita baja inmediata');
ri((int) $q("SELECT count(*) FROM inscripcion WHERE fk_modulo=? AND estado='activo' AND lista_espera=FALSE", [$modulo])->fetchColumn() === 1, 'las bajas liberan los cupos y conservan inscripciones nuevas');
$segundaMismoAnio = false; try { $servicio->configurarFecha($publica, $admin, '2027-04-15', $vencida); } catch (RuntimeException) { $segundaMismoAnio = true; }
ri($segundaMismoAnio, 'impide una segunda campaña en el mismo año');
$servicio->configurarFecha($publica, $admin, '2028-03-10', $vencida);
ri($q('SELECT reinscripcion_inicio FROM entidades WHERE id=?', [$publica])->fetchColumn() === '2028-03-10', 'permite configurar la campaña del año siguiente');

$perfil = file_get_contents(dirname(__DIR__, 2).'/web/perfil.php');
ri(is_string($perfil) && str_contains($perfil, 'Campaña de Reinscripción') && str_contains($perfil, 'Confirmar Reinscripción') && str_contains($perfil, 'Baja Módulo'), 'perfil contiene configuración y acciones');
echo "REINSCRIPCION_CONFIGURABLE_OK admin_publico_adulto_menor_ventana_vencimiento_cupo\n";
