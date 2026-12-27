<?php
session_start();
require_once 'conexion.php';

require_once 'auth.php';
// Solo permitimos el acceso al rol 'admin', 'empleado'
restringirAcceso(['admin', 'empleado', 'medico']);

$database = new Conexion();
$db = $database->getConnection();

// Datos de usuario/sesión predeterminados para evitar advertencias "Undefined variable"
$nombreUsuario = $_SESSION['nombre_usuario'] ?? 'Usuario';
$rolUsuario = $_SESSION['rol_usuario'] ?? 'Médico General';

// Conteo de métricas generales
$totalCitas = 0;
try {
    $totalCitas = $db->query("SELECT COUNT(*) FROM cita WHERE DATE(fechaHora) = CURDATE()")->fetchColumn() ?: 0;
} catch (Exception $e) {
    $totalCitas = 0;
}

$totalPacientes = 0;
try {
    $totalPacientes = $db->query("SELECT COUNT(*) FROM paciente")->fetchColumn() ?: 0;
} catch (Exception $e) {
    $totalPacientes = 0;
}

$totalMedicos = 0;
try {
    $totalMedicos = $db->query("SELECT COUNT(*) FROM medico")->fetchColumn() ?: 0;
} catch (Exception $e) {
    $totalMedicos = 0;
}

$totalConsultorios = 0;
try {
    $totalConsultorios = $db->query("SELECT COUNT(*) FROM consultorio")->fetchColumn() ?: 0;
} catch (Exception $e) {
    $totalConsultorios = 0;
}

// Próximas citas: el médico y el paciente solo ven las suyas
$filtro = "";
$params = [];
if ($_SESSION['rol'] === 'medico') {
    $filtro = " AND c.idMedico = :id";
    $params[':id'] = obtenerIdMedico();
} elseif ($_SESSION['rol'] === 'paciente') {
    $filtro = " AND c.idPaciente = :id";
    $params[':id'] = obtenerIdPaciente();
}
// Periodo a mostrar, contado desde hoy (hora de Colombia)
$ver = $_GET['ver'] ?? 'dia';
$dias = ['dia' => 1, 'semana' => 7, 'mes' => 30];
if (!isset($dias[$ver])) $ver = 'dia';
$hoy = new DateTime('today', new DateTimeZone('America/Bogota'));
$params[':desde'] = $hoy->format('Y-m-d H:i:s');
$params[':hasta'] = $hoy->modify('+' . $dias[$ver] . ' days')->format('Y-m-d H:i:s');

