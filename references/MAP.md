# Estructura de archivos y directorios del Proyecto Elyon-cms

Este archivo sirve como mapa principal de la estructura de archivos y directorios del proyecto. Debe actualizarse cuando se añadan o modifiquen estructuras importantes del mismo y también debe actualizarse cuando se agreguen nuevos archivos generados en el proceso de desarrollo.

Los archivos iniciales que contiene el proyecto (*.php, *.css, *.js) son archivos de ejemplo.  Durante el proceso de desarrollo podrán ser eliminados o modificados de acuerdo a la necesidad y conveniencia del proceso de desarrollo.

## Directorios y Archivos Principales

```Plain text
mi-proyecto/
│
├── public/                                 # Frontend.  Parte Frontend de la aplicación. Archivos estáticos públicos (Apache/Nginx expone esto). 
│   ├── index.html                          # Página Web Frontend.  Página HTML principal para el público. 
│   ├── css/                                # Archivos de estilos.
│   │   └── app.css                         # Estilos de la aplicación base.
│   ├── js/                                 # Archivos de la lógica Javascript.
│   │   ├── app.js                          # Lógica del componente raíz.
│   │   ├── api.js                          # Lógica para intercambio con el Backend.
│   │   └── modules/                        # Módulos Javascript.
│   │       └── usuarios.js                 # Módulos de Usuarios (Archivo de Ejemplo).
│   └── img/                                # Imágenes utilizadas en la aplicación.
│
├── src/                                    # Backend.  Parte privada de la aplicación. Archivos de la lógica del servidor (NO accesible directamente).
│   ├── config/                             # Configuraciones (Configuración de la aplicación).
│   │   └── config.php                      # Configuraciones del Sistema (Archivo de Ejemplo).
│   ├── core/                               # Archivos de procesos del Servidor (Infraestructura reutilizable).
│   │   ├── conexion.php                    # Archivo de conexión con MariaDB, base de datos `hipocrates` (Archivo de Ejemplo).
│   │   ├── Request.php                     # Archivo de gestión de solicitudes al servidor (Archivo de Ejemplo).
│   │   ├── Response.php                    # Archivo de gestión de respuestas del servidor (Archivo de Ejemplo).
│   │   └── Validator.php                   # Archivo para validación de datos (Archivo de Ejemplo).
│   ├── controllers/                        # Directorio de controladores.
│   │   └── UsuarioController.php           # Controlador de Usuarios (Archivo de Ejemplo).
│   ├── services/                           # Directorios de Servicios (Lógica de negocio).
│   │   └── UsuarioService.php              # Servicio de Usuarios (Archivo de Ejemplo).
│   ├── repositories/                       # Directorio de Repositorios (Esta capa para trabajo con SQL MariaDB).
│   │   └── UsuarioRepository.php           # Repositorio de usuarios (Archivo de Ejemplo - Aquí concentramos las consultas SQL).
│   ├── models/                             # Directorio de modelos (Aquí se representan las entidades del sistema).
│   │   └── Usuario.php                     # Modelo de usuarios (Archivo de Ejemplo).
│   └── routes/                             # Directorio de Rutas (Aquí se define qué endpoint corresponde a qué Controlador).
│       └── api.php                         # Rutas del sistema (Archivo de Ejemplo).
│
├── references/                             # Documentación de referencia para agentes/desarrolladores.
│   ├── resources/                          # Recursos y archivos guía para el diseño.
│   │   ├── dashboard_inicial               # Elementos de diseño del Prototipo de Dashboard inicial.
│   │   │   ├── code.html                   # Fichero HTML del prototipo de Dashboard inicial.
│   │   │   └── screen.png                  # Imagen del prototipo de Dashboard inicial.
│   │   └── login                           # Elementos de diseño de la pantalla de Login.
│   │   │   ├── code.html                   # Fichero HTML de la pantalla de Login.
│   │   │   ├── styles.css                  # Fichero de Estilos CSS de la pantalla de Login.
│   │   │   └── screen.png                  # Imagen de la pantalla de Login.
│   ├── planes/                             # Planes de Implementación de cada Fase de Desarrollo.
│   ├── tasks/                              # Listado de Tareas de cada Plan de Implementación.
│	├── database/                           # Directorio para el fichero de especificación de la Base de Datos.
│   │   └── hipocrates_bd_spec.md           # Fichero de especificación de la base de datos `hipocrates`.
│   ├── code-preferences.md                 # Especificación de Preferencias de Código.
│   ├── general-instruccions.md             # Especificación de Instrucciones Generales para el LLM.
│   ├── MAP.md                              # Estructura de carpetas del proyecto.
│   └── style-preferences.md                # Especificación de Preferencias de Estilo.
│
├── storage/                                # Directorio de almacenamiento del Sistema (NO accesible directamente).
│   └── logs/                               # Directorio de registro de logs del sistema.
│
├── .env                                    # Variables de entorno (NO accesible directamente).
├── .env.template                           # Plantilla para variables de entorno.
├── .gitignore                              # Archivos/carpetas ignorados por Git.
├── .htaccess                               # Archivo htaccess del Servidor Web.
└── README.md                               # Documentación principal del proyecto.
```

## Consideraciones

- **Frontend:** HTML5, CSS3 nativo y Javascript Moderno.
- **Backend:** PHP 8+ y Base de Datos `hipocrates` en MariaDB.
- **Diseño:** Basado en la carpeta `/references/resources`.
- **Referencias de Código y Estilos:** Ver archivos en la carpeta `/references`.
