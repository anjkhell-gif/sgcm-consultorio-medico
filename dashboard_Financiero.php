<?php
session_start();
require_once 'conexion.php';

require_once 'auth.php';
// Solo permitimos el acceso al rol 'admin' y 'empleado'
restringirAcceso(['admin']);

$database = new Conexion();
$db = $database->getConnection();

date_default_timezone_set('America/Bogota');
$uno = function ($sql) use ($db) { return $db->query($sql)->fetchColumn() ?: 0; };
$totalIngresos = $uno("SELECT SUM(valorTotal) FROM factura WHERE estadoPago = 'Pagado'");
$totalCitas = $uno("SELECT COUNT(*) FROM cita WHERE DATE(fechaHora) = '" . date('Y-m-d') . "' AND estado <> 'Cancelada'");
$citasPorCobrar = $uno("SELECT COUNT(*) FROM cita WHERE estado = 'Programada' AND estadoPago <> 'Pagado'");
$totalPacientes = $uno("SELECT COUNT(*) FROM paciente");

$stmtFacturas = $db->query("SELECT f.estadoPago, f.valorTotal, CONCAT(p.nombre, ' ', p.apellido) AS paciente
    FROM factura f LEFT JOIN paciente p ON f.idPaciente = p.idPaciente
    ORDER BY f.fechaEmision DESC, f.idFactura DESC LIMIT 5");

// Ingresos de los últimos 6 meses
$porMes = $db->query("SELECT DATE_FORMAT(fechaEmision, '%Y-%m') AS mes, SUM(valorTotal) FROM factura
    WHERE estadoPago = 'Pagado' GROUP BY mes")->fetchAll(PDO::FETCH_KEY_PAIR);
$nombres = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
$etiquetas = $valores = [];
for ($k = 5; $k >= 0; $k--) {
    $f = strtotime(date('Y-m-01') . " -$k months");
    $etiquetas[] = $nombres[date('n', $f) - 1] . ' ' . date('Y', $f);
    $valores[] = (float) ($porMes[date('Y-m', $f)] ?? 0);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - Sistema de Gestión Médica</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" />
    <!-- Chart.js para renderizar la gráfica de ingresos -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        .financial-grid {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 20px;
            margin-top: 25px;
        }
        .badge {
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: bold;
            color: #fff;
        }
        .badge-completado { background-color: #28a745; }
        .badge-pendiente { background-color: #ffc107; color: #000; }
        .badge-cancelado { background-color: #dc3545; }
    </style>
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
                    <h1>Dashboard del Consultorio</h1>
                    <p>Hoy es <?php echo date('d/m/Y'); ?></p>
                </div>

                <!-- Tarjetas de Estadísticas Principales -->
                <div class="stats-grid">
                    <div class="stat-card">
                        <span class="material-symbols-outlined">payments</span>
                        <h3>$<?php echo number_format($totalIngresos, 2); ?></h3>
                        <p>Ingresos Totales</p>
                    </div>
                    <div class="stat-card">
                        <span class="material-symbols-outlined">event_available</span>
                        <h3><?php echo $totalCitas; ?></h3>
                        <p>Citas Hoy</p>
                    </div>
                    <div class="stat-card">
                        <span class="material-symbols-outlined">pending_actions</span>
                        <h3><?php echo $citasPorCobrar; ?></h3>
                        <p>Citas por cobrar</p>
                    </div>
                    <div class="stat-card">
                        <span class="material-symbols-outlined">group</span>
                        <h3><?php echo $totalPacientes; ?></h3>
                        <p>Pacientes Registrados</p>
                    </div>
                </div>

                <!-- Sección Inferior: Gráfica de Ingresos y Últimas Transacciones -->
                <div class="financial-grid">
                    <!-- Gráfico Resumen de Ingresos -->
                    <div class="card-container">
                        <h2>Resumen de Ingresos Mensuales</h2>
                        <canvas id="chartIngresos" height="120"></canvas>
                    </div>

                    <!-- Lista de Últimas Transacciones / Facturas -->
                    <div class="card-container">
                        <h2>Últimas Transacciones</h2>
                        <div class="table-responsive">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Paciente</th>
                                        <th>Estado</th>
                                        <th>Monto</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if ($stmtFacturas !== null && $stmtFacturas->rowCount() > 0): ?>
                                        <?php while ($fac = $stmtFacturas->fetch(PDO::FETCH_ASSOC)): ?>
                                            <tr>
                                                <td><?php echo htmlspecialchars($fac['paciente'] ?? 'Cliente General'); ?></td>
                                                <td>
                                                    <span class="badge badge-<?php echo $fac['estadoPago'] === 'Pagado' ? 'completado' : 'cancelado'; ?>">
                                                        <?php echo htmlspecialchars($fac['estadoPago']); ?>
                                                    </span>
                                                </td>
                                                <td>$<?php echo number_format($fac['valorTotal'], 2); ?></td>
                                            </tr>
                                        <?php endwhile; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="3" style="text-align:center;">Sin transacciones recientes.</td>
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

    <script>
        // Inicialización de la gráfica con Chart.js
        const ctx = document.getElementById('chartIngresos').getContext('2d');
        new Chart(ctx, {
            type: 'line',
            data: {
                labels: <?php echo json_encode($etiquetas); ?>,
                datasets: [{
                    label: 'Ingresos Mensuales ($)',
                    data: <?php echo json_encode($valores); ?>,
                    borderColor: '#007bff',
                    backgroundColor: 'rgba(0, 123, 255, 0.1)',
                    fill: true,
                    tension: 0.3
                }]
            },
            options: {
                responsive: true,
                plugins: {
                    legend: { display: true }
                }
            }
        });
    </script>
</body>
</html>