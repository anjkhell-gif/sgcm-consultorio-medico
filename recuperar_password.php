<?php
session_start();
require_once 'conexion.php';

require_once 'auth.php';
// Solo permitimos el acceso al rol 'admin', 'empleado', 'medico' y 'paciente'
restringirAcceso(['admin', 'empleado', 'medico', 'paciente']);

$mensajeExito = "";
$mensajeError = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $identificador = trim($_POST['identificador'] ?? '');
    $nuevaPassword = $_POST['nueva_password'] ?? '';
    $confirmarPassword = $_POST['confirmar_password'] ?? '';

    if (!empty($identificador) && !empty($nuevaPassword) && !empty($confirmarPassword)) {
        if ($nuevaPassword !== $confirmarPassword) {
            $mensajeError = "Las contraseñas no coinciden.";
        } else {
            try {
                $database = new Conexion();
                $db = $database->getConnection();

                // Verificar si existe el usuario por correo o documento y obtener sus datos personales
                $query = "SELECT idUsuario, nombre, apellido FROM usuario WHERE email = :id OR documento = :id LIMIT 1";
                $stmt = $db->prepare($query);
                $stmt->bindParam(':id', $identificador);
                $stmt->execute();

                if ($stmt->rowCount() > 0) {
                    $row = $stmt->fetch(PDO::FETCH_ASSOC);
                    $idUsuario = $row['idUsuario'];
                    if ($_SESSION['rol'] !== 'admin' && $idUsuario != $_SESSION['idUsuario']) {
                        throw new PDOException("Solo puede cambiar su propia contraseña.");
                    }
                    $nombreCompleto = trim($row['nombre'] . ' ' . $row['apellido']);
                    if (empty($nombreCompleto)) {
                        $nombreCompleto = "Usuario";
                    }

                    // Actualizar contraseña
                    $updateQuery = "UPDATE usuario SET password = :pass WHERE idUsuario = :id";
                    $updateStmt = $db->prepare($updateQuery);
                    $updateStmt->bindValue(':pass', password_hash($nuevaPassword, PASSWORD_DEFAULT));
                    $updateStmt->bindParam(':id', $idUsuario);

                    if ($updateStmt->execute()) {
                        // Mensaje detallado tipo ventana emergente con el nombre y la nueva clave
                        $mensajeExito = "¡Contraseña actualizada con éxito, <strong>" . htmlspecialchars($nombreCompleto) . "</strong>!<br>Tu nueva contraseña es: <strong>" . htmlspecialchars($nuevaPassword) . "</strong><br><small>No olvides guardarla en un lugar seguro.</small>";
                    } else {
                        $mensajeError = "No se pudo actualizar la contraseña. Intente nuevamente.";
                    }
                } else {
                    $mensajeError = "No se encontró ningún usuario con los datos ingresados.";
                }
            } catch (PDOException $e) {
                $mensajeError = "Error en la base de datos: " . $e->getMessage();
            }
        }
    } else {
        $mensajeError = "Por favor complete todos los campos obligatorios.";
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Recuperar Contraseña - SGCM</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" />
</head>
<body>
    <div class="main-container">
        <aside class="sidebar">
            <div class="sidebar-top">
                <span class="material-symbols-outlined icon-cross">add_circle</span>
            </div>
            <?php mostrarMenu(); ?>
            <div class="sidebar-bottom">
                <div class="nav-item">
                    <span class="material-symbols-outlined">info</span>
                    <span class="nav-text">Ayuda</span>
                </div>
            </div>
        </aside>

        <main class="content-area">
            <?php mostrarUsuario(); ?>

            <section class="dashboard-content" style="display: flex; justify-content: center; align-items: center; min-height: 80vh;">
                <div class="card-container" style="max-width: 450px; width: 100%; text-align: center;">
                    <div style="margin-bottom: 20px;">
                        <span class="material-symbols-outlined" style="font-size: 54px; color: #202938;">lock_reset</span>
                        <h2 style="margin-top: 10px;">Recuperar Contraseña</h2>
                        <p style="color: #6c757d; font-size: 0.9rem;">Ingrese sus datos para restablecer su clave</p>
                    </div>

                    <?php if (!empty($mensajeError)): ?>
                        <div style="color: #721c24; background-color: #f8d7da; border: 1px solid #f5c6cb; padding: 12px; border-radius: 8px; margin-bottom: 20px; text-align: left; font-size: 0.9rem;">
                            <?php echo htmlspecialchars($mensajeError); ?>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($mensajeExito)): ?>
                        <div style="color: #155724; background-color: #d4edda; border: 1px solid #c3e6cb; padding: 15px; border-radius: 8px; margin-bottom: 20px; text-align: center; font-size: 0.95rem; box-shadow: 0 4px 6px rgba(0,0,0,0.05);">
                            <span class="material-symbols-outlined" style="font-size: 2rem; color: #28a745; vertical-align: middle; display: block; margin-bottom: 5px;">check_circle</span>
                            <?php echo $mensajeExito; ?>
                            <div style="margin-top: 15px;">
                                <a href="index.php" class="btn-accent" style="display: inline-block; padding: 8px 15px; text-decoration: none; border-radius: 5px; color: #fff;">Ir a Iniciar Sesión</a>
                            </div>
                        </div>
                    <?php else: ?>

                        <form action="recuperar_password.php" method="POST" style="text-align: left;">
                            <div class="form-group">
                                <label for="identificador">Correo o Documento *</label>
                                <input type="text" id="identificador" name="identificador" placeholder="Ej. 52891044 o elena@email.com" required autofocus style="width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 5px; box-sizing: border-box;">
                            </div>
                            <br>
                            <div class="form-group">
                                <label for="nueva_password">Nueva Contraseña *</label>
                                <input type="password" id="nueva_password" name="nueva_password" placeholder="••••••••" required style="width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 5px; box-sizing: border-box;">
                            </div>
                            <br>
                            <div class="form-group">
                                <label for="confirmar_password">Confirmar Nueva Contraseña *</label>
                                <input type="password" id="confirmar_password" name="confirmar_password" placeholder="••••••••" required style="width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 5px; box-sizing: border-box;">
                            </div>
                            <br>
                            <button type="submit" class="btn-accent" style="width: 100%; justify-content: center; font-size: 1rem; padding: 12px; cursor: pointer; display: flex; align-items: center; gap: 8px;">
                                <span class="material-symbols-outlined">save</span>
                                Actualizar Contraseña
                            </button>
                        </form>

                    <?php endif; ?>

                    <div style="margin-top: 20px; font-size: 0.9rem;">
                        <a href="index.php" style="color: #6c757d; text-decoration: none;">
                            ← Volver al Inicio de Sesión
                        </a>
                    </div>
                </div>
            </section>
        </main>
    </div>
</body>
</html>