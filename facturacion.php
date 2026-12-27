<?php
session_start();
require_once 'conexion.php';
require_once 'auth.php';

restringirAcceso(['admin', 'empleado']);

$mensajeError = "";
$mensajeExito = "";
$facturaGeneradaData = null;
$notaCreditoGeneradaData = null;

$database = new Conexion();
$db = $database->getConnection();

// Captura de parámetros de navegación y búsqueda
$tipoFacturacion = $_GET['tipo'] ?? 'consulta'; 
$documentoBusqueda = $_REQUEST['documento_paciente'] ?? '';
$busquedaFacturaNC = $_REQUEST['busqueda_factura'] ?? '';

$citasProgramadasPaciente = [];
$medicamentosDisponibles = [];
$facturaEncontradaNC = null;

try {
    // Cargar medicamentos con stock disponible[cite: 3]
    $sqlMed = "SELECT idMedicamento, nombreComercial, nombreGenerico, stockActual, precioVenta FROM medicamento WHERE stockActual > 0 ORDER BY nombreComercial ASC";
    $stmtM = $db->prepare($sqlMed);
    $stmtM->execute();
    $medicamentosDisponibles = $stmtM->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $mensajeError = "Error al cargar catálogo de medicamentos: " . $e->getMessage();
}

// PROCESAMIENTO DE ACCIONES (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $tipoAccion = $_POST['tipo_accion'] ?? '';
    $metodoPago = $_POST['metodoPago'] ?? 'Efectivo';
    
    // Mantener el documento de búsqueda si viene en el post[cite: 3]
    if (!empty($_POST['documento_paciente'])) {
        $documentoBusqueda = $_POST['documento_paciente'];
    }

    try {
        $db->beginTransaction();

        if ($tipoAccion === 'consulta') {
            $idCita = $_POST['idCita'] ?? null;
            if (!$idCita) {
                throw new Exception("Debe seleccionar una cita programada.");
            }

            // Validar que la cita no esté facturada previamente[cite: 3]
            $stmtCheck = $db->prepare("SELECT COUNT(*) FROM factura WHERE idCita = :cit AND estadoPago != 'Anulada'");
            $stmtCheck->execute([':cit' => $idCita]);
            if ($stmtCheck->fetchColumn() > 0) {
                throw new Exception("Esta cita ya cuenta con una factura activa generada.");
            }

            // Obtener datos de la cita y paciente[cite: 3]
            $stmtP = $db->prepare("SELECT c.idCita, c.idPaciente, p.documento, p.nombre, p.apellido FROM cita c INNER JOIN paciente p ON c.idPaciente = p.idPaciente WHERE c.idCita = :idCita");
            $stmtP->execute([':idCita' => $idCita]);
            $citaData = $stmtP->fetch(PDO::FETCH_ASSOC);

            if (!$citaData) {
                throw new Exception("No se encontró información de la cita seleccionada.");
            }

            $idPaciente = $citaData['idPaciente'];
            $documentoBusqueda = $citaData['documento'];
            $valorConsulta = 50000.00;
            $ivaConsulta = $valorConsulta * 0.19;
            $valorTotal = $valorConsulta + $ivaConsulta;
            $numeroFactura = 'FAC-CON-' . date('Ymd') . '-' . rand(100, 999);

            // Insertar factura[cite: 3]
            $sqlFactura = "INSERT INTO factura (numeroFactura, fechaEmision, valorSubtotal, impuesto, porcentajeIva, valorTotal, concepto, estadoPago, metodoPago, idCita, idPaciente)
                           VALUES (:num, NOW(), :sub, :imp, 19.00, :tot, 'Consulta médica general', 'Pagado', :met, :cit, :pac)";
            $stmtF = $db->prepare($sqlFactura);
            $stmtF->execute([
                ':num' => $numeroFactura, 
                ':sub' => $valorConsulta, 
                ':imp' => $ivaConsulta, 
                ':tot' => $valorTotal, 
                ':met' => $metodoPago, 
                ':cit' => $idCita, 
                ':pac' => $idPaciente
            ]);

            // Actualizar el estado de la cita: se mantiene como 'Programada' operativamente, 
            // pero actualizamos nuestro nuevo campo financiero 'estadoPago' a 'Pagado'.
            $stmtUpdCita = $db->prepare("UPDATE cita SET estado = 'Programada', estadoPago = 'Pagado' WHERE idCita = :cit");
            $stmtUpdCita->execute([':cit' => $idCita]);

            $db->commit();
            $mensajeExito = "¡Factura de consulta $numeroFactura generada con éxito y cita marcada como Pagada!";

            $facturaGeneradaData = [
                'tipo' => 'Consulta Médica',
                'numeroFactura' => $numeroFactura,
                'fecha' => date('Y-m-d H:i:s'),
                'paciente' => $citaData['nombre'] . ' ' . $citaData['apellido'],
                'documento' => $citaData['documento'],
                'metodoPago' => $metodoPago,
                'items' => [[
                    'concepto' => 'Consulta Médica General',
                    'cantidad' => 1,
                    'valorUnitario' => $valorConsulta,
                    'subtotal' => $valorConsulta,
                    'iva' => $ivaConsulta,
                    'total' => $valorTotal
                ]],
                'subtotal' => $valorConsulta,
                'impuesto' => $ivaConsulta,
                'total' => $valorTotal
            ];

        } elseif ($tipoAccion === 'medicamentos') {
            $documentoMed = $_POST['documento_paciente_med'] ?? '';
            $medicamentosSeleccionados = $_POST['medicamentos'] ?? [];

            if (empty($documentoMed)) {
                throw new Exception("Debe ingresar el documento del paciente.");
            }

            $stmtPac = $db->prepare("SELECT idPaciente, nombre, apellido FROM paciente WHERE documento = :doc");
            $stmtPac->execute([':doc' => $documentoMed]);
            $pacienteData = $stmtPac->fetch(PDO::FETCH_ASSOC);

            if (!$pacienteData) {
                throw new Exception("No se encontró un paciente registrado con ese documento.");
            }

            if (empty($medicamentosSeleccionados)) {
                throw new Exception("Debe seleccionar al menos un medicamento.");
            }

            $subtotalMedicamentos = 0;
            $detallesCalculados = [];
            $itemsFacturaVisual = [];

            foreach ($medicamentosSeleccionados as $med) {
                if (!empty($med['id']) && !empty($med['cantidad']) && intval($med['cantidad']) > 0) {
                    $idMed = intval($med['id']);
                    $cantComprar = intval($med['cantidad']);

                    $stmtStock = $db->prepare("SELECT stockActual, nombreComercial, precioVenta FROM medicamento WHERE idMedicamento = :id");
                    $stmtStock->execute([':id' => $idMed]);
                    $infoMed = $stmtStock->fetch(PDO::FETCH_ASSOC);

                    if (!$infoMed || intval($infoMed['stockActual']) < $cantComprar) {
                        throw new Exception("Stock insuficiente para: " . ($infoMed['nombreComercial'] ?? 'Medicamento'));
                    }

                    $precioUnitario = floatval($infoMed['precioVenta']);
                    $subtotalLinea = $precioUnitario * $cantComprar;
                    $ivaLinea = $subtotalLinea * 0.19;
                    $subtotalMedicamentos += $subtotalLinea;

                    $detallesCalculados[] = [
                        'idMedicamento' => $idMed,
                        'cantidad' => $cantComprar,
                        'precioUnitario' => $precioUnitario
                    ];

                    $itemsFacturaVisual[] = [
                        'concepto' => 'Medicamento: ' . $infoMed['nombreComercial'],
                        'cantidad' => $cantComprar,
                        'valorUnitario' => $precioUnitario,
                        'subtotal' => $subtotalLinea,
                        'iva' => $ivaLinea,
                        'total' => $subtotalLinea + $ivaLinea
                    ];
                }
            }

            if (empty($detallesCalculados)) {
                throw new Exception("Debe especificar cantidades válidas para los medicamentos.");
            }

            $impuestoMedicamentos = $subtotalMedicamentos * 0.19;
            $valorTotalMed = $subtotalMedicamentos + $impuestoMedicamentos;
            $numeroFacturaMed = 'FAC-MED-' . date('Ymd') . '-' . rand(100, 999);

            $sqlFacturaMed = "INSERT INTO factura (numeroFactura, fechaEmision, valorSubtotal, impuesto, porcentajeIva, valorTotal, concepto, estadoPago, metodoPago, idCita, idPaciente)
                              VALUES (:num, NOW(), :sub, :imp, 19.00, :tot, 'Venta de medicamentos', 'Pagado', :met, NULL, :pac)";
            $stmtFM = $db->prepare($sqlFacturaMed);
            $stmtFM->execute([
                ':num' => $numeroFacturaMed, 
                ':sub' => $subtotalMedicamentos, 
                ':imp' => $impuestoMedicamentos, 
                ':tot' => $valorTotalMed, 
                ':met' => $metodoPago, 
                ':pac' => $pacienteData['idPaciente']
            ]);
            $idFacturaGenerada = $db->lastInsertId();

            foreach ($detallesCalculados as $det) {
                $stmtDet = $db->prepare("INSERT INTO detalle_factura (idFactura, idMedicamento, cantidad, precioUnitario) VALUES (:fac, :med, :cant, :pre)");
                $stmtDet->execute([':fac' => $idFacturaGenerada, ':med' => $det['idMedicamento'], ':cant' => $det['cantidad'], ':pre' => $det['precioUnitario']]);

                $stmtUpd = $db->prepare("UPDATE medicamento SET stockActual = stockActual - :cant WHERE idMedicamento = :med");
                $stmtUpd->execute([':cant' => $det['cantidad'], ':med' => $det['idMedicamento']]);
            }

            $db->commit();
            $mensajeExito = "¡Factura de medicamentos $numeroFacturaMed generada con éxito!";

            $facturaGeneradaData = [
                'tipo' => 'Venta de Medicamentos',
                'numeroFactura' => $numeroFacturaMed,
                'fecha' => date('Y-m-d H:i:s'),
                'paciente' => $pacienteData['nombre'] . ' ' . $pacienteData['apellido'],
                'documento' => $documentoMed,
                'metodoPago' => $metodoPago,
                'items' => $itemsFacturaVisual,
                'subtotal' => $subtotalMedicamentos,
                'impuesto' => $impuestoMedicamentos,
                'total' => $valorTotalMed
            ];

        } elseif ($tipoAccion === 'notacredito') {
            $idFacturaAfectada = $_POST['idFacturaAfectada'] ?? null;
            $motivoNC = $_POST['motivo_nc'] ?? 'Anulación';
            $estadoDevolucion = $_POST['estado_devolucion'] ?? 'Bueno';

            if (!$idFacturaAfectada) {
                throw new Exception("No se especificó la factura a anular.");
            }

            $stmtOrig = $db->prepare("SELECT * FROM factura WHERE idFactura = :id");
            $stmtOrig->execute([':id' => $idFacturaAfectada]);
            $facturaOrig = $stmtOrig->fetch(PDO::FETCH_ASSOC);

            if (!$facturaOrig) {
                throw new Exception("La factura especificada no existe.");
            }

            $numeroNC = 'NC-' . date('Ymd') . '-' . rand(1000, 9999);
            
            // Anular factura[cite: 3]
            $stmtUpdF = $db->prepare("UPDATE factura SET estadoPago = 'Anulada' WHERE idFactura = :id");
            $stmtUpdF->execute([':id' => $idFacturaAfectada]);

            // Si tenía cita asociada, regresamos su estado de pago a 'Pendiente de Pago'[cite: 3]
            if (!empty($facturaOrig['idCita'])) {
                $stmtUpdC = $db->prepare("UPDATE cita SET estado = 'Programada', estadoPago = 'Pendiente de Pago' WHERE idCita = :cita");
                $stmtUpdC->execute([':cita' => $facturaOrig['idCita']]);
            }

            // Revertir inventario si aplica[cite: 3]
            $stmtDetalles = $db->prepare("SELECT * FROM detalle_factura WHERE idFactura = :id");
            $stmtDetalles->execute([':id' => $idFacturaAfectada]);
            $detallesOrig = $stmtDetalles->fetchAll(PDO::FETCH_ASSOC);

            $itemsNVisual = [];
            foreach ($detallesOrig as $det) {
                if ($estadoDevolucion === 'Bueno') {
                    $stmtRestock = $db->prepare("UPDATE medicamento SET stockActual = stockActual + :cant WHERE idMedicamento = :med");
                    $stmtRestock->execute([':cant' => $det['cantidad'], ':med' => $det['idMedicamento']]);
                }

                $stmtMedInfo = $db->prepare("SELECT nombreComercial FROM medicamento WHERE idMedicamento = :med");
                $stmtMedInfo->execute([':med' => $det['idMedicamento']]);
                $mInfo = $stmtMedInfo->fetch(PDO::FETCH_ASSOC);
                
                $subL = $det['cantidad'] * $det['precioUnitario'];
                $itemsNVisual[] = [
                    'concepto' => 'Reversión: ' . ($mInfo['nombreComercial'] ?? 'Medicamento'),
                    'cantidad' => $det['cantidad'],
                    'valorUnitario' => $det['precioUnitario'],
                    'subtotal' => $subL,
                    'iva' => $subL * 0.19,
                    'total' => ($subL * 1.19)
                ];
            }

            if (empty($detallesOrig)) {
                $itemsNVisual[] = [
                    'concepto' => 'Reversión de Consulta Médica',
                    'cantidad' => 1,
                    'valorUnitario' => $facturaOrig['valorSubtotal'],
                    'subtotal' => $facturaOrig['valorSubtotal'],
                    'iva' => $facturaOrig['impuesto'],
                    'total' => $facturaOrig['valorTotal']
                ];
            }

            $db->commit();
            $mensajeExito = "¡Nota Crédito $numeroNC generada con éxito!";

            $stmtPacNC = $db->prepare("SELECT nombre, apellido, documento FROM paciente WHERE idPaciente = :id");
            $stmtPacNC->execute([':id' => $facturaOrig['idPaciente']]);
            $pDataNC = $stmtPacNC->fetch(PDO::FETCH_ASSOC);

            $notaCreditoGeneradaData = [
                'numeroNC' => $numeroNC,
                'facturaAfectada' => $facturaOrig['numeroFactura'],
                'fecha' => date('Y-m-d H:i:s'),
                'paciente' => $pDataNC['nombre'] . ' ' . $pDataNC['apellido'],
                'documento' => $pDataNC['documento'],
                'motivo' => $motivoNC,
                'items' => $itemsNVisual,
                'subtotal' => $facturaOrig['valorSubtotal'],
                'impuesto' => $facturaOrig['impuesto'],
                'total' => $facturaOrig['valorTotal']
            ];
        }

    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $mensajeError = "Error en la operación: " . $e->getMessage();
    }
}

