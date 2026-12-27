<?php
session_start();
require_once 'auth.php';
// Solo permitimos el acceso al rol 'medico' y 'admin'
restringirAcceso(['medico', 'admin']);

require_once 'conexion.php';

$mensajeError = "";
$mensajeExito = "";
$tratamientoCreado = null;
$vista = $_GET['vista'] ?? 'registrar';
$busqueda = trim($_GET['busqueda'] ?? '');
$filtroCitas = trim($_GET['filtro_citas'] ?? '');

$pacienteEncontrado = null;
$citasPaciente = [];
$citaSeleccionada = null;
$tratamientosEncontrados = [];
$tratamientoEditar = null;
$todasLasCitas = [];

$database = new Conexion();
$db = $database->getConnection();

// 1. MODO EDICIÓN TRATAMIENTO
if (isset($_GET['editar_id'])) {
    try {
        $stmt = $db->prepare("SELECT * FROM tratamiento WHERE idTratamiento = :id");
        $stmt->execute([':id' => $_GET['editar_id']]);
        $tratamientoEditar = $stmt->fetch(PDO::FETCH_ASSOC);
        $vista = 'registrar';
    } catch (PDOException $e) {
        $mensajeError = "Error al obtener tratamiento: " . $e->getMessage();
    }
}

// 2. PASO 1: BUSCAR PACIENTE Y SUS CITAS PROGRAMADAS
if (isset($_GET['buscar_doc']) && !empty($_GET['doc_paciente'])) {
    $doc = trim($_GET['doc_paciente']);
    try {
        $stmtP = $db->prepare("SELECT idPaciente, nombre, apellido, documento FROM paciente WHERE documento = :doc");
        $stmtP->execute([':doc' => $doc]);
        $pacienteEncontrado = $stmtP->fetch(PDO::FETCH_ASSOC);

        if ($pacienteEncontrado) {
            // Consulta segura que verifica si existe factura asociada a la cita (compatible con cualquier estructura de factura)
            $queryCitas =   "SELECT c.*, u_med.nombre AS nom_medico, u_med.apellido AS ape_medico, m.especialidad,
                            (SELECT COUNT(*) FROM factura f WHERE f.idCita = c.idCita) AS esta_facturada
                            FROM cita c
                            INNER JOIN medico m ON c.idMedico = m.idMedico
                            INNER JOIN usuario u_med ON m.idUsuario = u_med.idUsuario
                            WHERE c.idPaciente = :idPaciente AND c.estado IN ('Programada', 'Facturada')
                            ORDER BY c.fechaHora DESC";
            $stmtC = $db->prepare($queryCitas);
            $stmtC->execute([':idPaciente' => $pacienteEncontrado['idPaciente']]);
            $citasPaciente = $stmtC->fetchAll(PDO::FETCH_ASSOC);

            if (empty($citasPaciente)) {
                $mensajeError = "El paciente no tiene citas registradas o pendientes para asociar un tratamiento.";
            }
        } else {
            $mensajeError = "No se encontró ningún paciente registrado con el documento: " . htmlspecialchars($doc);
        }
    } catch (PDOException $e) {
        $mensajeError = "Error al consultar paciente o citas: " . $e->getMessage();
    }
}

