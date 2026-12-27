<?php
class Usuario {
    private $conn;
    private $table_name = "usuario"; 

    // Columnas de la Base de Datos
    public $idUsuario; 
    public $nombre;
    public $apellido;
    public $documento;
    public $telefono;
    public $email;
    public $password;

    // Constructor con la conexión
    public function __construct($db) {
        $this->conn = $db;
    }

    // ==========================================
    // MÉTODO LEER USUARIOS
    // ==========================================
    public function leerUsuarios() {
        $query = "SELECT idUsuario, nombre, apellido, documento, telefono, email, password FROM " . $this->table_name;
        try {
            $stmt = $this->conn->prepare($query);
            $stmt->execute();
            return $stmt;
        } catch (PDOException $e) {
            echo "Error al consultar usuarios: " . $e->getMessage();
            return null;
        }
    }

    // ==========================================
    // MÉTODO PARA GUARDAR / CREAR USUARIO
    // ==========================================
    public function guardarUsuario() {
        $query = "INSERT INTO " . $this->table_name . " 
                (nombre, apellido, documento, telefono, email, password) 
                VALUES (:nombre, :apellido, :documento, :telefono, :email, :password)";
        
        try {
            $stmt = $this->conn->prepare($query);

            // 1. Limpieza de datos (Seguridad contra Scripts/Tags)
            $this->nombre    = htmlspecialchars(strip_tags($this->nombre));
            $this->apellido  = htmlspecialchars(strip_tags($this->apellido));
            $this->documento = htmlspecialchars(strip_tags($this->documento));
            $this->telefono  = htmlspecialchars(strip_tags($this->telefono));
            $this->email     = htmlspecialchars(strip_tags($this->email));
            $this->password  = htmlspecialchars(strip_tags($this->password));

            // 2. Vinculación de parámetros (Bind)
            $stmt->bindParam(":nombre", $this->nombre);
            $stmt->bindParam(":apellido", $this->apellido);
            $stmt->bindParam(":documento", $this->documento);
            $stmt->bindParam(":telefono", $this->telefono);
            $stmt->bindParam(":email", $this->email);
            $stmt->bindParam(":password", $this->password);

            // 3. Ejecución de la consulta
            if ($stmt->execute()) {
                return true;
            }
            return false;

        } catch (PDOException $e) {
            echo "Error al guardar usuario: " . $e->getMessage();
            return false;
        }
    }
}
?>