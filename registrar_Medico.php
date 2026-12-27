<?php
session_start();
require_once 'conexion.php';

require_once 'auth.php';
// Solo permitimos el acceso al rol 'admin', 'empleado'
restringirAcceso(['admin', 'empleado']);

$mensajeError = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $d = [];
    foreach (['nombre', 'apellido', 'documento', 'telefono', 'email', 'usuario', 'especialidad', 'tarjeta_profesional', 'horario'] as $campo) {
        $d[$campo] = trim($_POST[$campo] ?? '');
    }
    $password = $_POST['password'] ?? '';

    // Especialidad nueva: se guarda con el médico y desde ahí aparece en la lista
    if ($d['especialidad'] === '__nueva__') {
        $d['especialidad'] = preg_replace('/\s+/u', ' ', trim($_POST['nuevaEspecialidad'] ?? ''));
    }

    if (in_array('', $d, true) || strlen($password) < 8) {
        $mensajeError = "Complete todos los campos. La contraseña debe tener mínimo 8 caracteres.";
    } else {
        $db = (new Conexion())->getConnection();
        try {
            $s = $db->prepare("SELECT COUNT(*) FROM usuario WHERE documento = :d OR email = :e OR usuario = :u");
            $s->execute([':d' => $d['documento'], ':e' => $d['email'], ':u' => $d['usuario']]);
            if ($s->fetchColumn() > 0) {
                $mensajeError = "Ya existe una cuenta con ese documento, correo o nombre de usuario.";
            } else {
                // El médico queda como usuario, empleado y médico, todo o nada
                $db->beginTransaction();
                $db->prepare("INSERT INTO usuario (nombre, apellido, documento, telefono, email, password, usuario)
                              VALUES (:n, :a, :d, :t, :e, :p, :u)")
                   ->execute([':n' => $d['nombre'], ':a' => $d['apellido'], ':d' => $d['documento'], ':t' => $d['telefono'],
                              ':e' => $d['email'], ':p' => password_hash($password, PASSWORD_DEFAULT), ':u' => $d['usuario']]);
                $id = $db->lastInsertId();
                $db->prepare("INSERT INTO empleado (cargo, fechaContratacion, idUsuario) VALUES ('Médico', CURDATE(), :id)")
                   ->execute([':id' => $id]);
                $db->prepare("INSERT INTO medico (especialidad, registroMedico, horarioAtencion, idUsuario) VALUES (:es, :r, :h, :id)")
                   ->execute([':es' => $d['especialidad'], ':r' => $d['tarjeta_profesional'], ':h' => $d['horario'], ':id' => $id]);
                $db->commit();
                // Se muestran una sola vez en la ventana de confirmación
                $_SESSION['medico_creado'] = ['nombre' => $d['nombre'] . ' ' . $d['apellido'],
                    'especialidad' => $d['especialidad'], 'usuario' => $d['usuario'], 'password' => $password];
                header("Location: registrar_Medico.php");
                exit();
            }
        } catch (PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            $mensajeError = "No se pudo registrar el médico. Revise que el registro profesional no esté repetido.";
        }
    }
}

