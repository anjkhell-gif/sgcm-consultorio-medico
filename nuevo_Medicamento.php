<?php
session_start();
require_once 'conexion.php';

require_once 'auth.php';
// Solo permitimos el acceso al rol 'admin' y 'empleado',
restringirAcceso(['admin', 'empleado']);

$mensajeExito = "";
$mensajeError = "";
$modo = $_GET['modo'] ?? 'crear'; // Valores: crear, consultar, reabastecer, inventario

$database = new Conexion();
$db = $database->getConnection();

$medBuscado = [
    'idMedicamento' => '',
    'nombreComercial' => '',
    'nombreGenerico' => '',
    'formaFarmaceutica' => '',
    'numeroLote' => '',
    'stockActual' => '0',
    'fechaVencimiento' => '',
    'contraindicaciones' => ''
];

// -------------------------------------------------------------------
// 1. PROCESAMIENTO DE ACCIONES (POST)
// -------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';

    // CREAR MEDICAMENTO NUEVO
    if ($accion === 'guardar_nuevo') {
        $nombreComercial = trim($_POST['nombreComercial'] ?? '');
        $nombreGenerico = trim($_POST['nombreGenerico'] ?? '');
        $formaFarmaceutica = trim($_POST['formaFarmaceutica'] ?? '');
        $numeroLote = trim($_POST['numeroLote'] ?? '');
        $stockActual = intval($_POST['stockActual'] ?? 0);
        $fechaVencimiento = $_POST['fechaVencimiento'] ?? null;
        $contraindicaciones = trim($_POST['contraindicaciones'] ?? '');

        if (!empty($nombreComercial) && !empty($numeroLote) && !empty($fechaVencimiento)) {
            try {
                $query = "INSERT INTO medicamento (nombreComercial, nombreGenerico, formaFarmaceutica, numeroLote, stockActual, fechaVencimiento, contraindicaciones) 
                          VALUES (:nombreComercial, :nombreGenerico, :formaFarmaceutica, :numeroLote, :stockActual, :fechaVencimiento, :contraindicaciones)";
                
                $stmt = $db->prepare($query);
                $stmt->execute([
                    ':nombreComercial' => $nombreComercial,
                    ':nombreGenerico' => $nombreGenerico,
                    ':formaFarmaceutica' => $formaFarmaceutica,
                    ':numeroLote' => $numeroLote,
                    ':stockActual' => $stockActual,
                    ':fechaVencimiento' => !empty($fechaVencimiento) ? $fechaVencimiento : null,
                    ':contraindicaciones' => $contraindicaciones
                ]);

                $mensajeExito = "Nuevo medicamento registrado correctamente con Lote: {$numeroLote}.";
                $modo = 'crear';
            } catch (PDOException $e) {
                $mensajeError = "Error al crear registro: " . $e->getMessage();
                $modo = 'crear';
            }
        } else {
            $mensajeError = "Campos obligatorios requeridos: Nombre Comercial, Lote y Vencimiento.";
            $modo = 'crear';
        }
    }

    // MODIFICAR FICHA TÉCNICA
    elseif ($accion === 'actualizar_ficha') {
        $idMedicamento = $_POST['idMedicamento'] ?? null;
        $nombreComercial = trim($_POST['nombreComercial'] ?? '');
        $nombreGenerico = trim($_POST['nombreGenerico'] ?? '');
        $formaFarmaceutica = trim($_POST['formaFarmaceutica'] ?? '');
        $numeroLote = trim($_POST['numeroLote'] ?? '');
        $stockActual = intval($_POST['stockActual'] ?? 0);
        $fechaVencimiento = $_POST['fechaVencimiento'] ?? null;
        $contraindicaciones = trim($_POST['contraindicaciones'] ?? '');

        if (!empty($idMedicamento) && !empty($nombreComercial)) {
            try {
                $query = "UPDATE medicamento 
                          SET nombreComercial = :nombreComercial, 
                              nombreGenerico = :nombreGenerico, 
                              formaFarmaceutica = :formaFarmaceutica, 
                              numeroLote = :numeroLote, 
                              stockActual = :stockActual, 
                              fechaVencimiento = :fechaVencimiento, 
                              contraindicaciones = :contraindicaciones 
                          WHERE idMedicamento = :id";
                
                $stmt = $db->prepare($query);
                $stmt->execute([
                    ':nombreComercial' => $nombreComercial,
                    ':nombreGenerico' => $nombreGenerico,
                    ':formaFarmaceutica' => $formaFarmaceutica,
                    ':numeroLote' => $numeroLote,
                    ':stockActual' => $stockActual,
                    ':fechaVencimiento' => !empty($fechaVencimiento) ? $fechaVencimiento : null,
                    ':contraindicaciones' => $contraindicaciones,
                    ':id' => $idMedicamento
                ]);

                $mensajeExito = "Ficha del medicamento actualizada con éxito.";
                $modo = 'consultar';
            } catch (PDOException $e) {
                $mensajeError = "Error al actualizar: " . $e->getMessage();
                $modo = 'consultar';
            }
        }
    }

    // REABASTECIMIENTO DE EXISTENCIAS
    elseif ($accion === 'ingreso_reabastecimiento') {
        $idMedicamento = $_POST['idMedicamento'] ?? null;
        $nuevoLote = trim($_POST['numeroLote'] ?? '');
        $nuevaFechaVenc = $_POST['fechaVencimiento'] ?? null;
        $cantidadIngreso = intval($_POST['cantidadIngreso'] ?? 0);

        if (!empty($idMedicamento) && $cantidadIngreso > 0 && !empty($nuevoLote)) {
            try {
                $query = "UPDATE medicamento 
                          SET stockActual = stockActual + :cantidad, 
                              numeroLote = :lote, 
                              fechaVencimiento = :vencimiento 
                          WHERE idMedicamento = :id";
                
                $stmt = $db->prepare($query);
                $stmt->execute([
                    ':cantidad' => $cantidadIngreso,
                    ':lote' => $nuevoLote,
                    ':vencimiento' => !empty($nuevaFechaVenc) ? $nuevaFechaVenc : null,
                    ':id' => $idMedicamento
                ]);

                $mensajeExito = "Reabastecimiento exitoso (+{$cantidadIngreso} unidades). Lote activo: {$nuevoLote}.";
                $modo = 'reabastecer';
            } catch (PDOException $e) {
                $mensajeError = "Error en reabastecimiento: " . $e->getMessage();
                $modo = 'reabastecer';
            }
        } else {
            $mensajeError = "Complete todos los campos del formulario de entrada.";
            $modo = 'reabastecer';
        }
    }
}

