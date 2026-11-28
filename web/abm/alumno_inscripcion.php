<?php
$base_path = '../';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/VisibilidadEntidades.php';

// Validar que sea Alumno
redirect_if_not_logged_in(['Alumno']);

$user = get_logged_user();
$error_msg = '';
$success_msg = '';
$_SESSION['csrf_inscripcion'] ??= bin2hex(random_bytes(32));
if ($_SERVER['REQUEST_METHOD']==='POST' && (!is_string($_POST['csrf_inscripcion']??null) || !hash_equals($_SESSION['csrf_inscripcion'],$_POST['csrf_inscripcion']))) {http_response_code(403);exit('Recargá el formulario de inscripción.');}

$pre_modulo_id = isset($_GET['modulo_id']) ? intval($_GET['modulo_id']) : 0;

// Cargar Modulos Activas para el selector
$modulos = [];
try {
    [$visibilidadSql, $visibilidadParametros] = VisibilidadEntidades::condicion($user, 'e');
    $stmt = $pdo->prepare("
        SELECT c.*, d.nombre as actividad_nombre, e.nombre as entidad_nombre,
               COALESCE(sub.edad_minima, cat.edad_minima, 0) as edad_min,
               COALESCE(sub.edad_maxima, cat.edad_maxima, 99) as edad_max
        FROM modulos c
        JOIN actividades d ON c.fk_actividad = d.id
        JOIN entidades e ON c.fk_entidad = e.id
        LEFT JOIN categoria cat ON c.fk_categoria = cat.id
        LEFT JOIN subcategorias sub ON c.fk_subcategoria = sub.id AND sub.estado = TRUE
        WHERE multipro_modulo_disponible(c.id) AND e.estado = TRUE AND $visibilidadSql
        ORDER BY e.nombre, d.nombre, c.nombre ASC
    ");
    $stmt->execute($visibilidadParametros);
    $modulos = $stmt->fetchAll();
} catch (PDOException $e) {}

// Cargar Menores del Usuario
$menores = [];
try {
    $stmt = $pdo->prepare("SELECT * FROM menores WHERE fk_usuario = ? ORDER BY nombre, apellido ASC");
    $stmt->execute([$user['id']]);
    $menores = $stmt->fetchAll();
} catch (PDOException $e) {}

// Procesar Inscripción
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'inscribirse') {
    $modulo_id = intval($_POST['modulo_id']);
    $inscribir_a = $_POST['inscribir_a']; // 'tutor' (el padre) o el ID del menor
    
    // Obtener detalles de la modulo y edad límite
    $modulo_sel = null;
    foreach ($modulos as $c) {
        if ($c['id'] == $modulo_id) {
            $modulo_sel = $c;
            break;
        }
    }
    
    if (!$modulo_sel) {
        $error_msg = 'El módulo seleccionado no existe o no está activo.';
    } else {
        // Obtener datos de la persona a inscribir
        $persona_nombre = '';
        $persona_nacimiento = '';
        $fk_usuario = null;
        $fk_menor = null;
        
        if ($inscribir_a == 'tutor') {
            $persona_nombre = $user['nombre'] . ' ' . $user['apellido'];
            $persona_nacimiento = $user['fecha_nacimiento'];
            $fk_usuario = $user['id'];
        } else {
            $menor_id = intval($inscribir_a);
            $menor_sel = null;
            foreach ($menores as $m) {
                if ($m['id'] == $menor_id) {
                    $menor_sel = $m;
                    break;
                }
            }
            if ($menor_sel) {
                $persona_nombre = $menor_sel['nombre'] . ' ' . $menor_sel['apellido'];
                $persona_nacimiento = $menor_sel['fecha_nacimiento'];
                $fk_menor = $menor_sel['id'];
            }
        }
        
        $conformidad_menor = ($_POST['conformidad_menor'] ?? '') === '1';
        if ($fk_menor !== null && !$conformidad_menor) {
            $error_msg = 'Para inscribir a un menor debés aceptar la conformidad de protección de datos personales.';
        } elseif (empty($persona_nacimiento)) {
            $error_msg = 'La persona seleccionada no tiene cargada su fecha de nacimiento.';
        } else {
            // Calcular edad
            $age = date_diff(date_create($persona_nacimiento), date_create('today'))->y;
            $edad_min = $modulo_sel['edad_min'];
            $edad_max = $modulo_sel['edad_max'];
            
            // Validar edad
            if ($age < $edad_min || $age > $edad_max) {
                $error_msg = "Error de Inscripción: $persona_nombre tiene $age años. Este módulo está permitido únicamente para edades entre $edad_min y $edad_max años.";
            } else {
                try {
                    $pdo->beginTransaction();$pdo->exec('SELECT pg_advisory_xact_lock(76730009)');
                    $vigente=$pdo->prepare("SELECT c.cupo_maximo FROM modulos c JOIN entidades e ON e.id=c.fk_entidad
                        WHERE c.id=? AND multipro_modulo_disponible(c.id) AND e.estado=TRUE
                          AND (e.tipo_entidad='publica' OR e.id=?) FOR SHARE OF c,e");
                    $vigente->execute([$modulo_id, (int)($user['fk_entidad'] ?? 0)]);$cupo_vigente=$vigente->fetchColumn();
                    if($cupo_vigente===false)throw new RuntimeException('El módulo ya no está disponible.');
                    // Verificar si ya está inscripto en esta modulo
                    $stmt_chk = $pdo->prepare("
                        SELECT COUNT(*) 
                        FROM inscripcion 
                        WHERE fk_modulo = ? AND (fk_usuario = ? OR fk_menor = ?) AND estado IN ('activo','suspendido')
                    ");
                    $stmt_chk->execute([$modulo_id, $fk_usuario, $fk_menor]);
                    $duplicado = $stmt_chk->fetchColumn();
                    
                    if ($duplicado > 0) {
                        $error_msg = "$persona_nombre ya se encuentra inscrito en este módulo.";
                    } else {
                        // Contar cupos activos actuales
                        $stmt_cnt = $pdo->prepare("
                            SELECT COUNT(*) 
                            FROM inscripcion 
                            WHERE fk_modulo = ? AND lista_espera = FALSE AND estado = 'activo'
                        ");
                        $stmt_cnt->execute([$modulo_id]);
                        $activos = $stmt_cnt->fetchColumn();
                        
                        $lista_espera = $activos >= (int)$cupo_vigente ? 1 : 0;
                        
                        // Insertar inscripción
                        $stmt_ins = $pdo->prepare("
                            INSERT INTO inscripcion (fk_modulo, fk_usuario, fk_menor, lista_espera, fecha_le, estado)
                            VALUES (?, ?, ?, ?, CASE WHEN ? = 1 THEN CURRENT_TIMESTAMP ELSE NULL END, 'activo')
                        ");
                        // SQLite no soporta boolean directamente, usamos 1 o 0
                        $stmt_ins->execute([$modulo_id, $fk_usuario, $fk_menor, $lista_espera, $lista_espera]);
                        
                        if ($lista_espera) {
                            $success_msg = "¡Inscripción registrada! Debido a que el cupo está completo, $persona_nombre ha sido ingresado a la <strong>LISTA DE ESPERA</strong> del módulo.";
                        } else {
                            $success_msg = "¡Inscripción completada con éxito! $persona_nombre se ha incorporado al módulo activo.";
                        }
                    }
                    $pdo->commit();
                } catch (Throwable $e) {
                    if($pdo->inTransaction())$pdo->rollBack();
                    $error_msg = 'Error al procesar la inscripción en la base de datos: ' . $e->getMessage();
                }
            }
        }
    }
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="container my-4">
    <div class="row justify-content-center">
        <div class="col-lg-8">
            <div class="poliba-container-card mt-0">
                <h2 class="section-title text-dark">Inscripción a Módulos</h2>
                <p class="text-center text-muted mb-4">Inscribite a módulos de actividades o anotá a los menores a tu cargo.</p>
                
                <?php if (!empty($error_msg)): ?>
                    <div class="alert alert-danger" role="alert">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i> <?= $error_msg; ?>
                    </div>
                <?php endif; ?>
                
                <?php if (!empty($success_msg)): ?>
                    <div class="alert alert-success p-4" role="alert" style="border-radius:12px;">
                        <h4 class="alert-heading fw-bold"><i class="bi bi-check-circle-fill me-2"></i>Inscripción Procesada</h4>
                        <p class="mb-3"><?= $success_msg; ?></p>
                        <hr>
                        <p class="mb-0">Podés ver el estado de la inscripción en <a href="../perfil.php" class="alert-link text-decoration-none">Mi Perfil</a>.</p>
                    </div>
                <?php endif; ?>

                <form action="alumno_inscripcion.php" method="POST">
                    <input type="hidden" name="action" value="inscribirse">
                    <input type="hidden" name="csrf_inscripcion" value="<?= htmlspecialchars($_SESSION['csrf_inscripcion']); ?>">
                    
                    <!-- 1. Seleccionar persona a inscribir (Basado en Sitemap elegir cuenta) -->
                    <div class="mb-4">
                        <label class="form-label fw-bold text-dark fs-5">1. ¿Quién se va a inscribir?</label>
                        <div class="row g-3">
                            <!-- Opción 1: Tutor/Usuario principal -->
                            <div class="col-md-6">
                                <div class="border rounded p-3 h-100 hover-shadow" style="cursor:pointer; position:relative;">
                                    <input class="form-check-input position-absolute" type="radio" name="inscribir_a" 
                                           id="radio_tutor" value="tutor" required checked style="top:15px; right:15px;">
                                    <label class="form-check-label w-100 h-100 d-block cursor-pointer" for="radio_tutor">
                                        <div class="fw-bold text-dark fs-5">Mi cuenta</div>
                                        <small class="text-muted d-block mt-1"><?= htmlspecialchars($user['nombre'] . ' ' . $user['apellido']); ?></small>
                                        <small class="text-muted d-block">Edad: <?= date_diff(date_create($user['fecha_nacimiento']), date_create('today'))->y; ?> años</small>
                                    </label>
                                </div>
                            </div>
                            
                            <!-- Opción 2: Menores a cargo -->
                            <?php foreach ($menores as $men): 
                                $men_age = date_diff(date_create($men['fecha_nacimiento']), date_create('today'))->y;
                            ?>
                                <div class="col-md-6">
                                    <div class="border rounded p-3 h-100 hover-shadow" style="cursor:pointer; position:relative;">
                                        <input class="form-check-input position-absolute" type="radio" name="inscribir_a" 
                                               id="radio_menor_<?= $men['id']; ?>" value="<?= $men['id']; ?>" required style="top:15px; right:15px;">
                                        <label class="form-check-label w-100 h-100 d-block cursor-pointer" for="radio_menor_<?= $men['id']; ?>">
                                            <div class="fw-bold text-dark fs-5"><?= htmlspecialchars($men['nombre']); ?> <span class="badge bg-secondary" style="font-size:0.7rem;">Menor</span></div>
                                            <small class="text-muted d-block mt-1">Relación: <?= htmlspecialchars($men['relacion']); ?></small>
                                            <small class="text-muted d-block">Edad: <?= $men_age; ?> años</small>
                                        </label>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    
                    <!-- 2. Seleccionar la modulo -->
                    <div class="mb-4">
                        <label class="form-label fw-bold text-dark fs-5">2. Seleccioná el Módulo de la Actividad</label>
                        <select name="modulo_id" class="form-select rounded-pill px-3" required>
                            <option value="">-- Elegir Módulo --</option>
                            <?php foreach ($modulos as $cl):
                                $selected = ($pre_modulo_id == $cl['id']) ? 'selected' : '';
                            ?>
                                <option value="<?= $cl['id']; ?>" <?= $selected; ?>>
                                    [<?= htmlspecialchars($cl['entidad_nombre']); ?>] <?= htmlspecialchars($cl['actividad_nombre']); ?> - <?= htmlspecialchars($cl['nombre']); ?> (Edades: <?= $cl['edad_min']; ?> a <?= $cl['edad_max']; ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <?php if (!empty($menores)): ?>
                        <div class="alert alert-info small" role="note">
                            <strong>Conformidad para inscripción de menores — Ley 25.326.</strong>
                            Si seleccionás un menor, sus datos serán tratados exclusivamente para gestionar la inscripción, la actividad, su seguridad y las comunicaciones relacionadas. Podés solicitar acceso, rectificación, actualización, supresión o confidencialidad ante la entidad responsable.
                        </div>
                        <div class="form-check mb-4">
                            <input class="form-check-input" type="checkbox" name="conformidad_menor" value="1" id="conformidad-menor-inscripcion">
                            <label class="form-check-label small" for="conformidad-menor-inscripcion">
                                Declaro ejercer la responsabilidad parental o tutela, o contar con autorización válida del representante legal, y presto conformidad para inscribir al menor seleccionado.
                            </label>
                        </div>
                    <?php endif; ?>

                    <div class="text-center mt-5 pt-3 border-top">
                        <button type="submit" class="poliba-btn px-5 py-2 fw-bold text-uppercase fs-5">Inscribirse</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<style>
/* Estilos interactivos locales para las tarjetas de selección de cuenta */
.cursor-pointer {
    cursor: pointer;
}
.hover-shadow {
    transition: all 0.3s ease;
}
.hover-shadow:hover {
    background-color: rgba(197, 216, 82, 0.15);
    border-color: var(--poliba-dark-blue) !important;
}
input[type="radio"]:checked + label {
    color: var(--poliba-dark-blue);
}
input[type="radio"]:checked {
    border-color: var(--poliba-dark-blue);
    background-color: var(--poliba-dark-blue);
}
input[type="radio"]:checked ~ label {
    font-weight: bold;
}
</style>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
