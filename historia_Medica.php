<?php
session_start();
require_once 'conexion.php';
require_once 'auth.php';

// Solo permitimos el acceso al rol 'admin', 'empleado' y 'medico'
restringirAcceso(['admin', 'empleado', 'medico']);

$mensajeError = "";
$pacienteData = null;
$historialTratamientos = [];
$documentoBuscar = $_GET['documento'] ?? '';

try {
    $database = new Conexion();
    $db = $database->getConnection();

    if ($_SESSION['rol'] === 'paciente') {
        $documentoBuscar = pacienteActual($db)['documento'] ?? '';
    }

    // Si se ingresó un número de documento para buscar
    if (!empty($documentoBuscar)) {
        // Consulta adaptada exactamente a las columnas reales de tu tabla 'paciente'
        $sqlP = "SELECT idPaciente, documento, nombre, apellido, fechaNacimiento, tipoSangre, telefono, email, contactoEmergenciaNombre, contactoEmergenciaTelefono 
                 FROM paciente 
                 WHERE documento = :doc";
        $stmtP = $db->prepare($sqlP);
        $stmtP->execute([':doc' => $documentoBuscar]);
        $pacienteData = $stmtP->fetch(PDO::FETCH_ASSOC);

        if ($pacienteData) {
            $idP = $pacienteData['idPaciente'];

            // Consultar todos los tratamientos en orden cronológico enlazados mediante la cita
            $sqlT = "SELECT t.nombre AS tratamiento, t.descripcion, t.fechaInicio, t.fechaFin, c.fechaHora AS fechaEmision 
                     FROM tratamiento t
                     INNER JOIN cita c ON t.idCita = c.idCita
                     WHERE c.idPaciente = :idP
                     ORDER BY t.fechaInicio ASC";
            $stmtT = $db->prepare($sqlT);
            $stmtT->execute([':idP' => $idP]);
            $historialTratamientos = $stmtT->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $mensajeError = "No se encontró ningún paciente registrado con el número de documento ingresado.";
        }
    }

} catch (PDOException $e) {
    $mensajeError = "Error en la base de datos: " . $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Historia Clínica - SGCM</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" />
    <style>
        @media print {
            .sidebar, .header, .no-print {
                display: none !important;
            }
            .content-area {
                margin: 0 !important;
                padding: 0 !important;
                width: 100% !important;
            }
            body {
                background: #fff !important;
            }
            .card-container {
                box-shadow: none !important;
                border: none !important;
                padding: 0 !important;
            }
        }
    </style>
</head>
<body>
    <div class="main-container">
        <!-- Menú Lateral Sidebar -->
        <aside class="sidebar no-print">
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
                <div class="card-container">
                    <div style="display: flex; justify-content: space-between; align-items: center;" class="no-print">
                        <h2>Consulta de Historia Clínica</h2>
                        <?php if ($pacienteData): ?>
                            <button onclick="window.print();" class="btn-accent" style="cursor: pointer; display: flex; align-items: center; gap: 5px;">
                                <span class="material-symbols-outlined">print</span> Imprimir / Descargar PDF
                            </button>
                        <?php endif; ?>
                    </div>
                    <br class="no-print">

                    <!-- Formulario de Búsqueda por Documento -->
                    <form method="GET" action="historia_Medica.php" class="no-print" style="margin-bottom: 25px;">
                        <div class="form-group" style="display: flex; gap: 15px; align-items: flex-end;">
                            <div style="flex: 1;">
                                <label for="documento" style="display: block; margin-bottom: 5px; font-weight: bold;">Número de Documento del Paciente *</label>
                                <input type="text" id="documento" name="documento" value="<?php echo htmlspecialchars($documentoBuscar); ?>" required placeholder="Ingrese la cédula del paciente..." style="width: 100%; padding: 10px; border-radius: 5px; border: 1px solid #ccc;">
                            </div>
                            <button type="submit" class="btn-accent" style="height: 42px; display: flex; align-items: center; gap: 5px; padding: 0 20px; cursor: pointer;">
                                <span class="material-symbols-outlined">search</span> Buscar
                            </button>
                        </div>
                    </form>

                    <?php if (!empty($mensajeError)): ?>
                        <div style="padding: 15px; background: #ffebee; color: #c62828; border-radius: 5px; margin-bottom: 20px; border: 1px solid #ffcdd2;">
                            <?php echo htmlspecialchars($mensajeError); ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($pacienteData): ?>
                        <!-- Formato Visual e Imprimible de la Historia Clínica -->
                        <div style="border: 1px solid #202938; padding: 30px; border-radius: 8px; background-color: #fff; margin-top: 20px;">
                            
                            <!-- Encabezado del Documento -->
                            <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #202938; padding-bottom: 15px; margin-bottom: 20px;">
                                <div>
                                    <h3 style="margin: 0; color: #202938; font-size: 1.5rem;">CONSULTORIO MÉDICO GENERAL</h3>
                                    <p style="margin: 4px 0 0 0; font-size: 0.95rem; font-weight: bold; color: #555;">HISTORIA CLÍNICA INTEGRAL</p>
                                </div>
                                <div style="text-align: right; font-size: 0.85rem; color: #666;">
                                    <strong>Fecha de Consulta:</strong> <?php echo date('Y-m-d H:i'); ?>
                                </div>
                            </div>

                            <!-- Datos Personales y de Contacto del Paciente -->
                            <h4 style="margin-bottom: 10px; color: #202938; border-bottom: 1px solid #ddd; padding-bottom: 5px;">1. Información del Paciente</h4>
                            <table style="width: 100%; margin-bottom: 25px; border-collapse: collapse; font-size: 0.95rem;">
                                <tr>
                                    <td style="padding: 8px;"><strong>Nombre Completo:</strong> <?php echo htmlspecialchars($pacienteData['nombre'] . ' ' . $pacienteData['apellido']); ?></td>
                                    <td style="padding: 8px;"><strong>Documento de Identidad:</strong> <?php echo htmlspecialchars($pacienteData['documento']); ?></td>
                                </tr>
                                <tr>
                                    <td style="padding: 8px;"><strong>Teléfono:</strong> <?php echo htmlspecialchars($pacienteData['telefono'] ?? 'No registrado'); ?></td>
                                    <td style="padding: 8px;"><strong>Correo Electrónico:</strong> <?php echo htmlspecialchars($pacienteData['email'] ?? 'No registrado'); ?></td>
                                </tr>
                                <tr>
                                    <td style="padding: 8px;"><strong>Tipo de Sangre:</strong> <?php echo htmlspecialchars($pacienteData['tipoSangre'] ?? 'No registrado'); ?></td>
                                    <td style="padding: 8px;"><strong>Fecha de Nacimiento:</strong> <?php echo htmlspecialchars($pacienteData['fechaNacimiento'] ?? 'No registrado'); ?></td>
                                </tr>
                                <tr>
                                    <td colspan="2" style="padding: 8px;"><strong>Persona de Contacto / Emergencia:</strong> <?php echo htmlspecialchars($pacienteData['contactoEmergenciaNombre'] . ' (' . $pacienteData['contactoEmergenciaTelefono'] . ')'); ?></td>
                                </tr>
                            </table>

                            <!-- Historial Cronológico de Tratamientos -->
                            <h4 style="margin-bottom: 10px; color: #202938; border-bottom: 1px solid #ddd; padding-bottom: 5px;">2. Historial Cronológico de Tratamientos</h4>
                            <?php if (!empty($historialTratamientos)): ?>
                                <table style="width: 100%; border-collapse: collapse; margin-top: 10px; margin-bottom: 40px; font-size: 0.9rem;" border="1" cellpadding="8">
                                    <thead>
                                        <tr style="background-color: #202938; color: white; text-align: left;">
                                            <th>Fecha Emisión (Cita)</th>
                                            <th>Tratamiento / Descripción</th>
                                            <th>Fecha Inicio</th>
                                            <th>Fecha Fin / Duración</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($historialTratamientos as $t): ?>
                                            <tr>
                                                <td style="vertical-align: top;"><?php echo htmlspecialchars($t['fechaEmision']); ?></td>
                                                <td style="vertical-align: top;">
                                                    <strong><?php echo htmlspecialchars($t['tratamiento']); ?></strong><br>
                                                    <span style="font-size: 0.85em; color: #555;"><?php echo htmlspecialchars($t['descripcion']); ?></span>
                                                </td>
                                                <td style="vertical-align: top;"><?php echo htmlspecialchars($t['fechaInicio']); ?></td>
                                                <td style="vertical-align: top;"><?php echo htmlspecialchars($t['fechaFin'] ? $t['fechaFin'] : 'En curso / Indefinido'); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            <?php else: ?>
                                <p style="color: #666; font-style: italic; margin-bottom: 40px;">No se registran tratamientos previos para este paciente.</p>
                            <?php endif; ?>

                            <!-- Firma de Constancia del Funcionario -->
                            <div style="margin-top: 50px; display: flex; justify-content: flex-end;">
                                <div style="text-align: center; width: 280px;">
                                    <div style="border-bottom: 1px solid #000; margin-bottom: 8px; height: 45px;"></div>
                                    <p style="margin: 0; font-weight: bold; font-size: 0.95rem;">Firma de Constancia</p>
                                    <p style="margin: 2px 0 0 0; font-size: 0.85rem; color: #555;">Funcionario Encargado / Médico</p>
                                    <p style="margin: 2px 0 0 0; font-size: 0.85rem; color: #555;">Consultorio Médico General</p>
                                </div>
                            </div>

                        </div>
                    <?php endif; ?>
                </div>
            </section>
        </main>
    </div>
</body>
</html>