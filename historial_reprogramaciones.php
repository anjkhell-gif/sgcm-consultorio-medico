<?php
session_start();
require_once 'conexion.php';
require_once 'auth.php';

// Restringir acceso a los roles autorizados
restringirAcceso(['admin', 'empleado', 'medico']);

$database = new Conexion();
$db = $database->getConnection();

$mensajeError = "";
$busqueda = trim($_GET['busqueda'] ?? '');
$historialList = [];

try {
    // Consulta para obtener los registros del historial cruzando con datos de la cita, paciente y médico
    $query = "SELECT h.*, 
                     c.idCita, 
                     p.nombre AS nombre_paciente, p.apellido AS apellido_paciente, p.documento AS doc_paciente,
                     u.nombre AS nombre_medico, u.apellido AS apellido_medico,
                     us_mod.nombre AS mod_nombre, us_mod.apellido AS mod_apellido
              FROM historial_reprogramaciones h
              INNER JOIN cita c ON h.idCita = c.idCita
              INNER JOIN paciente p ON c.idPaciente = p.idPaciente
              INNER JOIN medico m ON c.idMedico = m.idMedico
              INNER JOIN usuario u ON m.idUsuario = u.idUsuario
              LEFT JOIN usuario us_mod ON h.reprogramado_por = us_mod.idUsuario";

    if (!empty($busqueda)) {
        $query .= " WHERE p.documento LIKE :b OR h.idCita = :b_exact";
        $query .= " ORDER BY h.fecha_modificacion DESC";
        $stmt = $db->prepare($query);
        $stmt->bindValue(':b', "%$busqueda%");
        $stmt->bindValue(':b_exact', $busqueda);
    } else {
        $query .= " ORDER BY h.fecha_modificacion DESC LIMIT 100";
        $stmt = $db->prepare($query);
    }

    $stmt->execute();
    $historialList = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    $mensajeError = "Error al consultar el historial de reprogramaciones: " . $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Historial de Reprogramaciones - SGCM</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
    <div class="container" style="max-width: 1200px; margin: 30px auto; padding: 20px;">
        <h2>Historial de Reprogramaciones de Citas</h2>
        <p>Consulte el registro de auditoría de cambios de fecha y hora en las citas médicas.</p>

        <?php if (!empty($mensajeError)): ?>
            <div class="alert alert-danger" style="color: red; margin-bottom: 15px;"><?= htmlspecialchars($mensajeError) ?></div>
        <?php endif; ?>

        <!-- Formulario de Búsqueda -->
        <form method="GET" action="historial_reprogramaciones.php" style="margin-bottom: 25px; display: flex; gap: 10px;">
            <input type="text" name="busqueda" placeholder="Buscar por Documento de Paciente o ID de Cita" value="<?= htmlspecialchars($busqueda) ?>" style="padding: 8px; width: 300px;">
            <button type="submit" class="btn btn-primary" style="padding: 8px 15px;">Buscar</button>
            <?php if (!empty($busqueda)): ?>
                <a href="historial_reprogramaciones.php" class="btn btn-secondary" style="padding: 8px 15px; text-decoration: none; background: #6c757d; color: white;">Limpiar</a>
            <?php endif; ?>
        </form>

        <!-- Tabla de Resultados -->
        <div class="table-responsive">
            <table class="table" border="1" cellpadding="10" cellspacing="0" style="width: 100%; border-collapse: collapse;">
                <thead>
                    <tr style="background-color: #f8f9fa;">
                        <th>ID Historial</th>
                        <th>ID Cita</th>
                        <th>Paciente</th>
                        <th>Médico</th>
                        <th>Fecha Anterior</th>
                        <th>Fecha Nueva</th>
                        <th>Motivo del Cambio</th>
                        <th>Modificado Por</th>
                        <th>Fecha de Modificación</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($historialList)): ?>
                        <?php foreach ($historialList as $row): ?>
                            <tr>
                                <td><?= htmlspecialchars($row['idHistorial']) ?></td>
                                <td><?= htmlspecialchars($row['idCita']) ?></td>
                                <td><?= htmlspecialchars($row['nombre_paciente'] . ' ' . $row['apellido_paciente'] . ' (' . $row['doc_paciente'] . ')') ?></td>
                                <td>Dr(a). <?= htmlspecialchars($row['nombre_medico'] . ' ' . $row['apellido_medico']) ?></td>
                                <td><?= htmlspecialchars($row['fecha_anterior']) ?></td>
                                <td><strong style="color: #007bff;"><?= htmlspecialchars($row['fecha_nueva']) ?></strong></td>
                                <td><?= htmlspecialchars($row['motivo_cambio']) ?></td>
                                <td><?= htmlspecialchars(trim(($row['mod_nombre'] ?? '') . ' ' . ($row['mod_apellido'] ?? '')) ?: 'Sistema / Desconocido') ?></td>
                                <td><?= htmlspecialchars($row['fecha_modificacion']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="9" style="text-align: center;">No se encontraron registros de reprogramaciones.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div style="margin-top: 20px;">
            <a href="dashboard.php" class="btn btn-secondary" style="text-decoration: none; padding: 8px 15px; background: #343a40; color: white;">Volver al Dashboard</a>
        </div>
    </div>
</body>
</html>