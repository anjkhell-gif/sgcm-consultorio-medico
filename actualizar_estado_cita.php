<?php
// 1. Conectar a base de datos
session_start();
require_once 'conexion.php';
require_once 'auth.php';
restringirAcceso(['admin', 'empleado', 'medico']);
$db = (new Conexion())->getConnection();

// 2. Obtener datos de la URL
$idCita = $_GET['id'] ?? null;
$nuevoEstado = $_GET['estado'] ?? null;

if ($idCita && $nuevoEstado) {
    // 3. Preparar consulta
    $stmt = $db->prepare("UPDATE cita SET estado = :estado WHERE idCita = :id");
    
    // 4. Ejecutar
    if ($stmt->execute([':estado' => $nuevoEstado, ':id' => $idCita])) {
        
        // --- AQUÍ LA LÓGICA DE NEGOCIO ---
        // Si el estado es 'Cancelada' o 'Reprogramada', 
        // podrías querer realizar acciones adicionales (opcional):
        
        if ($nuevoEstado === 'Cancelada') {
            // Ejemplo: Registrar motivo de cancelación o liberar recursos
        }
        
        // 5. Redirección exitosa
        header("Location: nuevo_Tratamiento.php?vista=gestionar_citas&exito=1");
        exit();
    } else {
        echo "Error al actualizar.";
    }
} else {
    echo "Datos incompletos.";
}
?>