<?php
session_start();
require_once 'conexion.php';

require_once 'auth.php';
// Solo permitimos el acceso al rol 'admin', 'empleado' y 'paciente'
// Sin sesión solo se permite el autorregistro
$esVisitante = !isset($_SESSION['idUsuario']);
if (!$esVisitante) {
    restringirAcceso(['admin', 'empleado', 'paciente']);
}
$esPaciente = ($_SESSION['rol'] ?? '') === 'paciente';


$mensajeExito = "";
$mensajeError = "";
$modo = $_GET['modo'] ?? 'crear'; // Valores: crear, consultar

$database = new Conexion();
$db = $database->getConnection();

// Variable para el modal de credenciales exitosas
$datosModal = null;

// Estructura por defecto para búsqueda/edición (cambiado idUsuario por usuario)
$pacienteBuscado = [
    'idPaciente' => '',
    'documento' => '',
    'nombre' => '',
    'apellido' => '',
    'telefono' => '',
    'email' => '',
    'fechaNacimiento' => '',
    'tipoSangre' => '',
    'contactoEmergenciaNombre' => '',
    'contactoEmergenciaTelefono' => '',
    'usuario' => '',
    'estado' => '1'
];

// Permisos: el visitante solo crea; el paciente solo ve y edita su propio registro
if ($esVisitante) {
    $modo = 'crear';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (($_POST['accion'] ?? '') !== 'guardar_nuevo') {
            http_response_code(403);
            exit('Acción no permitida.');
        }
    }
} elseif ($esPaciente) {
    $propio = pacienteActual($db);
    $modo = 'consultar';
    $_GET['busqueda'] = $propio['documento'] ?? '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (($_POST['accion'] ?? '') !== 'actualizar_paciente') {
            http_response_code(403);
            exit('Acción no permitida.');
        }
        foreach (['idPaciente', 'documento', 'usuario', 'estado'] as $campo) {
            $_POST[$campo] = $propio[$campo] ?? '';
        }
    }
}

// -------------------------------------------------------------------
// 1. ENDPOINT INTERNO AJAX PARA VALIDAR DOCUMENTO / USUARIO
// -------------------------------------------------------------------
if (isset($_GET['action']) && $_GET['action'] === 'validar_documento') {
    header('Content-Type: application/json');
    $doc = trim($_GET['documento'] ?? '');
    $idActual = $_GET['id_actual'] ?? '';
    
    if (!empty($idActual)) {
        $stmt = $db->prepare("SELECT idPaciente, nombre, apellido FROM paciente WHERE documento = :doc AND idPaciente != :id LIMIT 1");
        $stmt->execute([':doc' => $doc, ':id' => $idActual]);
    } else {
        $stmt = $db->prepare("SELECT idPaciente, nombre, apellido FROM paciente WHERE documento = :doc LIMIT 1");
        $stmt->execute([':doc' => $doc]);
    }
    
    $existe = $stmt->fetch(PDO::FETCH_ASSOC);

    echo json_encode([
        'existe' => (bool)$existe,
        'datos' => ($existe && !$esVisitante && !$esPaciente) ? $existe : null
    ]);
    exit();
}

if (isset($_GET['action']) && $_GET['action'] === 'validar_usuario') {
    header('Content-Type: application/json');
    $usuario = trim($_GET['usuario'] ?? '');
    $idActual = $_GET['id_actual'] ?? '';

    try {
        if (!empty($idActual)) {
            // Si estamos editando, excluimos al paciente actual para que no choque consigo mismo
            $stmt = $db->prepare("SELECT usuario FROM paciente WHERE usuario = :usu AND idPaciente != :id LIMIT 1");
            $stmt->execute([':usu' => $usuario, ':id' => $idActual]);
        } else {
            // Si es un registro nuevo
            $stmt = $db->prepare("SELECT usuario FROM paciente WHERE usuario = :usu LIMIT 1");
            $stmt->execute([':usu' => $usuario]);
        }
        $existe = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $existe = false;
    }

    echo json_encode([
        'existe' => (bool)$existe
    ]);
    exit();
}

