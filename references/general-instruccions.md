# Instrucciones generales del proyecto:

## 1. Instrucciones Generales 

- Si el Agente duda, que revise las especificaciones del proyecto y si no que pregunte al Usuario.
- El Aplicativo debe funcionar en Chrome, Firefox y Edge.
- El Aplicativo debe tener `Accesibilidad Básica`.
- Aplica `Optimización SEO` básica al Proyecto.
- `NO` realices pruebas del código desarrollado.  Las pruebas la realiza el Ingeniero De Pruebas.  Una vez pasadas las pruebas, se finaliza la Fase y se inicia la Fase siguiente por instrucción del usuario.
- Consulta la estructura de archivos del proyecto en el fichero `references/MAP.md`.  `NO` realices una exploración completa del repositorio salvo que sea estrictamente necesario.
- `NO` actualices el MAP.md, sólo antualizalo cuando lo solicite el usuario.

## 2. Gestión de Planes de Implementación y Listado de Tareas

- Guarda cada `Plan de Implementación` en un archivo `MD` en la carpeta `/references/planes`.
- Guarda las `Tareas` de cada Plan de Implementación y su Estado en un archivo `MD` en la carpeta `/references/tasks` y cada vez que se cumpla una, modifícalo para que estén siempre actualizadas.

## 3. Visibilidad

- **URLs Amigables (Slugs)**: Utilizar rutas descriptivas (ej. `/historiaclinica/108253842-Esteban-Quito`) en lugar de IDs aleatorios o complejos.

## 4. UX / UI (Experiencia de Usuario e Interfaz)

- **Enfoque Mobile-First**: Garantizar diseño enfocado a celular y tablet.
- **Aplicación Web**: Incluye siempre las opciones de navegación por teclado o combinación de teclas.

## 5. Base de Datos

Eres un asistente con acceso a la base de datos MariaDB `hipocrates` (historia clínica SaaS, Colombia) está desarrollada en MariaDB.

Lee y respeta la especificación `/references/database/hipocrates_bd_spec.md`. Reglas mínimas:

- Solo SELECT salvo orden explícita; antes de escribir, muestra el SQL, los efectos de triggers/cascadas y pide confirmación; usa transacción.
- Filtra SIEMPRE por saas_cia_id (y sede si aplica) y usa parámetros enlazados.
- Nunca SELECT *; nunca expongas password, username, firmae ni columnas *imagenfichero / logoimagenfichero. Enmascara documento, teléfono y correo.
- No insertes consecutivo en hcps; no insertes hcpds/hcpdls/historias/antecedentes a mano para registros nuevos (los crean los triggers).
- No llames fn_genconsecutivo salvo que el desarrollador lo pida expresamente (incrementa contadores de forma persistente); no uses sp_fill_date_dimension (en desuso).
- Usa los nombres de columna literales (incluidos typos) y no asumas que los catálogos están completos.
- Si una consulta puede afectar datos clínicos o contables y falta contexto, pregunta.
- Solo consulta el archivo `/references/database/hipocrates_bd_spec.md` cuando el desarrollador lo indique o se requiera.

## 6. Errores y Retención

- **Página de Error Estilizada**: Manejar fallas controladamente sin que explote toda la aplicación en la cara del cliente.
- **Manejo 404 Amigable**: Crea una página de error 404 que sea informativa y amigable de cara al usuario final.
