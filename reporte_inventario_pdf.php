<?php
session_start();
require_once 'conexion.php';

require_once 'auth.php';
// Solo permitimos el acceso al rol 'admin', 'empleado' y medico,
restringirAcceso(['admin', 'empleado', 'medico']);

$database = new Conexion();
$db = $database->getConnection();

try {
    $query = "SELECT idMedicamento, nombreComercial, nombreGenerico, formaFarmaceutica, numeroLote, stockActual, fechaVencimiento 
              FROM medicamento ORDER BY nombreComercial ASC";
    $stmt = $db->query($query);
    $medicamentos = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    die("Error al consultar la base de datos: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Reporte_Inventario_SGCM_<?php echo date('Ymd'); ?></title>
    <style>
        body {
            font-family: Arial, sans-serif;
            margin: 30px;
            color: #333;
        }
        .header-reporte {
            text-align: center;
            border-bottom: 2px solid #00a896;
            padding-bottom: 10px;
            margin-bottom: 20px;
        }
        .header-reporte h1 {
            margin: 0;
            color: #00a896;
            font-size: 20px;
        }
        .header-reporte h2 {
            margin: 5px 0;
            color: #444;
            font-size: 14px;
        }
        .header-reporte p {
            margin: 0;
            font-size: 11px;
            color: #666;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 10px;
            font-size: 12px;
        }
        th, td {
            border: 1px solid #ccc;
            padding: 8px;
            text-align: left;
        }
        th {
            background-color: #00a896;
            color: #fff;
        }
        tr:nth-child(even) {
            background-color: #f9f9f9;
        }
        .text-center { text-align: center; }
        .no-print {
            margin-bottom: 15px;
            display: flex;
            justify-content: flex-end;
        }
        .btn-imprimir {
            background: #00a896;
            color: white;
            border: none;
            padding: 8px 15px;
            border-radius: 4px;
            cursor: pointer;
            font-weight: bold;
        }
        @media print {
            .no-print { display: none; }
        }
    </style>
</head>
<body>

    <div class="no-print">
        <button onclick="window.print()" class="btn-imprimir">Guardar como PDF / Imprimir</button>
    </div>

    <div class="header-reporte">
        <h1>SISTEMA DE GESTIÓN CLÍNICA Y MÉDICA (SGCM)</h1>
        <h2>REPORTE OFICIAL DE INVENTARIO Y TRAZABILIDAD DE MEDICAMENTOS</h2>
        <p>Fecha de Generación: <?php echo date('d/m/Y H:i:s'); ?></p>
    </div>

    <table>
        <thead>
            <tr>
                <th class="text-center">ID</th>
                <th>Nombre Comercial</th>
                <th>Nombre Genérico</th>
                <th>Presentación</th>
                <th class="text-center">N° Lote</th>
                <th class="text-center">Stock</th>
                <th class="text-center">Vencimiento</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!empty($medicamentos)): ?>
                <?php foreach ($medicamentos as $med): ?>
                    <tr>
                        <td class="text-center">#<?php echo $med['idMedicamento']; ?></td>
                        <td><strong><?php echo htmlspecialchars($med['nombreComercial']); ?></strong></td>
                        <td><?php echo htmlspecialchars($med['nombreGenerico']); ?></td>
                        <td><?php echo htmlspecialchars($med['formaFarmaceutica']); ?></td>
                        <td class="text-center"><?php echo htmlspecialchars($med['numeroLote'] ?? 'N/A'); ?></td>
                        <td class="text-center"><?php echo $med['stockActual']; ?></td>
                        <td class="text-center"><?php echo htmlspecialchars($med['fechaVencimiento'] ?? 'N/A'); ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="7" class="text-center">No hay medicamentos registrados.</td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>

    <script>
        // Dispara la ventana de PDF/Impresión automáticamente al cargar
        window.onload = function() {
            window.print();
        }
    </script>
</body>
</html>