// -------------------------------------------------------------------
// 2. CONSULTAS Y CARGA DE DATOS (GET)
// -------------------------------------------------------------------
if ($modo === 'consultar' && isset($_GET['busqueda']) && !empty($_GET['busqueda'])) {
    $criterio = trim($_GET['busqueda']);
    try {
        $query = "SELECT * FROM medicamento WHERE idMedicamento = :crit OR nombreComercial LIKE :critLike OR numeroLote LIKE :critLike LIMIT 1";
        $stmt = $db->prepare($query);
        $stmt->execute([
            ':crit' => $criterio,
            ':critLike' => "%{$criterio}%"
        ]);
        $resultado = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($resultado) {
            $medBuscado = $resultado;
        } else {
            $mensajeError = "No se encontraron resultados para: '{$criterio}'.";
        }
    } catch (PDOException $e) {
        $mensajeError = "Error de búsqueda: " . $e->getMessage();
    }
}

// Cargar catálogo completo para el selector de reabastecimiento y tabla de inventario
$catalogoMedicamentos = [];
try {
    $stmtCat = $db->query("SELECT * FROM medicamento ORDER BY nombreComercial ASC");
    $catalogoMedicamentos = $stmtCat->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // Silencioso
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestión de Medicamentos - SGCM</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" />
    <style>
        .action-nav {
            display: flex;
            gap: 12px;
            margin-bottom: 25px;
            border-bottom: 2px solid #eef2f5;
            padding-bottom: 15px;
            flex-wrap: wrap;
        }
        .btn-action {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 10px 18px;
            background-color: #f8f9fa;
            color: #333;
            border: 1px solid #dcdfe3;
            border-radius: 6px;
            text-decoration: none;
            font-weight: 500;
            transition: all 0.2s ease;
        }
        .btn-action:hover, .btn-action.active {
            background-color: #00a896;
            color: #ffffff;
            border-color: #00a896;
        }
        .btn-pdf {
            background-color: #e63946;
            color: #ffffff;
            border-color: #e63946;
        }
        .btn-pdf:hover {
            background-color: #c1121f;
            border-color: #c1121f;
        }
        .grid-2 {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 15px;
        }
        .grid-3 {
            display: grid;
            grid-template-columns: 1fr 1fr 1fr;
            gap: 15px;
        }
        .search-box {
            display: flex;
            gap: 10px;
            background: #f4f6f8;
            padding: 15px;
            border-radius: 6px;
            margin-bottom: 20px;
        }
        .alert-success {
            color: #155724;
            background-color: #d4edda;
            border: 1px solid #c3e6cb;
            padding: 12px;
            border-radius: 5px;
            margin-bottom: 15px;
        }
        .alert-danger {
            color: #721c24;
            background-color: #f8d7da;
            border: 1px solid #f5c6cb;
            padding: 12px;
            border-radius: 5px;
            margin-bottom: 15px;
        }
        .tabla-inventario {
            width: 100%;
            border-collapse: collapse;
            margin-top: 15px;
        }
        .tabla-inventario th, .tabla-inventario td {
            border: 1px solid #e2e8f0;
            padding: 12px;
            text-align: left;
            font-size: 0.9rem;
        }
        .tabla-inventario th {
            background-color: #f1f5f9;
            color: #334155;
            font-weight: 600;
        }
        .tabla-inventario tr:nth-child(even) {
            background-color: #f8fafc;
        }
        .badge-stock {
            padding: 4px 8px;
            border-radius: 4px;
            font-weight: bold;
            font-size: 0.85rem;
        }
        .stock-ok { background-color: #d1fae5; color: #065f46; }
        .stock-low { background-color: #fee2e2; color: #991b1b; }
    </style>
</head>
<body>
    <div class="main-container">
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
                <div class="card-container">

                    <?php if (!empty($mensajeExito)): ?>
                        <div class="alert-success"><?php echo htmlspecialchars($mensajeExito); ?></div>
                    <?php endif; ?>
                    <?php if (!empty($mensajeError)): ?>
                        <div class="alert-danger"><?php echo htmlspecialchars($mensajeError); ?></div>
                    <?php endif; ?>

                    <!-- Navegación con 4 Botones Integrados -->
                    <div class="action-nav">
                        <a href="nuevo_Medicamento.php?modo=crear" class="btn-action <?php echo $modo === 'crear' ? 'active' : ''; ?>">
                            <span class="material-symbols-outlined">add_circle</span> Nuevo Medicamento
                        </a>
                        <a href="nuevo_Medicamento.php?modo=consultar" class="btn-action <?php echo $modo === 'consultar' ? 'active' : ''; ?>">
                            <span class="material-symbols-outlined">search</span> Consultar / Modificar
                        </a>
                        <a href="nuevo_Medicamento.php?modo=reabastecer" class="btn-action <?php echo $modo === 'reabastecer' ? 'active' : ''; ?>">
                            <span class="material-symbols-outlined">inventory</span> Entrada de Existencias
                        </a>
                        <a href="nuevo_Medicamento.php?modo=inventario" class="btn-action <?php echo $modo === 'inventario' ? 'active' : ''; ?>">
                            <span class="material-symbols-outlined">list_alt</span> Ver Inventario / PDF
                        </a>
                    </div>

                    <!-- MODO 1: CREAR NUEVO MEDICAMENTO -->
                    <?php if ($modo === 'crear'): ?>
                        <h2>Registrar Nuevo Medicamento</h2>
                        <br>
                        <form action="nuevo_Medicamento.php" method="POST">
                            <input type="hidden" name="accion" value="guardar_nuevo">

                            <div class="grid-2">
                                <div class="form-group">
                                    <label for="nombreComercial">Nombre Comercial *</label>
                                    <input type="text" id="nombreComercial" name="nombreComercial" placeholder="Ej. Dolex, Advil" required>
                                </div>
                                <div class="form-group">
                                    <label for="nombreGenerico">Nombre Genérico / Principio Activo</label>
                                    <input type="text" id="nombreGenerico" name="nombreGenerico" placeholder="Ej. Acetaminofén">
                                </div>
                            </div>
                            <br>

                            <div class="grid-3">
                                <div class="form-group">
                                    <label for="formaFarmaceutica">Forma Farmacéutica</label>
                                    <input type="text" id="formaFarmaceutica" name="formaFarmaceutica" placeholder="Ej. Tableta 500mg">
                                </div>
                                <div class="form-group">
                                    <label for="numeroLote">Número de Lote (INVIMA) *</label>
                                    <input type="text" id="numeroLote" name="numeroLote" placeholder="Ej. LOT-2026-A" required>
                                </div>
                                <div class="form-group">
                                    <label for="stockActual">Stock Inicial *</label>
                                    <input type="number" id="stockActual" name="stockActual" min="0" value="0" required>
                                </div>
                            </div>
                            <br>

                            <div class="form-group">
                                <label for="fechaVencimiento">Fecha de Vencimiento *</label>
                                <input type="date" id="fechaVencimiento" name="fechaVencimiento" required>
                            </div>
                            <br>

                            <div class="form-group">
                                <label for="contraindicaciones">Contraindicaciones / Observaciones</label>
                                <textarea id="contraindicaciones" name="contraindicaciones" rows="3"></textarea>
                            </div>
                            <br>

                            <button type="submit" class="btn-accent">
                                <span class="material-symbols-outlined">save</span> Guardar Medicamento
                            </button>
                        </form>
                    <?php endif; ?>

                    <!-- MODO 2: CONSULTAR Y MODIFICAR -->
                    <?php if ($modo === 'consultar'): ?>
                        <h2>Consultar o Editar Ficha Técnica</h2>
                        <br>
                        <form action="nuevo_Medicamento.php" method="GET" class="search-box">
                            <input type="hidden" name="modo" value="consultar">
                            <input type="text" name="busqueda" placeholder="Buscar por Nombre, Genérico o Lote..." value="<?php echo htmlspecialchars($_GET['busqueda'] ?? ''); ?>" style="flex: 1;" required>
                            <button type="submit" class="btn-accent">
                                <span class="material-symbols-outlined">search</span> Buscar
                            </button>
                        </form>

                        <form action="nuevo_Medicamento.php" method="POST">
                            <input type="hidden" name="accion" value="actualizar_ficha">
                            <input type="hidden" name="idMedicamento" value="<?php echo htmlspecialchars($medBuscado['idMedicamento']); ?>">

                            <div class="grid-2">
                                <div class="form-group">
                                    <label for="nombreComercial">Nombre Comercial *</label>
                                    <input type="text" id="nombreComercial" name="nombreComercial" value="<?php echo htmlspecialchars($medBuscado['nombreComercial']); ?>" required>
                                </div>
                                <div class="form-group">
                                    <label for="nombreGenerico">Nombre Genérico</label>
                                    <input type="text" id="nombreGenerico" name="nombreGenerico" value="<?php echo htmlspecialchars($medBuscado['nombreGenerico']); ?>">
                                </div>
                            </div>
                            <br>

                            <div class="grid-3">
                                <div class="form-group">
                                    <label for="formaFarmaceutica">Forma Farmacéutica</label>
                                    <input type="text" id="formaFarmaceutica" name="formaFarmaceutica" value="<?php echo htmlspecialchars($medBuscado['formaFarmaceutica']); ?>">
                                </div>
                                <div class="form-group">
                                    <label for="numeroLote">Lote Registrado</label>
                                    <input type="text" id="numeroLote" name="numeroLote" value="<?php echo htmlspecialchars($medBuscado['numeroLote']); ?>">
                                </div>
                                <div class="form-group">
                                    <label for="stockActual">Stock Actual</label>
                                    <input type="number" id="stockActual" name="stockActual" value="<?php echo htmlspecialchars($medBuscado['stockActual']); ?>">
                                </div>
                            </div>
                            <br>

                            <div class="form-group">
                                <label for="fechaVencimiento">Fecha Vencimiento</label>
                                <input type="date" id="fechaVencimiento" name="fechaVencimiento" value="<?php echo htmlspecialchars($medBuscado['fechaVencimiento']); ?>">
                            </div>
                            <br>

                            <div class="form-group">
                                <label for="contraindicaciones">Contraindicaciones</label>
                                <textarea id="contraindicaciones" name="contraindicaciones" rows="3"><?php echo htmlspecialchars($medBuscado['contraindicaciones']); ?></textarea>
                            </div>
                            <br>

                            <button type="submit" class="btn-accent">
                                <span class="material-symbols-outlined">edit</span> Actualizar Ficha
                            </button>
                        </form>
                    <?php endif; ?>

                    <!-- MODO 3: REABASTECIMIENTO -->
                    <?php if ($modo === 'reabastecer'): ?>
                        <h2>Entrada de Existencias por Reabastecimiento</h2>
                        <br>
                        <form action="nuevo_Medicamento.php" method="POST">
                            <input type="hidden" name="accion" value="ingreso_reabastecimiento">

                            <div class="form-group">
                                <label for="idMedicamentoSelect">Seleccione Medicamento a Reabastecer *</label>
                                <select id="idMedicamentoSelect" name="idMedicamento" style="width: 100%; padding: 10px; border-radius: 5px; border: 1px solid #ccc;" required>
                                    <option value="">-- Seleccionar producto --</option>
                                    <?php foreach ($catalogoMedicamentos as $item): ?>
                                        <option value="<?php echo $item['idMedicamento']; ?>">
                                            [ID: <?php echo $item['idMedicamento']; ?>] <?php echo htmlspecialchars($item['nombreComercial']); ?> | Stock: <?php echo $item['stockActual']; ?> | Lote Actual: <?php echo htmlspecialchars($item['numeroLote']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <br>

                            <div class="grid-3">
                                <div class="form-group">
                                    <label for="numeroLoteIngreso">Nuevo Lote Comprado *</label>
                                    <input type="text" id="numeroLoteIngreso" name="numeroLote" placeholder="Ej. LOT-2026-B" required>
                                </div>
                                <div class="form-group">
                                    <label for="cantidadIngreso">Cantidad Recibida *</label>
                                    <input type="number" id="cantidadIngreso" name="cantidadIngreso" min="1" value="1" required>
                                </div>
                                <div class="form-group">
                                    <label for="fechaVencimientoIngreso">Fecha Vencimiento Nuevo Lote *</label>
                                    <input type="date" id="fechaVencimientoIngreso" name="fechaVencimiento" required>
                                </div>
                            </div>
                            <br>

                            <button type="submit" class="btn-accent">
                                <span class="material-symbols-outlined">add_box</span> Sumar Existencias al Stock
                            </button>
                        </form>
                    <?php endif; ?>

                    <!-- MODO 4: VER INVENTARIO Y DESCARGA PDF -->
                    <?php if ($modo === 'inventario'): ?>
                        <div style="display: flex; justify-content: space-between; align-items: center;">
                            <h2>Inventario General de Medicamentos</h2>
                            <a href="reporte_inventario_pdf.php" target="_blank" class="btn-action btn-pdf">
                                <span class="material-symbols-outlined">picture_as_pdf</span> Descargar Reporte PDF
                            </a>
                        </div>
                        <br>

                        <table class="tabla-inventario">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Nombre Comercial</th>
                                    <th>Nombre Genérico</th>
                                    <th>Presentación</th>
                                    <th>N° Lote</th>
                                    <th>Stock</th>
                                    <th>Fecha Vencimiento</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($catalogoMedicamentos)): ?>
                                    <?php foreach ($catalogoMedicamentos as $med): ?>
                                        <tr>
                                            <td>#<?php echo $med['idMedicamento']; ?></td>
                                            <td><strong><?php echo htmlspecialchars($med['nombreComercial']); ?></strong></td>
                                            <td><?php echo htmlspecialchars($med['nombreGenerico']); ?></td>
                                            <td><?php echo htmlspecialchars($med['formaFarmaceutica']); ?></td>
                                            <td><code><?php echo htmlspecialchars($med['numeroLote'] ?? 'N/A'); ?></code></td>
                                            <td>
                                                <span class="badge-stock <?php echo $med['stockActual'] < 10 ? 'stock-low' : 'stock-ok'; ?>">
                                                    <?php echo $med['stockActual']; ?> uds
                                                </span>
                                            </td>
                                            <td><?php echo htmlspecialchars($med['fechaVencimiento'] ?? 'N/A'); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="7" style="text-align: center; color: #777;">No hay medicamentos registrados en el inventario.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>

                </div>
            </section>
        </main>
    </div>
</body>
</html>