// -------------------------------------------------------------------
// 2. PROCESAMIENTO DE FORMULARIOS (POST)
// -------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';

    // GUARDAR PACIENTE NUEVO
    if ($accion === 'guardar_nuevo') {
        $documento = trim($_POST['documento'] ?? '');
        $nombre = trim($_POST['nombre'] ?? '');
        $apellido = trim($_POST['apellido'] ?? '');
        
        // Validación estricta para evitar documentos vacíos
        if (empty($documento)) {
            $mensajeError = "El número de documento de identidad es obligatorio.";
            $modo = 'crear';
            goto fin_proceso;
        }

        $telefono = trim($_POST['telefono'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $fechaNacimiento = $_POST['fechaNacimiento'] ?? null;
        $tipoSangre = $_POST['tipoSangre'] ?? '';
        $contactoEmergenciaNombre = trim($_POST['contactoEmergenciaNombre'] ?? '');
        $contactoEmergenciaTelefono = trim($_POST['contactoEmergenciaTelefono'] ?? '');
        $usuario = trim($_POST['usuario'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($esVisitante && (empty($usuario) || empty($password) || empty($email))) {
            $mensajeError = "Para registrarse debe indicar correo, usuario y contraseña.";
            $modo = 'crear';
        } elseif (!empty($documento) && !empty($nombre) && !empty($apellido)) {
            try {
                $db->beginTransaction();

                // Validar duplicado de documento
                $stmtCheck = $db->prepare("SELECT idPaciente FROM paciente WHERE documento = :doc");
                $stmtCheck->execute([':doc' => $documento]);
                if ($stmtCheck->rowCount() > 0) {
                    $db->rollBack();
                    $mensajeError = "El documento de identidad {$documento} ya se encuentra registrado en el sistema.";
                    $modo = 'crear';
                    goto fin_proceso;
                }

                // Validar e insertar usuario si se proporcionó
                if (!empty($usuario) && !empty($password)) {
                    $stmtCheckUsu = $db->prepare("SELECT usuario FROM usuario WHERE usuario = :usu");
                    $stmtCheckUsu->execute([':usu' => $usuario]);
                    if ($stmtCheckUsu->rowCount() > 0) {
                        $db->rollBack();
                        $mensajeError = "El nombre de usuario '{$usuario}' ya está en uso. Por favor elija otro.";
                        $modo = 'crear';
                        goto fin_proceso;
                    }

                    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                    $stmtUsu = $db->prepare("INSERT INTO usuario (usuario, password, nombre, apellido, documento, telefono, email) VALUES (:usuario, :password, :nombre, :apellido, :documento, :telefono, :email)");
                    $stmtUsu->execute([
                        ':usuario' => $usuario, 
                        ':password' => $passwordHash,
                        ':nombre' => $nombre,
                        ':apellido' => $apellido,
                        ':documento' => $documento,
                        ':telefono' => $telefono,
                        ':email' => $email
                    ]);
                }

                // Insertar paciente utilizando el campo 'usuario' en lugar de 'idUsuario'
                $query = "INSERT INTO paciente (documento, nombre, apellido, telefono, email, fechaNacimiento, tipoSangre, contactoEmergenciaNombre, contactoEmergenciaTelefono, usuario, estado) 
                          VALUES (:documento, :nombre, :apellido, :telefono, :email, :fechaNacimiento, :tipoSangre, :contactoEmergenciaNombre, :contactoEmergenciaTelefono, :usuario, 1)";
                
                $stmt = $db->prepare($query);
                $stmt->execute([
                    ':documento' => $documento,
                    ':nombre' => $nombre,
                    ':apellido' => $apellido,
                    ':telefono' => $telefono,
                    ':email' => $email,
                    ':fechaNacimiento' => !empty($fechaNacimiento) ? $fechaNacimiento : null,
                    ':tipoSangre' => $tipoSangre,
                    ':contactoEmergenciaNombre' => $contactoEmergenciaNombre,
                    ':contactoEmergenciaTelefono' => $contactoEmergenciaTelefono,
                    ':usuario' => !empty($usuario) ? $usuario : null
                ]);

                $db->commit();
                $mensajeExito = "✓ ¡Paciente y credenciales de acceso registrados exitosamente en la base de datos!";
                $modo = 'crear';

                // Datos para disparar la ventana emergente modal
                $datosModal = [
                    'nombreCompleto' => $nombre . ' ' . $apellido,
                    'usuario' => !empty($usuario) ? $usuario : 'No asignado',
                    'password' => !empty($password) ? $password : 'No asignada'
                ];

            } catch (PDOException $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                $mensajeError = "Error al registrar paciente en la base de datos: " . $e->getMessage();
                $modo = 'crear';
            }
            fin_proceso:;
        } else {
            $mensajeError = "Por favor complete los campos obligatorios (*): Documento, Nombre(s) y Apellido(s).";
            $modo = 'crear';
        }
    }

    // ACTUALIZAR PACIENTE
    elseif ($accion === 'actualizar_paciente') {
        $idPaciente = $_POST['idPaciente'] ?? null;
        $documento = trim($_POST['documento'] ?? '');
        $nombre = trim($_POST['nombre'] ?? '');
        $apellido = trim($_POST['apellido'] ?? '');
        $telefono = trim($_POST['telefono'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $fechaNacimiento = $_POST['fechaNacimiento'] ?? null;
        $tipoSangre = $_POST['tipoSangre'] ?? '';
        $contactoEmergenciaNombre = trim($_POST['contactoEmergenciaNombre'] ?? '');
        $contactoEmergenciaTelefono = trim($_POST['contactoEmergenciaTelefono'] ?? '');
        $usuario = trim($_POST['usuario'] ?? '');
        $password = $_POST['password'] ?? '';
        $estado = $_POST['estado'] ?? 1;

        $_GET['busqueda'] = $documento;
        $modo = 'consultar';

        if (!empty($idPaciente) && !empty($nombre) && !empty($apellido) && !empty($documento)) {
            try {
                $db->beginTransaction();

                $stmtCheck = $db->prepare("SELECT idPaciente FROM paciente WHERE documento = :doc AND idPaciente != :id");
                $stmtCheck->execute([':doc' => $documento, ':id' => $idPaciente]);
                if ($stmtCheck->rowCount() > 0) {
                    $db->rollBack();
                    $mensajeError = "No se puede actualizar: El número de documento {$documento} ya está asignado a otro paciente.";
                    $pacienteBuscado = $_POST;
                    goto fin_actualizacion;
                }

                // Solo el administrador puede tocar la cuenta de otra persona
                if (!empty($usuario) && $_SESSION['rol'] !== 'admin' && !$esPaciente) {
                    $stmtDueno = $db->prepare("SELECT documento FROM usuario WHERE usuario = :usu");
                    $stmtDueno->execute([':usu' => $usuario]);
                    $docDueno = $stmtDueno->fetchColumn();
                    if ($docDueno !== false && $docDueno !== $documento) {
                        $db->rollBack();
                        $mensajeError = "Ese nombre de usuario pertenece a otra persona.";
                        $pacienteBuscado = $_POST;
                        goto fin_actualizacion;
                    }
                }

                // Manejo de la tabla usuario basado en el nombre de usuario
                if (!empty($usuario)) {
                    // Verificamos si ya existe el usuario en la tabla usuario
                    $stmtCheckUsu = $db->prepare("SELECT usuario FROM usuario WHERE usuario = :usu");
                    $stmtCheckUsu->execute([':usu' => $usuario]);
                    
                    if ($stmtCheckUsu->rowCount() > 0) {
                        // El usuario ya existe, actualizamos su contraseña si se proporcionó una nueva
                        if (!empty($password)) {
                            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                            $stmtUpdUsu = $db->prepare("UPDATE usuario SET password = :password WHERE usuario = :usuario");
                            $stmtUpdUsu->execute([':password' => $passwordHash, ':usuario' => $usuario]);
                        }
                    } else {
                        // Si no existe, lo creamos
                        $passwordHash = !empty($password) ? password_hash($password, PASSWORD_DEFAULT) : password_hash('123456', PASSWORD_DEFAULT);
                        $stmtInsUsu = $db->prepare("INSERT INTO usuario (usuario, password, nombre, apellido, documento) VALUES (:usuario, :password, :nombre, :apellido, :documento)");
                        $stmtInsUsu->execute([
                            ':usuario' => $usuario, 
                            ':password' => $passwordHash,
                            ':nombre' => $nombre,
                            ':apellido' => $apellido,
                            ':documento' => $documento
                        ]);
                    }
                }

                // Actualizar paciente usando el campo 'usuario'
                $query = "UPDATE paciente 
                          SET documento = :documento, nombre = :nombre, apellido = :apellido, telefono = :telefono, 
                              email = :email, fechaNacimiento = :fechaNacimiento, tipoSangre = :tipoSangre, 
                              contactoEmergenciaNombre = :contactoEmergenciaNombre, contactoEmergenciaTelefono = :contactoEmergenciaTelefono, 
                              usuario = :usuario, estado = :estado 
                          WHERE idPaciente = :id";
                
                $stmt = $db->prepare($query);
                $stmt->execute([
                    ':documento' => $documento,
                    ':nombre' => $nombre,
                    ':apellido' => $apellido,
                    ':telefono' => $telefono,
                    ':email' => $email,
                    ':fechaNacimiento' => !empty($fechaNacimiento) ? $fechaNacimiento : null,
                    ':tipoSangre' => $tipoSangre,
                    ':contactoEmergenciaNombre' => $contactoEmergenciaNombre,
                    ':contactoEmergenciaTelefono' => $contactoEmergenciaTelefono,
                    ':usuario' => !empty($usuario) ? $usuario : null,
                    ':estado' => $estado,
                    ':id' => $idPaciente
                ]);

                $db->commit();
                $mensajeExito = "Información del paciente ha sido actualizada correctamente en la base de datos.";
                
                // Recargar datos del paciente directamente (ya no requiere JOIN con idUsuario)
                $stmtReload = $db->prepare("SELECT * FROM paciente WHERE idPaciente = :id LIMIT 1");
                $stmtReload->execute([':id' => $idPaciente]);
                $pacienteBuscado = $stmtReload->fetch(PDO::FETCH_ASSOC);

            } catch (PDOException $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                $mensajeError = "Error al actualizar registro: " . $e->getMessage();
                $pacienteBuscado = $_POST;
            }
            fin_actualizacion:;
        } else {
            $mensajeError = "Por favor complete los campos obligatorios (*).";
            $pacienteBuscado = $_POST;
        }
    }
}

// -------------------------------------------------------------------
// 3. CONSULTA DE PACIENTE (GET)
// -------------------------------------------------------------------
if ($modo === 'consultar' && isset($_GET['busqueda']) && !empty($_GET['busqueda'])) {
    $criterio = trim($_GET['busqueda']);
    try {
        // Consulta directa a la tabla paciente (el campo usuario ya está integrado ahí)
        $query = "SELECT * FROM paciente WHERE documento = :crit OR idPaciente = :crit LIMIT 1";
        $stmt = $db->prepare($query);
        $stmt->execute([':crit' => $criterio]);
        $resultado = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($resultado) {
            $pacienteBuscado = $resultado;
        } else {
            $mensajeError = "No se encontró ningún paciente con el documento o ID: '{$criterio}'.";
        }
    } catch (PDOException $e) {
        $mensajeError = "Error en la consulta: " . $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestión de Pacientes - SGCM</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" />
    <style>
        .action-nav {
            display: flex;
            gap: 12px;
            margin-bottom: 25px;
            border-bottom: 2px solid #eef2f5;
            padding-bottom: 15px;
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
        .alert-danger {
            color: #721c24;
            background-color: #f8d7da;
            border: 1px solid #f5c6cb;
            padding: 12px;
            border-radius: 5px;
            margin-bottom: 15px;
        }
        .alert-success {
            color: #155724;
            background-color: #d4edda;
            border: 1px solid #c3e6cb;
            padding: 12px;
            border-radius: 5px;
            font-weight: 600;
            margin-bottom: 15px;
        }
        .section-subtitle {
            font-size: 1.05rem;
            color: #00a896;
            margin-top: 15px;
            margin-bottom: 10px;
            border-bottom: 1px dashed #00a896;
            padding-bottom: 5px;
        }
        .modal {
            display: none;
            position: fixed;
            z-index: 1000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0,0,0,0.5);
        }
        .modal-content {
            background-color: #fff;
            margin: 15% auto;
            padding: 20px;
            border-radius: 8px;
            width: 400px;
            text-align: center;
            box-shadow: 0 4px 10px rgba(0,0,0,0.3);
        }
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

                    <!-- Menú Superior de Navegación CRUD -->
                    <?php if (!$esVisitante && !$esPaciente): ?>
                    <div class="action-nav">
                        <a href="nuevo_Paciente.php?modo=crear" class="btn-action <?php echo $modo === 'crear' ? 'active' : ''; ?>">
                            <span class="material-symbols-outlined">person_add</span> Registrar Nuevo Paciente
                        </a>
                        <a href="nuevo_Paciente.php?modo=consultar" class="btn-action <?php echo $modo === 'consultar' ? 'active' : ''; ?>">
                            <span class="material-symbols-outlined">search</span> Consultar / Modificar Paciente
                        </a>
                    </div>

                    <?php endif; ?>

                    <!-- PESTAÑA 1: REGISTRAR PACIENTE -->
                    <?php if ($modo === 'crear'): ?>
                        <h2>Registrar Nuevo Paciente</h2>
                        <br>
                        <form action="nuevo_Paciente.php" method="POST" id="formCrearPaciente">
                            <input type="hidden" name="accion" value="guardar_nuevo">

                            <div class="form-group">
                                <label for="documento">Documento de Identidad *</label>
                                <input type="text" id="documento" name="documento" onblur="validarDocumentoExistente(this.value)" required>
                            </div>
                            <br>

                            <div class="grid-2">
                                <div class="form-group">
                                    <label for="nombre">Nombre(s) *</label>
                                    <input type="text" id="nombre" name="nombre" required>
                                </div>
                                <div class="form-group">
                                    <label for="apellido">Apellido(s) *</label>
                                    <input type="text" id="apellido" name="apellido" required>
                                </div>
                            </div>
                            <br>

                            <div class="grid-2">
                                <div class="form-group">
                                    <label for="telefono">Teléfono Contacto</label>
                                    <input type="tel" id="telefono" name="telefono">
                                </div>
                                <div class="form-group">
                                    <label for="email">Correo Electrónico</label>
                                    <input type="email" id="email" name="email" <?php echo $esVisitante ? 'required' : ''; ?>>
                                </div>
                            </div>
                            <br>

                            <div class="grid-2">
                                <div class="form-group">
                                    <label for="fechaNacimiento">Fecha de Nacimiento</label>
                                    <input type="date" id="fechaNacimiento" name="fechaNacimiento" required>
                                </div>
                                <div class="form-group">
                                    <label for="tipoSangre">Tipo de Sangre</label>
                                    <select id="tipoSangre" name="tipoSangre" style="width: 100%; padding: 10px; border-radius: 5px; border: 1px solid #ccc;">
                                        <option value="">-- Seleccionar --</option>
                                        <option value="O+">O+</option>
                                        <option value="O-">O-</option>
                                        <option value="A+">A+</option>
                                        <option value="A-">A-</option>
                                        <option value="B+">B+</option>
                                        <option value="B-">B-</option>
                                        <option value="AB+">AB+</option>
                                        <option value="AB-">AB-</option>
                                    </select>
                                </div>
                            </div>
                            <br>

                            <!-- SECCIÓN DATOS DE ACCESO (USUARIO) -->
                            <div class="section-subtitle">Credenciales de Acceso al Sistema</div>
                            <div class="grid-2">
                                <div class="form-group">
                                    <label for="usuario">Nombre de Usuario</label>
                                    <input type="text" id="usuario" name="usuario" <?php echo $esVisitante ? 'required' : ''; ?> placeholder="Ej. asilva" onblur="validarUsuarioExistente(this.value)">
                                </div>
                                <div class="form-group">
                                    <label for="password">Contraseña</label>
                                    <input type="password" id="password" name="password" <?php echo $esVisitante ? 'required' : ''; ?> placeholder="••••••••">
                                </div>
                            </div>
                            <br>

                            <!-- SECCIÓN CONTACTO DE EMERGENCIA -->
                            <div class="section-subtitle">Contacto de Emergencia</div>
                            <div class="grid-2">
                                <div class="form-group">
                                    <label for="contactoEmergenciaNombre">Nombre Completo del Contacto</label>
                                    <input type="text" id="contactoEmergenciaNombre" name="contactoEmergenciaNombre" placeholder="Ej. María Pérez (Madre)">
                                </div>
                                <div class="form-group">
                                    <label for="contactoEmergenciaTelefono">Teléfono de Emergencia</label>
                                    <input type="tel" id="contactoEmergenciaTelefono" name="contactoEmergenciaTelefono" placeholder="Ej. 3001234567">
                                </div>
                            </div>
                            <br>

                            <button type="submit" class="btn-accent" id="btnGuardar">
                                <span class="material-symbols-outlined">save</span> Guardar Paciente
                            </button>
                            <a href="<?php echo $esVisitante ? 'index.php' : 'dashboard.php'; ?>" class="btn-secondary" style="margin-left: 10px; text-decoration: none;">Cancelar</a>
                        </form>
                    <?php endif; ?>

                    <!-- PESTAÑA 2: CONSULTAR / MODIFICAR -->
                    <?php if ($modo === 'consultar'): ?>
                        <h2><?php echo $esPaciente ? 'Mis datos' : 'Consultar o Modificar Paciente'; ?></h2>
                        <br>
                        <?php if (!$esPaciente): ?>
                        <form action="nuevo_Paciente.php" method="GET" class="search-box">
                            <input type="hidden" name="modo" value="consultar">
                            <input type="text" name="busqueda" placeholder="Ingrese Documento de Identidad o ID de Paciente..." value="<?php echo htmlspecialchars($_GET['busqueda'] ?? ''); ?>" style="flex: 1;" required>
                            <button type="submit" class="btn-accent">
                                <span class="material-symbols-outlined">search</span> Buscar Paciente
                            </button>
                        </form>
                        <?php endif; ?>

                        <form action="nuevo_Paciente.php?modo=consultar" method="POST" id="formActualizarPaciente">
                            <input type="hidden" name="accion" value="actualizar_paciente">
                            <input type="hidden" name="idPaciente" id="idPacienteEdit" value="<?php echo htmlspecialchars($pacienteBuscado['idPaciente'] ?? ''); ?>">

                            <div class="form-group">
                                <label for="documento_edit">Documento de Identidad *</label>
                                <input type="text" id="documento_edit" name="documento" value="<?php echo htmlspecialchars($pacienteBuscado['documento'] ?? ''); ?>" onblur="validarDocumentoExistente(this.value)" required>
                            </div>
                            <br>

                            <div class="grid-2">
                                <div class="form-group">
                                    <label for="nombre_edit">Nombre(s) *</label>
                                    <input type="text" id="nombre_edit" name="nombre" value="<?php echo htmlspecialchars($pacienteBuscado['nombre'] ?? ''); ?>" required>
                                </div>
                                <div class="form-group">
                                    <label for="apellido_edit">Apellido(s) *</label>
                                    <input type="text" id="apellido_edit" name="apellido" value="<?php echo htmlspecialchars($pacienteBuscado['apellido'] ?? ''); ?>" required>
                                </div>
                            </div>
                            <br>

                            <div class="grid-2">
                                <div class="form-group">
                                    <label for="telefono_edit">Teléfono</label>
                                    <input type="tel" id="telefono_edit" name="telefono" value="<?php echo htmlspecialchars($pacienteBuscado['telefono'] ?? ''); ?>">
                                </div>
                                <div class="form-group">
                                    <label for="email_edit">Correo Electrónico</label>
                                    <input type="email" id="email_edit" name="email" value="<?php echo htmlspecialchars($pacienteBuscado['email'] ?? ''); ?>">
                                </div>
                            </div>
                            <br>

                            <div class="grid-3">
                                <div class="form-group">
                                    <label for="fechaNacimiento_edit">Fecha Nacimiento</label>
                                    <input type="date" id="fechaNacimiento_edit" name="fechaNacimiento" value="<?php echo htmlspecialchars($pacienteBuscado['fechaNacimiento'] ?? ''); ?>">
                                </div>
                                <div class="form-group">
                                    <label for="tipoSangre_edit">Tipo de Sangre</label>
                                    <select id="tipoSangre_edit" name="tipoSangre" style="width: 100%; padding: 10px; border-radius: 5px; border: 1px solid #ccc;">
                                        <option value="">-- Seleccionar --</option>
                                        <option value="O+" <?php echo (($pacienteBuscado['tipoSangre'] ?? '') === 'O+') ? 'selected' : ''; ?>>O+</option>
                                        <option value="O-" <?php echo (($pacienteBuscado['tipoSangre'] ?? '') === 'O-') ? 'selected' : ''; ?>>O-</option>
                                        <option value="A+" <?php echo (($pacienteBuscado['tipoSangre'] ?? '') === 'A+') ? 'selected' : ''; ?>>A+</option>
                                        <option value="A-" <?php echo (($pacienteBuscado['tipoSangre'] ?? '') === 'A-') ? 'selected' : ''; ?>>A-</option>
                                        <option value="B+" <?php echo (($pacienteBuscado['tipoSangre'] ?? '') === 'B+') ? 'selected' : ''; ?>>B+</option>
                                        <option value="B-" <?php echo (($pacienteBuscado['tipoSangre'] ?? '') === 'B-') ? 'selected' : ''; ?>>B-</option>
                                        <option value="AB+" <?php echo (($pacienteBuscado['tipoSangre'] ?? '') === 'AB+') ? 'selected' : ''; ?>>AB+</option>
                                        <option value="AB-" <?php echo (($pacienteBuscado['tipoSangre'] ?? '') === 'AB-') ? 'selected' : ''; ?>>AB-</option>
                                    </select>
                                </div>
                                <?php if (!$esPaciente): ?>
                                <div class="form-group">
                                    <label for="estado">Estado del Paciente</label>
                                    <select id="estado" name="estado" style="width: 100%; padding: 10px; border-radius: 5px; border: 1px solid #ccc;">
                                        <option value="1" <?php echo (($pacienteBuscado['estado'] ?? 1) == 1) ? 'selected' : ''; ?>>Activo</option>
                                        <option value="0" <?php echo (($pacienteBuscado['estado'] ?? 1) == 0) ? 'selected' : ''; ?>>Inactivo</option>
                                    </select>
                                </div>
                                <?php endif; ?>
                            </div>
                            <br>

                            <!-- SECCIÓN CONTACTO DE EMERGENCIA -->
                            <div class="section-subtitle">Contacto de Emergencia</div>
                            <div class="grid-2">
                                <div class="form-group">
                                    <label for="contactoEmergenciaNombre_edit">Nombre Completo del Contacto</label>
                                    <input type="text" id="contactoEmergenciaNombre_edit" name="contactoEmergenciaNombre" value="<?php echo htmlspecialchars($pacienteBuscado['contactoEmergenciaNombre'] ?? ''); ?>">
                                </div>
                                <div class="form-group">
                                    <label for="contactoEmergenciaTelefono_edit">Teléfono de Emergencia</label>
                                    <input type="tel" id="contactoEmergenciaTelefono_edit" name="contactoEmergenciaTelefono" value="<?php echo htmlspecialchars($pacienteBuscado['contactoEmergenciaTelefono'] ?? ''); ?>">
                                </div>
                            </div>
                            <br>

                            <button type="submit" class="btn-accent" id="btnActualizar">
                                <span class="material-symbols-outlined">edit</span> Actualizar Información
                            </button>
                            <a href="nuevo_Paciente.php?modo=consultar" class="btn-secondary" style="margin-left: 10px; text-decoration: none;">Cancelar</a>
                        </form>
                    <?php endif; ?>

                </div>
            </section>
        </main>
    </div>

    <!-- VENTANA EMERGENTE (MODAL ALERTA DE DUPLICADO) -->
    <div id="modalDuplicado" class="modal">
        <div class="modal-content">
            <span class="material-symbols-outlined" style="font-size: 48px; color: #e63946;">error</span>
            <h3>Aviso de Duplicidad</h3>
            <p id="modalMensaje">Este valor ya existe en la base de datos.</p>
            <br>
            <button onclick="cerrarModal()" class="btn-accent">Entendido</button>
        </div>
    </div>

    <script>
        function validarDocumentoExistente(documento) {
            if (documento.trim() === "") return;
            let idActual = document.getElementById('idPacienteEdit') ? document.getElementById('idPacienteEdit').value : '';

            let url = `nuevo_Paciente.php?action=validar_documento&documento=${encodeURIComponent(documento)}`;
            if (idActual) url += `&id_actual=${encodeURIComponent(idActual)}`;

            fetch(url)
                .then(response => response.json())
                .then(data => {
                    let btnGuardarRef = document.getElementById('btnGuardar');
                    let btnActualizarRef = document.getElementById('btnActualizar');

                    if (data.existe) {
                        document.getElementById('modalMensaje').innerText = 
                            `El documento ${documento} ya está registrado${data.datos ? `: ${data.datos.nombre} ${data.datos.apellido}` : ""}.`;
                        document.getElementById('modalDuplicado').style.display = 'block';
                        if (btnGuardarRef) btnGuardarRef.disabled = true;
                        if (btnActualizarRef) btnActualizarRef.disabled = true;
                    } else {
                        if (btnGuardarRef) btnGuardarRef.disabled = false;
                        if (btnActualizarRef) btnActualizarRef.disabled = false;
                    }
                })
                .catch(error => console.error('Error al validar documento:', error));
        }

        function validarUsuarioExistente(usuario) {
            if (usuario.trim() === "") return;
            let idActual = document.getElementById('idPacienteEdit') ? document.getElementById('idPacienteEdit').value : '';

            let url = `nuevo_Paciente.php?action=validar_usuario&usuario=${encodeURIComponent(usuario)}`;
            if (idActual) url += `&id_actual=${encodeURIComponent(idActual)}`;

            fetch(url)
                .then(response => response.json())
                .then(data => {
                    let btnGuardarRef = document.getElementById('btnGuardar');
                    let btnActualizarRef = document.getElementById('btnActualizar');

                    if (data.existe) {
                        document.getElementById('modalMensaje').innerText = 
                            `El nombre de usuario '${usuario}' ya se encuentra registrado en el sistema por otro usuario.`;
                        document.getElementById('modalDuplicado').style.display = 'block';
                        if (btnGuardarRef) btnGuardarRef.disabled = true;
                        if (btnActualizarRef) btnActualizarRef.disabled = true;
                    } else {
                        if (btnGuardarRef) btnGuardarRef.disabled = false;
                        if (btnActualizarRef) btnActualizarRef.disabled = false;
                    }
                })
                .catch(error => console.error('Error al validar usuario:', error));
        }

        function cerrarModal() {
            document.getElementById('modalDuplicado').style.display = 'none';
        }
    </script>

    <!-- Modal de Bienvenida y Credenciales (Si $datosModal tiene datos) -->
    <?php if (!empty($datosModal)): ?>
    <div class="modal fade show" id="modalCredenciales" tabindex="-1" role="dialog" style="display: block; background: rgba(0,0,0,0.6); z-index: 9999;" aria-modal="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content shadow-lg border-0">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title font-weight-bold">🏥 ¡Bienvenido al Consultorio Médico!</h5>
                </div>
                <div class="modal-body p-4">
                    <p class="lead text-dark">¡Hola, <strong><?php echo htmlspecialchars($datosModal['nombreCompleto']); ?></strong>!</p>
                    <p>Su registro se ha completado exitosamente. A continuación se detallan sus credenciales de acceso al sistema:</p>
                    <div class="card bg-light border p-3 my-3">
                        <ul class="list-unstyled mb-0">
                            <li class="mb-2"><strong>👤 Usuario en el sistema:</strong> <span class="text-primary font-weight-bold"><?php echo htmlspecialchars($datosModal['usuario']); ?></span></li>
                            <li><strong>🔑 Clave temporal:</strong> <span class="text-danger font-weight-bold"><?php echo htmlspecialchars($datosModal['password']); ?></span></li>
                        </ul>
                    </div>
                    <div class="alert alert-warning mb-0" role="alert">
                        <small>⚠️ Por favor, guarde estos datos en un lugar seguro. No se volverán a mostrar por motivos de seguridad.</small>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-success px-4" onclick="cerrarModalCredenciales()">Cerrar Ventana</button>
                </div>
            </div>
        </div>
    </div>

    <script>
    function cerrarModalCredenciales() {
        const modal = document.getElementById('modalCredenciales');
        if (modal) {
            modal.style.display = 'none';
            window.location.href = 'nuevo_Paciente.php';
        }
    }
    </script>
    <?php endif; ?>

</body>
</html>