$creado = $_SESSION['medico_creado'] ?? null;
unset($_SESSION['medico_creado']);
$especialidades = (new Conexion())->getConnection()
    ->query("SELECT DISTINCT especialidad FROM medico WHERE especialidad <> '' ORDER BY especialidad")
    ->fetchAll(PDO::FETCH_COLUMN);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Registrar Médico - SGCM</title>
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
                    <h2>Registrar Nuevo Médico</h2>
                    <br>
                    <?php if (!empty($mensajeError)): ?>
                        <div style="color: #721c24; background-color: #f8d7da; padding: 10px; border-radius: 5px; margin-bottom: 15px;">
                            <?php echo $mensajeError; ?>
                        </div>
                    <?php endif; ?>

                    <form action="registrar_Medico.php" method="POST">
                        <div class="form-group">
                            <label for="nombre">Nombre(s) *</label>
                            <input type="text" id="nombre" name="nombre" placeholder="Ej. Carlos" required>
                        </div>
                        <br>
                        <div class="form-group">
                            <label for="apellido">Apellido(s) *</label>
                            <input type="text" id="apellido" name="apellido" placeholder="Ej. Mendoza" required>
                        </div>
                        <br>
                        <div class="form-group">
                            <label for="documento">Documento de identidad *</label>
                            <input type="text" id="documento" name="documento" required>
                        </div>
                        <br>
                        <div class="form-group">
                            <label for="especialidad">Especialidad</label>
                            <select id="especialidad" name="especialidad" required
                                    onchange="var n = document.getElementById('nuevaEspecialidad'); n.hidden = n.disabled = this.value !== '__nueva__';">
                                <option value="">-- Seleccionar especialidad --</option>
                                <?php foreach ($especialidades as $esp): ?>
                                    <option value="<?php echo htmlspecialchars($esp); ?>"><?php echo htmlspecialchars($esp); ?></option>
                                <?php endforeach; ?>
                                <option value="__nueva__">+ Agregar nueva especialidad</option>
                            </select>
                            <input type="text" id="nuevaEspecialidad" name="nuevaEspecialidad" maxlength="100"
                                   placeholder="Nombre de la nueva especialidad" required hidden disabled>
                        </div>
                        <br>
                        <div class="form-group">
                            <label for="tarjeta_profesional">Tarjeta / Registro Profesional</label>
                            <input type="text" id="tarjeta_profesional" name="tarjeta_profesional" required placeholder="Ej. MP-123456">
                        </div>
                        <br>
                        <div class="form-group">
                            <label for="telefono">Teléfono de Contacto</label>
                            <input type="tel" id="telefono" name="telefono" required placeholder="Ej. 3001234567">
                        </div>
                        <br>
                        <div class="form-group">
                            <label for="email">Correo Electrónico</label>
                            <input type="email" id="email" name="email" required placeholder="Ej. medico@consultorio.com">
                        </div>
                        <br>
                        <div class="form-group">
                            <label for="horario">Horario de atención *</label>
                            <input type="text" id="horario" name="horario" required placeholder="Ej. 07:00 - 13:00">
                        </div>
                        <br>
                        <div class="form-group">
                            <label for="usuario">Nombre de usuario *</label>
                            <input type="text" id="usuario" name="usuario" required autocomplete="off">
                        </div>
                        <br>
                        <div class="form-group">
                            <label for="password">Contraseña *</label>
                            <input type="password" id="password" name="password" required minlength="8" autocomplete="new-password">
                        </div>
                        <br>
                        <button type="submit" class="btn-accent">
                            <span class="material-symbols-outlined">save</span>
                            Guardar Médico
                        </button>
                        <a href="dashboard.php" class="btn-secondary" style="margin-left: 10px; text-decoration: none;">Cancelar</a>
                    </form>
                </div>
            </section>
        </main>
    </div>
<?php if ($creado): ?>
<div id="modalCreado" role="dialog" aria-modal="true" style="position: fixed; z-index: 1100; inset: 0; background: rgba(0,0,0,0.5);">
    <div style="background: #fff; color: #333; margin: 15vh auto; padding: 25px; border-radius: 8px; width: 90%; max-width: 440px; box-sizing: border-box; text-align: center;">
        <h3 style="color: #00a896;">Usuario creado con éxito</h3>
        <p style="margin: 12px 0;"><?php echo htmlspecialchars($creado['nombre'] . ' — ' . $creado['especialidad']); ?></p>
        <p>Usuario: <strong><?php echo htmlspecialchars($creado['usuario']); ?></strong></p>
        <p>Contraseña: <strong><?php echo htmlspecialchars($creado['password']); ?></strong></p>
        <p style="margin: 12px 0; font-size: 13px;">Entregue estos datos al médico. La contraseña no se volverá a mostrar.</p>
        <button type="button" class="btn-accent" onclick="document.getElementById('modalCreado').remove()">Aceptar</button>
    </div>
</div>
<?php endif; ?>
</body>
</html>