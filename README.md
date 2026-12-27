# SGCM: Sistema de Gestión de Citas Médicas

Aplicación web para un consultorio de medicina general. Proyecto de formación de la Tecnología en Análisis y Desarrollo de Software (SENA).

## Funcionalidades
- Acceso por roles: administrador, empleado, médico y paciente.
- Autorregistro de pacientes.
- Agenda de citas en intervalos de 30 minutos, con límite de reprogramaciones.
- Gestión de pacientes, médicos, consultorios, medicamentos y tratamientos.
- Panel financiero para el administrador.
- Historia clínica y facturación.

## Tecnologías
PHP, MySQL/MariaDB, HTML5, CSS3 y JavaScript. Arquitectura cliente-servidor.

## Instalación local (XAMPP)
1. Copie el proyecto en `htdocs/sgcm`.
2. Cree la base `consultorio_medico` e importe `database/esquema.sql`.
3. Revise los datos de conexión en `conexion.php`.
4. Abra `http://localhost/sgcm` e ingrese con `admin` / `Demo1234*`.

Los datos de este repositorio son de demostración.

## Autor
Ángel Silva