$stmtCitas = $db->prepare("SELECT CONCAT(p.nombre, ' ', p.apellido) AS paciente,
                  CONCAT(u.nombre, ' ', u.apellido) AS medico, m.especialidad AS tipo, c.fechaHora AS fecha,
                  c.idCita, c.estadoPago, p.documento
           FROM cita c
           INNER JOIN paciente p ON c.idPaciente = p.idPaciente
           INNER JOIN medico m ON c.idMedico = m.idMedico
           INNER JOIN usuario u ON m.idUsuario = u.idUsuario
           WHERE c.estado = 'Programada'
                 AND c.fechaHora >= :desde AND c.fechaHora < :hasta $filtro
           ORDER BY c.fechaHora ASC");
$stmtCitas->execute($params);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - Sistema de Gestión Médica</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" />
</head>
<body>
    <div class="main-container">
        <!-- Menú Lateral Sidebar -->
        <aside class="sidebar">
            <div class="sidebar-top">
                <span class="material-symbols-outlined icon-cross">add_circle</span>
            </div>
            <?php mostrarMenu(); ?>
            <div class="sidebar-bottom">
                <a href="logout.php" class="nav-item">
                    <span class="material-symbols-outlined">logout</span>
                    <span class="nav-text">Salir</span>
                </a>
            </div>
        </aside>

        <!-- Área Principal -->
        <main class="content-area">
            <?php mostrarUsuario(); ?>

            <section class="dashboard-content">
                <div class="welcome-banner">
                    <h1>Bienvenido al Sistema de Gestión Médica</h1>
                    <p>Hoy es <?php echo date('d/m/Y'); ?></p>
                </div>

                <!-- Tarjetas de Estadísticas -->
                <?php if ($_SESSION['rol'] === 'admin'): ?>
                <p style="margin-bottom: 15px;">
                    <a href="dashboard_Financiero.php" class="btn-accent" style="text-decoration: none; display: inline-flex; align-items: center; gap: 6px;">
                        <span class="material-symbols-outlined">monitoring</span> Panel financiero
                    </a>
                </p>
                <?php endif; ?>

                <?php if (in_array($_SESSION['rol'], ['admin', 'empleado'])): ?>
                <div class="stats-grid">
                    <div class="stat-card">
                        <span class="material-symbols-outlined">event_available</span>
                        <h3><?php echo $totalCitas; ?></h3>
                        <p>Citas para hoy</p>
                    </div>
                    <div class="stat-card">
                        <span class="material-symbols-outlined">group</span>
                        <h3><?php echo $totalPacientes; ?></h3>
                        <p>Pacientes registrados</p>
                    </div>
                    <div class="stat-card">
                        <span class="material-symbols-outlined">group</span>
                        <h3><?php echo $totalMedicos; ?></h3>
                        <p>Médicos</p>
                    </div>
                    <div class="stat-card">
                        <span class="material-symbols-outlined">meeting_room</span>
                        <h3><?php echo $totalConsultorios; ?></h3>
                        <p>Consultorios activos</p>
                    </div>
                </div>

                <?php endif; ?>

                <!-- Tabla de Próximas Citas -->
                <div class="dashboard-main-content">
                    <div class="upcoming-appointments card-container">
                        <div class="card-header">
                            <h2>Próximas Citas</h2>
                            <button class="btn-accent" onclick="window.location.href='registrar_Cita.php'">
                                <span class="material-symbols-outlined">add</span>
                                Registrar cita
                            </button>
                        </div>
                        <div style="display: flex; gap: 8px; margin-bottom: 12px;">
                            <?php foreach (['dia' => 'Día', 'semana' => 'Semana', 'mes' => 'Mes'] as $clave => $texto): ?>
                                <a href="dashboard.php?ver=<?php echo $clave; ?>" style="padding: 6px 14px; border-radius: 6px; border: 1px solid #00a896; text-decoration: none; <?php echo $ver === $clave ? 'background: #00a896; color: #fff;' : 'color: #00a896;'; ?>"><?php echo $texto; ?></a>
                            <?php endforeach; ?>
                        </div>
                        <div class="table-responsive">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Paciente</th>
                                        <th>Médico</th>
                                        <th>Tipo de cita</th>
                                        <th>Fecha / Hora</th>
                                        <th>Pago</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if ($stmtCitas !== null && $stmtCitas->rowCount() > 0): ?>
                                        <?php while ($cita = $stmtCitas->fetch(PDO::FETCH_ASSOC)): ?>
                                            <tr>
                                                <td><?php echo htmlspecialchars($cita['paciente'] ?? ($cita['id_paciente'] ?? 'N/A')); ?></td>
                                                <td><?php echo htmlspecialchars($cita['medico'] ?? ($cita['id_medico'] ?? 'N/A')); ?></td>
                                                <td><?php echo htmlspecialchars($cita['tipo'] ?? 'N/A'); ?></td>
                                                <td><?php echo date('d/m/Y h:i A', strtotime($cita['fecha'])); ?></td>
                                                <td>
                                                    <?php if ($cita['estadoPago'] === 'Pagado'): ?>
                                                        Facturada
                                                    <?php elseif (in_array($_SESSION['rol'], ['admin', 'empleado'])): ?>
                                                        <a class="btn-accent" style="text-decoration: none; display: inline-block;"
                                                           href="facturacion.php?<?php echo htmlspecialchars(http_build_query(['tipo' => 'consulta', 'documento_paciente' => $cita['documento'], 'idCita' => $cita['idCita']])); ?>">Facturar</a>
                                                    <?php else: ?>
                                                        Pendiente
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endwhile; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="5" style="text-align:center;">No hay citas programadas en este periodo.</td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </section>
        </main>
    </div>
</body>
</html>