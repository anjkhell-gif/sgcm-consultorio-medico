<?php
session_start();
require_once 'conexion.php';

$tipo = $_GET['tipo'] ?? '';
$id = $_GET['id'] ?? null;

if (!$tipo || !$id) {
    die("Parámetros insuficientes para generar la impresión.");
}

$database = new Conexion();
$db = $database->getConnection();

require_once 'auth.php';
verificarSesion();
if ($_SESSION['rol'] === 'paciente') {
    $consultas = [
        'tratamiento' => "SELECT c.idPaciente FROM tratamiento t JOIN cita c ON t.idCita = c.idCita WHERE t.idTratamiento = :id",
        'historia' => "SELECT idPaciente FROM historia_clinica WHERE idHistoria = :id",
        'factura' => "SELECT idPaciente FROM factura WHERE idFactura = :id",
    ];
    $s = $db->prepare($consultas[$tipo] ?? "SELECT 0 WHERE :id IS NULL");
    $s->execute([':id' => $id]);
    if ($s->fetchColumn() != obtenerIdPaciente()) {
        http_response_code(403);
        exit('No tiene permiso para ver este documento.');
    }
}

$titulo = "";
$datos = null;

try {
    switch ($tipo) {
        case 'tratamiento':
            $titulo = "Comprobante de Tratamiento";
            // Consulta relacional: Tratamiento -> Cita -> Paciente / Medico -> Usuario
            $sql = "SELECT 
                        t.idTratamiento,
                        t.nombre,
                        t.descripcion,
                        t.fechaInicio,
                        t.fechaFin,
                        p.documento AS documento_paciente,
                        CONCAT(p.nombre, ' ', p.apellido) AS nombre_paciente,
                        CONCAT(u_med.nombre, ' ', u_med.apellido) AS nombre_medico,
                        m.especialidad AS especialidad_medico
                    FROM tratamiento t
                    LEFT JOIN cita c ON t.idCita = c.idCita
                    LEFT JOIN paciente p ON c.idPaciente = p.idPaciente
                                        LEFT JOIN medico m ON c.idMedico = m.idMedico
                    LEFT JOIN usuario u_med ON m.idUsuario = u_med.idUsuario
                    WHERE t.idTratamiento = :id";
            
            $stmt = $db->prepare($sql);
            $stmt->execute([':id' => $id]);
            $datos = $stmt->fetch(PDO::FETCH_ASSOC);

            // Fallback de parámetros URL si los JOINs retornan nulos (para registros antiguos o pasados por URL)
            if ($datos) {
                if (empty($datos['documento_paciente']) && isset($_GET['doc'])) {
                    $datos['documento_paciente'] = $_GET['doc'];
                }
                if (empty($datos['nombre_paciente']) && isset($_GET['pac'])) {
                    $datos['nombre_paciente'] = $_GET['pac'];
                }
                if (empty($datos['nombre_medico']) && !empty($_GET['med'])) {
                    $datos['nombre_medico'] = $_GET['med'];
                }
            }
            break;

        case 'historia':
            $titulo = "Historia Clínica Médica";
            $sql = "SELECT 
                        h.idHistoria,
                        h.fechaCreacion,
                        p.documento AS documento_paciente,
                        CONCAT(p.nombre, ' ', p.apellido) AS paciente,
                        CONCAT(u_med.nombre, ' ', u_med.apellido) AS medico_atendio,
                        h.motivoConsulta,
                        h.diagnostico,
                        h.tratamiento,
                        h.signosVitales,
                        h.alergias,
                        h.antecedentesPersonales,
                        h.antecedentesFamiliares
                    FROM historia_clinica h
                    LEFT JOIN paciente p ON h.idPaciente = p.idPaciente
                                        LEFT JOIN medico m ON h.idMedico = m.idMedico
                    LEFT JOIN usuario u_med ON m.idUsuario = u_med.idUsuario
                    WHERE h.idHistoria = :id";
            $stmt = $db->prepare($sql);
            $stmt->execute([':id' => $id]);
            $datos = $stmt->fetch(PDO::FETCH_ASSOC);
            break;

        case 'factura':
            $titulo = "Factura de Venta";
            $sql = "SELECT 
                        f.idFactura,
                        f.numeroFactura,
                        f.fechaEmision,
                        f.concepto,
                        f.valorSubtotal,
                        f.porcentajeIva,
                        f.impuesto,
                        f.valorTotal,
                        f.estadoPago,
                        f.metodoPago,
                        p.documento AS documento_paciente,
                        CONCAT(p.nombre, ' ', p.apellido) AS nombre_paciente
                    FROM factura f
                    LEFT JOIN paciente p ON f.idPaciente = p.idPaciente
                                        WHERE f.idFactura = :id";
            $stmt = $db->prepare($sql);
            $stmt->execute([':id' => $id]);
            $datos = $stmt->fetch(PDO::FETCH_ASSOC);
            break;

        default:
            die("Tipo de documento no válido.");
    }
} catch (PDOException $e) {
    die("Error al consultar la base de datos: " . $e->getMessage());
}

