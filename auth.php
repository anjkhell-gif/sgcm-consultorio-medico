<?php
// auth.php - Sistema de Autenticación y Control de Roles para el SGCM

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Función para verificar si el usuario ha iniciado sesión.
 * Si no está autenticado, lo redirige al index.php.
 */
function verificarSesion() {
    if (!isset($_SESSION['idUsuario']) || !isset($_SESSION['rol'])) {
        header("Location: index.php?error=acceso_no_autorizado");
        exit();
    }
}

/**
 * Función para restringir el acceso a páginas específicas según los roles permitidos.
 * 
 * @param array $rolesPermitidos Un array con los roles que tienen permiso (ej. ['admin', 'medico'])
 */
function restringirAcceso($rolesPermitidos = []) {
    // Primero validamos que la sesión esté activa
    verificarSesion();

    // Si se definieron roles específicos, validamos que el rol actual esté incluido
    if (!empty($rolesPermitidos)) {
        $rolActual = $_SESSION['rol'];
        
        if (!in_array($rolActual, $rolesPermitidos)) {
            // Opcional: Redirigir a una página de error o al dashboard general
            $inicio = $rolActual === 'paciente' ? 'registrar_Cita.php' : 'dashboard.php';
            header("Location: $inicio?error=rol_no_autorizado");
            exit();
        }
    }
}

/**
 * Función auxiliar para obtener el ID del médico logueado (si aplica)
 */
function obtenerIdMedico() {
    return $_SESSION['idMedico'] ?? null;
}

/**
 * Función auxiliar para obtener el ID del paciente logueado (si aplica)
 */
function obtenerIdPaciente() {
    return $_SESSION['idPaciente'] ?? null;
}

/** Imprime el menú lateral solo con los módulos del rol actual. */
function mostrarMenu() {
    $modulos = [
        ['dashboard.php', 'home', 'Inicio', ['admin','empleado','medico']],
        ['registrar_Cita.php', 'calendar_month', 'Citas', ['admin','empleado','medico','paciente']],
        ['nuevo_Paciente.php', 'person_add', 'Pacientes', ['admin','empleado','paciente']],
        ['registrar_Medico.php', 'medical_services', 'Médicos', ['admin','empleado']],
        ['nuevo_Tratamiento.php', 'medication', 'Tratamientos', ['admin','medico']],
        ['nuevo_Medicamento.php', 'medication', 'Medicamento', ['admin','empleado']],
        ['nuevo_Consultorio.php', 'meeting_room', 'Consultorios', ['admin','empleado']],
        ['historia_Medica.php', 'description', 'Historia Clínica', ['admin','empleado','medico']],
        ['facturacion.php', 'receipt_long', 'Facturación', ['admin','empleado']],
    ];
    $rol = $_SESSION['rol'] ?? '';
    $actual = basename($_SERVER['PHP_SELF']);
    // Menú algo más ancho y compacto para que quepan todos los nombres
    echo '<style>.sidebar{width:110px}.sidebar-menu{gap:10px;margin-top:12px}.nav-item{font-size:13px}</style>';
    echo '<nav class="sidebar-menu">';
    foreach ($modulos as [$archivo, $icono, $texto, $roles]) {
        if (!in_array($rol, $roles, true)) continue;
        $activo = $archivo === $actual ? ' active' : '';
        if ($rol === 'paciente' && $archivo === 'nuevo_Paciente.php') $texto = 'Mis datos';
        echo "<a href=\"$archivo\" class=\"nav-item$activo\"><span class=\"material-symbols-outlined\">$icono</span><span class=\"nav-text\">$texto</span></a>";
    }
    echo '</nav>';
}

/** Datos del paciente que tiene la sesión iniciada. */
function pacienteActual($db) {
    $stmt = $db->prepare("SELECT * FROM paciente WHERE idPaciente = :id");
    $stmt->execute([':id' => obtenerIdPaciente()]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

/** Encabezado con nombre, apellido y cargo o especialidad del usuario. */
function mostrarUsuario() {
    $texto = 'Sistema de Citas Médicas';
    if (isset($_SESSION['idUsuario'])) {
        $s = (new Conexion())->getConnection()->prepare(
            "SELECT u.nombre, u.apellido, e.cargo, m.especialidad FROM usuario u
             LEFT JOIN empleado e ON e.idUsuario = u.idUsuario
             LEFT JOIN medico m ON m.idUsuario = u.idUsuario
             WHERE u.idUsuario = :id LIMIT 1");
        $s->execute([':id' => $_SESSION['idUsuario']]);
        if ($u = $s->fetch(PDO::FETCH_ASSOC)) {
            $rol = $_SESSION['rol'];
            if ($rol === 'medico') $cargo = 'Médico · ' . $u['especialidad'];
            elseif ($rol === 'empleado') $cargo = $u['cargo'];
            else $cargo = $rol === 'admin' ? 'Administrador' : 'Paciente';
            $texto = $u['nombre'] . ' ' . $u['apellido'] . ' — ' . $cargo;
        }
    }
    echo '<header class="header no-print" style="justify-content: flex-start;"><div class="header-info">'
       . '<span class="material-symbols-outlined icon-profile">account_circle</span>'
       . '<span class="user-role">' . htmlspecialchars($texto) . '</span></div></header>';
}
?>
