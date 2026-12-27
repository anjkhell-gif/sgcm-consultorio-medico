<?php
session_start();
require_once 'conexion.php';

require_once 'auth.php';
// Solo permitimos el acceso al rol 'admin', 'empleado', 'medico' y 'paciente'
restringirAcceso(['admin', 'empleado', 'paciente', 'medico']);

// El paciente solo puede consultar y modificar sus propias citas
$esPaciente = $_SESSION['rol'] === 'paciente';
$miId = (int) obtenerIdPaciente();
if ($esPaciente) {
    $c = (new Conexion())->getConnection();
    if (isset($_GET['doc'])) {
        $_GET['doc'] = pacienteActual($c)['documento'] ?? '';
    }
    $idPedido = $_POST['idCita'] ?? $_GET['editar_id'] ?? '';
    if ($idPedido !== '') {
        $s = $c->prepare("SELECT COUNT(*) FROM cita WHERE idCita = :c AND idPaciente = :p");
        $s->execute([':c' => $idPedido, ':p' => $miId]);
        if (!$s->fetchColumn()) {
            http_response_code(403);
            exit('No tiene permiso sobre esta cita.');
        }
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $_POST['idPaciente'] = $miId;
        $_POST['estado'] = 'Programada';
    }
}

// Una cita cancelada o cumplida no se puede volver a modificar
$idPedido = $_POST['idCita'] ?? $_GET['editar_id'] ?? '';
if ($idPedido !== '') {
    $s = (new Conexion())->getConnection()->prepare("SELECT estado FROM cita WHERE idCita = :c");
    $s->execute([':c' => $idPedido]);
    if (in_array($s->fetchColumn(), ['Cancelada', 'Cumplida'], true)) {
        header("Location: registrar_Cita.php?vista=consultar&cerrada=1");
        exit();
    }
}

// Horario de atención: de 6:00 a. m. a 7:00 p. m., cada 30 minutos
date_default_timezone_set('America/Bogota');

function horasDisponibles($db, $fecha, $idMedico, $idConsultorio, $idPaciente, $idCita) {
    $s = $db->prepare("SELECT fechaHora FROM cita
                       WHERE DATE(fechaHora) = :f AND estado <> 'Cancelada' AND idCita <> :c
                             AND (idMedico = :m OR idConsultorio = :co OR idPaciente = :p)");
    $s->execute([':f' => $fecha, ':c' => (int) $idCita, ':m' => (int) $idMedico,
                 ':co' => (int) $idConsultorio, ':p' => (int) $idPaciente]);
    $ocupadas = array_map('strtotime', $s->fetchAll(PDO::FETCH_COLUMN));

    $libres = [];
    for ($h = strtotime("$fecha 06:00"); $h <= strtotime("$fecha 19:00"); $h += 1800) {
        if ($h <= time()) continue;
        foreach ($ocupadas as $o) {
            if (abs($o - $h) < 1800) continue 2;
        }
        $libres[] = date('H:i', $h);
    }
    return $libres;
}

if (isset($_GET['horas'])) {
    header('Content-Type: application/json');
    $fecha = $_GET['fecha'] ?? '';
    echo json_encode(preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)
        ? horasDisponibles((new Conexion())->getConnection(), $fecha, $_GET['medico'] ?? 0,
                           $_GET['consultorio'] ?? 0, $_GET['paciente'] ?? 0, $_GET['cita'] ?? 0)
        : []);
    exit();
}

// ---------------------------------------------------------
// RESPUESTA AJAX PARA BÚSQUEDA DE PACIENTE POR DOCUMENTO
// ---------------------------------------------------------
if (isset($_GET['action']) && $_GET['action'] === 'buscar_paciente_doc') {
    if (ob_get_length()) ob_clean();
    header('Content-Type: application/json; charset=utf-8');
    
    $doc = trim($_GET['doc'] ?? '');
    
    if (!empty($doc)) {
        try {
            $database = new Conexion();
            $db = $database->getConnection();
            
            $query = "SELECT * FROM paciente WHERE documento = :doc LIMIT 1";
            $stmtP = $db->prepare($query);
            $stmtP->execute([':doc' => $doc]);
            $paciente = $stmtP->fetch(PDO::FETCH_ASSOC);
            
            if ($paciente) {
                $idP = $paciente['idPaciente'] ?? $paciente['id_paciente'] ?? $paciente['id'] ?? '';
                $nombreP = $paciente['nombre'] ?? '';
                $apellidoP = $paciente['apellido'] ?? '';
                $nombreCompleto = trim($nombreP . ' ' . $apellidoP);
                $docResp = $paciente['documento'] ?? $doc;

                echo json_encode([
                    'success' => true,
                    'id' => $idP,
                    'nombre' => $nombreCompleto,
                    'documento' => $docResp
                ]);
            } else {
                echo json_encode([
                    'success' => false, 
                    'message' => 'No existe un paciente registrado con el documento ' . htmlspecialchars($doc)
                ]);
            }
        } catch (PDOException $e) {
            echo json_encode([
                'success' => false, 
                'message' => 'Error al consultar la base de datos: ' . $e->getMessage()
            ]);
        }
    } else {
        echo json_encode(['success' => false, 'message' => 'Ingrese un número de documento.']);
    }
    exit;
}

$mensajeExito = "";
$mensajeError = "";
$database = new Conexion();
$db = $database->getConnection();

$vistaActual = $_GET['vista'] ?? 'registrar'; 

