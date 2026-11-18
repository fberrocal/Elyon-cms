# Elyon-cms

Sistema Web para gestionar información de atención Médica y por Optometría.  El nombre del proyecto `Elyon-cms` es un homenaje a Dios, `Elyon` significa `El Dios Altísimo`.  Los usuarios podrán, configurar información de Pacientes, Aseguradoras en salud (también llamados Terceros), Servicios médicos prestados, Médicos y otros Maestros de Datos relacionados con la operación del sistema.  El proceso más importante del sistema es el registro de Historias Clínicas o Datos Clínicos de los Pacientes, los cuales se registran en el proceso de `atención médica`, también se registran sus Antecedentes, Diagnósticos, Ordenes Médicas o Prescripciones Médicas y otros datos relevantes.  Para el registro de atenciones médicas se usan `plantillas` pre-configuradas con los datos que el médico debe digitar.  Además el usuario podrá acceder a los reportes, infomes y estadísticas que el sistema ofrece.  El sistema utiliza como almacén de datos, la base de datos `hipocrates` desarrollada en el Sistema de Base de Datos `MariaDB`. 

## Objetivo

Crear una Aplicación de atención médica y de Optometría llamada `Elyon-cms`, usando HTML5, Javascript (Sin Frameworks), CSS Nativo (Sin Frameworks), Lenguaje PHP (Para el Backend), Base de Datos `hipocrates` construida en MariaDB (ya está creada y funcional, lista para usar).  Todo en una aplicación monolítica que incluya tanto el Frontend como el Backend.

El proyecto ya está creado con una estructura base inicial, pero sin estilos ni funcionalidades y con algunos archivos de ejemplo. El objetivo es implementar el diseño y las funcionalidades requeridas de una App para atención médica moderna, premium y minimalista, siguiendo exactamente los diseños presentados en las referencias que serán proporcionadas y que se encuentran en la carpeta "/references/resources" dentro del proyecto.

## Arquitectura general de la aplicación

### Parte pública:

Se tiene una `Web Pública`.  Esta será accedida por el público en general y tendrá su propia `URL` o ruta de acceso **público**. Esta `Web Pública` de Información Médica y de Optometría incluirá las secciones: Homepage, Sobre Nosotros, Servicios Ofrecidos, Especialidades Ofrecidas, Casos de éxito y Reseñas de nuestros pacientes, Formulario de Contacto, Navegación entre secciones, Optimización SEO básica.

Los archivos de la `Web pública`, se encuentran en el directorio `/public`.  Cualquier referencia o ajuste se realizará sobre estos.

Como **referencia** existe el archivo spec de la Página Web Pública, esta se puede consultar en `/references/publicpage-spec.md`.  Sólo consúltlo cuando se esté trabajando con la `Web Pública` y sea necesario.

### Parte privada (Sistema de Información)

Vamos a tener la Parte Privada, es decir, el Sistema de Información como tal.  En ésta los usuarios del sistema podrán acceder a través de una `Url específica` o `Ruta Privada` de acceso al sistema, autenticarse e ingresar al dashboard del sistema de información médica y de Optometría.  Esta Parte Privada estará dividida así:

- Frontend: Login, dashboard y demás vistas y funcionalidades del sistema de información para usuarios registrados.
- Backend: Login de usuario, seguridad y autenticación con `Tokens`, lógica de negocios, acceso a la Base De Datos y demás procesos.

## Stack tecnológico

- HTML5
- CSS3 (Sin Frameworks)
- JavaScript Moderno (Sin Frameworks)
- Wampp Server (Servidor Web Apache v 2.4.59)
- Lenguaje PHP v 8.3.36.1
- Sistema de Base de Datos MariaDB v 11.3.2

## Inicialización del proyecto

### Instalación de dependencias y librerías externas

- Se instalarán las dependencias o Librerías Externas estrictamente necesarias para el correcto funcionamiento del proyecto
- La idea es **NO** usar Dependencias Externas, sólo las estrictamente necesarias.
- Analiza la utilización de `JQuery`, si esta librería ayuda a crear un proyecto más eficiente y si es conveniente utilizarla.

### Repositorio en Github

## Estructura de Directorios y Archivos del proyecto

Estructura de Directorios y Archivos en el archivo `/references/MAP.md`

## Base de Datos Hipocrates

La especificación de la Base de Datos **hipocrates** está disponible en el directorio `/references/database/hipocrates_bd_spec.md`.  Este es un fichero de consulta para apoyar el proceso de desarrollo.

## Preferencias generales de diseño

Los diseños requeridos estarán disponibles en la carpeta `/references/resources`.  A medida que avance el proceso de desarrollo se irán definiendo los estilos generales del proyecto.