// 3. PASO 2: SELECCIONAR UNA CITA ESPECÍFICA
if (isset($_GET['id_cita_sel'])) {
    $idCitaSel = $_GET['id_cita_sel'];
    try {
        $querySel = "SELECT c.*, p.nombre AS nom_pac, p.apellido AS ape_pac, p.documento, 
                            u_med.nombre AS nom_med, u_med.apellido AS ape_med, m.especialidad 
                     FROM cita c
                     INNER JOIN paciente p ON c.idPaciente = p.idPaciente
                     INNER JOIN medico m ON c.idMedico = m.idMedico
                     INNER JOIN usuario u_med ON m.idUsuario = u_med.idUsuario
                     WHERE c.idCita = :idCita";
        $stmtSel = $db->prepare($querySel);
        $stmtSel->execute([':idCita' => $idCitaSel]);
        $citaSeleccionada = $stmtSel->fetch(PDO::FETCH_ASSOC);

        if ($citaSeleccionada) {
            $pacienteEncontrado = [
                'idPaciente' => $citaSeleccionada['idPaciente'],
                'nombre'     => $citaSeleccionada['nom_pac'],
                'apellido'   => $citaSeleccionada['ape_pac'],
                'documento'  => $citaSeleccionada['documento']
            ];
        }
    } catch (PDOException $e) {
        $mensajeError = "Error al obtener la cita seleccionada: " . $e->getMessage();
    }
}

// 4. CARGAR CITAS PARA LA VISTA DE GESTIÓN Y FILTRO GENERAL
if ($vista === 'gestionar_citas' || $vista === 'agenda') {
    try {
        $qCitas = "SELECT c.*, p.nombre AS nom_pac, p.apellido AS ape_pac, p.documento AS doc_pac,
                          u_med.nombre AS nom_med, u_med.apellido AS ape_med, m.especialidad 
                   FROM cita c
                   INNER JOIN paciente p ON c.idPaciente = p.idPaciente
                   INNER JOIN medico m ON c.idMedico = m.idMedico
                   INNER JOIN usuario u_med ON m.idUsuario = u_med.idUsuario";
        
        if (!empty($filtroCitas)) {
            $qCitas .= " WHERE p.nombre LIKE :f OR p.apellido LIKE :f OR p.documento LIKE :f OR c.estado LIKE :f OR u_med.nombre LIKE :f";
        }
        $qCitas .= " ORDER BY c.fechaHora DESC";
        
        $stmtGC = $db->prepare($qCitas);
        if (!empty($filtroCitas)) {
            $stmtGC->execute([':f' => '%' . $filtroCitas . '%']);
        } else {
            $stmtGC->execute();
        }
        $todasLasCitas = $stmtGC->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $mensajeError = "Error al cargar las citas: " . $e->getMessage();
    }
}

// 5. CONSULTAR TRATAMIENTOS
if ($vista === 'consultar' && !empty($busqueda)) {
    try {
        $query = "SELECT t.*, c.fechaHora, p.nombre AS nom_pac, p.apellido AS ape_pac, p.documento AS doc_pac 
                  FROM tratamiento t
                  INNER JOIN cita c ON t.idCita = c.idCita
                  INNER JOIN paciente p ON c.idPaciente = p.idPaciente
                  WHERE p.documento LIKE :b OR t.nombre LIKE :b OR t.descripcion LIKE :b 
                  ORDER BY t.fechaInicio DESC";
        $stmt = $db->prepare($query);
        $stmt->execute([':b' => '%' . $busqueda . '%']);
        $tratamientosEncontrados = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $mensajeError = "Error en la consulta: " . $e->getMessage();
    }
}