// ---------------------------------------------------------
// 1. PROCESAR ACCIONES (POST: GUARDAR / CANCELAR)
// ---------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';

    if ($accion === 'guardar_cita') {
        $idCita = $_POST['idCita'] ?? '';
        $idPaciente = $_POST['idPaciente'] ?? '';
        $tipoCita = $_POST['tipoCita'] ?? '';
        $idMedico = $_POST['idMedico'] ?? '';
        $idConsultorio = !empty($_POST['idConsultorio']) ? $_POST['idConsultorio'] : null;
        $fechaHoraNueva = $_POST['fechaHora'] ?? '';
        $motivo = trim($_POST['motivo'] ?? '');
        $estado = $_POST['estado'] ?? 'Programada';

        // La hora debe estar libre (salvo que al editar no se haya cambiado)
        $errorHora = '';
        $momento = strtotime($fechaHoraNueva);
        if ($momento) {
            $sinCambio = false;
            if (!empty($idCita)) {
                $s = $db->prepare("SELECT fechaHora FROM cita WHERE idCita = :c");
                $s->execute([':c' => $idCita]);
                $sinCambio = strtotime((string) $s->fetchColumn()) === $momento;
            }
            if (!$sinCambio && !in_array(date('H:i', $momento),
                    horasDisponibles($db, date('Y-m-d', $momento), $idMedico, $idConsultorio, $idPaciente, $idCita), true)) {
                $errorHora = 'La hora elegida no está disponible. Seleccione otra.';
            }
        }

        if ($errorHora) {
            $mensajeError = $errorHora;
        } elseif (!empty($idPaciente) && !empty($idMedico) && !empty($fechaHoraNueva)) {
            try {
                $db->beginTransaction();

                $esEdicion = !empty($idCita);
                $fechaHoraAntigua = null;
                $contadorReprogramaciones = 0;

                if ($esEdicion) {
                    // 1. Obtener la fecha anterior y el contador actual de reprogramaciones
                    $stmtCheck = $db->prepare("SELECT fechaHora, contador_reprogramaciones FROM cita WHERE idCita = :idCita");
                    $stmtCheck->execute([':idCita' => $idCita]);
                    $datosCitaActual = $stmtCheck->fetch(PDO::FETCH_ASSOC);
                    
                    if ($datosCitaActual) {
                        $fechaHoraAntigua = $datosCitaActual['fechaHora'];
                        $contadorReprogramaciones = (int)($datosCitaActual['contador_reprogramaciones'] ?? 0);
                    }
                    
                    $limitePermitido = 2; // Límite máximo de modificaciones permitidas

                    // 2. Validar si ya alcanzó o superó el límite
                    if ($contadorReprogramaciones >= $limitePermitido) {
                        $queryCancelAuto = "UPDATE cita 
                                            SET estado = 'Cancelada', 
                                                motivo = CONCAT(COALESCE(motivo,''), ' [Cancelada automáticamente: Límite de reprogramaciones excedido]') 
                                            WHERE idCita = :idCita";
                        $stmtCA = $db->prepare($queryCancelAuto);
                        $stmtCA->execute([':idCita' => $idCita]);

                        // Es importante hacer commit de esta cancelación automática antes de salir
                        $db->commit();

                        // Redirección informando el bloqueo por límite excedido
                        header("Location: registrar_Cita.php?vista=consultar&error_limite=1&id_cita=" . $idCita);
                        exit();
                    }

                    // 3. Actualizar la cita e incrementar el contador en 1
                    $query = "UPDATE cita 
                              SET idPaciente = :idPaciente, idMedico = :idMedico, idConsultorio = :idConsultorio, 
                                  fechaHora = :fechaHora, motivo = :motivo, estado = :estado,
                                  contador_reprogramaciones = contador_reprogramaciones + 1 
                              WHERE idCita = :idCita";
                    $stmt = $db->prepare($query);
                    $stmt->bindParam(':idCita', $idCita);
                } else {
                    // Inserción de una nueva cita (inicia con 0 reprogramaciones)
                    $query = "INSERT INTO cita (idPaciente, idMedico, idConsultorio, fechaHora, motivo, estado, contador_reprogramaciones) 
                              VALUES (:idPaciente, :idMedico, :idConsultorio, :fechaHora, :motivo, :estado, 0)";
                    $stmt = $db->prepare($query);
                }

                $stmt->bindParam(':idPaciente', $idPaciente);
                $stmt->bindParam(':idMedico', $idMedico);
                
                if ($idConsultorio !== null) {
                    $stmt->bindParam(':idConsultorio', $idConsultorio);
                } else {
                    $stmt->bindValue(':idConsultorio', null, PDO::PARAM_NULL);
                }

                $stmt->bindParam(':fechaHora', $fechaHoraNueva);
                $stmt->bindParam(':motivo', $motivo);
                
                if ($esEdicion) {
                    $stmt->bindParam(':estado', $estado);
                } else {
                    $stmt->bindValue(':estado', 'Programada');
                }

                if ($stmt->execute()) {
                    // 4. Si es una modificación y la fecha cambió, registramos en 'historial_reprogramaciones'
                    if ($esEdicion && $fechaHoraAntigua !== $fechaHoraNueva) {
                        $queryHistorial = "INSERT INTO historial_reprogramaciones (idCita, fecha_anterior, fecha_nueva, reprogramado_por, motivo_cambio) 
                                           VALUES (:idCita, :fAnterior, :fNueva, :idUsuario, :motivo)";
                        $stmtHist = $db->prepare($queryHistorial);
                        $stmtHist->execute([
                            ':idCita' => $idCita,
                            ':fAnterior' => $fechaHoraAntigua,
                            ':fNueva' => $fechaHoraNueva,
                            ':idUsuario' => $_SESSION['idUsuario'] ?? null,
                            ':motivo' => ($motivo !== '' ? $motivo : 'Reprogramación de cita')
                        ]);
                    }

                    // 2. CONFIRMAR LA TRANSACCIÓN (COMMIT) SI TODO SALIÓ BIEN
                    $db->commit();

                    // Obtenemos el nombre del paciente para pasarlo por URL a la ventana emergente
                    $stmtNom = $db->prepare("SELECT CONCAT(nombre, ' ', apellido) AS nombre_completo FROM paciente WHERE idPaciente = :id");
                    $stmtNom->execute([':id' => $idPaciente]);
                    $datosPac = $stmtNom->fetch(PDO::FETCH_ASSOC);
                    $nombrePacienteStr = $datosPac ? $datosPac['nombre_completo'] : 'Paciente';

                    $formatoFecha = date('d/m/Y H:i', strtotime($fechaHoraNueva));

                    // Redirección con parámetros de éxito para activar el modal en la vista de consulta
                    header("Location: registrar_Cita.php?vista=consultar&exito_cita=1&paciente=" . urlencode($nombrePacienteStr) . "&tipo=" . urlencode($tipoCita) . "&fecha=" . urlencode($formatoFecha));
                    exit();
                } else {
                    // Si falla la ejecución de la sentencia principal, revertimos
                    $db->rollBack();
                    $mensajeError = "No se pudo procesar la cita. Intente de nuevo.";
                }
            } catch (PDOException $e) {
                // 3. REVERTIR CAMBIOS EN CASO DE ERROR (ROLLBACK)
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                $mensajeError = "Error en base de datos: " . $e->getMessage();
            }
        } else {
            $mensajeError = "Por favor complete todos los campos obligatorios (*).";
        }
    }

    if ($accion === 'cancelar_cita') {
        $idCitaCancelar = $_POST['idCita'] ?? '';
        $motivoCancelacion = $_POST['motivo_cancelacion'] ?? '';

        if (!empty($idCitaCancelar)) {
            try {
                $query = "UPDATE cita SET estado = 'Cancelada', motivo = CONCAT(COALESCE(motivo,''), ' [Cancelada: ', :motivoC, ']') WHERE idCita = :idCita";
                $stmt = $db->prepare($query);
                $stmt->bindParam(':motivoC', $motivoCancelacion);
                $stmt->bindParam(':idCita', $idCitaCancelar);
                if ($stmt->execute()) {
                    $mensajeExito = "La cita fue cancelada exitosamente.";
                    $vistaActual = 'consultar';
                }
            } catch (PDOException $e) {
                $mensajeError = "Error al cancelar la cita: " . $e->getMessage();
            }
        }
    }
}

