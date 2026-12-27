<?php
session_start();
require_once 'conexion.php';

$mensajeError = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $usuarioInput = trim($_POST['usuario'] ?? '');
    $passwordInput = $_POST['password'] ?? '';

    if (!empty($usuarioInput) && !empty($passwordInput)) {
        try {
            $database = new Conexion();
            $db = $database->getConnection();

            // Búsqueda estricta por el campo 'usuario' o 'email'
            $query = "SELECT * FROM usuario WHERE usuario = :user OR email = :user LIMIT 1";
            $stmt = $db->prepare($query);
            $stmt->bindParam(':user', $usuarioInput);
            $stmt->execute();

            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            // Claves cifradas (nuevas) o en texto plano (antiguas)
            $claveOk = false;
            if ($user) {
                $claveOk = password_verify($passwordInput, $user['password']);
                if (!$claveOk && password_get_info($user['password'])['algoName'] === 'unknown'
                    && hash_equals($user['password'], $passwordInput)) {
                    $claveOk = true;
                    // Se cifra la clave antigua en este primer ingreso
                    $db->prepare("UPDATE usuario SET password = :p WHERE idUsuario = :id")
                       ->execute([':p' => password_hash($passwordInput, PASSWORD_DEFAULT), ':id' => $user['idUsuario']]);
                }
            }

            if ($claveOk) {
                $buscar = function ($sql, $params) use ($db) {
                    $s = $db->prepare($sql);
                    $s->execute($params);
                    return $s->fetchColumn();
                };
                $id = [':id' => $user['idUsuario']];
                $rol = null;
                $idMedico = null;
                $idPaciente = null;

                if ($buscar("SELECT idAdmin FROM administrador WHERE idUsuario = :id", $id)) {
                    $rol = 'admin';
                } elseif ($idMedico = $buscar("SELECT idMedico FROM medico WHERE idUsuario = :id", $id)) {
                    $rol = 'medico';
                } elseif ($buscar("SELECT idEmpleado FROM empleado WHERE idUsuario = :id", $id)) {
                    $rol = 'empleado';
                } else {
                    // El paciente se relaciona por nombre de usuario o, si no tiene, por documento
                    $idPaciente = $buscar("SELECT idPaciente FROM paciente WHERE usuario = :u", [':u' => $user['usuario']])
                        ?: $buscar("SELECT idPaciente FROM paciente WHERE documento = :d", [':d' => $user['documento']]);
                    if ($idPaciente) $rol = 'paciente';
                }

                if ($rol) {
                    session_regenerate_id(true);
                    $_SESSION = [
                        'idUsuario' => $user['idUsuario'],
                        'nombre' => $user['nombre'] . ' ' . $user['apellido'],
                        'rol' => $rol,
                        'idMedico' => $idMedico ?: null,
                        'idPaciente' => $idPaciente ?: null,
                    ];
                    header("Location: dashboard.php");
                    exit();
                }
                $mensajeError = "Su cuenta no tiene un rol asignado. Contacte al administrador.";
            } else {
                $mensajeError = "Usuario o contraseña incorrectos.";
            }
        } catch (PDOException $e) {
            $mensajeError = "Error en la base de datos: " . $e->getMessage();
        }
    } else {
        $mensajeError = "Por favor ingrese su usuario y contraseña.";
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Iniciar Sesión - SGCM</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" />
</head>
<body>
    <div class="main-container">
        <aside class="sidebar">
            <div class="sidebar-top"><span class="material-symbols-outlined icon-cross">add_circle</span></div>
            <nav class="sidebar-menu">
                <a href="index.php" class="nav-item active"><span class="material-symbols-outlined">login</span><span class="nav-text">Acceso</span></a>
            </nav>
        </aside>

        <main class="content-area">
            <header class="header">
                <div class="header-info"><span class="user-role">Sistema de Citas Médicas</span></div>
            </header>

            <section class="dashboard-content" style="display: flex; justify-content: center; align-items: center; min-height: 80vh;">
                <div class="card-container" style="max-width: 450px; width: 100%; text-align: center;">
                    <h2>Inicio de Sesión</h2>
                    
                    <?php if (!empty($mensajeError)): ?>
                        <div style="color: #721c24; background-color: #f8d7da; padding: 10px; border-radius: 5px; margin-bottom: 20px; text-align: left; font-size: 0.9rem;">
                            <?php echo htmlspecialchars($mensajeError); ?>
                        </div>
                    <?php endif; ?>

                    <form action="index.php" method="POST" style="text-align: left;">
                        <div class="form-group">
                            <label for="usuario">Usuario *</label>
                            <input type="text" id="usuario" name="usuario" placeholder="Ingrese su usuario" required autofocus style="width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 5px; box-sizing: border-box;">
                        </div>
                        <br>
                        <div class="form-group">
                            <label for="password">Contraseña *</label>
                            <input type="password" id="password" name="password" placeholder="••••••••" required style="width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 5px; box-sizing: border-box;">
                        </div>
                        <br>
                        <button type="submit" class="btn-accent" style="width: 100%; padding: 12px; cursor: pointer;">Ingresar al Sistema</button>
                    </form>

                    <!-- Enlaces adicionales de autorregistro y recuperación -->
                    <div style="margin-top: 20px; display: flex; flex-direction: column; gap: 8px; font-size: 0.9rem;">
                        <a href="nuevo_Paciente.php" style="color: #0056b3; text-decoration: none;">¿Es paciente nuevo? Regístrese aquí</a>
                        <a href="recuperar_password.php" style="color: #666; text-decoration: none;">¿Olvidó su contraseña?</a>
                    </div>
                </div>
            </section>
        </main>
    </div>
</body>
</html>