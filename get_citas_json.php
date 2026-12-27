<?php
session_start();
header('Content-Type: application/json');

require_once 'conexion.php';

if (!isset($_SESSION['idUsuario'])) {
    echo json_encode([]);
    exit();
}

$idUsuario = $_SESSION['idUsuario'];
$rolUsuario = $_SESSION['rol'] ?? '';

// Capturar los filtros enviados por JavaScript
$filtroMedicoId = $_GET['idMedico'] ?? null;
$filtroPacienteId = $_GET['idPaciente'] ?? null;

try {
    $database = new Conexion();
    $db = $database->getConnection();

    $query = "SELECT c.idCita, c.fechaHora, c.estado, 
                     p.idPaciente, p.nombre AS nom_pac, p.apellido AS ape_pac, 
                     u_med.nombre AS nom_med, u_med.apellido AS ape_med,
                     m.idMedico
              FROM cita c
              INNER JOIN paciente p ON c.idPaciente = p.idPaciente
              INNER JOIN medico m ON c.idMedico = m.idMedico
              INNER JOIN usuario u_med ON m.idUsuario = u_med.idUsuario";

    $conditions = [];
    $params = [];

    // Si el rol es médico y no es admin/empleado, por defecto acotamos a sus citas (a menos que el sistema permita ver global)
    if ($rolUsuario === 'medico') {
        $stmtMed = $db->prepare("SELECT idMedico FROM medico WHERE idUsuario = :idUsuario");
        $stmtMed->execute([':idUsuario' => $idUsuario]);
        $medicoData = $stmtMed->fetch(PDO::FETCH_ASSOC);

        if ($medicoData) {
            // Descomenta la siguiente línea si el médico solo debe ver sus citas por defecto, 
            // o déjala comentada si quieres que el médico también pueda ver todas y usar el filtro libremente:
            // $conditions[] = "c.idMedico = :idMedicoPropio";
            // $params[':idMedicoPropio'] = $medicoData['idMedico'];
        }
    }

    if ($rolUsuario === 'paciente') {
        $filtroPacienteId = (int) ($_SESSION['idPaciente'] ?? 0) ?: -1;
    }

    // Aplicar filtros dinámicos si se seleccionan en las listas desplegables
    if (!empty($filtroMedicoId)) {
        $conditions[] = "c.idMedico = :filtroMedico";
        $params[':filtroMedico'] = $filtroMedicoId;
    }

    if (!empty($filtroPacienteId)) {
        $conditions[] = "c.idPaciente = :filtroPaciente";
        $params[':filtroPaciente'] = $filtroPacienteId;
    }

    if (count($conditions) > 0) {
        $query .= " WHERE " . implode(" AND ", $conditions);
    }

    $stmt = $db->prepare($query);
    $stmt->execute($params);
    $citas = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $eventos = [];

    foreach ($citas as $cita) {
        $startIso = date('c', strtotime($cita['fechaHora']));

        // Construir el título que se ve en el calendario
        $titulo = "Paciente: " . $cita['nom_pac'] . " " . $cita['ape_pac'] . " (Dr. " . $cita['nom_med'] . ")";

        $eventos[] = [
            'id'    => $cita['idCita'],
            'title' => $titulo,
            'start' => $startIso,
            'backgroundColor' => ($cita['estado'] === 'Programada') ? '#0d9488' : '#64748b',
            'borderColor' => ($cita['estado'] === 'Programada') ? '#0f766e' : '#475569',
            'textColor' => '#ffffff'
        ];
    }

    echo json_encode($eventos);

} catch (PDOException $e) {
    echo json_encode(['error' => $e->getMessage()]);
}