// ---------------------------------------------------------
// 2. CONSULTAS Y BÚSQUEDAS DE CITAS PROGRAMADAS
// ---------------------------------------------------------
$busqueda = trim($_GET['busqueda'] ?? '');
if ($esPaciente) {
    // El paciente ve sus citas sin tener que buscarlas
    $busqueda = pacienteActual($db)['documento'] ?? '';
}
$citasEncontradas = [];
$citaEditar = null;

if (!empty($_GET['editar_id'])) {
    $idEdit = $_GET['editar_id'];
    $stmtE = $db->prepare("SELECT c.*, m.especialidad AS esp_medico FROM cita c LEFT JOIN medico m ON c.idMedico = m.idMedico WHERE c.idCita = :id");
    $stmtE->execute([':id' => $idEdit]);
    $citaEditar = $stmtE->fetch(PDO::FETCH_ASSOC);
    $vistaActual = 'registrar';
}

if ($vistaActual === 'consultar' && !empty($busqueda)) {
    try {
        $querySearch = "SELECT c.*, 
                            p.nombre AS nombre_p, p.apellido AS apellido_p, p.documento AS doc_p,
                            u.nombre AS nombre_m, u.apellido AS apellido_m, m.especialidad AS esp_m,
                            co.numeroConsultorio AS num_consultorio
                        FROM cita c
                        INNER JOIN paciente p ON c.idPaciente = p.idPaciente
                        INNER JOIN medico m ON c.idMedico = m.idMedico
                        INNER JOIN usuario u ON m.idUsuario = u.idUsuario
                        LEFT JOIN consultorio co ON c.idConsultorio = co.idConsultorio
                        WHERE (p.documento LIKE :b OR c.idCita = :b_exact)
                        AND c.estado = 'Programada'
                        " . ($esPaciente ? " AND c.idPaciente = $miId " : "") . "
                        ORDER BY c.fechaHora ASC";
        $stmtS = $db->prepare($querySearch);
        $stmtS->bindValue(':b', "%$busqueda%");
        $stmtS->bindValue(':b_exact', $busqueda);
        $stmtS->execute();
        $citasEncontradas = $stmtS->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $mensajeError = "Error al realizar la búsqueda: " . $e->getMessage();
    }
}

// ---------------------------------------------------------
// 3. CARGAR CATÁLOGOS DE DATOS
// ---------------------------------------------------------
try {
    $pacientesList = $db->query("SELECT * FROM paciente " . ($esPaciente ? "WHERE idPaciente = $miId " : "") . "ORDER BY nombre ASC")->fetchAll(PDO::FETCH_ASSOC) ?? [];
} catch (PDOException $e) {
    $pacientesList = [];
}