if (!$datos) {
    die("No se encontraron registros para la solicitud realizada.");
}

// Función auxiliar para calcular tiempo/duración estimada entre fechas
$duracionEstimada = "No especificada";
if ($tipo === 'tratamiento' && !empty($datos['fechaInicio']) && !empty($datos['fechaFin'])) {
    $fInicio = new DateTime($datos['fechaInicio']);
    $fFin = new DateTime($datos['fechaFin']);
    $diferencia = $fInicio->diff($fFin);

    if ($diferencia->m > 0 || $diferencia->y > 0) {
        $mesesTotales = ($diferencia->y * 12) + $diferencia->m;
        $duracionEstimada = $mesesTotales . " mes(es)" . ($diferencia->d > 0 ? " y {$diferencia->d} día(s)" : "");
    } else {
        $duracionEstimada = $diferencia->d . " día(s)";
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $titulo; ?> - SGCM</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            color: #333;
            margin: 20px;
            padding: 0;
            background-color: #fff;
        }
        .print-container {
            max-width: 800px;
            margin: 0 auto;
            border: 1px solid #ccc;
            padding: 30px;
            border-radius: 8px;
        }
        .header {
            text-align: center;
            border-bottom: 2px solid #007bb5;
            padding-bottom: 10px;
            margin-bottom: 20px;
        }
        .header h1 { margin: 0; color: #007bb5; font-size: 24px; }
        .header p { margin: 5px 0 0; color: #666; font-size: 14px; text-transform: uppercase; letter-spacing: 1px; }
        
        .info-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 15px;
            background-color: #f9f9f9;
            padding: 15px;
            border-radius: 6px;
            margin-bottom: 20px;
            border: 1px solid #eee;
        }
        .info-item { font-size: 14px; }
        .info-item strong { color: #111; display: inline-block; margin-bottom: 2px; }

        .section-title {
            font-size: 15px;
            font-weight: bold;
            color: #007bb5;
            margin-top: 20px;
            margin-bottom: 8px;
            border-bottom: 1px solid #ddd;
            padding-bottom: 4px;
        }

        .text-box {
            background: #fff;
            padding: 5px 0;
            font-size: 14px;
            line-height: 1.6;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 15px;
        }
        table, th, td { border: 1px solid #ddd; }
        th, td { padding: 10px; text-align: left; font-size: 14px; }
        th { background-color: #f5f5f5; }

        .doctor-signature-area {
            margin-top: 60px;
            display: flex;
            justify-content: flex-end;
        }
        .signature-box {
            text-align: center;
            width: 280px;
            border-top: 1px solid #333;
            padding-top: 8px;
        }
        .doctor-name { font-weight: bold; font-size: 14px; color: #111; }
        .doctor-spec { font-size: 12px; color: #555; }

        .actions-bar {
            text-align: center;
            margin-bottom: 20px;
        }
        .btn-print {
            background-color: #007bb5;
            color: white;
            border: none;
            padding: 10px 20px;
            font-size: 14px;
            border-radius: 4px;
            cursor: pointer;
            font-weight: bold;
        }

        /* Ocultar elementos de UI durante la impresión */
        @media print {
            .actions-bar { display: none; }
            .print-container { border: none; padding: 0; }
            body { margin: 0; }
        }
    </style>
</head>
<body>

    <div class="actions-bar">
        <button onclick="window.print()" class="btn-print">Imprimir / Guardar en PDF</button>
    </div>

    <div class="print-container">
        <div class="header">
            <h1>Sistema de Gestión Centro Médico (SGCM)</h1>
            <p><?php echo $titulo; ?></p>
        </div>

        <?php if ($tipo === 'tratamiento'): ?>
            <!-- Información del Paciente y Tratamiento -->
            <div class="info-grid">
                <div class="info-item">
                    <strong>ID Tratamiento:</strong> #<?php echo htmlspecialchars($datos['idTratamiento']); ?>
                </div>
                <div class="info-item">
                    <strong>Documento Paciente:</strong> <?php echo htmlspecialchars($datos['documento_paciente'] ?? 'N/A'); ?>
                </div>
                <div class="info-item">
                    <strong>Nombre del Paciente:</strong> <?php echo htmlspecialchars($datos['nombre_paciente'] ?? 'Paciente General'); ?>
                </div>
                <div class="info-item">
                    <strong>Duración Estimada:</strong> <?php echo htmlspecialchars($duracionEstimada); ?>
                </div>
                <div class="info-item">
                    <strong>Fecha de Inicio:</strong> <?php echo htmlspecialchars($datos['fechaInicio'] ?? 'N/A'); ?>
                </div>
                <div class="info-item">
                    <strong>Fecha Estimada Fin:</strong> <?php echo htmlspecialchars($datos['fechaFin'] ?? 'En tratamiento'); ?>
                </div>
            </div>

            <!-- Contenido del Tratamiento -->
            <div class="section-title">Nombre del Tratamiento</div>
            <div class="text-box" style="font-weight: bold; font-size: 15px;">
                <?php echo htmlspecialchars($datos['nombre']); ?>
            </div>

            <div class="section-title">Descripción / Protocolo e Indicaciones</div>
            <div class="text-box">
                <p style="white-space: pre-line; text-align: justify; margin: 0;">
                    <?php echo nl2br(htmlspecialchars($datos['descripcion'])); ?>
                </p>
            </div>

            <!-- Firma y Datos del Médico Dinámicos -->
            <div class="doctor-signature-area">
                <div class="signature-box">
                    <div class="doctor-name">
                        <?php 
                            $nombreMed = !empty($datos['nombre_medico']) ? $datos['nombre_medico'] : 'Médico Tratante';
                            echo (strpos($nombreMed, 'Dr') === false ? 'Dr(a). ' : '') . htmlspecialchars($nombreMed);
                        ?>
                    </div>
                    <div class="doctor-spec">
                        Especialidad: <?php echo htmlspecialchars($datos['especialidad_medico'] ?? 'Medicina General'); ?>
                    </div>
                    <div style="font-size: 11px; color: #777; margin-top: 3px;">Firma / Registro Médico - SGCM</div>
                </div>
            </div>

        <?php elseif ($tipo === 'historia'): ?>
            <div class="info-grid">
                <div class="info-item"><strong>Fecha de Registro:</strong> <?php echo $datos['fechaCreacion']; ?></div>
                <div class="info-item"><strong>Paciente:</strong> <?php echo htmlspecialchars($datos['paciente']); ?> (<?php echo $datos['documento_paciente']; ?>)</div>
                <div class="info-item"><strong>Médico Tratante:</strong> <?php echo htmlspecialchars($datos['medico_atendio']); ?></div>
                <div class="info-item"><strong>Signos Vitales:</strong> <?php echo htmlspecialchars($datos['signosVitales']); ?></div>
            </div>
            <hr>
            <div class="info-item"><strong>Motivo de Consulta:</strong> <p><?php echo nl2br(htmlspecialchars($datos['motivoConsulta'])); ?></p></div>
            <div class="info-item"><strong>Diagnóstico:</strong> <p><?php echo nl2br(htmlspecialchars($datos['diagnostico'])); ?></p></div>
            <div class="info-item"><strong>Tratamiento Formulado:</strong> <p><?php echo nl2br(htmlspecialchars($datos['tratamiento'])); ?></p></div>
            <div class="info-item"><strong>Alergias:</strong> <p><?php echo htmlspecialchars($datos['alergias']); ?></p></div>

        <?php elseif ($tipo === 'factura'): ?>
            <div class="info-grid">
                <div class="info-item"><strong>N° Factura:</strong> <?php echo htmlspecialchars($datos['numeroFactura']); ?></div>
                <div class="info-item"><strong>Fecha Emisión:</strong> <?php echo $datos['fechaEmision']; ?></div>
                <div class="info-item"><strong>Paciente:</strong> <?php echo htmlspecialchars($datos['nombre_paciente']); ?></div>
                <div class="info-item"><strong>Documento:</strong> <?php echo htmlspecialchars($datos['documento_paciente']); ?></div>
                <div class="info-item"><strong>Estado de Pago:</strong> <?php echo htmlspecialchars($datos['estadoPago']); ?></div>
                <div class="info-item"><strong>Método de Pago:</strong> <?php echo htmlspecialchars($datos['metodoPago']); ?></div>
            </div>
            <table>
                <thead>
                    <tr>
                        <th>Concepto</th>
                        <th>Subtotal</th>
                        <th>IVA (<?php echo $datos['porcentajeIva']; ?>%)</th>
                        <th>Total</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td><?php echo htmlspecialchars($datos['concepto']); ?></td>
                        <td>$<?php echo number_format($datos['valorSubtotal'], 2); ?></td>
                        <td>$<?php echo number_format($datos['impuesto'], 2); ?></td>
                        <td><strong>$<?php echo number_format($datos['valorTotal'], 2); ?></strong></td>
                    </tr>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

</body>
</html>