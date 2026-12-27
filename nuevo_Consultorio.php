<?php
session_start();
require_once 'conexion.php';

require_once 'auth.php';
// Solo permitimos el acceso al rol 'admin', 'empleado'
restringirAcceso(['admin', 'empleado']);

$mensajeError = "";

$db = (new Conexion())->getConnection();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $numero = filter_var($_POST['numero'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $piso = filter_var($_POST['piso'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $tipo = trim($_POST['tipo'] ?? '');
    $estado = $_POST['estado'] ?? 'Activo';

    if ($numero === false || $piso === false || $tipo === '' || !in_array($estado, ['Activo', 'Inactivo', 'Mantenimiento'], true)) {
        $mensajeError = "Complete el número, el piso, el tipo y el estado.";
    } else {
        $s = $db->prepare("SELECT COUNT(*) FROM consultorio WHERE numeroConsultorio = :n");
        $s->execute([':n' => $numero]);
        if ($s->fetchColumn() > 0) {
            $mensajeError = "Ya existe un consultorio con ese número.";
        } else {
            $db->prepare("INSERT INTO consultorio (numeroConsultorio, piso, tipo, estado) VALUES (:n, :p, :t, :e)")
               ->execute([':n' => $numero, ':p' => $piso, ':t' => $tipo, ':e' => $estado]);
            header("Location: nuevo_Consultorio.php?creado=" . $numero);
            exit();
        }
    }
}

// El tipo se elige entre las especialidades, para que coincida al agendar citas
$tipos = $db->query("SELECT especialidad FROM medico WHERE especialidad <> ''
                     UNION SELECT tipo FROM consultorio WHERE tipo <> '' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nuevo Consultorio - SGCM</title>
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



        <main class="content-area">
            <?php mostrarUsuario(); ?>

            <section class="dashboard-content">
                <div class="card-container">
                    <h2>Registrar Nuevo Consultorio</h2>
                    <br>
                    <?php if (!empty($mensajeError)): ?>
                        <div style="color: #721c24; background-color: #f8d7da; padding: 10px; border-radius: 5px; margin-bottom: 15px;">
                            <?php echo $mensajeError; ?>
                        </div>
                    <?php endif; ?>

                    <form action="nuevo_Consultorio.php" method="POST">
                        <?php if (isset($_GET['creado'])): ?>
                            <p style="color: #155724; background: #d4edda; padding: 10px; border-radius: 5px;">Consultorio <?php echo (int) $_GET['creado']; ?> registrado con éxito.</p>
                        <?php endif; ?>
                        <div class="form-group">
                            <label for="numero">Número de consultorio *</label>
                            <input type="number" id="numero" name="numero" min="1" placeholder="Ej. 104" required>
                        </div>
                        <br>
                        <div class="form-group">
                            <label for="piso">Piso *</label>
                            <input type="number" id="piso" name="piso" min="0" placeholder="Ej. 1" required>
                        </div>
                        <br>
                        <div class="form-group">
                            <label for="tipo">Tipo / Especialidad *</label>
                            <select id="tipo" name="tipo" required>
                                <option value="">-- Seleccionar --</option>
                                <?php foreach ($tipos as $op): ?>
                                    <option value="<?php echo htmlspecialchars($op); ?>"><?php echo htmlspecialchars($op); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <br>
                        <div class="form-group">
                            <label for="estado">Estado</label>
                            <select id="estado" name="estado">
                                <option value="Activo">Activo</option>
                                <option value="Mantenimiento">Mantenimiento</option>
                                <option value="Inactivo">Inactivo</option>
                            </select>
                        </div>
                        <br>
                        <button type="submit" class="btn-accent">
                            <span class="material-symbols-outlined">save</span>
                            Guardar Consultorio
                        </button>
                        <a href="dashboard.php" class="btn-secondary" style="margin-left: 10px; text-decoration: none;">Cancelar</a>
                    </form>
                </div>
            </section>
        </main>
    </div>
</body>
</html>