// 6. GUARDAR / ACTUALIZAR TRATAMIENTO
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion']) && $_POST['accion'] === 'guardar_tratamiento') {
    $idTratamiento = $_POST['idTratamiento'] ?? null;
    $idCita        = $_POST['idCita'] ?? null;
    $docPaciente   = trim($_POST['docPaciente'] ?? '');
    $nomPaciente   = trim($_POST['nomPaciente'] ?? '');
    $nomMedico     = trim($_POST['nomMedico'] ?? '');
    $espMedico     = trim($_POST['espMedico'] ?? '');
    $nombre        = trim($_POST['nombre'] ?? '');
    $descripcion   = trim($_POST['descripcion'] ?? '');
    $fechaInicio   = !empty($_POST['fechaInicio']) ? $_POST['fechaInicio'] : date('Y-m-d');
    $fechaFin      = !empty($_POST['fechaFin']) ? $_POST['fechaFin'] : null;

    if (!empty($nombre)) {
        try {
            if ($idTratamiento) {
                $query = "UPDATE tratamiento SET nombre = :nombre, descripcion = :descripcion, fechaInicio = :fechaInicio, fechaFin = :fechaFin WHERE idTratamiento = :id";
                $stmt = $db->prepare($query);
                $stmt->bindParam(':id', $idTratamiento);
            } else {
                if (empty($idCita)) {
                    throw new Exception("Debe seleccionar una cita médica antes de registrar el tratamiento.");
                }
                $query = "INSERT INTO tratamiento (idCita, nombre, descripcion, fechaInicio, fechaFin) VALUES (:idCita, :nombre, :descripcion, :fechaInicio, :fechaFin)";
                $stmt = $db->prepare($query);
                $stmt->bindParam(':idCita', $idCita);
            }

            $stmt->bindParam(':nombre', $nombre);
            $stmt->bindParam(':descripcion', $descripcion);
            $stmt->bindParam(':fechaInicio', $fechaInicio);
            
            if (empty($fechaFin)) {
                $stmt->bindValue(':fechaFin', null, PDO::PARAM_NULL);
            } else {
                $stmt->bindParam(':fechaFin', $fechaFin);
            }

            if ($stmt->execute()) {
                $idFinal = $idTratamiento ? $idTratamiento : $db->lastInsertId();
                
                if (!$idTratamiento) { 
                    $stmtUpdate = $db->prepare("UPDATE cita SET estado = 'Cumplida' WHERE idCita = :idCita");
                    $stmtUpdate->execute([':idCita' => $idCita]);
                }
                
                $queryParams = "exito=1&id=" . $idFinal . "&doc=" . urlencode($docPaciente) . "&pac=" . urlencode($nomPaciente) . "&med=" . urlencode($nomMedico) . "&esp=" . urlencode($espMedico);
                echo "<script>window.location.href = '" . $_SERVER['PHP_SELF'] . "?" . $queryParams . "';</script>";
                exit();
            }
        } catch (Exception $e) {
            $mensajeError = "Error al guardar el tratamiento: " . $e->getMessage();
        }
    } else {
        $mensajeError = "Por favor ingrese el nombre del tratamiento.";
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestión de Tratamientos y Citas - SGCM</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" />
    <style>
        .nav-tabs { display: flex; gap: 5px; margin-bottom: 20px; border-bottom: 2px solid #e0e0e0; flex-wrap: wrap; }
        .tab-btn { padding: 10px 15px; border: none; background: #f5f5f5; cursor: pointer; font-weight: bold; border-radius: 5px 5px 0 0; text-decoration: none; color: #333; display: flex; align-items: center; gap: 6px; font-size: 14px; }
        .tab-btn.active { background: #00897b; color: white; }
        .search-box { display: flex; gap: 10px; margin-bottom: 20px; }
        .search-box input { flex: 1; padding: 10px; border: 1px solid #ccc; border-radius: 5px; }
        .table-custom { width: 100%; border-collapse: collapse; margin-top: 15px; margin-bottom: 20px; }
        .table-custom th, .table-custom td { padding: 10px; border: 1px solid #e0e0e0; text-align: left; font-size: 14px; }
        .table-custom th { background-color: #f8f9fa; }
        .badge { padding: 4px 8px; border-radius: 4px; font-size: 12px; font-weight: bold; display: inline-block; }
        .badge-programada { background-color: #e3f2fd; color: #1565c0; }
        .badge-cumplida { background-color: #e8f5e9; color: #2e7d32; }
        .badge-cancelada { background-color: #ffebee; color: #c62828; }
        .btn-select { background-color: #00897b; color: white; padding: 6px 12px; border-radius: 4px; text-decoration: none; font-weight: bold; display: inline-flex; align-items: center; gap: 4px; font-size: 13px; transition: background 0.2s; }
        .btn-select:hover { background-color: #00695c; }
    </style>
</head>
<body>
    <div class="main-container">
        <!-- Sidebar -->
        <aside class="sidebar">
            <div class="sidebar-top"><span class="material-symbols-outlined icon-cross">add_circle</span></div>
            <?php mostrarMenu(); ?>
            <div class="sidebar-bottom"><a href="logout.php" class="nav-item"><span class="material-symbols-outlined">logout</span><span class="nav-text">Salir</span></a></div>
        </aside>

        <main class="content-area">
            <?php mostrarUsuario(); ?>

            <section class="dashboard-content">
                <div class="card-container">
                    
                    <!-- Pestañas de Navegación -->
                    <div class="nav-tabs">
                        <a href="<?php echo $_SERVER['PHP_SELF']; ?>?vista=agenda" class="tab-btn <?php echo $vista === 'agenda' ? 'active' : ''; ?>">
                            <span class="material-symbols-outlined">calendar_today</span> Mi Agenda
                        </a>
                        <a href="<?php echo $_SERVER['PHP_SELF']; ?>?vista=gestionar_citas" class="tab-btn <?php echo $vista === 'gestionar_citas' ? 'active' : ''; ?>">
                            <span class="material-symbols-outlined">event_note</span> Consultar y Gestionar Citas
                        </a>
                        <a href="<?php echo $_SERVER['PHP_SELF']; ?>?vista=registrar" class="tab-btn <?php echo $vista === 'registrar' ? 'active' : ''; ?>">
                            <span class="material-symbols-outlined">add_task</span> <?php echo $tratamientoEditar ? 'Editar Tratamiento' : 'Registrar Tratamiento'; ?>
                        </a>
                        <a href="<?php echo $_SERVER['PHP_SELF']; ?>?vista=consultar" class="tab-btn <?php echo $vista === 'consultar' ? 'active' : ''; ?>">
                            <span class="material-symbols-outlined">search</span> Consultar Tratamiento
                        </a>
                    </div>

                    <?php if (!empty($mensajeError)): ?>
                        <div style="color: #721c24; background-color: #f8d7da; padding: 10px; border-radius: 5px; margin-bottom: 15px;"><?php echo $mensajeError; ?></div>
                    <?php endif; ?>

                    <!-- VISTA 1: MI AGENDA -->
                    <?php if ($vista === 'agenda'): ?>
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
                            <h3 style="color: #1e293b; font-weight: 700; margin: 0;">Mi Agenda y Gestión de Citas</h3>
                        </div>

                        <div style="background: linear-gradient(135deg, #f8fafc 0%, #f1f5f9 100%); padding: 20px; border-radius: 12px; margin-bottom: 20px; border: 1px solid #e2e8f0; display: flex; gap: 20px; flex-wrap: wrap;">
                            <div style="flex: 1; min-width: 240px;">
                                <label for="filtroMedico" style="font-weight: 600; display: block; margin-bottom: 8px; color: #475569; font-size: 0.9rem;">Filtrar por Médico:</label>
                                <select id="filtroMedico" class="form-control" style="border-radius: 8px; border: 1px solid #cbd5e1; padding: 10px; background-color: #fff; font-size: 0.95rem; width: 100%;" onchange="actualizarFiltrosCalendario()">
                                    <option value="">-- Todos los médicos --</option>
                                    <?php
                                    try {
                                        $dbConn = (new Conexion())->getConnection();
                                        $stmtMedicos = $dbConn->query("SELECT m.idMedico, u.nombre, u.apellido FROM medico m INNER JOIN usuario u ON m.idUsuario = u.idUsuario ORDER BY u.apellido ASC");
                                        while ($med = $stmtMedicos->fetch(PDO::FETCH_ASSOC)) {
                                            echo '<option value="' . $med['idMedico'] . '">Dr. ' . $med['nombre'] . ' ' . $med['apellido'] . '</option>';
                                        }
                                    } catch (Exception $e) {}
                                    ?>
                                </select>
                            </div>

                            <div style="flex: 1; min-width: 240px;">
                                <label for="filtroPaciente" style="font-weight: 600; display: block; margin-bottom: 8px; color: #475569; font-size: 0.9rem;">Filtrar por Paciente:</label>
                                <select id="filtroPaciente" class="form-control" style="border-radius: 8px; border: 1px solid #cbd5e1; padding: 10px; background-color: #fff; font-size: 0.95rem; width: 100%;" onchange="actualizarFiltrosCalendario()">
                                    <option value="">-- Todos los pacientes --</option>
                                    <?php
                                    try {
                                        $stmtPacientes = $dbConn->query("SELECT idPaciente, nombre, apellido FROM paciente ORDER BY apellido ASC");
                                        while ($pac = $stmtPacientes->fetch(PDO::FETCH_ASSOC)) {
                                            echo '<option value="' . $pac['idPaciente'] . '">' . $pac['apellido'] . ' ' . $pac['nombre'] . '</option>';
                                        }
                                    } catch (Exception $e) {}
                                    ?>
                                </select>
                            </div>
                        </div>

                        <div id="calendar" style="background: white; padding: 20px; border-radius: 12px; box-shadow: 0 10px 15px -3px rgba(0,0,0,0.05); border: 1px solid #e2e8f0;"></div>

                        <link href='https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/index.global.min.css' rel='stylesheet' />
                        <script src='https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/index.global.min.js'></script>
                        <script>
                        let calendar;
                        document.addEventListener('DOMContentLoaded', function() {
                            var calendarEl = document.getElementById('calendar');
                            calendar = new FullCalendar.Calendar(calendarEl, {
                                initialView: 'dayGridMonth',
                                locale: 'es',
                                headerToolbar: { left: 'prev,next today', center: 'title', right: 'dayGridMonth,timeGridWeek,timeGridDay' },
                                events: 'get_citas_json.php',
                                eventContent: function(arg) {
                                    let hora = arg.timeText;
                                    let tituloCompleto = arg.event.title;
                                    let el = document.createElement('div');
                                    el.style.cssText = "overflow: hidden; text-overflow: ellipsis; white-space: nowrap;";
                                    el.innerHTML = `<span style="font-weight: 700; font-size: 0.8rem;">${hora}</span> <br><span style="font-weight: 500;">${tituloCompleto}</span>`;
                                    return { domNodes: [el] };
                                }
                            });
                            calendar.render();
                        });

                        function actualizarFiltrosCalendario() {
                            let medicoId = document.getElementById('filtroMedico').value;
                            let pacienteId = document.getElementById('filtroPaciente').value;
                            let url = 'get_citas_json.php?';
                            let params = [];
                            if (medicoId) params.push('idMedico=' + medicoId);
                            if (pacienteId) params.push('idPaciente=' + pacienteId);
                            url += params.join('&');
                            calendar.setOption('events', url);
                        }
                        </script>

                    <!-- VISTA 2: CONSULTAR Y GESTIONAR CITAS -->
                    <?php elseif ($vista === 'gestionar_citas'): ?>
                        <form action="<?php echo $_SERVER['PHP_SELF']; ?>" method="GET" class="search-box">
                            <input type="hidden" name="vista" value="gestionar_citas">
                            <input type="text" name="filtro_citas" value="<?php echo htmlspecialchars($filtroCitas); ?>" placeholder="Filtro general: busque por paciente, documento, estado o médico...">
                            <button type="submit" class="btn-accent" style="width: auto;"><span class="material-symbols-outlined">filter_alt</span> Filtrar</button>
                        </form>
                        <h3>Detalle y Gestión de Citas</h3>
                        <table class="table-custom">
                            <thead>
                                <tr><th>ID</th><th>Fecha / Hora</th><th>Paciente</th><th>Médico</th><th>Estado</th><th>Asistencia (Sí/No)</th></tr>
                            </thead>
                            <tbody>
                                <?php if(count($todasLasCitas) > 0): ?>
                                    <?php foreach ($todasLasCitas as $c): ?>
                                        <tr>
                                            <td>#<?php echo $c['idCita']; ?></td>
                                            <td><strong><?php echo $c['fechaHora']; ?></strong></td>
                                            <td><?php echo htmlspecialchars($c['nom_pac'] . ' ' . $c['ape_pac']); ?> (<?php echo $c['doc_pac']; ?>)</td>
                                            <td>Dr(a). <?php echo htmlspecialchars($c['nom_med'] . ' ' . $c['ape_med']); ?></td>
                                            <td>
                                                <select onchange="cambiarEstadoCita(<?php echo $c['idCita']; ?>, this)">
                                                    <option value="Programada" <?php echo ($c['estado'] === 'Programada') ? 'selected' : ''; ?>>Programada</option>
                                                    <?php if ($c['estado'] === 'Cumplida'): ?>
                                                        <option value="Cumplida" selected disabled>Cumplida (Automático)</option>
                                                    <?php endif; ?>
                                                    <option value="Reprogramada" <?php echo ($c['estado'] === 'Reprogramada') ? 'selected' : ''; ?>>Reprogramada</option>
                                                    <option value="Cancelada" <?php echo ($c['estado'] === 'Cancelada') ? 'selected' : ''; ?>>Cancelada</option>
                                                </select>
                                            </td>
                                            <td>
                                                <select onchange="window.location.href='actualizar_asistencia_cita.php?id=<?php echo $c['idCita']; ?>&asistencia='+this.value">
                                                    <option value="Pendiente" <?php echo ($c['asistencia'] ?? '') === 'Pendiente' ? 'selected' : ''; ?>>- Seleccionar -</option>
                                                    <option value="Sí" <?php echo ($c['asistencia'] ?? '') === 'Sí' ? 'selected' : ''; ?>>Sí</option>
                                                    <option value="No" <?php echo ($c['asistencia'] ?? '') === 'No' ? 'selected' : ''; ?>>No</option>
                                                </select>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="6">No se encontraron citas registradas.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>

                    <!-- VISTA 3: REGISTRAR / EDITAR TRATAMIENTO -->
                    <?php elseif ($vista === 'registrar'): ?>
                        <?php if (!$tratamientoEditar && !$citaSeleccionada): ?>
                            <form action="<?php echo $_SERVER['PHP_SELF']; ?>" method="GET" class="search-box">
                                <input type="hidden" name="vista" value="registrar">
                                <input type="text" name="doc_paciente" value="<?php echo htmlspecialchars($_GET['doc_paciente'] ?? ''); ?>" placeholder="Ingrese Documento del Paciente para buscar citas..." required>
                                <button type="submit" name="buscar_doc" value="1" class="btn-accent" style="width: auto;"><span class="material-symbols-outlined">search</span> Buscar Paciente</button>
                            </form>
                        <?php endif; ?>

                        <?php if (!empty($citasPaciente) && !$citaSeleccionada): ?>
                            <div style="background: #fdfdfd; padding: 15px; border: 1px solid #00897b; border-radius: 6px; margin-bottom: 20px;">
                                <h3 style="margin-top: 0; color: #00897b;">Citas de: <?php echo htmlspecialchars($pacienteEncontrado['nombre'] . ' ' . $pacienteEncontrado['apellido']); ?></h3>
                                <table class="table-custom">
                                    <thead>
                                        <tr><th>ID Cita</th><th>Fecha / Hora</th><th>Médico Asignado</th><th>Estado</th><th>Facturación</th><th>Acción</th></tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($citasPaciente as $c): ?>
                                            <?php 
                                                $esProgramada = (isset($c['estado']) && $c['estado'] === 'Programada');
                                                $estaFacturada = (isset($c['esta_facturada']) && $c['esta_facturada'] > 0);
                                            ?>
                                            <tr>
                                                <td>#<?php echo $c['idCita']; ?></td>
                                                <td><strong><?php echo $c['fechaHora']; ?></strong></td>
                                                <td>Dr(a). <?php echo htmlspecialchars($c['nom_medico'] . ' ' . $c['ape_medico']); ?></td>
                                                <td>
                                                    <span class="badge <?php echo $esProgramada ? 'badge-programada' : 'badge-cancelada'; ?>">
                                                        <?php echo htmlspecialchars($c['estado'] ?? 'Desconocido'); ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <?php if ($estaFacturada): ?>
                                                        <span class="badge badge-cumplida">Facturada</span>
                                                    <?php else: ?>
                                                        <span class="badge badge-cancelada">Pendiente de Pago</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <?php if ($esProgramada && $estaFacturada): ?>
                                                        <a href="<?php echo $_SERVER['PHP_SELF']; ?>?vista=registrar&doc_paciente=<?php echo urlencode($pacienteEncontrado['documento']); ?>&buscar_doc=1&id_cita_sel=<?php echo $c['idCita']; ?>" class="btn-select">
                                                            <span class="material-symbols-outlined" style="font-size: 16px;">check_circle</span> Seleccionar Cita
                                                        </a>
                                                    <?php else: ?>
                                                        <span style="font-size: 12px; color: #c62828; font-weight: bold;">Requiere estar Programada y Facturada</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>

                        <?php if ($citaSeleccionada || $tratamientoEditar): ?>
                            <form action="<?php echo $_SERVER['PHP_SELF']; ?>" method="POST" style="border: 1px solid #ddd; padding: 20px; border-radius: 8px; background: #fafafa;">
                                <h3 style="margin-top:0; color: #00897b;">Formulario de Registro de Tratamiento</h3>
                                <input type="hidden" name="accion" value="guardar_tratamiento">
                                <input type="hidden" name="idTratamiento" value="<?php echo $tratamientoEditar['idTratamiento'] ?? ''; ?>">
                                <input type="hidden" name="idCita" value="<?php echo $citaSeleccionada['idCita'] ?? ''; ?>">
                                
                                <?php 
                                    $docActual = $pacienteEncontrado['documento'] ?? '';
                                    $nomActual = isset($pacienteEncontrado) ? $pacienteEncontrado['nombre'] . ' ' . $pacienteEncontrado['apellido'] : '';
                                    $medActual = isset($citaSeleccionada) ? $citaSeleccionada['nom_med'] . ' ' . $citaSeleccionada['ape_med'] : '';
                                    $espActual = isset($citaSeleccionada) ? $citaSeleccionada['especialidad'] : 'Medicina General';
                                ?>
                                <input type="hidden" name="docPaciente" value="<?php echo htmlspecialchars($docActual); ?>">
                                <input type="hidden" name="nomPaciente" value="<?php echo htmlspecialchars($nomActual); ?>">
                                <input type="hidden" name="nomMedico" value="<?php echo htmlspecialchars($medActual); ?>">
                                <input type="hidden" name="espMedico" value="<?php echo htmlspecialchars($espActual); ?>">

                                <div class="form-group" style="margin-bottom: 15px;">
                                    <label for="nombre">Nombre del Tratamiento *</label>
                                    <input type="text" id="nombre" name="nombre" value="<?php echo htmlspecialchars($tratamientoEditar['nombre'] ?? ''); ?>" placeholder="Ej. Control de Hipertensión" required style="width:100%; padding:8px;">
                                </div>
                                <div class="form-group" style="margin-bottom: 15px;">
                                    <label for="descripcion">Descripción / Indicaciones</label>
                                    <textarea id="descripcion" name="descripcion" rows="4" placeholder="Detalles del tratamiento..." style="width:100%; padding:8px;"><?php echo htmlspecialchars($tratamientoEditar['descripcion'] ?? ''); ?></textarea>
                                </div>
                                <div style="display: flex; gap: 15px; margin-bottom: 20px;">
                                    <div style="flex: 1;"><label>Fecha de Inicio *</label><input type="date" name="fechaInicio" value="<?php echo $tratamientoEditar['fechaInicio'] ?? date('Y-m-d'); ?>" required style="width:100%; padding:8px;"></div>
                                    <div style="flex: 1;"><label>Fecha Fin Estimada</label><input type="date" name="fechaFin" value="<?php echo $tratamientoEditar['fechaFin'] ?? ''; ?>" style="width:100%; padding:8px;"></div>
                                </div>
                                <button type="submit" class="btn-accent"><span class="material-symbols-outlined">save</span> Guardar Tratamiento</button>
                                <a href="<?php echo $_SERVER['PHP_SELF']; ?>" style="margin-left: 10px; text-decoration: none; color: #555;">Cancelar</a>
                            </form>
                        <?php endif; ?>

                    <!-- VISTA 4: CONSULTAR TRATAMIENTO -->
                    <?php else: ?>
                        <form action="<?php echo $_SERVER['PHP_SELF']; ?>" method="GET" class="search-box">
                            <input type="hidden" name="vista" value="consultar">
                            <input type="text" name="busqueda" value="<?php echo htmlspecialchars($busqueda); ?>" placeholder="Buscar tratamiento por nombre o descripción para modificar..." required>
                            <button type="submit" class="btn-accent" style="width: auto;"><span class="material-symbols-outlined">search</span> Buscar</button>
                        </form>

                        <?php if (!empty($busqueda)): ?>
                            <h3>Tratamientos Encontrados para Modificar / Actualizar:</h3>
                            <?php if (count($tratamientosEncontrados) > 0): ?>
                                <table class="table-custom">
                                    <thead>
                                        <tr><th>Tratamiento</th><th>Descripción</th><th>Fecha Inicio</th><th>Fecha Fin</th><th>Acciones</th></tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($tratamientosEncontrados as $t): ?>
                                            <tr>
                                                <td><strong><?php echo htmlspecialchars($t['nombre']); ?></strong></td>
                                                <td><?php echo htmlspecialchars($t['descripcion']); ?></td>
                                                <td><?php echo $t['fechaInicio']; ?></td>
                                                <td><?php echo $t['fechaFin'] ? $t['fechaFin'] : 'En tratamiento'; ?></td>
                                                <td>
                                                    <a href="<?php echo $_SERVER['PHP_SELF']; ?>?editar_id=<?php echo $t['idTratamiento']; ?>" style="color: #00897b; font-weight: bold; text-decoration: none; margin-right: 10px;"><span class="material-symbols-outlined" style="vertical-align: middle;">edit</span> Modificar</a>
                                                    <a href="imprimir.php?tipo=tratamiento&id=<?php echo $t['idTratamiento']; ?>" target="_blank" style="color: #2196F3; font-weight: bold; text-decoration: none;"><span class="material-symbols-outlined" style="vertical-align: middle;">print</span> PDF</a>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            <?php else: ?>
                                <p>No se encontraron tratamientos registrados.</p>
                            <?php endif; ?>
                        <?php endif; ?>
                    <?php endif; ?>

                </div>
            </section>
        </main>
    </div>

    <script>
    function cambiarEstadoCita(idCita, selectElement) {
        let nuevoEstado = selectElement.value;
        if (confirm("¿Desea cambiar el estado de la cita #" + idCita + " a '" + nuevoEstado + "'?")) {
            window.location.href = 'actualizar_estado_cita.php?id=' + idCita + '&estado=' + nuevoEstado;
        } else {
            window.location.reload();
        }
    }
    </script>
</body>
</html>