// CONSULTAS PARA MOSTRAR EN PANTALLA
try {
    if (!empty($documentoBusqueda) && $tipoFacturacion === 'consulta') {
        $sqlCitas = "SELECT c.idCita, c.fechaHora, p.idPaciente, p.documento, p.nombre, p.apellido
                     FROM cita c
                     INNER JOIN paciente p ON c.idPaciente = p.idPaciente
                     LEFT JOIN factura f ON c.idCita = f.idCita AND f.estadoPago != 'Anulada'
                     WHERE c.estado = 'Programada' 
                       AND c.estadoPago = 'Pendiente de Pago'
                       AND p.documento = :doc 
                       AND f.idFactura IS NULL
                     ORDER BY c.fechaHora ASC";
        $stmtC = $db->prepare($sqlCitas);
        $stmtC->execute([':doc' => $documentoBusqueda]);
        $citasProgramadasPaciente = $stmtC->fetchAll(PDO::FETCH_ASSOC);
    }

    if (!empty($busquedaFacturaNC) && $tipoFacturacion === 'notacredito') {
        $sqlF = "SELECT f.*, p.nombre, p.apellido, p.documento 
                 FROM factura f 
                 INNER JOIN paciente p ON f.idPaciente = p.idPaciente 
                 WHERE f.numeroFactura = :num AND f.estadoPago = 'Pagado'";
        $stmtF = $db->prepare($sqlF);
        $stmtF->execute([':num' => $busquedaFacturaNC]);
        $facturaEncontradaNC = $stmtF->fetch(PDO::FETCH_ASSOC);

        if (!$facturaEncontradaNC && empty($mensajeError)) {
            $mensajeError = "No se encontró una factura activa o pagada con el número: " . htmlspecialchars($busquedaFacturaNC);
        }
    }
} catch (PDOException $e) {
    $mensajeError = "Error al consultar registros: " . $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Módulo de Facturación y Caja - SGCM</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" />
    <style>
        @media print {
            .sidebar, .header, .no-print { display: none !important; }
            .content-area { margin: 0 !important; padding: 0 !important; width: 100% !important; }
            body { background: #fff !important; }
        }
        .tab-btn { padding: 10px 20px; cursor: pointer; border: none; background: #e0e0e0; font-weight: bold; border-radius: 5px 5px 0 0; text-decoration: none; display: inline-block; color: #333; }
        .tab-btn.active { background: #202938; color: white; }
        .fila-medicamento { display: flex; gap: 10px; margin-bottom: 10px; align-items: center; background: #fff; padding: 8px; border: 1px solid #ddd; border-radius: 5px; }
    </style>
</head>
<body>
    <div class="main-container">
        <aside class="sidebar no-print">
            <div class="sidebar-top"><span class="material-symbols-outlined icon-cross">add_circle</span></div>
            <?php mostrarMenu(); ?>
            <div class="sidebar-bottom"><a href="logout.php" class="nav-item"><span class="material-symbols-outlined">logout</span><span class="nav-text">Salir</span></a></div>
        </aside>

        <main class="content-area">
            <?php mostrarUsuario(); ?>

            <section class="dashboard-content">
                <div class="card-container">
                    <h2 class="no-print">Módulo de Facturación y Caja</h2>
                    <p class="no-print" style="color: #555; font-size: 0.9rem; margin-bottom: 15px;">Seleccione el trámite a realizar:</p>

                    <div class="no-print" style="display: flex; gap: 10px; margin-bottom: 20px; border-bottom: 2px solid #202938; padding-bottom: 5px;">
                        <a href="facturacion.php?tipo=consulta" class="tab-btn <?php echo ($tipoFacturacion === 'consulta') ? 'active' : ''; ?>">Facturar Consulta</a>
                        <a href="facturacion.php?tipo=medicamentos" class="tab-btn <?php echo ($tipoFacturacion === 'medicamentos') ? 'active' : ''; ?>">Facturar Medicamentos</a>
                        <a href="facturacion.php?tipo=notacredito" class="tab-btn <?php echo ($tipoFacturacion === 'notacredito') ? 'active' : ''; ?>" style="background: <?php echo ($tipoFacturacion === 'notacredito') ? '#a94442' : '#d9534f'; ?>; color: white;">Nota Crédito</a>
                    </div>

                    <?php if (!empty($mensajeError)): ?>
                        <div style="padding: 15px; background: #ffebee; color: #c62828; border-radius: 5px; margin-bottom: 20px; border: 1px solid #ffcdd2;">
                            <?php echo htmlspecialchars($mensajeError); ?>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($mensajeExito)): ?>
                        <div style="padding: 15px; background: #e8f5e9; color: #2e7d32; border-radius: 5px; margin-bottom: 20px; border: 1px solid #c8e6c9;">
                            <?php echo htmlspecialchars($mensajeExito); ?>
                        </div>
                    <?php endif; ?>

                    <!-- OPCIÓN 1: CONSULTA -->
                    <?php if ($tipoFacturacion === 'consulta'): ?>
                        <div class="no-print" style="background: #f8f9fa; padding: 20px; border-radius: 8px; border: 1px solid #e9ecef; margin-bottom: 25px;">
                            <h3>Buscar Citas del Paciente</h3>
                            <form method="GET" action="facturacion.php" style="display: flex; gap: 10px; margin-top: 10px;">
                                <input type="hidden" name="tipo" value="consulta">
                                <input type="text" name="documento_paciente" value="<?php echo htmlspecialchars($documentoBusqueda); ?>" placeholder="Número de cédula..." required style="flex: 1; padding: 10px; border-radius: 5px; border: 1px solid #ccc;">
                                <button type="submit" style="padding: 10px 20px; background: #202938; color: white; border: none; border-radius: 5px; cursor: pointer;">Buscar</button>
                            </form>
                        </div>

                        <?php if (!empty($documentoBusqueda)): ?>
                            <?php if (!empty($citasProgramadasPaciente)): ?>
                                <form method="POST" action="facturacion.php?tipo=consulta" class="no-print">
                                    <input type="hidden" name="tipo_accion" value="consulta">
                                    <input type="hidden" name="documento_paciente" value="<?php echo htmlspecialchars($documentoBusqueda); ?>">
                                    <div class="form-group" style="margin-bottom: 20px;">
                                        <label for="idCita" style="font-weight: bold; display: block; margin-bottom: 8px;">Citas Programadas Disponibles *</label>
                                        <select name="idCita" id="idCita" required style="width: 100%; padding: 10px; border-radius: 5px; border: 1px solid #ccc;">
                                            <option value="">-- Seleccione una cita --</option>
                                            <?php foreach ($citasProgramadasPaciente as $c): ?>
                                                <option value="<?php echo $c['idCita']; ?>" <?php echo (($_GET['idCita'] ?? '') == $c['idCita']) ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars("Cita ID: {$c['idCita']} | Paciente: {$c['nombre']} {$c['apellido']} | Fecha: {$c['fechaHora']}"); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="form-group" style="margin-bottom: 20px;">
                                        <label for="metodoPago" style="font-weight: bold; display: block; margin-bottom: 8px;">Método de Pago *</label>
                                        <select name="metodoPago" id="metodoPago" style="width: 100%; padding: 10px; border-radius: 5px; border: 1px solid #ccc;">
                                            <option value="Efectivo">Efectivo</option>
                                            <option value="Tarjeta">Tarjeta</option>
                                            <option value="Transferencia">Transferencia</option>
                                        </select>
                                    </div>
                                    <button type="submit" style="padding: 12px 25px; background: #28a745; color: white; border: none; border-radius: 5px; cursor: pointer; font-weight: bold;">Cobrar Consulta</button>
                                </form>
                            <?php else: ?>
                                <div style="padding: 15px; background: #fff3cd; color: #856404; border-radius: 5px; border: 1px solid #ffeeba;">
                                    No hay citas pendientes para facturar con este número de documento.
                                </div>
                            <?php endif; ?>
                        <?php endif; ?>
                    <?php endif; ?>

                    <!-- OPCIÓN 2: MEDICAMENTOS -->
                    <?php if ($tipoFacturacion === 'medicamentos'): ?>
                        <form method="POST" action="facturacion.php?tipo=medicamentos" class="no-print" style="background: #f8f9fa; padding: 20px; border-radius: 8px; border: 1px solid #e9ecef;">
                            <input type="hidden" name="tipo_accion" value="medicamentos">
                            
                            <div style="display: flex; gap: 15px; margin-bottom: 20px;">
                                <div style="flex: 2;">
                                    <label style="font-weight: bold; display: block; margin-bottom: 8px;">Documento del Paciente *</label>
                                    <input type="text" name="documento_paciente_med" placeholder="Cédula..." required style="width: 100%; padding: 10px; border-radius: 5px; border: 1px solid #ccc;">
                                </div>
                                <div style="flex: 1;">
                                    <label style="font-weight: bold; display: block; margin-bottom: 8px;">Método de Pago *</label>
                                    <select name="metodoPago" style="width: 100%; padding: 10px; border-radius: 5px; border: 1px solid #ccc;">
                                        <option value="Efectivo">Efectivo</option>
                                        <option value="Tarjeta">Tarjeta</option>
                                        <option value="Transferencia">Transferencia</option>
                                    </select>
                                </div>
                            </div>

                            <h3>Detalle de Medicamentos</h3>
                            <div id="contenedor-medicamentos">
                                <div class="fila-medicamento">
                                    <select name="medicamentos[0][id]" class="select-medicamento" style="flex: 3; padding: 8px; border-radius: 5px; border: 1px solid #ccc;" required onchange="calcularTotalesTabla()">
                                        <option value="" data-precio="0">-- Seleccionar --</option>
                                        <?php foreach ($medicamentosDisponibles as $m): ?>
                                            <option value="<?php echo $m['idMedicamento']; ?>" data-precio="<?php echo $m['precioVenta']; ?>">
                                                <?php echo htmlspecialchars("{$m['nombreComercial']} (Stock: {$m['stockActual']}) - $" . number_format($m['precioVenta'], 2)); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <input type="number" name="medicamentos[0][cantidad]" class="input-cantidad" min="1" value="1" style="flex: 1; padding: 8px; border-radius: 5px; border: 1px solid #ccc;" required oninput="calcularTotalesTabla()">
                                    <button type="button" style="background: #d9534f; color: white; border: none; padding: 8px 12px; border-radius: 4px; cursor: pointer;" onclick="eliminarFilaMedicamento(this)">X</button>
                                </div>
                            </div>
                            
                            <button type="button" id="agregar-mas" style="margin-top: 10px; padding: 8px 15px; background: #6c757d; color: white; border: none; border-radius: 4px; cursor: pointer;">+ Añadir otro</button>

                            <div style="margin-top: 25px; background: #fff; padding: 15px; border: 1px solid #ccc; border-radius: 6px;">
                                <h4>Resumen</h4>
                                <table style="width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 0.9rem;" border="1" cellpadding="6">
                                    <thead>
                                        <tr style="background-color: #202938; color: white;">
                                            <th>Concepto</th><th>Cant.</th><th>Vr. Unitario</th><th>Subtotal</th><th>IVA</th><th>Total</th>
                                        </tr>
                                    </thead>
                                    <tbody id="tabla-preview-cuerpo"></tbody>
                                </table>
                                <div style="text-align: right; margin-top: 10px;">
                                    <strong>TOTAL: <span id="lbl-total">$0.00</span></strong>
                                </div>
                            </div>

                            <button type="submit" style="margin-top: 20px; padding: 12px 25px; background: #007bff; color: white; border: none; border-radius: 5px; cursor: pointer; font-weight: bold;">Generar Venta</button>
                        </form>
                    <?php endif; ?>

                    <!-- OPCIÓN 3: NOTA CRÉDITO -->
                    <?php if ($tipoFacturacion === 'notacredito'): ?>
                        <div class="no-print" style="background: #fff3f3; padding: 20px; border-radius: 8px; border: 1px solid #f5c6cb; margin-bottom: 25px;">
                            <h3 style="color: #a94442;">Anulación de Factura</h3>
                            <form method="GET" action="facturacion.php" style="display: flex; gap: 10px; margin-top: 10px;">
                                <input type="hidden" name="tipo" value="notacredito">
                                <input type="text" name="busqueda_factura" value="<?php echo htmlspecialchars($busquedaFacturaNC); ?>" placeholder="N° de factura..." required style="flex: 1; padding: 10px; border-radius: 5px; border: 1px solid #ccc;">
                                <button type="submit" style="padding: 10px 20px; background: #d9534f; color: white; border: none; border-radius: 5px; cursor: pointer;">Buscar</button>
                            </form>
                        </div>

                        <?php if (!empty($facturaEncontradaNC)): ?>
                            <form method="POST" action="facturacion.php?tipo=notacredito" class="no-print" style="background: #fff; padding: 20px; border: 1px solid #ddd; border-radius: 8px;">
                                <input type="hidden" name="tipo_accion" value="notacredito">
                                <input type="hidden" name="idFacturaAfectada" value="<?php echo $facturaEncontradaNC['idFactura']; ?>">
                                <p><strong>Factura:</strong> <?php echo $facturaEncontradaNC['numeroFactura']; ?></p>
                                <p><strong>Paciente:</strong> <?php echo htmlspecialchars($facturaEncontradaNC['nombre'] . ' ' . $facturaEncontradaNC['apellido']); ?></p>
                                <p><strong>Total:</strong> $<?php echo number_format($facturaEncontradaNC['valorTotal'], 2); ?></p>
                                
                                <div style="margin: 15px 0;">
                                    <label style="font-weight: bold; display: block; margin-bottom: 5px;">Motivo *</label>
                                    <textarea name="motivo_nc" rows="3" required style="width: 100%; padding: 8px; border-radius: 5px; border: 1px solid #ccc;"></textarea>
                                </div>
                                <div style="margin: 15px 0;">
                                    <label style="font-weight: bold; display: block; margin-bottom: 5px;">Estado de devolución de inventario *</label>
                                    <select name="estado_devolucion" required style="width: 100%; padding: 8px; border-radius: 5px; border: 1px solid #ccc;">
                                        <option value="Bueno">Bueno (Reingresa a stock)</option>
                                        <option value="Dañado">Dañado (No reingresa)</option>
                                    </select>
                                </div>
                                <button type="submit" style="padding: 12px 25px; background: #d9534f; color: white; border: none; border-radius: 5px; cursor: pointer; font-weight: bold;">Generar Nota Crédito</button>
                            </form>
                        <?php endif; ?>
                    <?php endif; ?>
                   
                    <!-- COMPROBANTE IMPRIMIBLE -->
                    <?php if (!empty($facturaGeneradaData) || !empty($notaCreditoGeneradaData)):
                        $dataImpresion = $facturaGeneradaData ?? $notaCreditoGeneradaData;
                        $esNC = !empty($notaCreditoGeneradaData);
                    ?>
                        <div style="border: 2px dashed #333; padding: 25px; border-radius: 8px; background-color: #fff; margin-top: 30px;">
                            <div style="text-align: center; border-bottom: 2px solid #333; padding-bottom: 10px; margin-bottom: 15px;">
                                <h3>COMPROBANTE DE CAJA</h3>
                                <p><?php echo $esNC ? 'NOTA CRÉDITO: ' . $dataImpresion['numeroNC'] : 'FACTURA: ' . $dataImpresion['numeroFactura']; ?></p>
                            </div>
                            <p><strong>Paciente:</strong> <?php echo htmlspecialchars($dataImpresion['paciente']); ?></p>
                            <p><strong>Fecha:</strong> <?php echo $dataImpresion['fecha']; ?></p>
                            <table style="width: 100%; border-collapse: collapse; margin-top: 15px;" border="1" cellpadding="6">
                                <tr style="background: #202938; color: white;">
                                    <th>Concepto</th><th>Cant.</th><th>Vr. Unitario</th><th>Total</th>
                                </tr>
                                <?php foreach ($dataImpresion['items'] as $item): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($item['concepto']); ?></td>
                                        <td><?php echo $item['cantidad']; ?></td>
                                        <td>$<?php echo number_format($item['valorUnitario'], 2); ?></td>
                                        <td>$<?php echo number_format($item['total'], 2); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </table>
                            <div style="text-align: right; margin-top: 15px;">
                                <h3>TOTAL: $<?php echo number_format($dataImpresion['total'], 2); ?></h3>
                            </div>
                            <div style="text-align: center; margin-top: 20px;" class="no-print">
                                <button onclick="window.print()" style="padding: 10px 20px; background: #007bff; color: white; border: none; border-radius: 5px; cursor: pointer;">Imprimir</button>
                            </div>
                        </div>
                    <?php endif; ?>

                </div>
            </section>
        </main>
    </div>

    <script>
        let contadorFila = 1;
        const btnAgregar = document.getElementById('agregar-mas');

        function calcularTotalesTabla() {
            const filas = document.querySelectorAll('.fila-medicamento');
            const tbodyPreview = document.getElementById('tabla-preview-cuerpo');
            if (!tbodyPreview) return;

            tbodyPreview.innerHTML = '';
            let acumuladoTotal = 0;

            filas.forEach((fila) => {
                const select = fila.querySelector('.select-medicamento');
                const inputCant = fila.querySelector('.input-cantidad');
                if (!select || !inputCant) return;

                const optionSelected = select.options[select.selectedIndex];
                const nombreMed = optionSelected.text.split(' (Stock:')[0];
                const precio = parseFloat(optionSelected.getAttribute('data-precio')) || 0;
                const cantidad = parseInt(inputCant.value) || 0;

                if (select.value && cantidad > 0) {
                    const subtotal = precio * cantidad;
                    const iva = subtotal * 0.19;
                    const totalLinea = subtotal + iva;
                    acumuladoTotal += totalLinea;

                    const tr = document.createElement('tr');
                    tr.innerHTML = `
                        <td>${nombreMed}</td>
                        <td>${cantidad}</td>
                        <td>$${precio.toFixed(2)}</td>
                        <td>$${subtotal.toFixed(2)}</td>
                        <td>$${iva.toFixed(2)}</td>
                        <td>$${totalLinea.toFixed(2)}</td>
                    `;
                    tbodyPreview.appendChild(tr);
                }
            });

            const lblTot = document.getElementById('lbl-total');
            if (lblTot) lblTot.textContent = '$' + acumuladoTotal.toFixed(2);
        }

        function eliminarFilaMedicamento(btn) {
            const filas = document.querySelectorAll('.fila-medicamento');
            if (filas.length > 1) {
                btn.closest('.fila-medicamento').remove();
                calcularTotalesTabla();
            } else {
                alert("Debe mantenerse al menos una línea.");
            }
        }

        if (btnAgregar) {
            btnAgregar.addEventListener('click', function() {
                const container = document.getElementById('contenedor-medicamentos');
                const nuevaFila = document.createElement('div');
                nuevaFila.className = 'fila-medicamento';
                nuevaFila.innerHTML = `
                    <select name="medicamentos[${contadorFila}][id]" class="select-medicamento" style="flex: 3; padding: 8px; border-radius: 5px; border: 1px solid #ccc;" required onchange="calcularTotalesTabla()">
                        <option value="" data-precio="0">-- Seleccionar --</option>
                        <?php foreach ($medicamentosDisponibles as $m): ?>
                            <option value="<?php echo $m['idMedicamento']; ?>" data-precio="<?php echo $m['precioVenta']; ?>">
                                <?php echo htmlspecialchars("{$m['nombreComercial']} (Stock: {$m['stockActual']}) - $" . number_format($m['precioVenta'], 2)); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <input type="number" name="medicamentos[${contadorFila}][cantidad]" class="input-cantidad" min="1" value="1" style="flex: 1; padding: 8px; border-radius: 5px; border: 1px solid #ccc;" required oninput="calcularTotalesTabla()">
                    <button type="button" style="background: #d9534f; color: white; border: none; padding: 8px 12px; border-radius: 4px; cursor: pointer;" onclick="eliminarFilaMedicamento(this)">X</button>
                `;
                container.appendChild(nuevaFila);
                contadorFila++;
                calcularTotalesTabla();
            });
        }
    </script>
</body>
</html>