try {
    $queryMedicos = "SELECT m.idMedico, m.especialidad, u.nombre, u.apellido 
                     FROM medico m 
                     INNER JOIN usuario u ON m.idUsuario = u.idUsuario 
                     ORDER BY u.nombre ASC";
    $medicosList = $db->query($queryMedicos)->fetchAll(PDO::FETCH_ASSOC) ?? [];
} catch (PDOException $e) {
    $medicosList = [];
}

try {
    $consultoriosList = $db->query("SELECT * FROM consultorio ORDER BY 1 ASC")->fetchAll(PDO::FETCH_ASSOC) ?? [];
} catch (PDOException $e) {
    $consultoriosList = [];
}

$especialidadesList = array_unique(array_filter(array_column($medicosList, 'especialidad')));
sort($especialidadesList);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestión de Citas - SGCM</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" />
    <style>
        .tabs-container { display: flex; gap: 10px; margin-bottom: 20px; }
        .tab-btn { padding: 10px 20px; border: none; border-radius: 5px; cursor: pointer; text-decoration: none; font-weight: bold; display: inline-flex; align-items: center; gap: 8px; }
        .tab-btn.active { background-color: #00a896; color: white; }
        .tab-btn.inactive { background-color: #f0f0f0; color: #333; }
        .table-custom { width: 100%; border-collapse: collapse; margin-top: 15px; }
        .table-custom th, .table-custom td { border: 1px solid #ddd; padding: 10px; text-align: left; }
        .table-custom th { background-color: #f4f6f8; }
        .badge { padding: 4px 8px; border-radius: 4px; font-size: 0.85em; font-weight: bold; }
        .badge-prog { background-color: #e3f2fd; color: #0d47a1; }
        .doc-search-box { display: flex; gap: 10px; align-items: center; }
        .doc-search-box input { flex: 1; padding: 8px; border: 1px solid #ccc; border-radius: 4px; }
        .btn-search-doc { background-color: #00a896; color: white; border: none; padding: 8px 15px; border-radius: 4px; cursor: pointer; display: flex; align-items: center; gap: 5px; font-weight: bold; }
        .btn-search-doc:hover { background-color: #008f80; }
        .search-msg { font-size: 0.85em; margin-top: 5px; font-weight: bold; }
    </style>
</head>
<body>
    <div class="main-container">
        <!-- Sidebar -->
        <aside class="sidebar">
            <div class="sidebar-top">
                <span class="material-symbols-outlined icon-cross">add_circle</span>
            </div>
            <?php mostrarMenu(); ?>
            <div class="sidebar-bottom">
                <a href="logout.php" class="nav-item"><span class="material-symbols-outlined">logout</span><span class="nav-text">Salir</span></a>
            </div>
        </aside>

        <main class="content-area">
            <?php mostrarUsuario(); ?>

            <section class="dashboard-content">
                <?php if (!empty($mensajeExito)): ?>
                    <div style="color: #155724; background-color: #d4edda; padding: 12px; border-radius: 5px; margin-bottom: 15px;">
                        <?php echo htmlspecialchars($mensajeExito); ?>
                    </div>
                <?php endif; ?>
                <?php if (!empty($mensajeError)): ?>
                    <div style="color: #721c24; background-color: #f8d7da; padding: 12px; border-radius: 5px; margin-bottom: 15px;">
                        <?php echo htmlspecialchars($mensajeError); ?>
                    </div>
                <?php endif; ?>

                <!-- Pestañas -->
                <div class="tabs-container">
                    <a href="registrar_Cita.php?vista=registrar" class="tab-btn <?php echo $vistaActual === 'registrar' ? 'active' : 'inactive'; ?>">
                        <span class="material-symbols-outlined">person_add</span>
                        <?php echo $citaEditar ? 'Modificar Cita' : 'Registrar Nueva Cita'; ?>
                    </a>
                    <a href="registrar_Cita.php?vista=consultar" class="tab-btn <?php echo $vistaActual === 'consultar' ? 'active' : 'inactive'; ?>">
                        <span class="material-symbols-outlined">search</span> Consultar / Modificar Cita
                    </a>
                </div>

                <div class="card-container">
                    <?php if ($vistaActual === 'registrar'): ?>
                        <h2><?php echo $citaEditar ? 'Editar Cita Médica #' . $citaEditar['idCita'] : 'Registrar Nueva Cita Médica'; ?></h2>
                        <br>
                        <form action="registrar_Cita.php?vista=registrar" method="POST">
                            <input type="hidden" name="accion" value="guardar_cita">
                            <input type="hidden" name="idCita" value="<?php echo $citaEditar['idCita'] ?? ''; ?>">

                            <?php if (!$esPaciente): ?>
                            <!-- Búsqueda rápida por documento -->
                            <div class="form-group" style="background-color: #f8f9fa; padding: 15px; border-radius: 6px; border: 1px solid #e9ecef; margin-bottom: 15px;">
                                <label for="doc_paciente_buscar" style="font-weight: bold; color: #00a896;">
                                    <span class="material-symbols-outlined" style="vertical-align: middle; font-size: 18px;">badge</span> Buscar Paciente por Documento
                                </label>
                                <div class="doc-search-box" style="margin-top: 5px;">
                                    <input type="text" id="doc_paciente_buscar" placeholder="Ingrese número de documento...">
                                    <button type="button" class="btn-search-doc" onclick="buscarPacientePorDoc()">
                                        <span class="material-symbols-outlined">search</span> Buscar
                                    </button>
                                </div>
                                <div id="msg_doc_search" class="search-msg"></div>
                            </div>

                            <?php endif; ?>

                            <!-- Paciente -->
                            <div class="form-group">
                                <label for="idPaciente">Paciente *</label>
                                <select id="idPaciente" name="idPaciente" required>
                                    <option value="">-- Seleccionar Paciente --</option>
                                    <?php foreach ($pacientesList as $p): 
                                        $idP = $p['idPaciente'] ?? $p['id_paciente'] ?? $p['id'] ?? '';
                                        $nombreP = ($p['nombre'] ?? '') . ' ' . ($p['apellido'] ?? '');
                                        $docP = $p['documento'] ?? '';
                                        $selected = (($citaEditar && $citaEditar['idPaciente'] == $idP) || $esPaciente) ? 'selected' : '';
                                    ?>
                                        <option value="<?php echo htmlspecialchars($idP); ?>" data-doc="<?php echo htmlspecialchars($docP); ?>" <?php echo $selected; ?>>
                                            <?php echo htmlspecialchars($nombreP . ($docP ? ' (' . $docP . ')' : '')); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <br>

                            <!-- Especialidad -->
                            <div class="form-group">
                                <label for="tipoCita">Tipo de Cita / Especialidad *</label>
                                <select id="tipoCita" name="tipoCita" required onchange="filtrarMedicosYConsultorios()">
                                    <option value="">-- Seleccionar Tipo / Especialidad --</option>
                                    <?php foreach ($especialidadesList as $esp): 
                                        $selectedEsp = ($citaEditar && isset($citaEditar['esp_medico']) && $citaEditar['esp_medico'] === $esp) ? 'selected' : '';
                                    ?>
                                        <option value="<?php echo htmlspecialchars($esp); ?>" <?php echo $selectedEsp; ?>>
                                            <?php echo htmlspecialchars($esp); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <br>

                            <!-- Médico -->
                            <div class="form-group">
                                <label for="idMedico">Médico *</label>
                                <select id="idMedico" name="idMedico" required>
                                    <option value="">-- Seleccionar Médico --</option>
                                    <?php foreach ($medicosList as $m): 
                                        $idM = $m['idMedico'] ?? '';
                                        $nombreM = trim(($m['nombre'] ?? '') . ' ' . ($m['apellido'] ?? ''));
                                        if (empty($nombreM)) $nombreM = "Dr. Asignado (#$idM)";
                                        $espM = $m['especialidad'] ?? '';
                                        $selected = ($citaEditar && $citaEditar['idMedico'] == $idM) ? 'selected' : '';
                                    ?>
                                        <option value="<?php echo htmlspecialchars($idM); ?>" data-especialidad="<?php echo htmlspecialchars($espM); ?>" <?php echo $selected; ?>>
                                            <?php echo htmlspecialchars($nombreM . ($espM ? ' (' . $espM . ')' : '')); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <br>

                            <!-- Consultorio -->
                            <div class="form-group">
                                <label for="idConsultorio">Consultorio</label>
                                <select id="idConsultorio" name="idConsultorio">
                                    <option value="">-- Seleccionar Consultorio --</option>
                                    <?php foreach ($consultoriosList as $c): 
                                        $idC = $c['idConsultorio'] ?? '';
                                        $numC = $c['numeroConsultorio'] ?? 'N/A';
                                        $espC = $c['tipo'] ?? '';
                                        $selected = ($citaEditar && $citaEditar['idConsultorio'] == $idC) ? 'selected' : '';
                                    ?>
                                        <option value="<?php echo htmlspecialchars($idC); ?>" data-especialidad="<?php echo htmlspecialchars($espC); ?>" <?php echo $selected; ?>>
                                            <?php echo htmlspecialchars('Consultorio ' . $numC . ($espC ? ' (' . $espC . ')' : '')); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <br>

                            <!-- Fecha y Hora -->
                            <?php $momentoActual = $citaEditar ? strtotime($citaEditar['fechaHora']) : null; ?>
                            <div class="form-group">
                                <label for="fechaCita">Fecha de la Cita *</label>
                                <input type="date" id="fechaCita" min="<?php echo date('Y-m-d'); ?>"
                                       value="<?php echo $momentoActual ? date('Y-m-d', $momentoActual) : ''; ?>" required>
                            </div>
                            <div class="form-group">
                                <label for="horaCita">Hora disponible *</label>
                                <select id="horaCita" data-actual="<?php echo $momentoActual ? date('H:i', $momentoActual) : ''; ?>" required>
                                    <option value="">-- Seleccione primero la fecha y el médico --</option>
                                </select>
                                <input type="hidden" id="fechaHora" name="fechaHora">
                            </div>
                            <br>

                            <?php if ($citaEditar && !$esPaciente): ?>
                            <div class="form-group">
                                <label for="estado">Estado de la Cita</label>
                                <select id="estado" name="estado">
                                    <option value="Programada" <?php echo $citaEditar['estado'] === 'Programada' ? 'selected' : ''; ?>>Programada</option>
                                    <option value="Cumplida" <?php echo $citaEditar['estado'] === 'Cumplida' ? 'selected' : ''; ?>>Cumplida</option>
                                    <option value="Cancelada" <?php echo $citaEditar['estado'] === 'Cancelada' ? 'selected' : ''; ?>>Cancelada</option>
                                </select>
                            </div>
                            <br>
                            <?php endif; ?>

                            <!-- Motivo -->
                            <div class="form-group">
                                <label for="motivo">Observaciones / Motivo de Consulta</label>
                                <textarea id="motivo" name="motivo" rows="3"><?php echo htmlspecialchars($citaEditar['motivo'] ?? ''); ?></textarea>
                            </div>
                            <br>

                            <button type="submit" class="btn-accent">
                                <span class="material-symbols-outlined">save</span>
                                <?php echo $citaEditar ? 'Actualizar Cita' : 'Programar Cita'; ?>
                            </button>
                            <a href="registrar_Cita.php?vista=consultar" class="btn-secondary" style="margin-left: 10px; text-decoration: none;">Cancelar</a>
                        </form>

                    <?php else: ?>
                        <!-- VISTA CONSULTAR CITAS PROGRAMADAS -->
                        <h2>Consultar Citas Programadas por Documento</h2>
                        <br>
                        <form action="registrar_Cita.php" method="GET" style="display: flex; gap: 10px;">
                            <input type="hidden" name="vista" value="consultar">
                            <input type="text" name="busqueda" style="flex: 1; padding: 10px; border: 1px solid #ccc; border-radius: 5px;" 
                                   placeholder="Ingrese Número de Documento del Paciente o ID de Cita..." value="<?php echo htmlspecialchars($busqueda); ?>" required>
                            <button type="submit" class="btn-accent" style="display: flex; align-items: center; gap: 5px;">
                                <span class="material-symbols-outlined">search</span> Buscar Cita
                            </button>
                        </form>

                        <?php if (!empty($busqueda)): ?>
                            <br>
                            <h3>Citas Programadas Encontradas:</h3>
                            <?php if (count($citasEncontradas) > 0): ?>
                                <table class="table-custom">
                                    <thead>
                                        <tr>
                                            <th>ID</th>
                                            <th>Paciente</th>
                                            <th>Médico</th>
                                            <th>Fecha y Hora</th>
                                            <th>Consultorio</th>
                                            <th>Estado</th>
                                            <th>Acciones</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($citasEncontradas as $cita): ?>
                                            <tr>
                                                <td>#<?php echo $cita['idCita']; ?></td>
                                                <td><?php echo htmlspecialchars($cita['nombre_p'] . ' ' . $cita['apellido_p']); ?><br><small>Doc: <?php echo htmlspecialchars($cita['doc_p']); ?></small></td>
                                                <td><?php echo htmlspecialchars($cita['nombre_m'] . ' ' . $cita['apellido_m']); ?><br><small><?php echo htmlspecialchars($cita['esp_m']); ?></small></td>
                                                <td><?php echo date('d/m/Y H:i', strtotime($cita['fechaHora'])); ?></td>
                                                <td><?php echo $cita['num_consultorio'] ? 'Cons. ' . htmlspecialchars($cita['num_consultorio']) : 'N/A'; ?></td>
                                                <td>
                                                    <span class="badge badge-prog">
                                                        <?php echo htmlspecialchars($cita['estado']); ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <a href="registrar_Cita.php?editar_id=<?php echo $cita['idCita']; ?>" style="color: #00a896; font-weight: bold; text-decoration: none; margin-right: 15px;">Modificar</a>
                                                    <a href="javascript:void(0)" onclick="cancelarCita(<?php echo $cita['idCita']; ?>)" style="color: #d9534f; font-weight: bold; text-decoration: none;">Cancelar</a>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            <?php else: ?>
                                <p style="margin-top: 15px; color: #666;">No se encontraron citas en estado programado para la búsqueda ingresada.</p>
                            <?php endif; ?>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </section>
        </main>
    </div>

    <!-- Formulario Oculto para Cancelación -->
    <form id="formCancelar" action="registrar_Cita.php" method="POST" style="display:none;">
        <input type="hidden" name="accion" value="cancelar_cita">
        <input type="hidden" name="idCita" id="cancelar_idCita">
        <input type="hidden" name="motivo_cancelacion" id="cancelar_motivo">
    </form>

<!-- VENTANA EMERGENTE (MODAL DE CITA PROGRAMADA CON ÉXITO) -->
<div id="modalCitaExito" class="modal" style="display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.5);">
    <div class="modal-content" style="background-color: #fff; margin: 12% auto; padding: 25px; border-radius: 8px; width: 450px; text-align: center; box-shadow: 0 4px 15px rgba(0,0,0,0.3);">
        <span class="material-symbols-outlined" style="font-size: 48px; color: #00a896;">event_available</span>
        <h3 style="color: #00a896; margin-top: 10px;">¡Cita Programada con Éxito!</h3>
        <br>
        <div id="contenidoMensajeCita" style="font-size: 1rem; color: #333; line-height: 1.6; text-align: left; background-color: #f8f9fa; padding: 15px; border-radius: 6px; border-left: 4px solid #00a896;">
            <!-- El texto dinámico se inyectará aquí -->
        </div>
        <br>
        <button type="button" onclick="cerrarModalCitaExito()" class="btn-accent" style="padding: 10px 20px; background-color: #00a896; color: white; border: none; border-radius: 5px; cursor: pointer; font-weight: 500; width: 100%;">Entendido</button>
    </div>
</div>

<!-- VENTANAS EMERGENTES DE LA POLÍTICA DE REPROGRAMACIÓN -->
<?php
$usadas = (int) ($citaEditar['contador_reprogramaciones'] ?? 0);
$excedida = isset($_GET['error_limite']);
$avisos = [];
if ($excedida) {
    $avisos = ['Cita cancelada', 'Su cita ha sido cancelada por exceso de reprogramaciones. Debe programar una nueva cita.'];
} elseif (isset($_GET['cerrada'])) {
    $avisos = ['Cita cerrada', 'Esta cita está cancelada o cumplida y no se puede modificar. Programe una nueva cita.'];
} elseif ($vistaActual === 'registrar' && !isset($_GET['exito_cita'])) {
    $texto = "Cada cita permite máximo 2 modificaciones. Al intentar la tercera, la cita se cancela. Modificaciones realizadas: $usadas de 2.";
    if ($usadas >= 2) $texto .= " Atención: si guarda otro cambio, la cita será cancelada.";
    $avisos = ['Política de reprogramación', $texto];
}
if ($avisos): ?>
<div id="modalPolitica" role="dialog" aria-modal="true" style="position: fixed; z-index: 1100; inset: 0; background: rgba(0,0,0,0.5);">
    <div style="background: #fff; color: #333; margin: 15vh auto; padding: 25px; border-radius: 8px; width: 90%; max-width: 450px; text-align: center; box-sizing: border-box;">
        <h3 style="color: <?php echo $excedida ? '#d9534f' : '#00a896'; ?>;"><?php echo $avisos[0]; ?></h3>
        <p style="margin: 15px 0; line-height: 1.5;"><?php echo $avisos[1]; ?></p>
        <?php if ($excedida || isset($_GET['cerrada'])): ?>
            <a href="registrar_Cita.php?vista=registrar" class="btn-accent" style="text-decoration: none;">Programar nueva cita</a>
        <?php else: ?>
            <button type="button" class="btn-accent" onclick="document.getElementById('modalPolitica').remove()">Entendido</button>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<!-- SCRIPT UNIFICADO (Contiene toda tu lógica de negocio y los modales sin duplicados) -->
<script>
// 1. Funciones de Búsqueda y Filtrado
function buscarPacientePorDoc() {
    const inputDoc = document.getElementById('doc_paciente_buscar');
    const msgBox = document.getElementById('msg_doc_search');
    const selectPaciente = document.getElementById('idPaciente');
    const doc = inputDoc.value.trim();

    if (!doc) {
        msgBox.style.color = '#d9534f';
        msgBox.textContent = 'Por favor, ingrese un número de documento.';
        return;
    }

    let encontradoEnSelect = false;
    for (let i = 0; i < selectPaciente.options.length; i++) {
        const opt = selectPaciente.options[i];
        const docAttribute = opt.getAttribute('data-doc') || '';
        const textContent = opt.textContent || '';
        
        if ((docAttribute && docAttribute === doc) || textContent.includes(`(${doc})`)) {
            selectPaciente.value = opt.value;
            cargarHoras();
            msgBox.style.color = '#155724';
            msgBox.textContent = `✓ Paciente seleccionado: ${opt.textContent}`;
            encontradoEnSelect = true;
            break;
        }
    }

    if (!encontradoEnSelect) {
        msgBox.style.color = '#00a896';
        msgBox.textContent = 'Consultando base de datos...';

        fetch(`registrar_Cita.php?action=buscar_paciente_doc&doc=${encodeURIComponent(doc)}`)
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    selectPaciente.value = data.id;
                    if (selectPaciente.value == data.id) {
                        msgBox.style.color = '#155724';
                        msgBox.textContent = `✓ Paciente encontrado: ${data.nombre} (Doc: ${data.documento})`;
                    } else {
                        const newOption = document.createElement('option');
                        newOption.value = data.id;
                        newOption.textContent = `${data.nombre} (${data.documento})`;
                        newOption.setAttribute('data-doc', data.documento);
                        selectPaciente.appendChild(newOption);
                        selectPaciente.value = data.id;

                        msgBox.style.color = '#155724';
                        msgBox.textContent = `✓ Paciente encontrado y cargado: ${data.nombre}`;
                    }
                } else {
                    selectPaciente.value = '';
                    msgBox.style.color = '#d9534f';
                    msgBox.textContent = '✗ ' + data.message;
                }
            })
            .catch(error => {
                console.error('Error AJAX:', error);
                msgBox.style.color = '#d9534f';
                msgBox.textContent = '✗ Error al procesar la búsqueda.';
            });
    }
}

function cancelarCita(id) {
    const motivo = prompt("Indique el motivo de la cancelación de la cita:");
    if (motivo !== null && motivo.trim() !== "") {
        document.getElementById('cancelar_idCita').value = id;
        document.getElementById('cancelar_motivo').value = motivo;
        document.getElementById('formCancelar').submit();
    }
}

function filtrarMedicosYConsultorios() {
    const selectTipo = document.getElementById('tipoCita');
    if (!selectTipo) return;
    const especialidadSeleccionada = selectTipo.value.toLowerCase();
    
    const selectMedico = document.getElementById('idMedico');
    if (selectMedico) {
        const opcionesMedicos = selectMedico.options;
        for (let i = 1; i < opcionesMedicos.length; i++) {
            const espMedico = (opcionesMedicos[i].getAttribute('data-especialidad') || '').toLowerCase();
            if (!especialidadSeleccionada || espMedico === especialidadSeleccionada) {
                opcionesMedicos[i].style.display = '';
            } else {
                opcionesMedicos[i].style.display = 'none';
            }
        }
        if (selectMedico.selectedIndex > 0 && selectMedico.options[selectMedico.selectedIndex].style.display === 'none') selectMedico.value = '';
    }

    const selectConsultorio = document.getElementById('idConsultorio');
    if (selectConsultorio) {
        const opcionesConsultorios = selectConsultorio.options;
        for (let i = 1; i < opcionesConsultorios.length; i++) {
            const espConsultorio = (opcionesConsultorios[i].getAttribute('data-especialidad') || '').toLowerCase();
            if (!especialidadSeleccionada || !espConsultorio || espConsultorio === especialidadSeleccionada) {
                opcionesConsultorios[i].style.display = '';
            } else {
                opcionesConsultorios[i].style.display = 'none';
            }
        }
        if (selectConsultorio.selectedIndex > 0 && selectConsultorio.options[selectConsultorio.selectedIndex].style.display === 'none') selectConsultorio.value = '';
    }
}

// Carga las horas libres según fecha, médico, consultorio y paciente
function etiquetaHora(hora) {
    const [h, m] = hora.split(':').map(Number);
    if (h === 12 && m === 0) return '12:00 m.';
    return String(h % 12 || 12).padStart(2, '0') + ':' + String(m).padStart(2, '0') + (h < 12 ? ' a. m.' : ' p. m.');
}

async function cargarHoras() {
    const fecha = document.getElementById('fechaCita');
    const hora = document.getElementById('horaCita');
    if (!fecha || !hora) return;
    const valor = nombre => (document.querySelector('[name="' + nombre + '"]') || {}).value || '';
    const elegida = hora.value || hora.dataset.actual;
    document.getElementById('fechaHora').value = '';
    if (!fecha.value || !valor('idMedico')) {
        hora.innerHTML = '<option value="">-- Seleccione primero la fecha y el médico --</option>';
        return;
    }
    const params = new URLSearchParams({ horas: 1, fecha: fecha.value, medico: valor('idMedico'),
        consultorio: valor('idConsultorio'), paciente: valor('idPaciente'), cita: valor('idCita') });
    let horas = [];
    try {
        horas = await (await fetch('registrar_Cita.php?' + params)).json();
    } catch (e) {
        hora.innerHTML = '<option value="">No se pudieron cargar las horas</option>';
        return;
    }
    // Al editar se conserva la hora que ya tenía la cita
    const actual = hora.dataset.actual;
    if (actual && fecha.value === fecha.defaultValue && !horas.includes(actual)) horas.push(actual);
    horas.sort();
    hora.innerHTML = '';
    hora.add(new Option(horas.length ? '-- Seleccionar hora --' : 'No hay horas disponibles este día', ''));
    horas.forEach(h => hora.add(new Option(etiquetaHora(h), h)));
    if (horas.includes(elegida)) hora.value = elegida;
    unirFechaHora();
}

function unirFechaHora() {
    const f = document.getElementById('fechaCita').value;
    const h = document.getElementById('horaCita').value;
    document.getElementById('fechaHora').value = f && h ? f + 'T' + h : '';
}

document.addEventListener('change', function(e) {
    if (e.target.id === 'horaCita') unirFechaHora();
    else if (['fechaCita', 'tipoCita', 'idMedico', 'idConsultorio', 'idPaciente'].includes(e.target.id)) cargarHoras();
});

// 2. Inicialización Global al Cargar el DOM
document.addEventListener('DOMContentLoaded', function() {
    // Configurar evento Enter en buscador de documentos
    const inputDoc = document.getElementById('doc_paciente_buscar');
    if (inputDoc) {
        inputDoc.addEventListener('keypress', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                buscarPacientePorDoc();
            }
        });
    }

    // Filtrar médicos si ya hay una especialidad seleccionada
    if (document.getElementById('tipoCita') && document.getElementById('tipoCita').value !== '') {
        filtrarMedicosYConsultorios();
    }
    cargarHoras();

    // Procesar parámetros de URL (Modales de Éxito o Error de Límite)
    const urlParams = new URLSearchParams(window.location.search);

    // Modal de Éxito
    if (urlParams.get('exito_cita') === '1') {
        let paciente = urlParams.get('paciente') || 'Paciente';
        let tipo = urlParams.get('tipo') || 'General';
        let fechaHora = urlParams.get('fecha') || '';

        let mensajeHTML = `
            <p>Estimado(a) <strong>${paciente}</strong>,</p>
            <p>Su cita de <strong>${tipo}</strong> ha sido programada con éxito para el día y hora: <strong>${fechaHora}</strong>.</p>
            <p style="margin-top: 10px;">⚠️ <strong>Recomendación:</strong> No olvide traer su documento de identificación.</p>
            <p style="margin-top: 8px; color: #d90429;">💡 <em>Si desea modificar su cita, utilice las opciones de la tabla inferior.</em></p>
        `;
        const contenedorMsg = document.getElementById('contenidoMensajeCita');
        if (contenedorMsg) contenedorMsg.innerHTML = mensajeHTML;
        
        const modalExito = document.getElementById('modalCitaExito');
        if (modalExito) modalExito.style.display = 'block';
    }

});

// Función global para cerrar el modal de éxito y limpiar la URL
function cerrarModalCitaExito() {
    const modalExito = document.getElementById('modalCitaExito');
    if (modalExito) modalExito.style.display = 'none';
    
    const url = new URL(window.location);
    url.searchParams.delete('exito_cita');
    url.searchParams.delete('paciente');
    url.searchParams.delete('tipo');
    url.searchParams.delete('fecha');
    window.history.replaceState({}, document.title, url.pathname + "?" + url.searchParams.toString());
}
</script>
</body>
</html>