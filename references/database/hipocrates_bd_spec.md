# Especificación de la base de datos `hipocrates` (para agentes de IA)

> **Audiencia:** una Inteligencia Artificial (agente SQL, asistente de desarrollo, analista de datos) que debe **conocer** y **operar** esta base de datos.
> **Fuente:** volcado `hipocrates_bd_316f93.sql` — **revisión 3** de la base (HeidiSQL 12.11, servidor origen MariaDB 11.3.2 / Win64). **Generado:** 15 de noviembre de 2026. Los cambios frente a las revisiones anteriores están en el Apéndice C.
> **Verificación:** el volcado se cargó completo en MariaDB 10.11 y se **volvieron a probar** (revisión 3) triggers, funciones, procedimientos, restricciones y las consultas del §11. Lo verificado se marca ✅; lo inferido (no demostrable solo con el esquema) se marca 🔎.

| Propiedad | Valor |
|---|---|
| Nombre de la BD | `hipocrates` |
| Motor / charset | InnoDB · `utf8mb3` / `utf8mb3_general_ci` (⚠️ sin caracteres de 4 bytes: **no emojis**) |
| Zona horaria del volcado | `+00:00` (UTC) |
| Tablas | 94 (todas InnoDB) · 1.084 columnas · 188 claves foráneas declaradas |
| Vistas | 1 (`vwm_historia`) |
| Funciones / procedimientos / triggers | 6 / 3 / 3 |
| Tablas con filas en el volcado | 48 de 94 (volcado **parcial**: ver §13) |
| Idioma de nombres y datos | Español (identificadores abreviados, minúsculas) |
| Dominio | Software SaaS de **historia clínica y gestión de IPS/consultorios** en Colombia (agenda, HC, órdenes, facturación, caja, RIPS) |

---

## 0. Cómo usar este documento

1. Lee **§2 (reglas obligatorias)** antes de generar cualquier SQL. Son restricciones que, de ignorarse, producen datos corruptos, fugas de información clínica o errores en triggers.
2. Usa **§4–§5** para ubicar el módulo y **§10** como diccionario de datos (columnas, tipos, FKs, índices, ejemplos).
3. Para escribir datos, sigue **§6** (flujos y efectos de los triggers) y **§9** (rutinas).
4. Para consultar, parte del **§11 (recetario validado)**.
5. Antes de afirmar algo sobre el contenido real, revisa **§12–§13**: el volcado es parcial y contiene anomalías conocidas (§12.1 lista los defectos vigentes: ya quedan pocos y todos en rutinas auxiliares).

**Convenciones de este documento:** ✅ verificado en DDL/datos/pruebas · 🔎 inferido, confirmar con el equipo o la aplicación · ⚠️ riesgo o trampa · `código` = identificador SQL literal (respeta mayúsculas/minúsculas y errores de ortografía: son los nombres reales).

---

## 1. Qué es esta base de datos

`hipocrates` soporta una aplicación **multi-compañía (SaaS)** para prestadores de servicios de salud (en los datos: optometría/consulta externa). Cubre:

- **Administración SaaS:** cuentas → compañías → sedes → usuarios/roles.
- **Pacientes y terceros:** pacientes, acompañantes, EPS/aseguradoras/proveedores, contratos y tarifarios.
- **Agenda y citas:** modelo de agenda por médico (JSON), festivos, citas.
- **Historia clínica (HC) dinámica:** las plantillas definen los campos en **JSON**; al crear un registro de HC un trigger **materializa** esos campos en filas (`hcpds`). Incluye antecedentes, signos vitales, diagnósticos **CIE-10**, órdenes médicas e incapacidades.
- **Facturación y caja:** atenciones, facturas (numeración DIAN), recibos, transacciones.
- **RIPS:** archivos de reporte (AF, AD, US, AN y detalle) por tercero/contrato.

Los datos clínicos son **datos personales sensibles** (Ley 1581 de 2012 y normas de historia clínica como la Res. 1995 de 1999 y la Ley 2015 de 2020 — referencias orientativas, verificar vigencia). Trátalos con el máximo cuidado (regla R8).

---

## 2. Reglas operativas obligatorias para la IA

**R1 — Aislamiento multi-compañía.** 39 tablas tienen `saas_cia_id` (la compañía/tenant). **Toda** consulta o escritura sobre ellas debe filtrar por `saas_cia_id = :cia`. Las tablas hijas sin esa columna (p. ej. `hcpds`, `facturads`, `tercntdets`) se aíslan **a través de su padre** (haz `JOIN` al padre y filtra allí). Donde exista `saas_ciasede_id`, filtra también por sede si el usuario está acotado a una. Los catálogos **globales** (sin tenant): `paises`, `deptos`, `ciudades`, `mdxs`, `tgedets`/`tges`, `unidades`, `idms`, `impuestos`, `vsvitales`, `tertipos`, `tercats`, `saas_mnds`, `saas_planes`, `seg_roles`, `rencrs`. `variables` **sí** tiene `saas_cia_id` y es única por (`saas_cia_id`,`codvariable`); desde la revisión 3 los triggers de pacientes también la leen filtrando por compañía ✅.

**R2 — Solo lectura por defecto.** Ejecuta `SELECT` salvo instrucción explícita. Para `INSERT/UPDATE/DELETE`: muestra la sentencia, explica los efectos (triggers, cascadas), pide confirmación y usa una **transacción**. **Nunca** `DROP`, `TRUNCATE`, `ALTER` ni borrados masivos sin orden expresa y copia de seguridad.

**R3 — No borrar físicamente; usa banderas.** El sistema usa borrado lógico: `activo` (0/1), `anulada`, `estado`, `cancelada/cumplida`. Hay **27 FKs con `ON DELETE CASCADE`** (Apéndice A): borrar una fila padre elimina sus hijas (p. ej. borrar una `factura` borra sus `facturads`; borrar un `ome` borra sus `omeds`). Las demás FKs son `NO ACTION` (rechazan el borrado si hay hijas).

**R4 — Efectos secundarios de los triggers (verificados ✅).**
- `INSERT INTO pacientes` ⇒ crea automáticamente **1 `historias`**, **1 `antecedentes`**, **15 `antcampos`** y **18 `antvalorlistas`** (con el seed actual) y consume 1 número del consecutivo `@HC` ✅ (re-verificado en la revisión 3). **No** insertes `historias`/`antecedentes` a mano para un paciente nuevo. Ahora `pacientes` tiene `UNIQUE (saas_cia_id, tipodoc, docidpaciente)`: un documento repetido en la misma compañía se rechaza con `ERROR 1062` ✅.
- `INSERT INTO hcps` ⇒ el trigger *BEFORE* **sobrescribe `consecutivo`** y el *AFTER* crea **72 `hcpds`** y **2 `hcpdls`** (para la plantilla OPTOMETRIA). **No** insertes `hcpds`/`hcpdls` manualmente en una HC nueva y **no envíes `consecutivo`**.
- Requisitos del trigger de pacientes: filas en `variables` con `codvariable='MEDICOSISTEMA'` (id de médico) y `'PLTANTECEDENTES'` (id de plantilla), `saas_ciasedes.codsede` de la sede, y la plantilla de antecedentes con `campos` JSON válido. Si faltan, el `INSERT` del paciente puede fallar o crear registros vacíos.
- ✅ **Multi-compañía corregido (rev. 3):** `trg_pacientes_after_insert` y `sp_creaHistoriaAtecedentes` ya filtran `variables` por `saas_cia_id` (`NEW.saas_cia_id` / `cia_id`). Probado con una segunda compañía que define sus propias `MEDICOSISTEMA`/`PLTANTECEDENTES`: el alta en la compañía 1 y el procedimiento funcionan (en la revisión 2 fallaban con `ERROR 1172`). **Cada compañía debe tener sus dos variables** definidas antes de dar de alta pacientes.

**R5 — Consecutivos.** Nunca uses `MAX(x)+1`. El mecanismo es la tabla `consecutivos` + `fn_genconsecutivo(cia, sede, prefijo)` (`RETURNS BIGINT`, `MODIFIES SQL DATA`; atómica con `INSERT … ON DUPLICATE KEY UPDATE … LAST_INSERT_ID(consecutivo+1)`; `SIGNAL SQLSTATE '45000'` si algún parámetro es `NULL` o el prefijo está en blanco ✅).
> **Política de uso (indicada por el equipo):** `fn_genconsecutivo` **se usa solo cuando el usuario/desarrollador lo solicite expresamente** durante el desarrollo. **No la llames por iniciativa propia**, ni en pruebas, ni para «ver cuál sigue»: cada llamada **incrementa el contador de forma persistente** (y no se revierte salvo `ROLLBACK`). Para consultar el estado usa un `SELECT` sobre `consecutivos` (Q18). Ten presente que los triggers `trg_hcp_before_insert` y `trg_pacientes_after_insert` **ya la invocan** internamente al insertar `hcps`/`pacientes` (prefijo `@HC`).
> **Estado:** en la revisión 2 la primera llamada de un prefijo nuevo devolvía el `consecutivo_id` autoincremental en vez de 1; **corregido** en la revisión 3 porque `consecutivos` ya no tiene PK autoincremental ✅ (primera llamada → 1, segunda → 2). El formato de HC/antecedentes es `CONCAT(saas_cia_id, codsede, LPAD(n, 8, '0'))` ✅ (ej. `10100000011` = cia 1, sede `01`, nº 11). Prefijos presentes: `@HC` y `@OM` (🔎 órdenes médicas).

**R6 — Zonas horarias.** `created_at`/`updated_at` los pone el servidor en **UTC**; los `datetime` que llena la aplicación (`fecha`, `fechacita`, `fechaultimavis`, `fechaapertura`…) están en **hora local de Colombia (UTC−5)** ✅ observado: los pares difieren exactamente 5 h (ej. `fechaultimavis 2020-12-15 19:06:57` vs `created_at 2020-12-16 00:06:57`). No mezcles ambas sin convertir.

**R7 — Dinero e impuestos.** Valores en `decimal(14,2)` (moneda local, COP 🔎; `saas_mnds` no tiene filas). `valorunitario` en tarifas **incluye IVA**; `base + IVA = total` (50 000 = 42 017 + 7 983 ✅). Los porcentajes se guardan como factor (`0.19`) en `tarifadets.porcentajeiva`/`impuestos.factorporcentaje`, y como porcentaje (`19.00`) en `impuestos.porcentaje`. Redondea siempre a 2 decimales.

**R8 — Datos sensibles y columnas prohibidas.** Nunca uses `SELECT *` sobre tablas clínicas. **No leas ni muestres:** `seg_usuarios.password`, `saas_cuentas.password` (ambas ahora `varchar(400)`, ambas deben guardar un hash), `username`, y los BLOB `medicos.firmae`, `pacdocs.imagenfichero`, `terdocs.imagenfichero`, `gddocds.imagenfichero`, `saas_cias.logoimagenfichero`. Aplica minimización: solo las columnas necesarias, agregados cuando basten, enmascara documento/teléfono/correo en respuestas, y no copies datos de pacientes a otros sistemas o a prompts sin autorización.

**R9 — Nombres literales.** Usa los identificadores exactamente como están, **incluidos los errores de ortografía y las inconsistencias** (§3.3): `facturaDian`, `factura` (en `citas`: `factura`), `encabezado3`, `seg_usuaroalta_id`, `tarifa_id` (en `tercnts`), `tercnt_id`, `seg_usuario_id`, `factura_id`, `tged_id`… No los «corrijas».

**R10 — Texto y collation.** Charset `utf8mb3`: no insertes caracteres de 4 bytes (emojis, algunos símbolos); con `STRICT_TRANS_TABLES` el `INSERT` fallará. La collation `*_general_ci` hace comparaciones **insensibles a mayúsculas y a acentos** (`'á' = 'a'`). Desde esta versión `seg_usuarios.username/password` también son `utf8mb3` (antes `latin1`); **aún quedan 13 columnas `latin1`** (6 en `seg_usuarios`, 2 en `terceros`, 5 en `tertipos`; ver su tipo en §10): evita acentos o símbolos fuera de latin1 en ellas y cuidado al compararlas con columnas `utf8mb3`. En los datos predominan las **MAYÚSCULAS** (pacientes, servicios, dx) ✅; `fn_UC_Words()` capitaliza si se requiere.

**R11 — Columnas JSON.** Hay 8 columnas `longtext/mediumtext` con JSON: `plantillas.campos`, `plantillas.paginas`, `plantillas.propiedadesadi`, `pacientes.responsables`, `medicos.especialidades`, `terceros.contactos`, `festivos.diasfestivos`, `medages.dias`. **Seis** tienen `CHECK (json_valid(...))` (todas salvo `plantillas.propiedadesadi` 🔎 y `medages.dias`, que no lo tienen: valida tú el JSON antes de escribirlas). Manipúlalas con `JSON_TABLE`, `JSON_EXTRACT`, `JSON_SET`; valida con `JSON_VALID` antes de escribir. Sus claves son minúsculas y sus números suelen ir como **strings** (`"secuencia":"100.0"`).

**R12 — Rendimiento.** `hcpds` crece ~72 filas por consulta: filtra siempre por `hcp_id` (índice `idx_hcpds_hcpid`). La vista `vwm_historia` llama a `fn_valoresHcpdl()` por fila para campos multi-selección: **no la consultes sin filtro** de `paciente_id`/`hcp_id`. `mdxs` (12 417 filas ✅) y `ciudades` (1 122) se buscan por `coddx`/`codciudad` (únicos) o `nomdx`/… con `LIKE 'texto%'`. Usa siempre `LIMIT` al explorar.

**R13 — Catálogos.** En la revisión 3 el volcado trae los catálogos **completos**: `tgedets` (218), `ciudades` (1 122), `deptos` (33), `paises` (240), `mesps` (75), `ocups` (107), `mdxs` (12 417), `unidades` (21), y ya **no hay referencias huérfanas** ✅. Aun así son datos de un momento dado: ante la duda, consulta la BD en uso.

**R14 — Códigos normativos.** `ambito`, `finalidad`, `causaexterna`, `tipodx`, `personal_at`, `tipodeusuario`, `tipoafiliado`, `tipozona`, `grupoetnico`, `estadocivil`, `tipocontrato`, `tiposolicitud`, etc. siguen la normativa **RIPS** colombiana y están en el catálogo `tgedets` (§8.1; 218 filas). **Guarda siempre el `codigo`**, no la descripción, y valida contra el catálogo (no hay FK). En la revisión 3 los datos de ejemplo ya respetan los catálogos ✅ (§12.4).

**R15 — Estilo SQL esperado.** Backticks en identificadores, parámetros enlazados (nunca concatenar entradas del usuario), `JOIN` explícitos, alias claros, `LIMIT`, columnas explícitas, fechas `'YYYY-MM-DD HH:MM:SS'`, rangos semiabiertos (`>= a AND < b`), y `COALESCE` en JSON/NULL. Edad: `TIMESTAMPDIFF(YEAR, fechanacimiento, CURDATE())`.

**R16 — Ante la duda, pregunta.** Si falta contexto (compañía, sede, usuario, entorno prueba/producción) o una consulta puede afectar datos clínicos o contables, detente y confirma.

**R17 — Funciones especiales.** Las funciones `sp_creaCamposHC` y `sp_creaHistoriaAtecedentes` son funciones especiales usadas únicamente si los Triggers de creación de campos y antecedentes fallan.

**R18 - Lectura de la vista vwm_historia.** Las consultas SELECT sobre la vista vwm_historia siempre deben incluir un filtro WHERE debido a que es muy costosa sin filtro.  Ejemplo `SELECT * FROM vwm_historia WHERE hca_id=1`

---

## 3. Entorno técnico y convenciones

### 3.1 Entorno
- Servidor de origen **MariaDB 11.3.2**; probado también en 10.11 ✅. Usa `JSON_TABLE` (requiere MariaDB ≥ 10.6).
- `SQL_MODE` de creación de triggers: `STRICT_TRANS_TABLES, ERROR_FOR_DIVISION_BY_ZERO, NO_AUTO_CREATE_USER, NO_ENGINE_SUBSTITUTION`.
- El volcado desactiva `FOREIGN_KEY_CHECKS` al cargar (permite orden arbitrario e integridad parcial).
- Hay **un solo tipo de `CHECK`** (los 6 de `json_valid`), ningún evento programado y ninguna secuencia. El documento del paciente ya es único por compañía (`idx_ciapacientes_unique`).

### 3.2 Convenciones de nombres
| Elemento | Convención ✅ | Ejemplo |
|---|---|---|
| Tablas | plural abreviado en minúsculas | `pacientes`, `hcps`, `hcpds` |
| PK | `<singular>_id` autoincremental `int(11)` | `paciente_id`, `hcp_id`, `hcpd_id` |
| FK | mismo nombre que la PK referenciada | `hcps.paciente_id → pacientes.paciente_id` |
| Tenant / sede | `saas_cia_id`, `saas_ciasede_id` | — |
| Usuario que registra | `seg_usuario_id` | — |
| Auditoría | `created_at`, `updated_at` (`timestamp NULL DEFAULT current_timestamp()`) en 62 tablas; `updated_at` **se actualiza sola** (`ON UPDATE current_timestamp()`) ✅. Excepciones: `historias` usa `fechaapertura`/`fechamodificacion` (esta última también con `ON UPDATE`) | — |
| Banderas | `tinyint`/`smallint` 0/1 (`activo`, `anulada`, `impreso`…) | `activo = 1` |
| Índices | `idx_<tabla>_<campo>`; FKs `<tabla>_<ref>_FK` / `fk_<tabla>_ibfk_*` | `idx_pac_ciaid` |
| Rutinas / vista | `fn_*`, `sp_*`, `trg_*`, `vwm_*` | `fn_genconsecutivo` |
| Prefijos de módulo | `saas_` SaaS · `seg_` seguridad · `ter*` terceros · `pac*` paciente · `med*` médico · `hcp*` HC · `ant*` antecedentes · `om*` órdenes · `caja*`/`transaccion*` caja · `ren*` RIPS · `gd*` gestión documental · `tge*` tabla general | — |
| Clave natural de negocio | columna `cod…`/`id…`/`no…` | `codservicio`, `idmedico`, `noatencion` |

### 3.3 Excepciones e inconsistencias de nombres (úsalas tal cual)
| Esperado | Real | Dónde |
|---|---|---|
| `seg_usuario_id` | `seg_usuario_edita`, `seg_usuarioalta`, `seg_usuariotarea`, `seg_usuaroalta_id` (typo) | `tarifadets`, `paceves`/`tereves`, `gddocs` |
| PK `<x>_id` | `cit_id` (en `time_dimension`); `consecutivos` **sin PK** | `time_dimension` · `consecutivos` |
| Typos en datos/constraints | «Hábitos Nosivos», «Transferecnias», «Excentos», `chk_respondables_json`, `chk_diasfesctivos_json`, `chk_contactors_json` | datos y nombres de CHECK |
| Renombrados en la rev. 3 ✅ | `RoleID`→`seg_role_id`; `tar_id`→`tarifa_id` (`tarifadets`); `ciu_id`→`ciudad_id` (`terceros`); `tipo_doc`→`tipodoc` (`renrusrs`); `fecharessultados`→`fecharesultados`; `diasresol_id`→`dianresol_id`; `numfactura`/`nunfacturaDian`→`factura`/`facturaDian` | `seg_roles`, `seg_usuarios`, `tarifadets`, `terceros`, `renrusrs`, `omeds`, `dianresols`, `facturas` |

---

## 4. Mapa del dominio

| Módulo | Descripción | Tablas |
|---|---|---|
| **D1 · Multi-tenant (SaaS) y seguridad** | Cuentas, compañías (IPS/consultorios), sedes, usuarios y roles. Raíz del aislamiento de datos. | `saas_cuentas`, `saas_cias`, `saas_ciasedes`, `saas_cueusus`, `saas_mnds`, `saas_planes`, `saas_plndets`, `seg_roles`, `seg_usuarios`, `seg_usuarios_roles`, `seg_menus`, `seg_menu_permission` |
| **D2 · Configuración y catálogos generales del sistema** | Parámetros, consecutivos, tablas generales (códigos), impuestos, formas de pago, unidades, festivos, eventos y tablas auxiliares de agenda. | `variables`, `consecutivos`, `tges`, `tgedets`, `unidades`, `idms`, `impuestos`, `fpas`, `festivos`, `pt_eventos`, `time_dimension`, `xxagendas` |
| **D3 · Geografía y demografía** | Países, departamentos, ciudades (códigos DANE) y ocupaciones. | `paises`, `deptos`, `ciudades`, `ocups` |
| **D4 · Terceros, contratación y tarifas** | Entidades (EPS, aseguradoras, proveedores, clientes), sus tipos/categorías, contratos, copagos y tarifarios. | `terceros`, `tertipos`, `tercats`, `tercerotipos`, `tercerocats`, `tercnts`, `tercntdets`, `tercops`, `terdocs`, `tereves`, `tarifas`, `tarifadets` |
| **D5 · Pacientes** | Maestro de pacientes, acompañantes, documentos adjuntos, eventos y signos vitales. | `pacientes`, `acomps`, `pacdocs`, `paceves`, `pacsvs`, `vsvitales` |
| **D6 · Profesionales y agenda médica** | Médicos/profesionales, especialidades, servicios y diagnósticos asignados, modelo de agenda. | `medicos`, `mesps`, `medsers`, `medmdxs`, `medages` |
| **D7 · Catálogo clínico: servicios y diagnósticos** | Catálogo de servicios/procedimientos (CUPS u homólogo), tipos de orden, diagnósticos CIE-10 y agrupaciones. | `servicios`, `sernotas`, `omtipos`, `tomprovs`, `mdxs`, `gdxs`, `gdxdets` |
| **D8 · Citas** | Agendamiento de citas y su clasificación. | `citas`, `mtcs` |
| **D9 · Historia clínica (HC)** | Plantillas dinámicas (JSON), historias, registros de HC, campos materializados, antecedentes, órdenes médicas, incapacidades y gestión documental. | `plantillas`, `plantillasers`, `historias`, `hcps`, `hcpds`, `hcpdls`, `antecedentes`, `antcampos`, `antvalorlistas`, `omes`, `omeds`, `incs`, `gddocs`, `gddocds` |
| **D10 · Atención y facturación** | Atenciones/prestaciones a facturar, facturas, anulaciones, conceptos y resoluciones DIAN. | `atds`, `atdsdets`, `cfas`, `facturas`, `facturads`, `facanuls`, `dianresols` |
| **D11 · Caja y recaudo** | Cajas, cajeros, aperturas/cierres, recibos de caja y transacciones. | `cajas`, `cajeros`, `cajaaps`, `cajaccs`, `cajarcs`, `cajarcds`, `transacciones`, `transacciondets` |
| **D12 · RIPS (envíos de información a terceros pagadores)** | Generación de archivos RIPS por tercero/contrato: cabecera de envío, facturas incluidas y archivos AF, AD, US, AN y detalle de servicios. | `rencrs`, `rens`, `rends`, `renrs`, `renrads`, `renrafs`, `renrans`, `renrusrs` |

### 4.1 Diagrama entidad-relación — núcleo clínico y comercial
Solo relaciones con FK declarada ✅ (las demás están en §10).

```mermaid
erDiagram
  saas_cuentas ||--o{ saas_cias : "tiene"
  saas_cias ||--o{ saas_ciasedes : "tiene"
  saas_cias ||--o{ pacientes : "tenant"
  saas_cias ||--o{ medicos : "tenant"
  saas_cias ||--o{ terceros : "tenant"
  pacientes }o--o| terceros : "entidad responsable"
  pacientes ||--o{ historias : "carpeta HC"
  historias ||--o{ antecedentes : "tiene"
  antecedentes ||--o{ antcampos : "campos"
  antcampos ||--o{ antvalorlistas : "opciones"
  historias ||--o{ hcps : "registros de HC"
  plantillas ||--o{ hcps : "define campos"
  hcps ||--o{ hcpds : "campos materializados"
  hcpds ||--o{ hcpdls : "opciones de lista"
  hcps }o--|| medicos : "atiende"
  hcps }o--o| citas : "origen"
  hcps }o--o| mdxs : "dx principal"
  hcps }o--o| pacsvs : "signos vitales"
  pacientes ||--o{ citas : "agenda"
  medicos ||--o{ citas : "agenda"
  medicos ||--o{ medages : "modelo de agenda"
  citas }o--o| servicios : "servicio"
  citas }o--o| mtcs : "tipo de cita"
  citas }o--o| tercnts : "contrato (tercid)"
  terceros ||--o{ tercnts : "contratos"
  tercnts ||--o{ tercntdets : "servicios pactados"
  tercntdets }o--|| servicios : "servicio"
  tarifas ||--o{ tarifadets : "valores"
  tarifadets }o--|| servicios : "servicio"
  pacientes ||--o{ pacsvs : "signos vitales"
  vsvitales ||--o{ pacsvs : "variable"
  dianresols ||--o{ consecutivos : "registros de consecutivos"
```

### 4.2 Diagrama — órdenes, facturación, caja y RIPS
```mermaid
erDiagram
  pacientes ||--o{ omes : "ordenes"
  omtipos ||--o{ omes : "tipo"
  omes ||--o{ omeds : "detalle"
  omeds }o--|| servicios : "servicio"
  pacientes ||--o{ atds : "atenciones"
  atds ||--o{ atdsdets : "items (servicio_id sin FK)"
  atdsdets }o--o| tercnts : "contrato (tercid)"
  terceros ||--o{ facturas : "cliente"
  tercnts ||--o{ facturas : "contrato (tercid)"
  facturas ||--o{ facturads : "detalle (CASCADE)"
  facturads }o--o| servicios : "servicio"
  facturas ||--o{ facanuls : "anulaciones"
  dianresols ||--o{ consecutivos : "dianresol_id (sin FK)"
  cajas ||--o{ cajaaps : "aperturas"
  cajas ||--o{ cajarcs : "recibos"
  cajarcs ||--o{ cajarcds : "detalle"
  cajarcds }o--|| transacciones : "saldan"
  terceros ||--o{ transacciones : "tercero"
  transacciones ||--o{ transacciondets : "detalle"
  tercnts ||--o{ rens : "envio RIPS"
  rens ||--o{ rends : "facturas"
  rends }o--|| facturas : "factura"
  rens ||--o{ renrs : "detalle (CASCADE)"
  rens ||--o{ renrafs : "AF"
  rens ||--o{ renrads : "AD"
  rens ||--o{ renrusrs : "US"
  rens ||--o{ renrans : "AN"
```

---

## 5. Inventario de tablas

| # | Tabla | Módulo | Filas volcado | ~Filas origen | Descripción |
|--:|---|---|--:|--:|---|
| 1 | [`saas_cuentas`](#saas_cuentas) | D1 | 1 |  | Cuentas de empresas usuarias del sistema |
| 2 | [`saas_cias`](#saas_cias) | D1 | 1 |  | Información de las Compañías usuarias |
| 3 | [`saas_ciasedes`](#saas_ciasedes) | D1 | 1 |  | Información de Sedes por Compañía |
| 4 | [`saas_cueusus`](#saas_cueusus) | D1 | — |  | Usuarios x compañía |
| 5 | [`saas_mnds`](#saas_mnds) | D1 | — |  | Monedas |
| 6 | [`saas_planes`](#saas_planes) | D1 | — |  | Planes encabezado |
| 7 | [`saas_plndets`](#saas_plndets) | D1 | — |  | Detalle de planes |
| 8 | [`seg_roles`](#seg_roles) | D1 | 1 |  | Roles de Usuarios del sistema |
| 9 | [`seg_usuarios`](#seg_usuarios) | D1 | 1 |  | Usuarios del sistema |
| 10 | [`variables`](#variables) | D2 | 11 |  | Variables del Sistema |
| 11 | [`consecutivos`](#consecutivos) | D2 | 2 |  | Consecutivos del sistema |
| 12 | [`tges`](#tges) | D2 | 15 |  | Valores generales (Tabla general) |
| 13 | [`tgedets`](#tgedets) | D2 | 218 |  | Campos de tabla general |
| 14 | [`unidades`](#unidades) | D2 | 21 | ~22 | Unidades de medida |
| 15 | [`idms`](#idms) | D2 | 6 |  | Catálogo de idiomas |
| 16 | [`impuestos`](#impuestos) | D2 | 5 |  | Catálogo y configuración de Impuestos en el Sistema |
| 17 | [`fpas`](#fpas) | D2 | 5 |  | Formas de Pago |
| 18 | [`festivos`](#festivos) | D2 | 1 |  | Festivos |
| 19 | [`pt_eventos`](#pt_eventos) | D2 | — |  | Secuencia de Eventos en un contexto |
| 20 | [`time_dimension`](#time_dimension) | D2 | — |  | Tabla del sistema dimensiones de fecha y tiempo |
| 21 | [`xxagendas`](#xxagendas) | D2 | — |  | tabla auxiliar de agendas |
| 22 | [`paises`](#paises) | D3 | 240 |  | Catálogo de Países |
| 23 | [`deptos`](#deptos) | D3 | 33 |  | Departamentos |
| 24 | [`ciudades`](#ciudades) | D3 | 1122 |  | Ciudades |
| 25 | [`ocups`](#ocups) | D3 | 107 |  | Catálogo de Ocupaciones |
| 26 | [`terceros`](#terceros) | D4 | 18 |  | Terceros |
| 27 | [`tertipos`](#tertipos) | D4 | 11 |  | Tipos de Tercero |
| 28 | [`tercats`](#tercats) | D4 | 17 |  | Categorías del tercero |
| 29 | [`tercerotipos`](#tercerotipos) | D4 | 18 |  | Yo como tercero soy de este tipo de tercero |
| 30 | [`tercerocats`](#tercerocats) | D4 | 18 |  | Categorias de un tercero |
| 31 | [`tercnts`](#tercnts) | D4 | 1 |  | Contratos con terceros |
| 32 | [`tercntdets`](#tercntdets) | D4 | 2 |  | Detalles del contrato |
| 33 | [`tercops`](#tercops) | D4 | — |  | Copagos y moderadoras contratados |
| 34 | [`terdocs`](#terdocs) | D4 | — |  | Documentos adjuntos del Tecero |
| 35 | [`tereves`](#tereves) | D4 | — |  | Eventos generados por el tercero |
| 36 | [`tarifas`](#tarifas) | D4 | 2 |  | Tarifas |
| 37 | [`tarifadets`](#tarifadets) | D4 | 4 |  | Valores de servicio por tarifa |
| 38 | [`pacientes`](#pacientes) | D5 | 3 |  | Catálogo de Pacientes |
| 39 | [`acomps`](#acomps) | D5 | 1 |  | Acompañantes |
| 40 | [`pacdocs`](#pacdocs) | D5 | — |  | Documentos adjuntos del paciente |
| 41 | [`paceves`](#paceves) | D5 | — |  | Eventos del paciente |
| 42 | [`pacsvs`](#pacsvs) | D5 | — |  | Signos vitales del paciente |
| 43 | [`vsvitales`](#vsvitales) | D5 | 14 |  | Variables de sgno vital |
| 44 | [`medicos`](#medicos) | D6 | 3 |  | Catálogo de Médicos |
| 45 | [`mesps`](#mesps) | D6 | 75 |  | Especialidades médicas |
| 46 | [`medsers`](#medsers) | D6 | — |  | Servicios asignados al médico |
| 47 | [`medmdxs`](#medmdxs) | D6 | — |  | Diagnósticos asignados al médico |
| 48 | [`medages`](#medages) | D6 | 1 |  | Modelo de agenda médica |
| 49 | [`servicios`](#servicios) | D7 | 2 |  | Catálogo de Servicios |
| 50 | [`sernotas`](#sernotas) | D7 | — |  | Notas de servicios |
| 51 | [`omtipos`](#omtipos) | D7 | 10 |  | Tipo de Orden Médica |
| 52 | [`tomprovs`](#tomprovs) | D7 | — |  | Proveedores configurados para un tipo de orden |
| 53 | [`mdxs`](#mdxs) | D7 | 12417 |  | Diagnósticos |
| 54 | [`gdxs`](#gdxs) | D7 | 1 |  | Grupos de Dx |
| 55 | [`gdxdets`](#gdxdets) | D7 | 4 |  | Diagnósticos agrupados |
| 56 | [`citas`](#citas) | D8 | 1 |  | Citas |
| 57 | [`mtcs`](#mtcs) | D8 | 5 |  | Tipos de cita |
| 58 | [`plantillas`](#plantillas) | D9 | 2 |  | Plantillas de historia clínica |
| 59 | [`plantillasers`](#plantillasers) | D9 | — |  | Servicios asociados a plantilla |
| 60 | [`historias`](#historias) | D9 | 1 |  | Historias Clínicas |
| 61 | [`hcps`](#hcps) | D9 | 1 |  | Registros de Historia Clínica |
| 62 | [`hcpds`](#hcpds) | D9 | 72 |  | Campos de Historia Clínica |
| 63 | [`hcpdls`](#hcpdls) | D9 | 2 |  | Valores de lista de Historia Clínica |
| 64 | [`antecedentes`](#antecedentes) | D9 | 1 |  | Encabezado, información general de antecedentes |
| 65 | [`antcampos`](#antcampos) | D9 | 15 |  | Campos de Antecedentes |
| 66 | [`antvalorlistas`](#antvalorlistas) | D9 | 18 |  | Campos de Antecedentes |
| 67 | [`omes`](#omes) | D9 | — |  | Ordenes médicas |
| 68 | [`omeds`](#omeds) | D9 | — |  | Detalle de orden médica |
| 69 | [`incs`](#incs) | D9 | — |  | Incapacidades |
| 70 | [`gddocs`](#gddocs) | D9 | — |  | Gestión documental |
| 71 | [`gddocds`](#gddocds) | D9 | — |  | Detalle Gestión Documental |
| 72 | [`atds`](#atds) | D10 | — |  | Atención de pacientes |
| 73 | [`atdsdets`](#atdsdets) | D10 | — |  | Detalles de atención de pacientes (Items para facturar) |
| 74 | [`cfas`](#cfas) | D10 | — |  | Conceptos de facturación |
| 75 | [`facturas`](#facturas) | D10 | — |  | Facturas |
| 76 | [`facturads`](#facturads) | D10 | — |  | Detalles de factura |
| 77 | [`facanuls`](#facanuls) | D10 | — |  | Facturas anuladas |
| 78 | [`dianresols`](#dianresols) | D10 | — |  | Consecutivos resoluciones Dian |
| 79 | [`cajas`](#cajas) | D11 | — |  | Cajas |
| 80 | [`cajeros`](#cajeros) | D11 | — |  | Cajeros |
| 81 | [`cajaaps`](#cajaaps) | D11 | — |  | Aperturas de caja |
| 82 | [`cajaccs`](#cajaccs) | D11 | — |  | Conceptos de Caja |
| 83 | [`cajarcs`](#cajarcs) | D11 | — |  | Recibo de caja |
| 84 | [`cajarcds`](#cajarcds) | D11 | — |  | Detalles de Recibo de Caja |
| 85 | [`transacciones`](#transacciones) | D11 | — |  | Transacciones para recibos de caja |
| 86 | [`transacciondets`](#transacciondets) | D11 | — |  | Detalles de Transacciones |
| 87 | [`rencrs`](#rencrs) | D12 | — |  | Conceptos para RIPS |
| 88 | [`rens`](#rens) | D12 | — |  | Envío de Rips por Tercero |
| 89 | [`rends`](#rends) | D12 | — |  | Detalle de envíos |
| 90 | [`renrs`](#renrs) | D12 | — |  | Información archivos Rips detalles |
| 91 | [`renrads`](#renrads) | D12 | — |  | Archivo AD Resumen de archivos Rips |
| 92 | [`renrafs`](#renrafs) | D12 | — |  | Archvo AF Facturas Rips |
| 93 | [`renrans`](#renrans) | D12 | — |  | Archivo AN Recién Nacidos |
| 94 | [`renrusrs`](#renrusrs) | D12 | — |  | Archivo Rips US Usuarios Pacientes atendidos |
| 95 | [`seg_menus`](#seg_menus) | D1 | - |  | Catálogo jerárquico de menús del sistema médico |
| 96 | [`seg_menu_permission`](#seg_menu_permission) | D1 | - |  | Asignación (Muchos a Muchos) de menús por Role |
| 97 | [`seg_usuarios_roles`](#seg_usuarios_roles) | D1 | - |  | Asignación (Muchos a Muchos) de Roles por Usuario |

*«~Filas origen» solo se muestra cuando el volcado trae menos filas que la estimación del servidor de origen (catálogos truncados). Las estimaciones `~` provienen de las estadísticas del motor y pueden ser inexactas.*

---

## 6. Flujos de negocio y efectos de escritura

> Los pasos con ✅ fueron **ejecutados** en MariaDB (dentro de una transacción con `ROLLBACK`). El resto (facturación, caja, RIPS) se describe por el esquema y **no tiene datos** en el volcado 🔎.

### 6.1 Alta de paciente ✅
1. `INSERT INTO pacientes (saas_cia_id, papellido, pnombre, tipodoc, docidpaciente, fechanacimiento, sexo, saas_ciasede_id, seg_usuario_id, …)`.
2. Trigger `trg_pacientes_after_insert`:
   - lee `variables` → `MEDICOSISTEMA` (médico por defecto) y `PLTANTECEDENTES` (plantilla de antecedentes);
   - inserta `historias` (apertura/modificación por el médico del sistema);
   - genera consecutivo `@HC` (`fn_genconsecutivo`) → `antecedentes.consecutivo`;
   - copia los 15 campos de la plantilla de antecedentes a `antcampos` y sus opciones de lista a `antvalorlistas` (18).
3. Resultado de la prueba (repetida en la revisión 2): +1 `historias`, +1 `antecedentes`, +15 `antcampos`, +18 `antvalorlistas`, y `consecutivos.@HC` pasó de 13 a 14. Un segundo alta con el mismo (compañía, tipo, documento) falla con `ERROR 1062`.

### 6.2 Agenda y cita 🔎
1. Definir la agenda del médico en `medages` (JSON `dias`: día, horario, intervalo en minutos, horas excluidas, vigencia) y los festivos en `festivos` (JSON).
2. Crear `citas` (`medico_id`, `paciente_id`, `fechacita`, `mtc_id`, `servicio_id`, `tercero_id` + `tercid` contrato, valores y copagos). La cita nace con `cumplida=0`, `facturado=0`, `estado=0`.
3. Al atender, se enlaza desde `hcps.cit_id`; `citas.cumplida`/`horaatencion`/`fechafin` registran el cumplimiento (lo actualiza la aplicación 🔎).

### 6.3 Consulta / registro de HC ✅
1. `INSERT INTO hcps (historia_id, saas_cia_id, saas_ciasede_id, plantilla_id, medico_id, paciente_id, fecha, tipodx, mdx_id, causaexterna, finalidad, activo, cit_id, seg_usuario_id …)` — **sin** `consecutivo`.
2. `trg_hcp_before_insert` asigna `consecutivo` (`<cia><codsede><nº 8 dígitos>`).
3. `trg_hcps_after_insert` crea una fila de `hcpds` por cada elemento de `plantillas.campos` y las filas de `hcpdls` para los campos con `valoresselect` (probado: 72 `hcpds`, 2 `hcpdls`).
4. La aplicación **actualiza** `hcpds` con lo diligenciado (valor según `tipocampo`) y puede registrar signos vitales en `pacsvs` (`hcps.pacsv_id`).
5. Lectura aplanada: `vwm_historia` (solo `hcps.activo = 1`).

### 6.4 Órdenes médicas 🔎
`omes` (cabecera: paciente, médico, `omtipo_id`, consecutivo único, totales) → `omeds` (servicios, cantidades, valores, `resultado`). `tomprovs` define el proveedor (tercero) por tipo de orden.

### 6.5 Atención → factura 🔎
`atds` (atención, `noatencion` única) → `atdsdets` (ítems con servicio, autorización y datos RIPS) → `facturas` + `facturads` (numeración `numFactura`; `nunFacturaDian` para la DIAN; resoluciones en `dianresols`, referenciadas por `consecutivos.dianresol_id`) → anulación en `facanuls` y `facturas.anulada`. `citas.facturado`/`factura_id` marcan la cita facturada.

### 6.6 Caja y recaudo 🔎
`cajaaps` (apertura/cierre por caja y usuario) → `cajarcs` (recibo) → `cajarcds` (aplica el recibo a una `transacciones`) → `transacciones`/`transacciondets` (cuentas por cobrar de terceros; `traoriginal` encadena transacciones).

### 6.7 RIPS 🔎
`rens` (envío por contrato `tercnt_id` y rango de fechas) → `rends` (facturas incluidas) → archivos: `renrafs` (AF), `renrads` (AD), `renrusrs` (US), `renrans` (AN) y `renrs` (detalle de servicios/procedimientos/medicamentos).

---

## 7. Motor de plantillas dinámicas de HC

**Idea:** el diseño del formulario clínico **no está en columnas**, sino en `plantillas.campos` (JSON). Cada registro de HC copia esa definición a filas (`hcpds`) para poder guardar el valor de cada campo.

### 7.1 Estructura de `plantillas.campos` ✅
Arreglo JSON; cada elemento tiene estas claves (todas como string, salvo `valoresselect`):

| Clave | Significado |
|---|---|
| `secuencia` | Orden del campo (ej. `"100.0"`, `"4100.1"`); se castea a `decimal(10,4)` |
| `campo` | Código técnico del campo (ej. `MOTCONS`, `RXOD`) |
| `desccampo` | Etiqueta visible |
| `tipocampo` | Tipo de control (ver §7.2) |
| `sexo` | `A` ambos / `M` / `F` ✅ (coincide con el catálogo `genero` de `tgedets`) |
| `valorminimo`, `valormaximo`, `formato` | Validaciones/máscara |
| `mayusculas`, `capitalize` | Normalización de texto (0/1) |
| `requerido`, `sololectura`, `visible` | Banderas (0/1) |
| `valordefecto` | Valor inicial |
| `arrastra` | Si el valor se «arrastra» de la HC anterior 🔎 |
| `imprimir`, `imprimesindato`, `contador` | Control de impresión/contador |
| `antecedente`, `plantillaant`, `canpoantecedente`, `tipocampoant` | Vínculo con campos de antecedentes 🔎 |
| `paginanumero`, `ancho`, `alto`, `filagrilla`, `columnagrilla` | Maquetación |
| `valoresselect` | Para listas: arreglo `[{"valormostrar":"Si","valorlista":"SI"}, …]`; cadena vacía en los demás |

> Solo `secuencia`, `tipocampo`, `campo`, `desccampo` y `valoresselect` se materializan en BD (ver trigger). El resto permanece en la plantilla y la aplicación lo lee de ahí.

Plantillas en el volcado: `OPTOMETRIA` (id 2, **72 campos**) y `ATECEDENTES` (id 3, **15 campos**; la ortografía es la del dato).

### 7.2 Catálogo `tipocampo` ✅ (`tgedets`, `tge_id=1`, `campo='tipocampo'`)
| `tipocampo` | Control (HTML) | Uso en las plantillas del volcado |
|:-:|---|---|
| 1 | `checkbox` | multi-selección (valores en `hcpdls.checkm`) |
| 2 | `date` | fecha |
| 3 | `datetime-local` | fecha-hora |
| 4 | `time` | hora |
| 5 | `table` | tabla/grilla |
| 6 | `select` | lista desplegable (**5** campos en OPTOMETRIA, **9** en ATECEDENTES) |
| 7 | `number` | número |
| 8 | `range` | rango |
| 9 | `section` | sección |
| 10 | `text` | texto corto (**44** campos en OPTOMETRIA) |
| 11 | `textarea` | texto largo (**7** + **3**) |
| 12 | `email` | correo |
| 13 | `url` | URL |
| 14 | `search` | búsqueda |
| 15 | `radio` | radio (opciones en `hcpdls`) |
| 16 | `color` | color |
| 17 | `file` | archivo |
| 18 | `title level 1` | título nivel 1 (**14** + **3**) |
| 19 | `title level 2` | título nivel 2 (**2**) |

El catálogo ahora incluye también **17** (`file`), **18** (`title level 1`: encabezado de sección, p. ej. «AGUDEZA VISUAL») y **19** (`title level 2`: sub-encabezado) ✅ — en la versión anterior 18 y 19 no estaban catalogados. Distribución en `OPTOMETRIA`: 10 (texto)=44, 18=14, 11 (textarea)=7, 6 (select)=5, 19=2. En `ATECEDENTES`: 6=9, 18=3, 11=3.

### 7.3 Dónde se guarda el valor ✅
`hcpds` tiene cinco columnas de valor: `alfanumerico`, `fecha`, `memo`, `numerico`, `lista` (+ `obs`). Desde esta versión la vista `vwm_historia` **coincide con el catálogo** `tipocampo` y es la referencia de dónde vive cada tipo:

| `tipocampo` | Control | Valor que expone la vista |
|:-:|---|---|
| `1`, `15` | checkbox, radio | `fn_valoresHcpdl(hcpd_id)` (opciones de `hcpdls` con `checkm=1`, separadas por coma) |
| `2`, `3`, `4` | date, datetime-local, time | `hcpds.fecha` |
| `5`, `10`, `12`, `13`, `16`, `17` | table, text, email, url, color, file | `hcpds.alfanumerico` (12 y 13 con `COALESCE(…,'')`) |
| `6` | select | `hcpds.lista` |
| `7` | number | `hcpds.numerico` |
| `11` | textarea | `COALESCE(hcpds.memo,'')` |
| `8`, `9`, `14` | range, section, search | cadena vacía |
| cualquier otro (incl. `18`, `19`: títulos) | — | `hcpds.alfanumerico` |

> Corrección frente a la versión anterior: antes el `textarea` (11) y el `select` (6) caían en `alfanumerico` y el `memo` se leía solo para el tipo 13; ya no. En el volcado **todos los campos están sin diligenciar** (ver §10 `hcpds`), por lo que la vista devuelve `NULL`/vacío en las 72 filas.

---

## 8. Catálogos y configuración

### 8.1 «Tabla general» (`tges` + `tgedets`) ✅
`tges.tge_id` identifica el grupo (normalmente la tabla a la que pertenece el catálogo); `tgedets.campo` es el nombre del catálogo; `codigo`/`descripcion` el valor. **En esta versión el catálogo está completo en el volcado: 15 grupos y 218 filas** (antes 30). Para leer uno: consulta Q23 (§11).

| `tge_id` | `tabla` | Descripción |
|:-:|---|---|
| 1 | `plantillas` | Plantillas de Historia Clínica |
| 2 | `General` | Valores Generales |
| 3 | `citas` | Tabla de citas médicas |
| 4 | `pacientes` | Registro de pacientes |
| 5 | `medicos` | Catálogo de médicos |
| 6 | `variables` | Variables del sistema |
| 7 | `mdxs` | Catálogo de diagnósticos |
| 8 | `atds` | Catálogo de prestaciones |
| 9 | `incs` | Tabla de incapacidades |
| 10 | `facturas` | Registro de facturas |
| 11 | `mesps` | Especialidades médicas |
| 12 | `servicios` | Catálogo de servicios |
| 13 | `tercnts` | Catálogo de contratos |
| 14 | `terceros` | Catálogo de terceros |
| 15 | `vsvitales` | Catálogo de signos vitales |


**Catálogos disponibles y columnas que los usan.** Formato: `codigo = descripción`. «Columnas» = columnas del esquema cuyo nombre coincide con el catálogo (✅ por nombre; 🔎 si es una suposición).

| Grupo (`tges.tabla`) | `campo` | Columnas que lo usan | n | Valores `codigo = descripción` |
|---|---|---|--:|---|
| 1 · `plantillas` | `claseplantilla` | `plantillas.clase` | 4 | HC = Historia Clínica; LX = Laboratorio; NE = Nota Enfermería; OD = Odontología |
| 1 · `plantillas` | `tipocampo` | `antcampos.tipocampo`, `hcpds.tipocampo` | 19 | 1 = checkbox; 2 = date; 3 = datetime-local; 4 = time; 5 = table; 6 = select; 7 = number; 8 = range; 9 = section; 10 = text; 11 = textarea; 12 = email; 13 = url; 14 = search; 15 = radio; 16 = color; 17 = file; 18 = title level 1; 19 = title level 2 |
| 2 · `General` | `activoalfa` | estados A/I 🔎 | 2 | A = Activo; I = Inactivo |
| 2 · `General` | `activonumero` | estados 1/0 🔎 | 2 | 1 = Activo; 0 = Inactivo |
| 2 · `General` | `ambito` | `atdsdets.ambito`, `omes.ambito`, `omtipos.ambito`, `plantillas.ambito`, `renrs.ambito` | 3 | 1 = Ambulatorio; 2 = Hospitalario; 3 = Urgencias |
| 2 · `General` | `causaexterna` | `hcps.causaexterna`, `atdsdets.causaexterna`, `omes.causaexterna`, `omtipos.causaexterna` | 15 | 1 = Accidente de trabajo; 2 = Accidente de tránsito; 3 = Accidente rábico; 4 = Accidente ofídico; 5 = Otro tipo de accidente; 6 = Evento catastrófico; 7 = Lesión por agresión; 8 = Lesión auto infligida; 9 = Sospecha de maltrato físico; 10 = Sospecha de abuso sexual; 11 = Sospecha de violencia sexual; 12 = Sospecha de maltrato emocional; 13 = Enfermedad general; 14 = Enfermedad profesional; 15 = Otra |
| 2 · `General` | `contexto` | `gddocs.contexto`, `pt_eventos.contexto` | 2 | AFI = Afiliado; AS = Asistencial |
| 2 · `General` | `finalidad` | `hcps.finalidad`, `atdsdets.finalidad`, `omes.finalidad`, `omtipos.finalidad`, `renrs.finalidad` | 5 | 1 = Diagnóstico; 2 = Terapéutico; 3 = Protección específica; 4 = Detección temprana de enfermedad general; 5 = Detección temprana de enfermedad laboral |
| 2 · `General` | `personal_at` | `atdsdets.personal_at`, `mesps.personalat`, `renrs.personalat` | 8 | 1 = MÉDICO ESPECIALISTA; 2 = MÉDICO GENERAL; 3 = ENFERMERA(O); 4 = AUXILIAR DE ENFERMERÍA; 5 = OTRO; 6 = FISIOTERAPEUTA; 7 = Odontología General; 8 = Odontología Especialista |
| 2 · `General` | `sexo` | `pacientes.sexo`, `renrans.sexo`, `renrusrs.sexo` | 3 | M = Masculino; F = Femenino; I = Indefinido |
| 2 · `General` | `sino` | banderas de plantillas 🔎 | 2 | SI = SI; NO = NO |
| 2 · `General` | `tipoafiliado` | `pacientes.tipoafiliado` | 3 | A = Adicional; B = Beneficiario; C = Cotizante |
| 2 · `General` | `tipodeusuario` | `renrusrs.tipousuario` 🔎 | 8 | 1 = Contributivo; 2 = Subsidiado; 3 = Vinculado; 4 = Particular; 5 = Otro; 6 = Víctima con afiliación al Régimen Contributivo; 7 = Víctima con afiliación al Régimen subsidiado; 8 = Víctima no asegurado (Vinculado) |
| 2 · `General` | `tipodocumento` | `pacientes.tipodoc`, `acomps.tipodoc`, `renrs.tipodoc`, `renrusrs.tipodoc` | 11 | AS = Adulto Sin Identificar; CC = Cédula Ciudadanía; CD = Carnet Displomático; CE = Cédula de Extranjería; MS = Menor Sin Identificar; NU = NUI; PE = Permiso especial permanencia; PT = Pasaporte; RC = Registro Civil; SV = Salvoconducto especial; TI = Tarjeta Identidad |
| 3 · `citas` | `claseorden` | sin columna homónima 🔎 | 2 | Morbilidad = Morbilidad; PYM = Promoción y Maternindad |
| 3 · `citas` | `tiposolicitud` | `citas.tiposolicitud` (código) | 3 | 1 = Presencial; 2 = Teléfonica; 3 = Web |
| 4 · `pacientes` | `estadocivil` | `pacientes.estadocivil` | 5 | C = CASADO(A); P = SEPARADO(A); S = SOLTERO(A); U = UNION LIBRE; V = VIUDO(A) |
| 4 · `pacientes` | `genero` | `mdxs.sexo`, `servicios.sexo`, clave `sexo` del JSON de plantillas 🔎 | 3 | M = Masculino; F = Femenino; A = Ambos |
| 4 · `pacientes` | `gradodiscapacidad` | `pacientes.gradodiscapacidad` | 3 | 1 = Bajo; 2 = Medio; 3 = Alto |
| 4 · `pacientes` | `grupoetnico` | `pacientes.grupoetnico` | 16 | 00 = Ninguno; 1 = Indigena; 2 = ROM (Gitano); 3 = Raizal (Archipielago San Andrés y Providencia); 4 = Palenquero de San Basilio; 400 = Rom; 5 = Negro(a) o mulato(a) o afrocolombiano(a) o afrodescendiente; 5M = mulato(a); 5N = Negro(a); 6 = Otras etnias; 7 = Ninguna de las anteriores; 999 = Otro; B = blanco(a); G = Gitanos(a); M = mestizo(a); Z = zambo(a) |
| 4 · `pacientes` | `gruposanguineo` | `pacientes.gruposanguineo` | 8 | A+ = Grupo A+; A- = Grupo A-; B+ = Grupo B+; B- = Grupo B-; AB+ = Grupo AB+; AB- = Grupo AB-; O+ = Grupo O+; O- = Grupo O- |
| 4 · `pacientes` | `nivelatencion` | sin columna homónima 🔎 | 4 | 1 = Atención nivel 1; 2 = Atención nivel 2; 3 = Atención nivel 3; 4 = Atención nivel 4 |
| 4 · `pacientes` | `parentesco` | `acomps.parentesco`, `pacientes.responsables[].respparentesco` | 18 | PAREJA TEMPORAL = PAREJA TEMPORAL; CONYUGES = CONYUGES; DOCENTE = DOCENTE; HIJOS = HIJOS; NIETOS = NIETOS; SIN DEFINIR = SIN DEFINIR; ABUELOS = ABUELOS; BISABUELOS = BISABUELOS; BISNIETOS = BISNIETOS; HERMANOS = HERMANOS; HIJASTROS = HIJASTROS; PADRASTROS = PADRASTROS; PRIMOS = PRIMOS; SOBRINOS = SOBRINOS; SUEGROS = SUEGROS; TIOS = TIOS; NUERA = NUERA; YERNO = YERNO |
| 4 · `pacientes` | `tipodiscapacidad` | `pacientes.tipodiscapacidad` | 17 | 01 = Discapacidad física; 02 = Discapacidad visual; 03 = Discapacidad auditiva; 04 = Discapacidad intelectual; 05 = Discapacidad sicosocial (mental); 06 = Sordoceguera; 07 = Discapacidad múltiple; 08 = Sin discapacidad; A = auditiva; C = cognitiva; E = USUARIO ESPECIAL; F = física; M = Mental; MU = Multiple; N = NO APLICA; NI = Ninguna; V = visual |
| 4 · `pacientes` | `tipozona` | `pacientes.tipozona`, `renrusrs.zona` 🔎 | 2 | R = Rural; U = Urbana |
| 5 · `medicos` | `tipomedico` | `medicos.tipo` | 3 | Medico = Médico; Administrativo = Administrativo; Enfermera = Enfermera |
| 6 · `variables` | `tipovariable` | `variables.tipovariable` | 2 | 1 = Alfanumérica; 2 = Numérica |
| 7 · `mdxs` | `tipodx` | `hcps.tipodx`, `renrs.tipodx` | 3 | 1 = Impresión diagnóstica (Presuntivo); 2 = Confirmado nuevo (Definitivo); 3 = Confirmado repetido |
| 8 · `atds` | `estado` | `atds.estado` | 3 | 0 = Anulada; 1 = Iniciada; 2 = Finalizada |
| 9 · `incs` | `contingencia` | `incs.contingencia` | 4 | AT = Accidente de trabajo; EC = Enfermedad Común; EP = Enfermedad Profesional; LM = Licencia de maternidad |
| 9 · `incs` | `estado` | `incs.estado` | 2 | A = Activa; X = Anulada |
| 10 · `facturas` | `tipofactura` | `facturas.tipofactura` | 2 | C = Factura Comercial; S = Factura de Salud |
| 11 · `mesps` | `claseespecialidad` | `mesps.clase` 🔎 | 2 | E = Especialidad médica; G = Especialidad Administrativa |
| 12 · `servicios` | `manualtarifario` | `servicios.manualt` 🔎 | 6 | CUPS = CUPS; ISS = ISS 2001 - 2004; Materiales = MATERIALES E INSUMOS; Medicamentos = MEDICAMENTOS POS; Particular = PARTICULAR; SOAT = SOAT |
| 12 · `servicios` | `tipomedicamento` | `servicios.tipomedicamento` | 5 | 01 = Medicamento con uso con registro sanitario; 02 = Medicamento con uso como vital no disponible definido por INVIMA; 03 = Preparacion magistral; 04 = Medicamento con uso no incluido en  el registro sanitario (Listado UNIRS); 05 = Medicamento con autorizacion sanitaria de uso emergencia ASUE |
| 13 · `tercnts` | `tipocontrato` | `tercnts.tipocontrato` | 5 | A = Administrativo; C = Capitado; E = Evento; P = PGP; X = No cobertura |
| 14 · `terceros` | `tiposistema` | `tertipos.tiposistema` | 9 | Contributivo = Contributivo; DesplazadoC = Desplazado Contributivo; DesplazadoN = Desplazado No Asegurado; DesplazadoS = Desplazado Subsidiado; Otro = Otro; Particular = Particular; Prepagado = Prepagado; Subsidiado = Subsidiado; Vinculado = Vinculado |
| 15 · `vsvitales` | `gruposv` | `vsvitales.grupo` | 4 | FISICO = Físicos; HEMODINAMICOS = Hemodinámicos; PULMONAR = Pulmonares; ANTROP = Antropomórficos |

*38 catálogos · 218 filas.*

> Los catálogos **no tienen FK** hacia las tablas operativas: la integridad por código depende de la aplicación (ver discrepancias de datos en §12.4). `tipodocumento` además usa `valor1` = orden numérico y `dato1` = aplicabilidad por edad (MAYOR/MENOR/AMBOS).

### 8.2 Variables del sistema (`variables`) ✅
| `variable_id` | `codvariable` | `nomvariable` | `dato` | `texto` |
|:-:|---|---|---|---|
| 1 | `@docmedicodef` | Documento de médico predeterminado | `12***` |  |
| 2 | `@sedeingreso` | Sede donde el usuario realiza el ingreso | `1` |  |
| 3 | `@causaextdef` | Código Causa Externa predeterminado | `13` |  |
| 4 | `@finalidaddef` | Código Finalidad predeterminado | `1` |  |
| 5 | `@CAMPOSLISTA` | Tipo de campo cuyos Valores de lista se guardan en hcpdls | `'6'` |  |
| 6 | `@MINMODIFICACIONHC` | Cantidad de minutos predeterminados para edición de Historias | `480` |  |
| 7 | `@CODCAMPOLISTA` | Código del tipo de campo Select | `6` |  |
| 8 | `@ambitoCE` | Ambito para Consulta Externa | `1` |  |
| 9 | `@nitpropietario` | NIT de la empresa poseedora de la licencia del software | `123456789` |  |
| 11 | `PLTANTECEDENTES` | Plantilla para antecedentes médicos de pacientes | `3` | ATECEDENTES |
| 12 | `MEDICOSISTEMA` | Médico predefinido para el sistema (Para registros generales que lo requieran) | `2` |  |

*Variables clave:* `MEDICOSISTEMA` (id de `medicos` para registros automáticos; **dato = 2** ✅) y `PLTANTECEDENTES` (id de `plantillas` de antecedentes; **dato = 3** ✅) son **obligatorias para cada compañía** antes de dar de alta pacientes (los triggers las leen filtrando `saas_cia_id`). `@CAMPOSLISTA` guarda `'6'` **con comillas** ✅ (dato mal formado; el valor correcto de tipo select es `6`, que ya está en `@CODCAMPOLISTA`). `@MINMODIFICACIONHC` = 480 min de ventana para editar una HC. `@causaextdef` = 13 (Enfermedad general) y `@finalidaddef` = 1 (Diagnóstico) son los valores RIPS por defecto ✅ (catálogo `tgedets`). `tipovariable`: 1 Alfanumérica, 2 Numérica (todas las filas usan 1).

### 8.3 Otros catálogos presentes en el volcado
**`fpas`** — formas de pago

| `fpa_id` | `formapago` | `descripcion` |
|---|---|---|
| 1 | 01 | Efectivo |
| 2 | 02 | Transferecnias |
| 3 | 03 | Tarjeta Débito |
| 4 | 04 | Tarjeta Crédito |
| 5 | 05 | Otros |

**`mtcs`** — tipos de cita

| `mtc_id` | `tipocita` | `desctipocita` |
|---|---|---|
| 1 | 01 | Cita |
| 2 | 02 | Procedimiento |
| 3 | 03 | Cita Prioritaria |
| 4 | 04 | Remisión |
| 5 | 05 | Teleconsulta |

**`impuestos`** — impuestos

| `impuesto_id` | `codigo` | `descripcion` | `esporcentaje` | `porcentaje` | `factorporcentaje` | `esretencion` |
|---|---|---|---|---|---|---|
| 1 | iva19 | Impuesto IVA 19% | 1 | 19.00 | 0.19 | 0 |
| 2 | iva5 | Impuesto IVA 5% | 1 | 5.00 | 0.05 | 0 |
| 3 | iva10 | Impuesto IVA 10% | 1 | 10.00 | 0.10 | 0 |
| 4 | Excentos | Productos Excelntos 0% | 1 | 0.00 | 0.00 | 0 |
| 5 | Excluidos | Productos Excluidos | 0 | 0.00 | 0.00 | 0 |

**`omtipos`** — tipos de orden médica

| `omtipo_id` | `codtipoorden` | `nomtipoorden` | `esprocedimiento` | `eslaboratorio` | `reqresultados` | `finalidad` | `ambito` | `causaexterna` |
|---|---|---|---|---|---|---|---|---|
| 1 | 10 | Medicamentos | 0 | 0 | 0 | 3 | 1 | 13 |
| 2 | 11 | Laboratorios | 0 | 1 | 1 | 1 | 1 | 13 |
| 3 | 12 | Procedimientos Quimioterapia | 1 | 0 | 0 | 2 | 2 | 14 |
| 4 | 13 | Imagenología | 0 | 0 | 1 | 1 | 2 | 13 |
| 5 | 14 | Cirugías, procedimientos diagnósticos, monitoreo | 1 | 0 | 0 | 3 | 2 | 13 |
| 6 | 15 | Consultas | 0 | 0 | 0 | 4 | 1 | 13 |
| 7 | 16 | Órdenes Generales | 0 | 0 | 0 | 3 | 1 | 13 |
| 8 | 17 | Radioterapia / Braquiterapia | 1 | 0 | 0 | 2 | 3 | 14 |
| 9 | 18 | Medicamentos Investigación | 0 | 0 | 0 | 1 | 2 | 14 |
| 10 | 19 | Medicina Nuclear | 0 | 0 | 0 | 3 | 2 | 14 |

**`tertipos`** — tipos de tercero

| `tertipo_id` | `tipotercero` | `descripcion` | `tiposistema` |
|---|---|---|---|
| 1 | ARL | Administradora de Riesgos Laborales | Contributivo |
| 2 | ASEG | Companías Aseguradoras | Otro |
| 3 | EPS | Empresa Promotora de Salud Contributiva | Contributivo |
| 4 | EPSS | Empresa Promotora de Salud Subsidiada | Subsidiado |
| 5 | ESE | Empresas Sociales del Estado | Contributivo |
| 6 | ESPREV | Entidades Especiales de Previsión | Contributivo |
| 7 | FOSYGA | Fondo de Solidaridad y Gtias. Acc.Trans  | Contributivo |
| 8 | IPS | Institución Prestadora de Servicios | Otro |
| 9 | PARTJ | Particulares Personas Jurídicas | Contributivo |
| 10 | PARTN | Particulares Personas Naturales | Contributivo |
| 11 | VINC | Vinculados | Vinculado |

**`tercats`** — categorías de tercero

| `tercat_id` | `codcategoria` | `descripcion` |
|---|---|---|
| 1 | CLI | CLIENTE |
| 2 | CON | CONTRATANTE |
| 3 | EMP | EMPLEADOR |
| 4 | EPS | EPS |
| 5 | FAB | FABRICANTES |
| 6 | FUN | FUNCIONARIOS CLINICA |
| 7 | IPS | IPS |
| 8 | PREP | MEDICINA PREPAGADA |
| 9 | MED | MEDICOS |
| 10 | MUN | MUNICIPIO |
| 11 | OTR | OTRO |
| 12 | PTO | PRESUPUESTO |
| 13 | PRO | PROVEEDOR |
| 14 | REX | REGIMEN DE EXCEPCION |
| 15 | SOC | SOCIO |
| 16 | VINC | VINCULADOS |
| 17 | PART | PARTICULARES |

**`vsvitales`** — variables de signos vitales

| `vsvital_id` | `idvariable` | `descvariable` | `unidadmedida` | `grupo` |
|---|---|---|---|---|
| 1 | AU | Altura Uterina | cm | FISICO |
| 2 | FC | Frecuencia Cardiaca | lpm | HEMODINAMICOS |
| 3 | FR | Frecuencia Respiratoria | rpm | PULMONAR |
| 4 | IMC | Indice de Masa Corporal | kg/m2 | ANTROP |
| 5 | O2SAT | Saturación de Oxigeno | % | PULMONAR |
| 6 | PABDOMINAL | Presión Abdominal | mmHg | ANTROP |
| 7 | PC | Perímetro Cefálico | cm | FISICO |
| 8 | PESO | Peso | kg/gr | FISICO |
| 9 | PULSO | Pulso | lpm | HEMODINAMICOS |
| 10 | SMC | Superficie de Masa Corporal | m2 | FISICO |
| 11 | TEM | Temperatura | gc | FISICO |
| 12 | TAD | Tensión Arterial Diastólica | mmHg | HEMODINAMICOS |
| 13 | TAS | Tensión Arterial Sistólica | mmHg | HEMODINAMICOS |
| 14 | TALLA | Talla | mts/cm | FISICO |

**`unidades`** — unidades de medida

| `unidad_id` | `unidad` | `descripcion` |
|---|---|---|
| 1 | mg | Miligramos |
| 2 | mg/ml | Miligramos/Mililitro |
| 3 | g | Gramos |
| 4 | iu | Unidad Internacional |
| 5 | million iu | Millón de Unidad Internacional |
| 6 | mcg | Microgramos |
| 7 | % | Porcentaje |
| 8 | ml | Mililitros |
| 9 | mmol | Mililitros/mol |
| 10 | µ | Micras |
| 11 | NA | No Aplica |
| 12 | µg | Microgramos |
| 13 | galon | Galón |
| 14 | kiu/ml | Kilounidades Int. por Mililitro |
| 15 | kui | Kilounidades internacionales |
| 18 | litros | Litros |
| 19 | m | Metros |
| 20 | m2 | Metros cuadrados |
| 21 | m3 | Metros cúbicos |
| 22 | un | Unidad |

*… 1 filas más.*

**`idms`** — idiomas

| `idm_id` | `codigo` | `descripcion` |
|---|---|---|
| 1 | AL | Alemán |
| 2 | ES | Español |
| 3 | FR | Francés |
| 4 | EN | Inglés |
| 5 | IT | Italiano |
| 6 | CMN | Chino Mandarín |

---

## 9. Objetos programables

> Todos fueron ejecutados en MariaDB 10.11. «Estado» resume el resultado real.

### 9.1 Vista `vwm_historia` ✅
Aplana `hcps` ⨝ `hcpds` (solo `hcps.activo = 1`). Columnas: `hcp_id, consecutivo, paciente_id, fecha, plantilla_id, tipodx, mdx_id, mdxid1, mdxid2, mdxid3, causaexterna, finalidad, activo, campo, desccampo, valor, hcpd_id, tipocampo, secuencia`. `valor` es `char(8000)` calculado según `tipocampo` con el mapeo **corregido** de §7.3. ⚠️ Costosa sin filtro (llama a `fn_valoresHcpdl` por fila en los tipos 1 y 15); `SQL SECURITY DEFINER`.

### 9.2 Funciones
| Función | Firma → retorno | Qué hace | Estado |
|---|---|---|---|
| `fn_genconsecutivo` | `(p_saas_ciaid INT, p_saas_ciasid INT, p_prefijo VARCHAR(20)) → BIGINT` | Incrementa (o crea) el contador de `consecutivos` de forma atómica (`INSERT … ON DUPLICATE KEY UPDATE`, apoyada en el `UNIQUE` de la tabla) y lo devuelve. `SIGNAL 45000` si algún parámetro es `NULL` o el prefijo está en blanco (`TRIM`). `MODIFIES SQL DATA`. **Uso solo a solicitud del desarrollador** (R5); la invocan los triggers de `hcps` y `pacientes`. | ✅ Rev. 3: primera llamada de un prefijo nuevo → 1, segunda → 2, `@HC` existente → +1; parámetros nulos/blancos → error 45000 |
| `fn_UC_Words` | `(str VARCHAR(255)) → VARCHAR(255)` | Pone en mayúscula la 1.ª letra de cada palabra. | ✅ |
| `fn_valoresHcpdl` | `(hcpdid_p INT) → VARCHAR(500)` | `GROUP_CONCAT(valorlista)` de `hcpdls` con `checkm=1` (multi-selección). | ✅ |
| `fn_uuidFromBin` / `fn_uuidToBin` / `fn_uuid_ordered` | UUID `BINARY(16)` ⇄ `BINARY(36)` | Reordenan bytes de UUID (estilo UUID v1 ordenable). ⚠️ Sus `COMMENT` dicen «encripta/decodifica», pero **no cifran nada**. No se usan en el esquema actual 🔎. | — |

### 9.3 Procedimientos
| Procedimiento | Parámetros | Estado |
|---|---|---|
| `sp_creaCamposHC` | `(hcp_id_p INT, plantilla_id_p INT)` | ✅ **Ya no falla** (se quitó el `NEW.` indebido). ⚠️ **No es idempotente:** si el registro ya tiene campos, los **duplica** (probado: `hcpds` de `hcp_id=27` pasó de 72 a 144). Como `trg_hcps_after_insert` ya materializa los campos al insertar el `hcps`, **no lo llames** para una HC creada con `INSERT`; solo serviría para un registro sin `hcpds`. |
| `sp_creaHistoriaAtecedentes` | `(cia_id, sede_id, paciente_id, medico_id, usuario_id)` | ✅ Funciona y **ya filtra `variables` por `cia_id`** (rev. 3). ⚠️ Sigue **duplicando** `historias`/`antecedentes` si el paciente ya los tiene (probado en la revisión 3: pasó de 1 a 2). Úsalo solo para pacientes **sin** historia. `medico_id=0` ⇒ usa `MEDICOSISTEMA` de esa compañía. |
| `sp_fill_date_dimension` | `(startdate DATE, stopdate DATE)` | ⛔ **En desuso: no se usará y probablemente se eliminará de la BD** (indicación del equipo). Además sigue fallando (`ERROR 1136`, 12 valores en una tabla de 14 columnas). **No lo uses ni lo recomiendes**; si se elimina, también desaparece de las referencias de `time_dimension`. |

### 9.4 Triggers
| Trigger | Evento | Efecto | Estado |
|---|---|---|---|
| `trg_hcp_before_insert` | BEFORE INSERT `hcps` | `NEW.consecutivo = CONCAT(cia, codsede, LPAD(fn_genconsecutivo(cia, sede, '@HC'),8,'0'))`. | ✅ |
| `trg_hcps_after_insert` | AFTER INSERT `hcps` | Materializa `hcpds` y `hcpdls` desde `plantillas.campos` (§7). Une listas por `secuencia`, por lo que **secuencias repetidas** pueden asociar opciones al campo equivocado. | ✅ |
| `trg_pacientes_after_insert` | AFTER INSERT `pacientes` | Crea `historias`, `antecedentes` (+ consecutivo `@HC`), `antcampos`, `antvalorlistas`. ✅ Rev. 3: lee `MEDICOSISTEMA` y `PLTANTECEDENTES` **filtrando por `NEW.saas_cia_id`** (probado con dos compañías). Requiere esas dos variables para la compañía del paciente. | ✅ |

---

## 10. Diccionario de datos

**Cómo leerlo.** Por tabla: propósito, claves, índices y columnas. *Tipo* sin el ancho de visualización (`int(11)` → `int`). *NN* = `NOT NULL`. Las columnas de auditoría estándar (`created_at` y `updated_at`: `timestamp NULL DEFAULT current_timestamp()`; `updated_at` además con `ON UPDATE current_timestamp()`) se **omiten** y se indica con «Auditoría ✔». **Ejemplos** solo en tablas con filas en el volcado: se omiten las columnas `NULL`, las cadenas largas se truncan y **los datos personales están anonimizados** (nombres, documentos, correos, teléfonos y direcciones).

### D1 · Multi-tenant (SaaS) y seguridad
*Cuentas, compañías (IPS/consultorios), sedes, usuarios y roles. Raíz del aislamiento de datos.*

#### `saas_cuentas`
**Cuentas de empresas usuarias del sistema.** Cuenta contratante del SaaS: agrupa una o varias compañías (`saas_cias`). Incluye `username`/`password` (`password` ahora `varchar(400)`): **nunca leer ni exponer**. Fila de ejemplo es de prueba (razón social ficticia).
- PK: `saas_cuenta_id` · Filas en el volcado: **1** · AUTO_INCREMENT siguiente: 2 · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_saascuentas_ciuid`(ciudad_id); `idx_saascuentas_plnid`(saas_plan_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `saas_cuenta_id` | int | ✔ |  | **PK** AI |
| `idtributaria` | varchar(20) |  | NULL |  |
| `razonsocial` | varchar(250) |  | NULL |  |
| `direccion` | varchar(200) |  | NULL |  |
| `email` | varchar(50) |  | NULL |  |
| `ciudad_id` | int |  | NULL | FK→`ciudades.ciudad_id` |
| `saas_plan_id` | int |  | NULL | FK→`saas_planes.saas_plan_id` |
| `identificacion` | varchar(15) |  | NULL |  |
| `apellidos` | varchar(25) |  | NULL |  |
| `nombres` | varchar(25) |  | NULL |  |
| `movil` | varchar(20) |  | NULL |  |
| `username` | varchar(50) |  | NULL |  |
| `password` | varchar(400) |  | NULL | **No exponer** (`varchar(400)`). |
| `supervisor` | tinyint |  | 0 |  |
| `activa` | smallint |  | 1 |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 1 (columnas NULL omitidas)
saas_cuenta_id: 1
idtributaria: 2222
razonsocial: empres xyz
direccion: "[dirección enmascarada]"
email: a***@xyz.com
supervisor: 0
activa: 1
```

#### `saas_cias`
**Información de las Compañías usuarias.** **Compañía usuaria (tenant principal).** Casi todas las tablas operativas la referencian con `saas_cia_id`. `nit`+`dv` = identificación tributaria; `idsgsss` = código ante el SGSSS 🔎 (habilitación/REPS); `numeracionxsede` (=1 en el ejemplo) probablemente activa la numeración por sede 🔎. Única por (`saas_cuenta_id`,`idtributaria`). Contiene logo (`logoimagenfichero` longblob) y encabezados/pies de impresión.
- PK: `saas_cia_id` · Filas en el volcado: **1** · AUTO_INCREMENT siguiente: 2 · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_saascias_cueid`(saas_cuenta_id, idtributaria)
- **Índices:** `idx_saascias_ciuid`(ciudad_id); `idx_saascias_palnid`(saas_plan_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `saas_cia_id` | int | ✔ |  | **PK** AI |
| `saas_cuenta_id` | int | ✔ |  | FK→`saas_cuentas.saas_cuenta_id` |
| `nit` | varchar(20) |  | NULL |  |
| `dv` | varchar(2) |  | NULL |  |
| `razonsocial` | varchar(250) |  | NULL |  |
| `idtributaria` | varchar(20) |  | NULL |  |
| `direccion` | varchar(200) |  | NULL |  |
| `urlweb` | varchar(255) |  | NULL |  |
| `telefonos` | varchar(60) |  | NULL |  |
| `celular` | varchar(45) |  | NULL |  |
| `email` | varchar(50) |  | NULL |  |
| `ciudad_id` | int |  | NULL | FK→`ciudades.ciudad_id` |
| `idsgsss` | varchar(20) |  | NULL |  |
| `rmedico` | varchar(20) |  | NULL |  |
| `saas_plan_id` | int |  | NULL | FK→`saas_planes.saas_plan_id` |
| `logonomfichero` | varchar(500) |  | NULL |  |
| `logoimagenfichero` | longblob |  | NULL |  |
| `encabezado1` | varchar(50) |  | NULL |  |
| `encabezado2` | varchar(50) |  | NULL |  |
| `encabezado3` | varchar(50) |  | NULL |  |
| `pie1` | varchar(50) |  | NULL |  |
| `pie2` | varchar(50) |  | NULL |  |
| `pie3` | varchar(50) |  | NULL |  |
| `numeracionxsede` | tinyint | ✔ | 1 |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 1 (columnas NULL omitidas)
saas_cia_id: 1
saas_cuenta_id: 1
nit: 800600500
dv: 4
razonsocial: WWWWW
idtributaria: 15
direccion: CALLE 35 NO 25 48
urlweb: abc@xyz.com
telefonos: 11111
celular: 4545454
email: correo@empresa.com
ciudad_id: 429
idsgsss: 45454545
rmedico: 4545
numeracionxsede: 1
```

#### `saas_ciasedes`
**Información de Sedes por Compañía.** Sede de una compañía. `codsede` (ej. `'01'`) ✅ se usa para armar consecutivos (`CONCAT(cia, codsede, LPAD(n,8,'0'))`). Única por (`saas_cia_id`,`codsede`).
- PK: `saas_ciasede_id` · Filas en el volcado: **1** · AUTO_INCREMENT siguiente: 2 · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_saasciasedes_ciasede`(saas_cia_id, codsede)
- **Índices:** `idx_saasciasedes_ciuid`(ciudad_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `saas_ciasede_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int | ✔ |  | FK→`saas_cias.saas_cia_id` ⚠️CASCADE |
| `codsede` | varchar(10) |  | NULL |  |
| `nomsede` | varchar(250) |  | NULL |  |
| `direccion` | varchar(200) |  | NULL |  |
| `email` | varchar(50) |  | NULL |  |
| `ciudad_id` | int |  | NULL | FK→`ciudades.ciudad_id` |
| `activo` | smallint |  | NULL |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 1 (columnas NULL omitidas)
saas_ciasede_id: 1
saas_cia_id: 1
codsede: 01
nomsede: Almacen ppal
direccion: calle 45 no 25 48
email: abc@yahoo.com
ciudad_id: 423
activo: 1
```

#### `saas_cueusus`
**Usuarios x compañía.** Asignación usuario ↔ cuenta ↔ compañía ↔ sede. `user_id` **no tiene FK declarada** 🔎 (equivale a `seg_usuarios.seg_usuario_id`).
- PK: `saas_cueusu_id` · Filas en el volcado: **0** · Sin auditoría estándar
- **UNIQUE:** `idx_saas_cueu_saas_cueid`(saas_cuenta_id, saas_cia_id, saas_ciasede_id, user_id)
- **Índices:** `idx_saas_cueu_saas_ciaid`(saas_cia_id); `idx_saas_cueu_saas_ciasid`(saas_ciasede_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `saas_cueusu_id` | int | ✔ |  | **PK** AI |
| `saas_cuenta_id` | int |  | NULL | FK→`saas_cuentas.saas_cuenta_id` ⚠️CASCADE |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `saas_ciasede_id` | int |  | NULL | FK→`saas_ciasedes.saas_ciasede_id` |
| `seg_usuario_id` | int |  | NULL |  |

#### `saas_mnds`
**Monedas.** Catálogo de monedas del plan SaaS (código ISO en `codmoneda`). Sin filas en el dump.
- PK: `saas_mnd_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_saas_mnd_codmoneda`(codmoneda)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `saas_mnd_id` | int | ✔ |  | **PK** AI |
| `codmoneda` | varchar(10) | ✔ |  |  |
| `codmonedanum` | int | ✔ |  |  |
| `nommoneda` | varchar(30) | ✔ |  |  |
| `simbolomoneda` | varchar(10) |  | NULL |  |

#### `saas_planes`
**Planes encabezado.** Planes comerciales del SaaS (encabezado). Sin filas en el dump.
- PK: `saas_plan_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_saas_cia_idplan`(idplan)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `saas_plan_id` | int | ✔ |  | **PK** AI |
| `idplan` | varchar(20) | ✔ |  |  |
| `nomplan` | varchar(250) | ✔ |  |  |
| `descripcion` | mediumtext |  | NULL |  |
| `activo` | smallint |  | 1 |  |

#### `saas_plndets`
**Detalle de planes.** Precio del plan por periodo (`periodomes`) y moneda. Único por (`periodomes`,`saas_mnd_id`) — ⚠️ no incluye `saas_plan_id`, así que solo puede haber un plan por periodo/moneda.
- PK: `saas_plndet_id` · Filas en el volcado: **0** · Sin auditoría estándar
- **UNIQUE:** `idx_saas_cia_periodomes`(periodomes, saas_mnd_id)
- **Índices:** `idx_saas_cia_saas_mndid`(saas_mnd_id); `idx_saas_plnd_ibfk_1`(saas_plan_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `saas_plndet_id` | int | ✔ |  | **PK** AI |
| `saas_plan_id` | int | ✔ |  | FK→`saas_planes.saas_plan_id` ⚠️CASCADE |
| `periodomes` | int | ✔ | 1 |  |
| `nomperiodo` | varchar(30) | ✔ |  |  |
| `saas_mnd_id` | int | ✔ |  | FK→`saas_mnds.saas_mnd_id` |
| `vlrservicio` | decimal(16,2) | ✔ | 0.00 |  |

#### `seg_roles`
**Roles de Usuarios del sistema.** Roles de usuario. PK `seg_role_id` (✅ rev. 3: antes `RoleID`); columnas `Label`, `Comment`. Una fila en el volcado (`Admin`).
- PK: `seg_role_id` · Filas en el volcado: **2** · AUTO_INCREMENT siguiente: 2 · Sin auditoría estándar

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `seg_role_id` | int | ✔ |  | **PK** AI |
| `Label` | varchar(300) |  | NULL |  |
| `Comment` | longtext |  | NULL |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 1 (columnas NULL omitidas)
seg_role_id: 1
Label: Admin
Comment: Superusuarios Administradores del Sistema
---
# fila 1 de 1 (columnas NULL omitidas)
seg_role_id: 2
Label: Medicos
Comment: Usuarios Médicos Asistenciales
```

#### `seg_usuarios`
**Usuarios del sistema.** Usuarios del sistema. `password` es `varchar(400)` y, junto con `username`, usa `utf8mb3`; parece guardar un hash 🔎: **nunca exponer**. `medico_id` enlaza al profesional cuando el usuario es médico; `lenguaje` ↔ `idms.codigo` 🔎. Única por `identificacion` (global, no por compañía). Aún conserva 6 columnas `latin1`.
- PK: `seg_usuario_id` · Filas en el volcado: **1** · AUTO_INCREMENT siguiente: 2 · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_segusuarios_identificacion`(identificacion)
- **Índices:** `idx_segusuarios_apellidosnombres`(apellidos, nombres); `idx_segusuarios_ciudadid`(ciudad_id); `seg_usuarios_medicos_FK`(medico_id); `seg_usuarios_saas_cias_FK`(saas_cia_id);

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `seg_usuario_id` | int | ✔ |  | **PK** AI |
| `identificacion` | varchar(15) (latin1) |  | NULL |  |
| `apellidos` | varchar(25) (latin1) |  | NULL |  |
| `nombres` | varchar(25) (latin1) |  | NULL |  |
| `movil` | varchar(20) (latin1) |  | NULL |  |
| `direccion` | varchar(200) (latin1) |  | NULL |  |
| `ciudad_id` | int |  | NULL | FK→`ciudades.ciudad_id` |
| `email` | varchar(50) (latin1) |  | NULL |  |
| `username` | varchar(50) (utf8mb3) |  | NULL |  |
| `password` | varchar(400) (utf8mb3) |  | NULL | **No exponer** (`varchar(400)`), debe guardar un hash  |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `medico_id` | int |  | NULL | FK→`medicos.medico_id` |
| `activo` | tinyint |  | 1 |  |
| `lenguaje` | varchar(20) |  | NULL |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 1 (columnas NULL omitidas)
seg_usuario_id: 1 
identificacion: 7871****
apellidos: Ber***** Ma*****
nombres: Fran***** Mi****
movil: 314506****
direccion: C 32 N 88 00 B CIUDAD
ciudad_id: 429 
email: ADMIN@*******.c**
username: admi****
password: *************
saas_cia_id: 1
activo: 1
lenguaje: ES
```

### D2 · Configuración y catálogos generales del sistema
*Parámetros, consecutivos, tablas generales (códigos), impuestos, formas de pago, unidades, festivos, eventos y tablas auxiliares de agenda.*

#### `variables`
**Variables del Sistema.** Parámetros del sistema (clave/valor). Convención ✅: `codvariable` suele empezar con `@` (ej. `@sedeingreso`), salvo `PLTANTECEDENTES` y `MEDICOSISTEMA`, que usan los triggers/procedimientos. **UNIQUE por (`saas_cia_id`,`codvariable`)** (desde rev. 2) y, desde rev. 3, `trg_pacientes_after_insert` y `sp_creaHistoriaAtecedentes` **ya filtran por `saas_cia_id`** ✅ (probado con dos compañías). `tipovariable` ↔ `tgedets` (1 Alfanumérica, 2 Numérica) ✅. Ver §8.2.
- PK: `variable_id` · Filas en el volcado: **11** · AUTO_INCREMENT siguiente: 13 · Sin auditoría estándar
- **UNIQUE:** `idx_varc_codvariable`(saas_cia_id, codvariable)
- **Índices:** `idx_varc_ciaid`(saas_cia_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `variable_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `codvariable` | varchar(20) | ✔ |  |  |
| `nomvariable` | varchar(100) |  | NULL |  |
| `tipovariable` | smallint |  | NULL | Catálogo `tipovariable`: 1 Alfanumérica, 2 Numérica ✅. |
| `dato` | varchar(100) |  | NULL | Valor (siempre texto; castear según `tipovariable`). |
| `texto` | longtext |  | NULL |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 11 (columnas NULL omitidas)
variable_id: 1
saas_cia_id: 1
codvariable: @docmedicodef
nomvariable: Documento de médico predeterminado
tipovariable: 1
dato: 12345
---
# fila 2 de 11
variable_id: 2
saas_cia_id: 1
codvariable: @sedeingreso
nomvariable: Sede donde el usuario realiza el ingreso
tipovariable: 1
dato: 1
```
*… 9 filas más en el volcado.*

#### `consecutivos`
**Consecutivos del sistema.** Contadores por (`saas_cia_id`, `saas_ciasede_id`, `prefijo`). **Rev. 3: la tabla ya no tiene PK ni `consecutivo_id`**; su identidad es el `UNIQUE uq_consecutivos_empresa_sede_prefijo` ✅, `consecutivo` es `NOT NULL` (sin DEFAULT) y se añadió `dianresol_id` (enlace a `dianresols` **sin FK**; la FK `dianresols → consecutivos` se eliminó). Prefijos en el volcado: `@HC` (historias, antecedentes y registros de HC) y `@OM` (🔎 órdenes médicas; ambos en 10). Se incrementa con `fn_genconsecutivo()`, que **solo debe invocarse cuando el desarrollador/usuario lo solicite** (ver R5); los triggers de `pacientes` y `hcps` la invocan internamente.
- PK: **ninguna** (identidad por UNIQUE) · Filas en el volcado: **2** · Sin auditoría estándar
- **UNIQUE:** `uq_consecutivos_empresa_sede_prefijo`(saas_cia_id, saas_ciasede_id, prefijo)
- **Índices:** `consecutivos_saas_ciasedes_FK`(saas_ciasede_id); `idx_consec_ciaid`(saas_cia_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `saas_cia_id` | int | ✔ |  | FK→`saas_cias.saas_cia_id` |
| `saas_ciasede_id` | int | ✔ |  | FK→`saas_ciasedes.saas_ciasede_id` |
| `prefijo` | varchar(20) | ✔ |  | Ej. '@HC'. |
| `dianresol_id` | int |  | NULL | Resolución DIAN asociada (sin FK) 🔎. |
| `consecutivo` | int | ✔ |  | Último número emitido (`NOT NULL`, sin DEFAULT). |

**Ejemplo de datos** (anonimizado):

| saas_cia_id | saas_ciasede_id | prefijo | dianresol_id | consecutivo |
|---|---|---|---|---|
| 1 | 1 | @HC | NULL | 10 |
| 1 | 1 | @OM | NULL | 10 |

#### `tges`
**Valores generales (Tabla general).** Cabecera de la «tabla general»: **15 grupos** ✅ (1 plantillas, 2 General, 3 citas, 4 pacientes, 5 medicos, 6 variables, 7 mdxs, 8 atds, 9 incs, 10 facturas, 11 mesps, 12 servicios, 13 tercnts, 14 terceros, 15 vsvitales). El nombre en `tabla` indica a qué tabla pertenece el catálogo (`General` = transversales). Ver §8.1.
- PK: `tge_id` · Filas en el volcado: **15** · AUTO_INCREMENT siguiente: 16 · Sin auditoría estándar
- **UNIQUE:** `idx_tabla`(tabla)
- **Índices:** `idx_tge_descripcion`(descripcion)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `tge_id` | int | ✔ |  | **PK** AI |
| `tabla` | varchar(20) | ✔ |  |  |
| `descripcion` | varchar(100) | ✔ |  |  |

**Ejemplo de datos** (anonimizado):

| tge_id | tabla | descripcion |
|---|---|---|
| 1 | plantillas | Plantillas de Historia Clínica |
| 2 | General | Valores Generales |
| 3 | citas | Tabla de citas médicas |
| 4 | pacientes | Registro de pacientes |
| 5 | medicos | Catálogo de médicos |
| 6 | variables | Variables del sistema |

*… 9 filas más en el volcado.*

#### `tgedets`
**Campos de tabla general.** Detalle de la «tabla general»: filas `(tge_id, campo, codigo, descripcion, valor1, valor2, dato1, dato2, num1, num2)`. **Es el catálogo de códigos más importante y ahora está completo en el volcado (218 filas, 38 catálogos)**: tipos de documento, ámbito, finalidad, causa externa, tipo de usuario/afiliado, tipo de campo de plantilla (1–19), tipo de dx, estado civil, grupo étnico, etc. PK atípica: `tgedid`. No tiene FK desde las tablas operativas. Ver §8.1.
- PK: `tgedid` · Filas en el volcado: **218** · AUTO_INCREMENT siguiente: 219 · Sin auditoría estándar
- **Índices:** `idx_tged_tgeid`(tge_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `tged_id` | int | ✔ |  | **PK** AI |
| `tge_id` | int |  | NULL | FK→`tges.tge_id` |
| `campo` | varchar(40) |  | NULL |  |
| `codigo` | varchar(20) | ✔ |  |  |
| `descripcion` | varchar(255) |  | NULL |  |
| `valor1` | decimal(14,2) |  | NULL | En 'tipodocumento' = orden/código numérico (ej. CC=1.00). |
| `valor2` | decimal(14,2) |  | NULL |  |
| `dato1` | varchar(255) |  | NULL | En 'tipodocumento' = aplicabilidad por edad: MAYOR / MENOR / AMBOS. |
| `dato2` | varchar(255) |  | NULL |  |
| `num1` | int |  | NULL |  |
| `num2` | int |  | NULL |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 218 (columnas NULL omitidas)
tgedid: 1
tge_id: 3
campo: tiposolicitud
codigo: 1
descripcion: Presencial
---
# fila 2 de 218
tgedid: 2
tge_id: 3
campo: tiposolicitud
codigo: 2
descripcion: Teléfonica
```
*… 216 filas más en el volcado.*

#### `unidades`
**Unidades de medida.** Unidades de medida (mg, mg/ml, g, UI, µ, litros, m, un…) usadas por `servicios.unidad_id` (medicamentos). Sin auditoría. Completo (21 filas).
- PK: `unidad_id` · Filas en el volcado: **21** (estimadas en origen: ~22) · AUTO_INCREMENT siguiente: 24 · Sin auditoría estándar

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `unidad_id` | int | ✔ |  | **PK** AI |
| `unidad` | varchar(12) | ✔ |  |  |
| `descripcion` | varchar(60) |  | NULL |  |

**Ejemplo de datos** (anonimizado):

| unidad_id | unidad | descripcion |
|---|---|---|
| 1 | mg | Miligramos |
| 2 | mg/ml | Miligramos/Mililitro |
| 3 | g | Gramos |
| 4 | iu | Unidad Internacional |
| 5 | million iu | Millón de Unidad Internacional |
| 6 | mcg | Microgramos |

*… 15 filas más en el volcado.*

#### `idms`
**Catálogo de idiomas.** Catálogo de idiomas (`codigo`, `descripcion`).
- PK: `idm_id` · Filas en el volcado: **6** · AUTO_INCREMENT siguiente: 7 · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_idm_codigo`(codigo)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `idm_id` | int | ✔ |  | **PK** AI |
| `codigo` | varchar(12) |  | NULL |  |
| `descripcion` | varchar(60) |  | NULL |  |

**Ejemplo de datos** (anonimizado):

| idm_id | codigo | descripcion |
|---|---|---|
| 1 | AL | Alemán |
| 2 | ES | Español |
| 3 | FR | Francés |
| 4 | EN | Inglés |
| 5 | IT | Italiano |
| 6 | CMN | Chino Mandarín |

#### `impuestos`
**Catálogo y configuración de Impuestos en el Sistema.** Catálogo de impuestos/retenciones. `esvalor`/`esporcentaje` indican si aplica valor fijo o porcentaje; `factorporcentaje` = porcentaje/100 (ej. 0.19). IDs ✅: 1=iva19, 2=iva5, 3=iva10, 4=Excentos, 5=Excluidos. `servicios.impuesto_id` apunta aquí.
- PK: `impuesto_id` · Filas en el volcado: **5** · AUTO_INCREMENT siguiente: 6 · Auditoría ✔ (`created_at`, `updated_at`)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `impuesto_id` | int | ✔ |  | **PK** AI |
| `codigo` | varchar(20) | ✔ |  |  |
| `descripcion` | varchar(60) |  | NULL |  |
| `esvalor` | smallint |  | 0 |  |
| `valor` | decimal(10,2) |  | 0.00 |  |
| `esporcentaje` | smallint |  | 0 |  |
| `porcentaje` | decimal(10,2) |  | 0.00 |  |
| `factorporcentaje` | decimal(10,2) |  | 0.00 |  |
| `activo` | tinyint |  | 1 |  |
| `esretencion` | tinyint |  | 0 |  |
| `seg_usuario_id` | int |  | NULL |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 5 (columnas NULL omitidas)
impuesto_id: 1
codigo: iva19
descripcion: Impuesto IVA 19%
esvalor: 0
valor: 0.00
esporcentaje: 1
porcentaje: 19.00
factorporcentaje: 0.19
activo: 1
esretencion: 0
seg_usuario_id: 1
---
# fila 2 de 5
impuesto_id: 2
codigo: iva5
descripcion: Impuesto IVA 5%
esvalor: 0
valor: 0.00
esporcentaje: 1
porcentaje: 5.00
factorporcentaje: 0.05
activo: 1
esretencion: 0
seg_usuario_id: 1
```
*… 3 filas más en el volcado.*

#### `fpas`
**Formas de Pago.** Formas de pago (`formapago` '01'…'05': Efectivo, Transferencias, Tarjeta débito, Tarjeta crédito, Otros).
- PK: `fpa_id` · Filas en el volcado: **5** · AUTO_INCREMENT siguiente: 6 · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `fpas_saas_cias_FK`(saas_cia_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `fpa_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `formapago` | varchar(4) |  | NULL |  |
| `descripcion` | varchar(30) |  | NULL |  |

**Ejemplo de datos** (anonimizado):

| fpa_id | saas_cia_id | formapago | descripcion |
|---|---|---|---|
| 1 | 1 | 01 | Efectivo |
| 2 | 1 | 02 | Transferecnias |
| 3 | 1 | 03 | Tarjeta Débito |
| 4 | 1 | 04 | Tarjeta Crédito |
| 5 | 1 | 05 | Otros |

#### `festivos`
**Festivos.** Festivos por compañía/país/año. `diasfestivos` = JSON ✅ (`CHECK json_valid`): `[{fecha, fechastring, dia, mes}]`. ⚠️ Solo contiene 3 festivos de 2026 en el dump (incompleto).
- PK: `festivo_id` · Filas en el volcado: **1** · AUTO_INCREMENT siguiente: 2 · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `festivos_paises_FK`(pais_id); `idx_festivos_ciaid`(saas_cia_id)
- **CHECK:** `CONSTRAINT `chk_diasfesctivos_json` CHECK (json_valid(`diasfestivos`))`

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `festivo_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `pais_id` | int |  | NULL | FK→`paises.pais_id` |
| `anio` | int |  | NULL |  |
| `diasfestivos` | longtext (utf8mb4) |  | NULL |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 1 (columnas NULL omitidas)
festivo_id: 1
saas_cia_id: 1
pais_id: 288
anio: 2026
diasfestivos: "[{\"fecha\":\"2026-10-12T00:00:00\",\"fechastring\": \"2026-10-12 00:00:00\",\"dia\":\"12\",\"mes\":\"10\"},{\"fecha\"… (+174 car.)"
```

#### `pt_eventos`
**Secuencia de Eventos en un contexto.** Catálogo de eventos (`nomevento`, `secuencia`, `contexto`) que alimenta `paceves` y `tereves`. Única por (`nomevento`,`contexto`).
- PK: `pt_evento_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_pteve_entidad`(contexto, nomevento); `idx_pteve_nomevento`(nomevento, contexto)
- **Índices:** `idx_pteve_ciaid`(saas_cia_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `pt_evento_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `nomevento` | varchar(50) |  | NULL |  |
| `secuencia` | int |  | NULL |  |
| `contexto` | varchar(20) |  | NULL |  |

#### `time_dimension`
**Tabla del sistema dimensiones de fecha y tiempo.** Dimensión de fechas (año, mes, trimestre, semana, festivo…). ⚠️ PK con nombre engañoso `cit_id`. El procedimiento que la llenaba (`sp_fill_date_dimension`) **falla y está en desuso (se eliminará)** ✅: la tabla queda sin mecanismo de carga; no la uses. Sin filas.
- PK: `cit_id` · Filas en el volcado: **0** · Sin auditoría estándar

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `cit_id` | int | ✔ |  | **PK** AI |
| `id` | int |  | NULL |  |
| `db_date` | date | ✔ |  |  |
| `fechacita` | datetime |  | NULL |  |
| `year` | int | ✔ |  |  |
| `month` | int | ✔ |  |  |
| `day` | int | ✔ |  |  |
| `quarter` | int | ✔ |  |  |
| `week` | int | ✔ |  |  |
| `day_name` | varchar(9) | ✔ |  |  |
| `month_name` | varchar(9) | ✔ |  |  |
| `holiday_flag` | char(1) |  | 'f' |  |
| `weekend_flag` | char(1) |  | 'f' |  |
| `event` | varchar(50) |  | NULL |  |

#### `xxagendas`
**tabla auxiliar de agendas.** Tabla auxiliar de agenda (`fecha`, `hora`, `fechacita`). Prefijo `xx` sugiere tabla temporal/de trabajo 🔎. Sin filas.
- PK: `xxagenda_id` · Filas en el volcado: **0** · AUTO_INCREMENT siguiente: 31 · Sin auditoría estándar

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `xxagenda_id` | int | ✔ |  | **PK** AI |
| `fecha` | date | ✔ |  |  |
| `hora` | time | ✔ |  |  |
| `fechacita` | datetime |  | NULL |  |

### D3 · Geografía y demografía
*Países, departamentos, ciudades (códigos DANE) y ocupaciones.*

#### `paises`
**Catálogo de Países.** Catálogo de países: `codpais` = ISO 3166-1 **numérico** (4=AFG, 170=COL), `codpaisalfa` = ISO alfa-3 ✅. **Colombia = `pais_id` 288** ✅ (coherente en `deptos.pais_id` y `festivos.pais_id` desde rev. 3). Volcado **completo** (240 filas).
- PK: `pais_id` · Filas en el volcado: **240** · AUTO_INCREMENT siguiente: 481 · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_pai_codpais`(codpais); `idx_pai_nompais`(nompais)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `pais_id` | int | ✔ |  | **PK** AI |
| `nompais` | varchar(50) |  | NULL |  |
| `codpais` | int |  | NULL |  |
| `codpaisalfa` | varchar(5) |  | NULL |  |

**Ejemplo de datos** (anonimizado):

| pais_id | nompais | codpais | codpaisalfa |
|---|---|---|---|
| 241 | "Afganistán " | 4 | AFG |
| 242 | "Albania " | 8 | ALB |
| 243 | "Antártida " | 10 | ATA |
| 244 | "Argel " | 12 | DZA |
| 245 | "Samoa Americana " | 16 | ASM |
| 246 | "Andorra " | 20 | AND |

*… 234 filas más en el volcado.*

#### `deptos`
**Departamentos.** Departamentos; `coddepartamento` = código DANE de 2 dígitos ✅ (ej. `'05'` Antioquia). Único. Completo en el volcado (33 filas), todos con `pais_id = 288` (Colombia).
- PK: `depto_id` · Filas en el volcado: **33** · AUTO_INCREMENT siguiente: 34 · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_deptos_coddepartamento`(coddepartamento)
- **Índices:** `idx_deptos_nomdepartamento`(nomdepartamento); `idx_deptos_paiid`(pais_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `depto_id` | int | ✔ |  | **PK** AI |
| `coddepartamento` | varchar(2) |  | NULL |  |
| `nomdepartamento` | varchar(50) |  | NULL |  |
| `pais_id` | int |  | NULL | FK→`paises.pais_id` |

**Ejemplo de datos** (anonimizado):

| depto_id | coddepartamento | nomdepartamento | pais_id |
|---|---|---|---|
| 1 | 91 | Amazonas | 288 |
| 2 | 05 | Antioquia | 288 |
| 3 | 81 | Arauca | 288 |
| 4 | 08 | Atlantico | 288 |
| 5 | 11 | Bogotá | 288 |
| 6 | 13 | Bolivar | 288 |

*… 27 filas más en el volcado.*

#### `ciudades`
**Ciudades.** Municipios; `codciudad` = código DANE/DIVIPOLA de 5 dígitos ✅ (depto+municipio, ej. `'05001'` Medellín). Único. Completo en el volcado (1 122 filas).
- PK: `ciudad_id` · Filas en el volcado: **1122** · AUTO_INCREMENT siguiente: 1123 · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_codciudad`(codciudad)
- **Índices:** `idx_ciudades_depid`(depto_id); `idx_ciudades_nomciudad`(nomciudad)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `ciudad_id` | int | ✔ |  | **PK** AI |
| `codciudad` | varchar(10) |  | NULL |  |
| `nomciudad` | varchar(50) |  | NULL |  |
| `depto_id` | int |  | NULL | FK→`deptos.depto_id` |

**Ejemplo de datos** (anonimizado):

| ciudad_id | codciudad | nomciudad | depto_id |
|---|---|---|---|
| 1 | 05001 | Medellín | 2 |
| 2 | 05002 | Abejorral | 2 |
| 3 | 05004 | Abriaquí | 2 |
| 4 | 05021 | Alejandría | 2 |
| 5 | 05030 | Amagá | 2 |
| 6 | 05031 | Amalfi | 2 |

*… 1116 filas más en el volcado.*

#### `ocups`
**Catálogo de Ocupaciones.** Catálogo de ocupaciones (`codocupacion`, `nomocupacion`) por compañía. Completo en el volcado (107 filas).
- PK: `ocup_id` · Filas en el volcado: **107** · AUTO_INCREMENT siguiente: 108 · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_ocups_ocupacion`(codocupacion)
- **Índices:** `idx_ocups_descripcion`(nomocupacion); `ocups_saas_cias_FK`(saas_cia_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `ocup_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `codocupacion` | varchar(5) | ✔ |  |  |
| `nomocupacion` | varchar(100) |  | NULL |  |

**Ejemplo de datos** (anonimizado):

| ocup_id | saas_cia_id | codocupacion | nomocupacion |
|---|---|---|---|
| 1 | 1 | 010 | FISICOS, QUIMICOS Y TECNICOS ASIMILADOS |
| 2 | 1 | 020 | ARQUITECTOS E INGENIEROS DE CUALQUIER AREA |
| 3 | 1 | 030 | TECNICOS EN INGENIERIA, MECANICA, MINERIA, ELECTRO |
| 4 | 1 | 041 | PILOTOS,  OFICIALES, MECANICOS DE AVIACION, CONTRO |
| 5 | 1 | 042 | PILOTOS Y OFICIALES DE CUBIERTA Y MAQUINISTAS (Na |
| 6 | 1 | 051 | BIOLOGOS Y TECNICOS EN CIENCIAS BIOLOGICAS |

*… 101 filas más en el volcado.*

### D4 · Terceros, contratación y tarifas
*Entidades (EPS, aseguradoras, proveedores, clientes), sus tipos/categorías, contratos, copagos y tarifarios.*

#### `terceros`
**Terceros.** **Terceros**: EPS, aseguradoras, ARL, proveedores, clientes, etc. Único por (`nit`,`saas_cia_id`). `idsgsss` = código de la entidad (ej. `EPS003`) 🔎. `contactos` = JSON de contactos (CHECK json_valid). ✅ Rev. 3: la FK de ciudad se llama ahora `ciudad_id` (antes `ciu_id`). Los tipos y categorías se asignan en tablas puente (`tercerotipos`, `tercerocats`).
- PK: `tercero_id` · Filas en el volcado: **18** · AUTO_INCREMENT siguiente: 28 · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_terceros_nit`(nit, saas_cia_id)
- **Índices:** `fk_terceros_cia`(saas_cia_id); `idx_ter_ciuid`(ciudad_id); `idx_ter_razonsocial`(razonsocial, saas_cia_id); `terceros_seg_usuarios_FK`(seg_usuario_id)
- **CHECK:** `CONSTRAINT `chk_contactors_json` CHECK (json_valid(`contactos`))`

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `tercero_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `nit` | varchar(20) |  | NULL |  |
| `razonsocial` | varchar(100) |  | NULL |  |
| `vip` | tinyint |  | 0 |  |
| `direccion` | varchar(100) |  | NULL |  |
| `celular` | varchar(10) |  | NULL |  |
| `telefonos` | varchar(50) |  | NULL |  |
| `ciudad_id` | int |  | NULL | FK→`ciudades.ciudad_id`; FK → `ciudades.ciudad_id`. |
| `idsgsss` | varchar(20) (latin1) |  | NULL | Código de la entidad ante el SGSSS 🔎 (ej. 'EPS003'). |
| `email` | varchar(100) (latin1) |  | NULL |  |
| `contactos` | longtext (utf8mb4) |  | NULL |  |
| `activo` | tinyint |  | 1 |  |
| `seg_usuario_id` | int |  | NULL | FK→`seg_usuarios.seg_usuario_id` |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 18 (columnas NULL omitidas)
tercero_id: 1
saas_cia_id: 1
nit: 800140949-6
razonsocial: CAFESALUD EPS
vip: 0
direccion: "Calle 73 #12-02 Piso 7º"
telefonos: 3171820-2188977-2182892-2565543-2557885-2570579
ciudad_id: 149
idsgsss: EPS003
activo: 1
seg_usuario_id: 1
---
# fila 2 de 18
tercero_id: 3
saas_cia_id: 1
nit: 830113831-0
razonsocial: COLMEDICA ENTIDAD PROMOTORA DE SALUD S.A.
vip: 0
direccion: "Avenida Eldorado #69C-03 P-3"
telefonos: 3240290
ciudad_id: 149
idsgsss: EPS001
activo: 1
seg_usuario_id: 1
```
*… 16 filas más en el volcado.*

#### `tertipos`
**Tipos de Tercero.** Tipos de tercero (ARL, ASEG, EPS, EPSS, ESE…). `tiposistema` = régimen/clase (Contributivo, Subsidiado, Otro) 🔎.
- PK: `tertipo_id` · Filas en el volcado: **11** · AUTO_INCREMENT siguiente: 12 · Auditoría ✔ (`created_at`, `updated_at`)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `tertipo_id` | int | ✔ |  | **PK** AI |
| `tipotercero` | varchar(12) (latin1) |  | NULL |  |
| `descripcion` | varchar(60) (latin1) |  | NULL |  |
| `cuenta` | varchar(20) (latin1) |  | NULL |  |
| `tipomov` | varchar(2) (latin1) |  | NULL |  |
| `tiposistema` | varchar(20) (latin1) |  | NULL | Catálogo `tiposistema` (Contributivo, Subsidiado, Vinculado, Particular, Prepagado, Desplazado*, Otro) ✅. |

**Ejemplo de datos** (anonimizado):

| tertipo_id | tipotercero | descripcion | cuenta | tipomov | tiposistema |
|---|---|---|---|---|---|
| 1 | ARL | Administradora de Riesgos Laborales | NULL | NULL | Contributivo |
| 2 | ASEG | Companías Aseguradoras | NULL | NULL | Otro |
| 3 | EPS | Empresa Promotora de Salud Contributiva | NULL | NULL | Contributivo |
| 4 | EPSS | Empresa Promotora de Salud Subsidiada | NULL | NULL | Subsidiado |
| 5 | ESE | Empresas Sociales del Estado | NULL | NULL | Contributivo |
| 6 | ESPREV | Entidades Especiales de Previsión | NULL | NULL | Contributivo |

*… 5 filas más en el volcado.*

#### `tercats`
**Categorías del tercero.** Categorías de tercero (CLI cliente, CON contratante, EMP empleador, EPS, FAB fabricantes…).
- PK: `tercat_id` · Filas en el volcado: **17** · AUTO_INCREMENT siguiente: 18 · Auditoría ✔ (`created_at`, `updated_at`)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `tercat_id` | int | ✔ |  | **PK** AI |
| `codcategoria` | varchar(12) |  | NULL |  |
| `descripcion` | varchar(100) |  | NULL |  |

**Ejemplo de datos** (anonimizado):

| tercat_id | codcategoria | descripcion |
|---|---|---|
| 1 | CLI | CLIENTE |
| 2 | CON | CONTRATANTE |
| 3 | EMP | EMPLEADOR |
| 4 | EPS | EPS |
| 5 | FAB | FABRICANTES |
| 6 | FUN | FUNCIONARIOS CLINICA |

*… 11 filas más en el volcado.*

#### `tercerotipos`
**Yo como tercero soy de este tipo de tercero.** Puente N:M terceros ↔ `tertipos`.
- PK: `tercerotipo_id` · Filas en el volcado: **18** · AUTO_INCREMENT siguiente: 54 · Sin auditoría estándar
- **Índices:** `idx_tercerotipo_terid`(tercero_id); `idx_tercerotipo_tertipoid`(tertipo_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `tercerotipo_id` | int | ✔ |  | **PK** AI |
| `tercero_id` | int | ✔ | 0 | FK→`terceros.tercero_id` ⚠️CASCADE |
| `tertipo_id` | int | ✔ | 0 | FK→`tertipos.tertipo_id` |

**Ejemplo de datos** (anonimizado):

| tercerotipo_id | tercero_id | tertipo_id |
|---|---|---|
| 36 | 1 | 3 |
| 37 | 3 | 3 |
| 38 | 4 | 3 |
| 39 | 5 | 3 |
| 40 | 6 | 3 |
| 41 | 7 | 3 |

*… 12 filas más en el volcado.*

#### `tercerocats`
**Categorias de un tercero.** Puente N:M terceros ↔ `tercats`.
- PK: `tercerocat_id` · Filas en el volcado: **18** · AUTO_INCREMENT siguiente: 22 · Sin auditoría estándar
- **Índices:** `tercerocats_tercats_FK`(tercat_id); `tercerocats_terceros_FK`(tercero_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `tercerocat_id` | int | ✔ |  | **PK** AI |
| `tercero_id` | int |  | NULL | FK→`terceros.tercero_id` |
| `tercat_id` | int |  | NULL | FK→`tercats.tercat_id` |

**Ejemplo de datos** (anonimizado):

| tercerocat_id | tercero_id | tercat_id |
|---|---|---|
| 4 | 1 | 2 |
| 5 | 3 | 2 |
| 6 | 4 | 2 |
| 7 | 5 | 2 |
| 8 | 6 | 2 |
| 9 | 7 | 2 |

*… 12 filas más en el volcado.*

#### `tercnts`
**Contratos con terceros.** **Contratos con terceros** (EPS/aseguradoras). `tar_id` → tarifario (`tarifas.tarifa_id`, **sin FK declarada**; ⚠️ nombre antiguo, `tarifadets` ya usa `tarifa_id`), `cfa_id` → concepto de facturación (**sin FK**), `valor` = valor del contrato, `diasplazo` = días de pago, `tipocontrato` (varchar(4); catálogo `tipocontrato` A/C/E/P/X ✅ rev. 3), `cobracopago`/`claborencaja` = flags. Una cita/atención referencia el contrato en la columna `tercid` ✅.
- PK: `tercnt_id` · Filas en el volcado: **1** · AUTO_INCREMENT siguiente: 2 · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_tercnt_cfaid`(cfa_id); `idx_tercnt_idcontrato`(idcontrato); `idx_tercnt_tarid`(tar_id); `idx_tercnt_terid`(tercero_id); `tercnts_seg_usuarios_FK`(seg_usuario_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `tercnt_id` | int | ✔ |  | **PK** AI |
| `tercero_id` | int |  | NULL | FK→`terceros.tercero_id` |
| `idcontrato` | varchar(10) | ✔ |  |  |
| `descripcion` | varchar(100) |  | NULL |  |
| `tipoplan` | smallint |  | NULL |  |
| `ripsidapb` | varchar(10) |  | NULL |  |
| `ripsnombreapb` | varchar(30) |  | NULL |  |
| `vip` | tinyint |  | 0 |  |
| `contacto` | varchar(45) |  | NULL |  |
| `facturable` | tinyint |  | 1 |  |
| `diasplazo` | smallint |  | NULL |  |
| `nocopias` | smallint |  | NULL |  |
| `redondeo` | smallint |  | NULL |  |
| `tipocontrato` | varchar(4) |  | NULL | Catálogo `tipocontrato`: A, C, E, P, X ✅ (`varchar(4)`; el ejemplo usa `E`). |
| `valor` | decimal(14,2) |  | NULL |  |
| `tarifa_id` | int |  | NULL |  |
| `factor` | double |  | NULL |  |
| `cobracopago` | tinyint |  | 0 |  |
| `cfa_id` | int |  | NULL |  |
| `claborencaja` | tinyint |  | 1 |  |
| `activo` | tinyint |  | 1 |  |
| `seg_usuario_id` | int |  | NULL | FK→`seg_usuarios.seg_usuario_id` |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 1 (columnas NULL omitidas)
tercnt_id: 1
tercero_id: 19
idcontrato: 1000125
descripcion: PRESTACION DE SERVICIOS A SALUD TOTAL EPS
vip: 0
contacto: I*** C*** C***
facturable: 1
diasplazo: 90
nocopias: 3
redondeo: 1
tipocontrato: E
valor: 12000000.00
tar_id: 2
factor: 1
cobracopago: 0
claborencaja: 1
activo: 1
seg_usuario_id: 1
```

#### `tercntdets`
**Detalles del contrato.** Servicios y valores pactados dentro de un contrato (`vlrservicio` = `valorbase` + `valoriva`).
- PK: `tercntdet_id` · Filas en el volcado: **2** · AUTO_INCREMENT siguiente: 3 · Sin auditoría estándar
- **Índices:** `idx_tercntd_serid`(servicio_id); `idx_tercntd_tercntid`(tercnt_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `tercntdet_id` | int | ✔ |  | **PK** AI |
| `tercnt_id` | int |  | NULL | FK→`tercnts.tercnt_id` ⚠️CASCADE |
| `servicio_id` | int |  | NULL | FK→`servicios.servicio_id` |
| `vlrservicio` | decimal(14,2) |  | 0.00 |  |
| `valorbase` | decimal(14,2) |  | 0.00 |  |
| `valoriva` | decimal(14,2) |  | 0.00 |  |
| `costoservicio` | decimal(14,2) |  | 0.00 |  |
| `activo` | tinyint |  | 1 |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 2 (columnas NULL omitidas)
tercntdet_id: 1
tercnt_id: 1
servicio_id: 1
vlrservicio: 35000.00
valorbase: 29412.00
valoriva: 5588.00
costoservicio: 0.00
activo: 1
---
# fila 2 de 2
tercntdet_id: 2
tercnt_id: 1
servicio_id: 2
vlrservicio: 35000.00
valorbase: 29412.00
valoriva: 5588.00
costoservicio: 0.00
activo: 1
```

#### `tercops`
**Copagos y moderadoras contratados.** Copagos y cuotas moderadoras pactados por nivel del usuario: prefijo `co*` = copago y `mo*` = moderadora 🔎 (`*formacobro`, `*valor`, `*vrtope`, `*vrminimo`).
- PK: `tercop_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_tercc_tercid`(tercnt_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `tercop_id` | int | ✔ |  | **PK** AI |
| `tercnt_id` | int |  | NULL | FK→`tercnts.tercnt_id` ⚠️CASCADE |
| `nivel` | varchar(5) | ✔ |  |  |
| `coformacobro` | varchar(10) |  | NULL |  |
| `covalor` | decimal(14,2) |  | 0.00 |  |
| `covrtope` | decimal(14,2) |  | 0.00 |  |
| `covrminimo` | decimal(14,2) |  | 0.00 |  |
| `moformacobro` | varchar(10) |  | NULL |  |
| `movalor` | decimal(14,2) |  | 0.00 |  |
| `movrtope` | decimal(14,2) |  | 0.00 |  |
| `movrminimo` | decimal(14,2) |  | 0.00 |  |

#### `terdocs`
**Documentos adjuntos del Tecero.** Documentos adjuntos del tercero (BLOB `imagenfichero`).
- PK: `terdoc_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_terdoc_ctzid`(tercero_id); `idx_terdoc_usridalta`(seg_usuarios_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `terdoc_id` | int | ✔ |  | **PK** AI |
| `tercero_id` | int | ✔ |  | FK→`terceros.tercero_id` |
| `fecha` | datetime |  | current_timestamp() |  |
| `obs` | longtext |  | NULL |  |
| `nomfichero` | varchar(500) |  | NULL |  |
| `imagenfichero` | longblob |  | NULL |  |
| `seg_usuarios_id` | int |  | NULL | FK→`seg_usuarios.seg_usuario_id` |

#### `tereves`
**Eventos generados por el tercero.** Eventos/tareas asociados al tercero (ver `pt_eventos`). ✅ Rev. 3: `created_at/updated_at` ahora `timestamp` estándar.
- PK: `tereve_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_tereve_pt_eveid`(pt_evento_id); `idx_tereve_saas_ciasid`(saas_cia_id); `idx_tereve_terid`(tercero_id, fechaevento); `tereves_seg_usuarios_FK`(seg_usuarioalta); `tereves_seg_usuarios_FK_1`(seg_usuariotarea)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `tereve_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `tercero_id` | int |  | NULL | FK→`terceros.tercero_id` ⚠️CASCADE |
| `pt_evento_id` | int |  | NULL | FK→`pt_eventos.pt_evento_id` |
| `obs` | longtext |  | NULL |  |
| `fechaevento` | datetime |  | current_timestamp() |  |
| `fechalimite` | date |  | NULL |  |
| `fechacumplida` | date |  | NULL |  |
| `fechaalta` | timestamp | ✔ | current_timestamp() |  |
| `generatarea` | tinyint |  | 0 |  |
| `tareaasignada` | int |  | 0 |  |
| `seg_usuariotarea` | int |  | NULL | FK→`seg_usuarios.seg_usuario_id` |
| `tareacumplida` | tinyint |  | 0 |  |
| `seg_usuarioalta` | int |  | NULL | FK→`seg_usuarios.seg_usuario_id` |

#### `tarifas`
**Tarifas.** Tarifarios (encabezado): `codtarifa`, `factordinero` (multiplicador). Única por (`codtarifa`,`saas_cia_id`).
- PK: `tarifa_id` · Filas en el volcado: **2** · AUTO_INCREMENT siguiente: 3 · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_tar_codtarifa`(codtarifa, saas_cia_id)
- **Índices:** `idx_fk_tar_ciaid`(saas_cia_id); `idx_tar_desctarifa`(nomtarifa, saas_cia_id); `tarifas_seg_usuarios_FK`(seg_usuario_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `tarifa_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `codtarifa` | varchar(10) | ✔ |  |  |
| `nomtarifa` | varchar(50) |  | NULL |  |
| `factordinero` | decimal(14,2) |  | NULL |  |
| `seg_usuario_id` | int |  | NULL | FK→`seg_usuarios.seg_usuario_id` |

**Ejemplo de datos** (anonimizado):

| tarifa_id | saas_cia_id | codtarifa | nomtarifa | factordinero | seg_usuario_id |
|---|---|---|---|---|---|
| 1 | 1 | 1001 | Precios servicios particulares | 1.00 | 1 |
| 2 | 1 | 1002 | Precios Especiales Aseguradoras | 1.00 | 1 |

#### `tarifadets`
**Valores de servicio por tarifa.** Valor de cada servicio por tarifa. ✅ Rev. 3: la FK a la tarifa es `tarifa_id` (antes `tar_id`; `tercnts.tar_id` conserva el nombre antiguo). `valorunitario` **incluye IVA** ✅ (50 000 = 42 017 base + 7 983 IVA). Las filas 3 y 4 suman 45 001 (1 peso de redondeo sobre 45 000).
- PK: `tarifadet_id` · Filas en el volcado: **4** · AUTO_INCREMENT siguiente: 5 · Sin auditoría estándar
- **Índices:** `idx_tard_serid`(servicio_id); `idx_tard_tardidservicio`(servicio_id, tarifa_id); `idx_tard_tarid`(tarifa_id); `tarifadets_seg_usuarios_FK`(seg_usuario_edita)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `tarifadet_id` | int | ✔ |  | **PK** AI |
| `tarifa_id` | int |  | NULL | FK→`tarifas.tarifa_id` ⚠️CASCADE; FK → `tarifas.tarifa_id`. |
| `servicio_id` | int |  | NULL | FK→`servicios.servicio_id` |
| `valorunitario` | decimal(14,2) |  | 0.00 | Valor con IVA incluido. |
| `porcentajeiva` | decimal(14,2) |  | 0.00 |  |
| `valorunidadiva` | decimal(14,2) |  | 0.00 |  |
| `valorunidadbase` | decimal(14,2) |  | 0.00 |  |
| `seg_usuario_edita` | int |  | NULL | FK→`seg_usuarios.seg_usuario_id` |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 4 (columnas NULL omitidas)
tarifadet_id: 1
tarifa_id: 1
servicio_id: 1
valorunitario: 50000.00
porcentajeiva: 0.19
valorunidadiva: 7983.00
valorunidadbase: 42017.00
seg_usuario_edita: 1
---
# fila 2 de 4
tarifadet_id: 2
tarifa_id: 1
servicio_id: 2
valorunitario: 50000.00
porcentajeiva: 0.19
valorunidadiva: 7983.00
valorunidadbase: 42017.00
seg_usuario_edita: 1
```
*… 2 filas más en el volcado.*

### D5 · Pacientes
*Maestro de pacientes, acompañantes, documentos adjuntos, eventos y signos vitales.*

#### `pacientes`
**Catálogo de Pacientes.** **Maestro de pacientes.** Documento: `tipodoc` (catálogo `tgedets` 'tipodocumento') + `docidpaciente`, **UNIQUE por (`saas_cia_id`,`tipodoc`,`docidpaciente`)** ✅ (duplicado → `ERROR 1062`). `tercero_id` = entidad responsable/pagadora (EPS) 🔎. `responsables` = JSON de responsables (CHECK json_valid). **Un `INSERT` dispara `trg_pacientes_after_insert`** (crea historia + antecedentes) ✅. Datos **sensibles** (Ley 1581/2012). Los campos de clasificación usan catálogos de `tgedets` (§8.1) y en rev. 3 los datos de ejemplo ya los respetan: `tipoafiliado`, `estadocivil`, `grupoetnico`, `gruposanguineo`, `tipozona` (ahora `varchar(4)`), `tipodiscapacidad`, `gradodiscapacidad`.
- PK: `paciente_id` · Filas en el volcado: **3** · AUTO_INCREMENT siguiente: 5 · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_ciapacientes_unique`(saas_cia_id, tipodoc, docidpaciente)
- **Índices:** `idx_pac_ciaid`(saas_cia_id); `idx_pac_ciuid`(ciudad_id); `idx_pac_ocuid`(ocup_id); `idx_pac_pacapellidosnombres`(papellido, sapellido, pnombre, snombre); `idx_pac_terid`(tercero_id); `pacientes_docidpaciente_IDX`(docidpaciente); `pacientes_saas_ciasedes_FK`(saas_ciasede_id); `pacientes_seg_usuarios_FK`(seg_usuario_id)
- **CHECK:** `CONSTRAINT `chk_respondables_json` CHECK (json_valid(`responsables`))`

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `paciente_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `papellido` | varchar(30) |  | NULL |  |
| `sapellido` | varchar(30) |  | NULL |  |
| `pnombre` | varchar(30) |  | NULL |  |
| `snombre` | varchar(30) |  | NULL |  |
| `tipodoc` | varchar(4) |  | NULL | Catálogo `tgedets` (`campo='tipodocumento'`): CC, TI, RC, CE, PT… |
| `docidpaciente` | varchar(20) |  | NULL | Número de documento; único con (`saas_cia_id`,`tipodoc`). |
| `email` | varchar(100) |  | NULL |  |
| `celular` | varchar(10) |  | NULL |  |
| `idalterna` | varchar(20) |  | NULL |  |
| `fechanacimiento` | date |  | NULL |  |
| `gruposanguineo` | varchar(5) |  | NULL | Catálogo `gruposanguineo` (A+, A-, B+, B-, AB+, AB-, O+, O-) ✅. |
| `estadocivil` | varchar(15) |  | NULL | Catálogo `estadocivil`: C, P, S, U, V ✅ (los ejemplos usan C y S). |
| `grupoetnico` | varchar(15) |  | NULL | Catálogo `grupoetnico` ✅ (ej. `6` = Otras etnias). |
| `sexo` | varchar(12) |  | NULL | 'M' / 'F' ✅ |
| `localidad` | varchar(50) |  | NULL |  |
| `tipozona` | varchar(4) |  | NULL | Catálogo `tipozona`: `R` rural / `U` urbana ✅ (`varchar(4)`; el ejemplo usa `U`). |
| `direccion` | varchar(100) |  | NULL |  |
| `cpostal` | varchar(10) |  | NULL | Código postal (en los datos coincide con el de la ciudad: '23001'). |
| `ciudad_id` | int |  | NULL | FK→`ciudades.ciudad_id` |
| `activo` | smallint |  | 1 |  |
| `ocup_id` | int |  | NULL | FK→`ocups.ocup_id` |
| `entidad` | varchar(120) |  | NULL |  |
| `tercero_id` | int |  | NULL | FK→`terceros.tercero_id`; Entidad responsable/pagadora (EPS/aseguradora) 🔎. |
| `nivel` | varchar(5) |  | NULL | Nivel del usuario (para copagos, ver `tercops.nivel`) 🔎. |
| `fechaultimavis` | datetime |  | NULL | Hora local de la última visita (ver regla R6 de zona horaria). |
| `incapacidadlaboral` | tinyint |  | 0 |  |
| `tipodiscapacidad` | varchar(4) |  | NULL | Catálogo `tipodiscapacidad` ✅. |
| `gradodiscapacidad` | varchar(4) |  | NULL | Catálogo `gradodiscapacidad`: 1 Bajo, 2 Medio, 3 Alto ✅. |
| `tipoafiliado` | varchar(4) |  | NULL | Catálogo `tipoafiliado`: A Adicional, B Beneficiario, C Cotizante ✅. |
| `nocaso` | int |  | NULL |  |
| `obs` | varchar(100) |  | NULL |  |
| `responsables` | longtext (utf8mb4) |  | NULL | JSON: `[{respnombre, respdireccion, resptelefono, respparentesco}]`. |
| `seg_usuario_id` | int |  | NULL | FK→`seg_usuarios.seg_usuario_id` |
| `saas_ciasede_id` | int |  | NULL | FK→`saas_ciasedes.saas_ciasede_id` |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 3 (columnas NULL omitidas)
paciente_id: 1
saas_cia_id: 1
papellido: B***
sapellido: M***
pnombre: F***
snombre: M***
tipodoc: CC
docidpaciente: 78******
email: f***@hotmal.com
celular: 314*******
fechanacimiento: 1973-01-18
gruposanguineo: O+
estadocivil: C
grupoetnico: 6
sexo: M
localidad: Comuna 8
tipozona: U
direccion: "[dirección enmascarada]"
cpostal: 23001
ciudad_id: 429
activo: 1
tercero_id: 19
nivel: 1
fechaultimavis: "2020-12-15 19:06:57"
incapacidadlaboral: 0
tipoafiliado: C
nocaso: 0
obs: Paciente de pruebas
responsables: "[{\"respnombre\":\"L*** G*** A***\",\"respdireccion\":\"[dirección enmascarada]\",\"resptelefono\":\"317*******… (+29 car.)"
seg_usuario_id: 1
saas_ciasede_id: 1
---
# fila 2 de 3
paciente_id: 2
saas_cia_id: 1
papellido: G***
sapellido: A***
pnombre: L***
snombre: D***
tipodoc: CC
docidpaciente: 50******
email: l***@yahoo.com
celular: 311*******
fechanacimiento: 1978-02-19
gruposanguineo: O+
estadocivil: C
grupoetnico: 6
sexo: F
localidad: Comuna 8
tipozona: U
direccion: "[dirección enmascarada]"
cpostal: 23001
ciudad_id: 429
activo: 1
tercero_id: 19
nivel: 1
fechaultimavis: "2020-12-15 19:17:27"
incapacidadlaboral: 0
tipoafiliado: C
nocaso: 0
obs: Paciente de pruebas
responsables: "[{\"respnombre\":\"F*** B*** M***\",\"respdireccion\":\"[dirección enmascarada]\",\"resptelefono\":\"314*******… (+29 car.)"
seg_usuario_id: 1
saas_ciasede_id: 1
```
*… 1 filas más en el volcado.*

#### `acomps`
**Acompañantes.** Acompañantes del paciente (puede ligarse a una cita `cit_id` y/o a un registro de HC `hcp_id`).
- PK: `acomp_id` · Filas en el volcado: **1** · AUTO_INCREMENT siguiente: 4 · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `acomps_citas_FK`(cit_id); `acomps_hcps_FK`(hcp_id); `idx_acomps_ciuid`(ciudad_id); `idx_acomps_pacid`(paciente_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `acomp_id` | int | ✔ |  | **PK** AI |
| `paciente_id` | int |  | NULL | FK→`pacientes.paciente_id` |
| `fecha` | datetime | ✔ | current_timestamp() |  |
| `nombreacompanante` | varchar(60) |  | NULL |  |
| `parentesco` | varchar(20) |  | NULL | Catálogo `parentesco` ✅. |
| `tipodoc` | varchar(4) |  | NULL |  |
| `numdocumento` | varchar(20) |  | NULL |  |
| `telefono` | varchar(20) |  | NULL |  |
| `direccion` | varchar(100) |  | NULL |  |
| `ciudad_id` | int |  | NULL | FK→`ciudades.ciudad_id` |
| `cit_id` | int |  | NULL | FK→`citas.cit_id` |
| `hcp_id` | int |  | NULL | FK→`hcps.hcp_id` |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 1 (columnas NULL omitidas)
acomp_id: 3
paciente_id: 1
fecha: "2026-10-03 20:46:31"
nombreacompanante: A*** C*** B***
parentesco: HIJA
tipodoc: CC
numdocumento: 10*********
telefono: 311******
direccion: "[dirección enmascarada]"
ciudad_id: 423
```

#### `pacdocs`
**Documentos adjuntos del paciente.** Documentos adjuntos del paciente (BLOB `imagenfichero`).
- PK: `pacdoc_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_pacdoc_ctzid`(paciente_id); `pacdocs_seg_usuarios_FK`(seg_usuario_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `pacdoc_id` | int | ✔ |  | **PK** AI |
| `paciente_id` | int | ✔ |  | FK→`pacientes.paciente_id` |
| `fecharegistro` | datetime |  | current_timestamp() |  |
| `obs` | longtext |  | NULL |  |
| `nomfichero` | varchar(500) |  | NULL |  |
| `imagenfichero` | longblob |  | NULL |  |
| `seg_usuario_id` | int |  | NULL | FK→`seg_usuarios.seg_usuario_id` |

#### `paceves`
**Eventos del paciente.** Eventos/tareas del paciente (`pt_eventos`), con fecha límite/cumplimiento y tarea asignada a un usuario.
- PK: `paceve_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_paceve_pt_eveid`(pt_evento_id); `paceves_pacientes_FK`(paciente_id); `paceves_saas_cias_FK`(saas_cia_id); `paceves_seg_usuarios_FK`(seg_usuariotarea); `paceves_seg_usuarios_FK_1`(seg_usuarioalta)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `paceve_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `paciente_id` | int |  | NULL | FK→`pacientes.paciente_id` |
| `pt_evento_id` | int |  | NULL | FK→`pt_eventos.pt_evento_id` |
| `obs` | longtext |  | NULL |  |
| `fechaevento` | datetime |  | current_timestamp() |  |
| `fechalimite` | date |  | NULL |  |
| `fechacumplida` | date |  | NULL |  |
| `fechaalta` | timestamp |  | NULL |  |
| `generatarea` | tinyint |  | 0 |  |
| `tareaasignada` | int |  | 0 |  |
| `seg_usuariotarea` | int |  | NULL | FK→`seg_usuarios.seg_usuario_id` |
| `tareacumplida` | tinyint |  | 0 |  |
| `seg_usuarioalta` | int |  | NULL | FK→`seg_usuarios.seg_usuario_id` |

#### `pacsvs`
**Signos vitales del paciente.** Toma de signos vitales: una fila por variable (`vsvital_id`) y toma; `valor1`/`valor2` (2º valor p. ej. tensión) y límites normales. Las HC la referencian con `hcps.pacsv_id`.
- PK: `pacsv_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_pacsv_pacid`(paciente_id); `idx_pacsv_vsvid`(vsvital_id); `pacsvs_medicos_FK`(medico_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `pacsv_id` | int | ✔ |  | **PK** AI |
| `paciente_id` | int |  | NULL | FK→`pacientes.paciente_id` |
| `medico_id` | int |  | NULL | FK→`medicos.medico_id` |
| `vsvital_id` | int |  | NULL | FK→`vsvitales.vsvital_id` |
| `fechatoma` | datetime | ✔ | current_timestamp() |  |
| `edadpaciente` | int |  | NULL |  |
| `valor1` | varchar(20) |  | NULL |  |
| `valor2` | varchar(20) |  | NULL |  |
| `limitenormalinferior` | varchar(20) |  | NULL |  |
| `limitenormalsuperior` | varchar(20) |  | NULL |  |

#### `vsvitales`
**Variables de sgno vital.** Catálogo de variables de signos vitales (`idvariable`: TAS, TAD, FC, FR, TEM, PESO, TALLA, IMC, O2SAT…). Único por `idvariable`.
- PK: `vsvital_id` · Filas en el volcado: **14** · AUTO_INCREMENT siguiente: 15 · Sin auditoría estándar
- **UNIQUE:** `idx_idvariable`(idvariable)
- **Índices:** `idx_vsv_descvariable`(descvariable)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `vsvital_id` | int | ✔ |  | **PK** AI |
| `idvariable` | varchar(20) | ✔ |  |  |
| `descvariable` | varchar(100) |  | NULL |  |
| `unidadmedida` | varchar(20) |  | NULL |  |
| `grupo` | varchar(20) |  | NULL | Catálogo `gruposv`: FISICO, HEMODINAMICOS, PULMONAR, ANTROP ✅. |
| `vlrminimo` | double |  | NULL |  |
| `vlrmaximo` | double |  | NULL |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 14 (columnas NULL omitidas)
vsvital_id: 1
idvariable: AU
descvariable: Altura Uterina
unidadmedida: cm
grupo: FISICO
---
# fila 2 de 14
vsvital_id: 2
idvariable: FC
descvariable: Frecuencia Cardiaca
unidadmedida: lpm
grupo: HEMODINAMICOS
```
*… 12 filas más en el volcado.*

### D6 · Profesionales y agenda médica
*Médicos/profesionales, especialidades, servicios y diagnósticos asignados, modelo de agenda.*

#### `medicos`
**Catálogo de Médicos.** **Profesionales de la salud** (`tipo`, ej. 'Medico'). `idmedico` (documento, único global), `mesp_id` = especialidad principal, `especialidades` = JSON `[{mesp_id, idemedica, registromedico}]` (CHECK json_valid), `firmae` = firma electrónica (longblob: **no exponer**), `sigla`.
- PK: `medico_id` · Filas en el volcado: **3** · AUTO_INCREMENT siguiente: 4 · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_medicos_idmedico`(idmedico)
- **Índices:** `idx_medicos_ciaid`(saas_cia_id); `idx_medicos_ciuid`(ciudad_id); `idx_medicos__mesid`(mesp_id); `idx_medicos__nombre`(nombre)
- **CHECK:** `CONSTRAINT `chk_med_especialidades_json` CHECK (json_valid(`especialidades`))`

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `medico_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `idmedico` | varchar(20) | ✔ |  |  |
| `tipo` | varchar(12) |  | NULL | Catálogo `tipomedico`: Medico, Administrativo, Enfermera ✅. |
| `nombre` | varchar(45) |  | NULL |  |
| `mesp_id` | int |  | NULL | FK→`mesps.mesp_id` |
| `registromedico` | varchar(30) |  | NULL |  |
| `direccion` | varchar(100) |  | NULL |  |
| `celular` | varchar(45) |  | NULL |  |
| `telefonos` | varchar(45) |  | NULL |  |
| `email` | varchar(100) |  | NULL |  |
| `ciudad_id` | int |  | NULL | FK→`ciudades.ciudad_id` |
| `sigla` | varchar(5) |  | NULL |  |
| `consultorio` | varchar(10) |  | NULL |  |
| `firmae` | longblob |  | NULL | Firma del profesional; BLOB de la firma: no exponer. |
| `especialidades` | longtext (utf8mb4) |  | NULL | JSON: `[{mesp_id, idemedica, registromedico}]`. |
| `activo` | smallint |  | 1 |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 3 (columnas NULL omitidas)
medico_id: 1
saas_cia_id: 1
idmedico: 12******
tipo: Medico
nombre: L*** D*** D*** E***
mesp_id: 62
registromedico: 22******
direccion: "[dirección enmascarada]"
celular: 322*******
telefonos: 555**
email: d***@gmail.com
ciudad_id: 429
sigla: DELD
consultorio: ""
especialidades: "[{\"mesp_id\":\"62\",\"idemedica\":\"500\",\"registromedico\":\"22******\"},{\"mesp_id\":\"56\",\"idemedica\":\"350\",\"r… (+23 car.)"
activo: 1
---
# fila 2 de 3
medico_id: 2
saas_cia_id: 1
idmedico: 12***
tipo: Medico
nombre: M*** G***
mesp_id: 75
registromedico: "****"
direccion: "[dirección enmascarada]"
celular: 555**
telefonos: 555**
email: e***@correo.com
ciudad_id: 429
sigla: MG
especialidades: "[{\"mesp_id\":\"75\",\"idemedica\":\"328\",\"registromedico\":\"****\"}]"
activo: 1
```
*… 1 filas más en el volcado.*

#### `mesps`
**Especialidades médicas.** Especialidades/ocupaciones del personal de salud (`idemedica` = código, único). `clase` ↔ catálogo `claseespecialidad` (E médica / G administrativa) 🔎. `personalat` = código «personal que atiende» (catálogo `personal_at`). Completo en el volcado (75 filas).
- PK: `mesp_id` · Filas en el volcado: **75** · AUTO_INCREMENT siguiente: 76 · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_mesps_idemedica`(idemedica)
- **Índices:** `idx_mesps_ciaid`(saas_cia_id); `idx_mesps_descripcion`(descripcion)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `mesp_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `idemedica` | varchar(10) | ✔ |  |  |
| `descripcion` | varchar(100) |  | NULL |  |
| `clasificador` | varchar(20) |  | NULL |  |
| `clase` | smallint |  | NULL | Catálogo `claseespecialidad` 🔎 (E / G). |
| `personalat` | smallint |  | NULL |  |
| `estado` | smallint |  | 1 |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 75 (columnas NULL omitidas)
mesp_id: 1
saas_cia_id: 1
idemedica: 001
descripcion: Enfermera Jefe
clase: 0
personalat: 1
estado: 1
---
# fila 2 de 75
mesp_id: 2
saas_cia_id: 1
idemedica: 002
descripcion: Bacteriologia
clase: 0
personalat: 1
estado: 1
```
*… 73 filas más en el volcado.*

#### `medsers`
**Servicios asignados al médico.** Servicios que puede prestar cada médico. ✅ **Corregido rev. 2:** `UNIQUE (medico_id, servicio_id)` impide duplicar el par.
- PK: `medser_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_medsers_medid`(medico_id, servicio_id)
- **Índices:** `idx_medsers_serid`(servicio_id); `medsers_saas_cias_FK`(saas_cia_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `medser_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `medico_id` | int |  | NULL | FK→`medicos.medico_id` ⚠️CASCADE |
| `servicio_id` | int |  | NULL | FK→`servicios.servicio_id` |

#### `medmdxs`
**Diagnósticos asignados al médico.** Diagnósticos habituales asignados a cada médico (atajos).
- PK: `medmdx_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_medmdxs_ciaid`(saas_cia_id); `idx_medmdxs_mdxid`(mdx_id); `idx_medmdxs_medid`(medico_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `medmdx_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `medico_id` | int |  | NULL | FK→`medicos.medico_id` ⚠️CASCADE |
| `mdx_id` | int |  | NULL | FK→`mdxs.mdx_id` |

#### `medages`
**Modelo de agenda médica.** **Modelo de agenda** del médico: `dias` = JSON (sin CHECK) `[{dia(1=lunes), nombre, horainicio, horafin, intervalo (min), horasexcluidas}]`, `fechavigencia`, `incluyefestivos`, `programadomingos`.
- PK: `medage_id` · Filas en el volcado: **1** · AUTO_INCREMENT siguiente: 2 · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_medages_ciaid`(saas_cia_id); `idx_medages_medid`(medico_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `medage_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `medico_id` | int |  | NULL | FK→`medicos.medico_id` ⚠️CASCADE |
| `incluyefestivos` | tinyint |  | 0 |  |
| `programadomingos` | tinyint |  | 0 |  |
| `fechavigencia` | datetime |  | NULL |  |
| `dias` | longtext |  | NULL | JSON de horarios por día (ver §11 Q12). |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 1 (columnas NULL omitidas)
medage_id: 1
saas_cia_id: 1
medico_id: 3
incluyefestivos: 0
programadomingos: 0
fechavigencia: "2026-01-01 00:00:00"
dias: "[{\"dia\":\"1\",\"nombre\":\"lunes\",\"horainicio\":\"08\",\"horafin\":\"18\",\"intervalo\":15,\"horasexcluidas\":\"12,13… (+626 car.)"
```

### D7 · Catálogo clínico: servicios y diagnósticos
*Catálogo de servicios/procedimientos (CUPS u homólogo), tipos de orden, diagnósticos CIE-10 y agrupaciones.*

#### `servicios`
**Catálogo de Servicios.** **Catálogo de servicios** (consultas, procedimientos, medicamentos…). `codservicio` (ej. CUPS `890207`) único por compañía. `omtipo_id` clasifica el tipo de orden; `manualt` ↔ catálogo `manualtarifario` (CUPS, ISS, SOAT, Materiales…) 🔎; `tipomedicamento` ↔ catálogo; `cobrable`, `pyp` (promoción y prevención), `procedimiento`, `sexo`, `edadinicial/edadfinal` restringen el uso; `impuesto_id` → `impuestos`; `rencr_id` → concepto RIPS.
- PK: `servicio_id` · Filas en el volcado: **2** · AUTO_INCREMENT siguiente: 3 · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_ser_codservicio`(codservicio, saas_cia_id)
- **Índices:** `idx_ser_ciaid`(saas_cia_id); `idx_ser_nomservicio`(nomservicio); `idx_ser_rencrid`(rencr_id); `servicios_impuestos_FK`(impuesto_id); `servicios_omtipos_FK`(omtipo_id); `servicios_unidades_FK`(unidad_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `servicio_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `omtipo_id` | int |  | NULL | FK→`omtipos.omtipo_id`; Tipo de orden → `omtipos`. |
| `codservicio` | varchar(20) | ✔ |  |  |
| `idalterna` | varchar(20) |  | NULL |  |
| `nomservicio` | varchar(300) |  | NULL |  |
| `nomgenerico` | varchar(300) |  | NULL |  |
| `prescripcion` | longtext |  | NULL |  |
| `cantidad` | smallint |  | NULL |  |
| `sexo` | varchar(10) |  | NULL |  |
| `edadinicial` | smallint |  | NULL |  |
| `edadfinal` | smallint |  | NULL |  |
| `cobrable` | tinyint |  | 0 |  |
| `pyp` | tinyint |  | 0 | 1 = servicio de promoción y prevención 🔎. |
| `procedimiento` | tinyint |  | 0 |  |
| `manualt` | int |  | NULL | Catálogo `manualtarifario` 🔎. |
| `tratamiento` | smallint |  | NULL |  |
| `tipomedicamento` | smallint |  | NULL |  |
| `formafarma` | varchar(20) |  | NULL |  |
| `concentracion` | varchar(20) |  | NULL |  |
| `unidad_id` | int |  | NULL | FK→`unidades.unidad_id` |
| `impuesto_id` | int |  | NULL | FK→`impuestos.impuesto_id` |
| `porcentajeiva` | decimal(14,2) |  | 0.00 |  |
| `obs` | mediumtext |  | NULL |  |
| `rencr_id` | int |  | NULL | FK→`rencrs.rencr_id` |
| `estado` | smallint |  | NULL |  |
| `activo` | tinyint |  | 1 |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 2 (columnas NULL omitidas)
servicio_id: 1
saas_cia_id: 1
omtipo_id: 6
codservicio: 890207
idalterna: 89
nomservicio: CONSULTA DE PRIMERA VEZ POR OPTOMETRIA
nomgenerico: CONSULTA OPTOMETRIA PVEZ
prescripcion: Consulta de primera vez por Optopmetría (Consulta inicial)
cantidad: 1
sexo: Ambos
edadinicial: 0
edadfinal: 120
cobrable: 1
pyp: 0
procedimiento: 0
tratamiento: 0
unidad_id: 11
impuesto_id: 5
porcentajeiva: 0.00
estado: 1
activo: 1
---
# fila 2 de 2
servicio_id: 2
saas_cia_id: 1
omtipo_id: 6
codservicio: 890307
idalterna: 89
nomservicio: CONSULTA DE CONTROL O DE SEGUIMIENTO POR OPTOMETRIA
nomgenerico: CONSULTA OPTOMETRIA CONTROL
prescripcion: Consulta de seguimiento por Optopmetría (Consulta de control)
cantidad: 1
sexo: Ambos
edadinicial: 0
edadfinal: 120
cobrable: 1
pyp: 0
procedimiento: 0
tratamiento: 0
unidad_id: 11
impuesto_id: 5
porcentajeiva: 0.00
estado: 1
activo: 1
```

#### `sernotas`
**Notas de servicios.** Notas de un servicio (`tiponota`, `nota`).
- PK: `sernota_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_sern_serid`(servicio_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `sernota_id` | int | ✔ |  | **PK** AI |
| `servicio_id` | int |  | NULL | FK→`servicios.servicio_id` ⚠️CASCADE |
| `fechanota` | datetime | ✔ | current_timestamp() |  |
| `tiponota` | varchar(20) | ✔ |  |  |
| `nota` | mediumtext |  | NULL |  |

#### `omtipos`
**Tipo de Orden Médica.** Tipos de orden médica (Medicamentos, Laboratorios, Imagenología, Consultas…). Banderas: `reqproveedor`, `esprocedimiento`, `cobrable`, `reqresultados`, `eslaboratorio`; valores por defecto `finalidad`, `ambito`, `causaexterna`.
- PK: `omtipo_id` · Filas en el volcado: **10** · AUTO_INCREMENT siguiente: 11 · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_tom_idproveedordef`(idproveedordef); `omtipos_saas_cias_FK`(saas_cia_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `omtipo_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `codtipoorden` | varchar(10) | ✔ |  |  |
| `nomtipoorden` | varchar(100) |  | NULL |  |
| `reqproveedor` | tinyint |  | 0 |  |
| `esprocedimiento` | tinyint |  | 0 |  |
| `cobrable` | tinyint |  | 0 |  |
| `reqresultados` | tinyint |  | 0 |  |
| `eslaboratorio` | tinyint |  | 0 |  |
| `idproveedordef` | int |  | NULL | FK→`terceros.tercero_id` |
| `finalidad` | varchar(2) |  | NULL |  |
| `ambito` | varchar(5) |  | NULL |  |
| `causaexterna` | varchar(2) |  | NULL |  |
| `activo` | tinyint |  | 1 |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 10 (columnas NULL omitidas)
omtipo_id: 1
saas_cia_id: 1
codtipoorden: 10
nomtipoorden: Medicamentos
reqproveedor: 0
esprocedimiento: 0
cobrable: 1
reqresultados: 0
eslaboratorio: 0
finalidad: 3
ambito: 1
causaexterna: 13
activo: 1
---
# fila 2 de 10
omtipo_id: 2
saas_cia_id: 1
codtipoorden: 11
nomtipoorden: Laboratorios
reqproveedor: 0
esprocedimiento: 0
cobrable: 1
reqresultados: 1
eslaboratorio: 1
finalidad: 1
ambito: 1
causaexterna: 13
activo: 1
```
*… 8 filas más en el volcado.*

#### `tomprovs`
**Proveedores configurados para un tipo de orden.** Proveedores (terceros) configurados por tipo de orden, con `prioridad`. Único por (`tercero_id`,`omtipo_id`).
- PK: `tomprov_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_tompro_proid`(tercero_id, omtipo_id)
- **Índices:** `tomprovs_omtipos_FK`(omtipo_id); `tomprovs_saas_cias_FK`(saas_cia_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `tomprov_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `omtipo_id` | int |  | NULL | FK→`omtipos.omtipo_id` |
| `tercero_id` | int |  | NULL | FK→`terceros.tercero_id` |
| `prioridad` | smallint |  | 0 |  |

#### `mdxs`
**Diagnósticos.** **Diagnósticos CIE-10** (`coddx` sin punto, ej. `A001`; `comentarios='DX CIE-10'`). Único por `coddx`. `reporteobligatorio` (vigilancia epidemiológica 🔎), restricciones por `sexo`/edad. Catálogo **global** (sin `saas_cia_id`). IDs desde 28801 ✅. **Completo en el volcado: 12 417 filas** — es la tabla con más datos; búscala siempre por `coddx` o prefijo.
- PK: `mdx_id` · Filas en el volcado: **12417** · AUTO_INCREMENT siguiente: 41218 · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_mdxsiddx`(coddx)
- **Índices:** `idx_mdxs_descripcion`(nomdx)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `mdx_id` | int | ✔ |  | **PK** AI |
| `coddx` | varchar(10) | ✔ |  |  |
| `nomdx` | varchar(250) |  | NULL |  |
| `sexo` | varchar(10) |  | NULL |  |
| `edadinicial` | smallint |  | NULL |  |
| `edadfinal` | smallint |  | NULL |  |
| `diasincapacidad` | smallint |  | NULL |  |
| `reporteobligatorio` | tinyint |  | NULL |  |
| `comentarios` | longtext |  | NULL |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 12417 (columnas NULL omitidas)
mdx_id: 28801
coddx: A001
nomdx: COLERA DEBIDO A VIBRIO CHOLERAE O1, BIOTIPO EL TOR
sexo: Ambos
edadinicial: 0
edadfinal: 0
diasincapacidad: 0
reporteobligatorio: 0
comentarios: DX CIE-10
---
# fila 2 de 12417
mdx_id: 28802
coddx: A009
nomdx: COLERA NO ESPECIFICADO
sexo: Ambos
edadinicial: 0
edadfinal: 0
diasincapacidad: 0
reporteobligatorio: 1
comentarios: DX CIE-10
```
*… 12415 filas más en el volcado.*

#### `gdxs`
**Grupos de Dx.** Grupos de diagnósticos (p. ej. «Sin Clasificar»).
- PK: `gdx_id` · Filas en el volcado: **1** · AUTO_INCREMENT siguiente: 2 · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_gdxs_grupoenf`(codgrupodx)
- **Índices:** `fk_gdxs_saas_cias`(saas_cia_id); `idx_gdxs_descripcion`(nomgrupodx)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `gdx_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `codgrupodx` | varchar(10) | ✔ |  |  |
| `nomgrupodx` | varchar(60) |  | NULL |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 1 (columnas NULL omitidas)
gdx_id: 1
saas_cia_id: 1
codgrupodx: 1
nomgrupodx: Sin Clasificar
```

#### `gdxdets`
**Diagnósticos agrupados.** Puente grupo de dx ↔ diagnóstico (`mdxs`).
- PK: `gdxdet_id` · Filas en el volcado: **4** · AUTO_INCREMENT siguiente: 16 · Sin auditoría estándar
- **Índices:** `gdxdets_gdxs_FK`(gdx_id); `gdxdets_mdxs_FK`(mdx_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `gdxdet_id` | int | ✔ |  | **PK** AI |
| `gdx_id` | int |  | NULL | FK→`gdxs.gdx_id` |
| `mdx_id` | int |  | NULL | FK→`mdxs.mdx_id` |

**Ejemplo de datos** (anonimizado):

| gdxdet_id | gdx_id | mdx_id |
|---|---|---|
| 12 | 1 | 28801 |
| 13 | 1 | 28802 |
| 14 | 1 | 28803 |
| 15 | 1 | 28804 |

### D8 · Citas
*Agendamiento de citas y su clasificación.*

#### `citas`
**Citas.** **Citas médicas.** `fechacita` (programada), `fechasolicitud`, `horallegada/horaatencion/fechafin` (seguimiento), `mtc_id` = tipo de cita, `servicio_id`, `tercero_id` (entidad) + `tercid` (**contrato**, FK a `tercnts`) ✅, valores monetarios (`vlrservicio`, `vlrcopago`, `vlrcuotamo`…), flags (`cumplida`, `asignada`, `facturado`, `impreso`, `urgencia`, `pvez`=primera vez) y `estado` (0 en el ejemplo). ⚠️ `factura_id` **sin FK**; `numfactura` en minúsculas. `tiposolicitud` guarda el **código** del catálogo `tgedets` (✅ rev. 3: `'1'` = Presencial). `hcps.cit_id` y `acomps.cit_id` la referencian.
- PK: `cit_id` · Filas en el volcado: **1** · AUTO_INCREMENT siguiente: 152 · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `citas_saas_cias_FK`(saas_cia_id); `citas_seg_usuarios_FK`(seg_usuario_id); `citas_terceros_FK`(tercero_id); `idx_citas_medid`(medico_id); `idx_citas_mtcid`(mtc_id); `idx_citas_pacid`(paciente_id); `idx_citas_serid`(servicio_id); `idx_citas_tercid`(tercid)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `cit_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `medico_id` | int |  | NULL | FK→`medicos.medico_id` |
| `fechacita` | datetime | ✔ |  |  |
| `fechasolicitud` | datetime |  | current_timestamp() |  |
| `horallegada` | datetime |  | NULL |  |
| `horaatencion` | datetime |  | NULL |  |
| `fechafin` | datetime |  | NULL |  |
| `sitio` | int |  | NULL |  |
| `paciente_id` | int |  | NULL | FK→`pacientes.paciente_id` |
| `mtc_id` | int |  | NULL | FK→`mtcs.mtc_id` |
| `telaviso` | varchar(50) |  | NULL |  |
| `tiposolicitud` | varchar(10) |  | NULL | Código del catálogo `tiposolicitud`: 1 Presencial, 2 Teléfonica, 3 Web ✅. |
| `tipoorden` | varchar(10) |  | NULL | Ej. 'ce' = consulta externa 🔎. |
| `pvez` | tinyint |  | NULL | 1 = primera vez 🔎. |
| `urgencia` | tinyint |  | NULL |  |
| `servicio_id` | int |  | NULL | FK→`servicios.servicio_id` |
| `valoriva` | decimal(14,2) |  | 0.00 |  |
| `valorbase` | decimal(14,2) |  | 0.00 |  |
| `vlrservicio` | decimal(14,2) |  | 0.00 |  |
| `vlrcopago` | decimal(14,2) |  | 0.00 |  |
| `vlrcuotamo` | decimal(14,2) |  | 0.00 |  |
| `vlrexedente` | decimal(14,2) |  | 0.00 |  |
| `impreso` | tinyint |  | 0 |  |
| `cumplida` | tinyint |  | 0 |  |
| `enviadocobrables` | tinyint |  | 0 |  |
| `asignada` | tinyint |  | 0 |  |
| `facturado` | tinyint |  | 0 |  |
| `factura_id` | int |  | NULL | Sin FK declarada. |
| `factura` | varchar(20) |  | NULL |  |
| `estado` | smallint |  | 0 | Estado de la cita (0 en el ejemplo) 🔎: no tiene catálogo propio en `tgedets`. |
| `obs` | varchar(200) |  | NULL |  |
| `tercero_id` | int |  | NULL | FK→`terceros.tercero_id` |
| `tercnt_id` | int |  | NULL | FK→`tercnts.tercnt_id`; FK → `tercnts.tercnt_id` (**contrato**), no a `terceros`. |
| `seg_usuario_id` | int |  | NULL | FK→`seg_usuarios.seg_usuario_id` |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 1 (columnas NULL omitidas)
cit_id: 151
saas_cia_id: 1
medico_id: 1
fechacita: "2026-11-05 20:23:12"
fechasolicitud: "2026-11-05 20:23:13"
sitio: 1
paciente_id: 4
mtc_id: 1
telaviso: 312******
tiposolicitud: 1
tipoorden: ce
pvez: 1
urgencia: 0
servicio_id: 1
valoriva: 0.00
valorbase: 0.00
vlrservicio: 0.00
vlrcopago: 0.00
vlrcuotamo: 0.00
vlrexedente: 0.00
impreso: 0
cumplida: 0
enviadocobrables: 0
asignada: 0
facturado: 0
estado: 0
obs: Cita paciente recomendado por EPS
tercero_id: 19
tercid: 1
seg_usuario_id: 1
```

#### `mtcs`
**Tipos de cita.** Tipos de cita (`tipocita` '01' Cita, '02' Procedimiento, '03' Prioritaria, '04' Remisión, '05' Teleconsulta). Único por `tipocita` (global).
- PK: `mtc_id` · Filas en el volcado: **5** · AUTO_INCREMENT siguiente: 6 · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_mtcs_tipocita`(tipocita)
- **Índices:** `idx_mtcs_desctipocita`(desctipocita); `mtcs_saas_cias_FK`(saas_cia_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `mtc_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `tipocita` | varchar(10) | ✔ |  |  |
| `desctipocita` | varchar(50) |  | NULL |  |

**Ejemplo de datos** (anonimizado):

| mtc_id | saas_cia_id | tipocita | desctipocita |
|---|---|---|---|
| 1 | 1 | 01 | Cita |
| 2 | 1 | 02 | Procedimiento |
| 3 | 1 | 03 | Cita Prioritaria |
| 4 | 1 | 04 | Remisión |
| 5 | 1 | 05 | Teleconsulta |

### D9 · Historia clínica (HC)
*Plantillas dinámicas (JSON), historias, registros de HC, campos materializados, antecedentes, órdenes médicas, incapacidades y gestión documental.*

#### `plantillas`
**Plantillas de historia clínica.** **Plantillas dinámicas de HC.** `campos` (longtext, CHECK json_valid) define los campos; `paginas` (JSON) las páginas. `clase` ↔ catálogo `claseplantilla` (HC, LX, NE, OD) ✅, `ambito`, `unica` (1 = una sola por paciente, p. ej. antecedentes), `arrastradx`, `reqdiagnosticos`, `reqsignosvitales`, `lapsomodificahc` (minutos de edición). En rev. 2 los `campo` y `secuencia` de las 2 plantillas del volcado son únicos ✅. Ver §7.
- PK: `plantilla_id` · Filas en el volcado: **2** · AUTO_INCREMENT siguiente: 4 · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_plahc_plantillahc`(codplantillahc)
- **Índices:** `idx_plahc_nomplantillahc`(nomplantillahc); `plantillas_saas_cias_FK`(saas_cia_id)
- **CHECK:** `CONSTRAINT `chk_plt_paginas_json` CHECK (json_valid(`paginas`))`; `CONSTRAINT `chk_plt_campos_json` CHECK (json_valid(`campos`))`

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `plantilla_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `codplantillahc` | varchar(20) | ✔ |  |  |
| `nomplantillahc` | varchar(100) |  | NULL |  |
| `clase` | varchar(20) |  | NULL | Catálogo `claseplantilla`: HC, LX, NE, OD ✅. |
| `ambito` | varchar(20) |  | NULL |  |
| `unica` | tinyint |  | 0 |  |
| `copiarpegar` | tinyint |  | 1 |  |
| `propiedadesadi` | mediumtext |  | NULL |  |
| `arrastradx` | tinyint |  | 0 |  |
| `activa` | tinyint |  | 1 |  |
| `lapsomodificahc` | int |  | 0 |  |
| `reqdiagnosticos` | tinyint |  | 0 |  |
| `reqsignosvitales` | tinyint |  | 0 |  |
| `numeropaginas` | int |  | 0 |  |
| `paginas` | longtext (utf8mb4) |  | NULL |  |
| `campos` | longtext (utf8mb4) |  | NULL |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 2 (columnas NULL omitidas)
plantilla_id: 2
saas_cia_id: 1
codplantillahc: OPTOMETRIA
nomplantillahc: HISTORIA CLINICA DE ATENCION EN OPTOMETRIA
clase: HC
ambito: 1
unica: 0
copiarpegar: 1
arrastradx: 1
activa: 1
lapsomodificahc: 0
reqdiagnosticos: 0
reqsignosvitales: 0
numeropaginas: 0
campos: "[{\"secuencia\":\"100.0\",\"campo\":\"ANAMNESIS\",\"desccampo\":\"ANAMNESIS\",\"tipocampo\":\"18\",\"sexo\":\"A\",\"valor… (+35414 car.)"
---
# fila 2 de 2
plantilla_id: 3
saas_cia_id: 1
codplantillahc: ATECEDENTES
nomplantillahc: HISTORIA DE ANTECEDENTES DEL PACIENTE
clase: HC
ambito: 1
unica: 1
copiarpegar: 1
arrastradx: 0
activa: 1
lapsomodificahc: 0
reqdiagnosticos: 0
reqsignosvitales: 0
numeropaginas: 0
campos: "[{\"secuencia\":\"100.0\",\"campo\":\"ANTFAMILIA\",\"desccampo\":\"Antecedentes Familiares\",\"tipocampo\":\"18\",\"s… (+7943 car.)"
```

#### `plantillasers`
**Servicios asociados a plantilla.** Servicios que habilitan/cobran una plantilla.
- PK: `plantillaser_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `fk_plantillaser_plaid`(plantilla_id); `plantillasers_servicios_FK`(servicio_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `plantillaser_id` | int | ✔ |  | **PK** AI |
| `plantilla_id` | int |  | NULL | FK→`plantillas.plantilla_id` ⚠️CASCADE |
| `servicio_id` | int |  | NULL | FK→`servicios.servicio_id` |
| `cantidad` | int |  | NULL |  |

#### `historias`
**Historias Clínicas.** **Carpeta de historia clínica del paciente** (una por paciente en el flujo normal ✅). Se crea automáticamente al insertar un paciente. `medicoapertura_id`/`medicomodifica_id` → `medicos`.
- PK: `historia_id` · Filas en el volcado: **1** · AUTO_INCREMENT siguiente: 4 · Sin auditoría estándar
- **Índices:** `idx_historias_medid`(medicoapertura_id); `idx_historias_medmodid`(medicomodifica_id); `idx_historias_pacid`(paciente_id); `idx_historias_saasciaid`(saas_cia_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `historia_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `paciente_id` | int |  | NULL | FK→`pacientes.paciente_id` |
| `activo` | tinyint |  | 1 |  |
| `medicoapertura_id` | int |  | NULL | FK→`medicos.medico_id` |
| `medicomodifica_id` | int |  | NULL | FK→`medicos.medico_id` |
| `fechaapertura` | datetime |  | current_timestamp() |  |
| `fechamodificacion` | datetime |  | current_timestamp() ON UPDATE current_timestamp() |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 1 (columnas NULL omitidas)
historia_id: 3
saas_cia_id: 1
paciente_id: 4
activo: 1
medicoapertura_id: 2
medicomodifica_id: 2
fechaapertura: "2026-11-06 11:14:15"
fechamodificacion: "2026-11-06 11:14:15"
```

#### `hcps`
**Registros de Historia Clínica.** **Registro (evento/consulta) de HC.** Cada fila = una atención diligenciada con una `plantilla_id`. `consecutivo` lo asigna `trg_hcp_before_insert` (**no enviarlo**) ✅. Dx: `mdx_id` (principal), `mdxid1..3` (relacionados), `tipodx` (catálogo 1 presuntivo / 2 confirmado nuevo / 3 confirmado repetido ✅); RIPS: `causaexterna`, `finalidad` (catálogos en `tgedets`); `cit_id` (cita), `pacsv_id` (signos vitales), `edad` (a la fecha), `impreso`, `activo`. **Un `INSERT` dispara `trg_hcps_after_insert`**, que materializa los campos en `hcpds`/`hcpdls` ✅.
- PK: `hcp_id` · Filas en el volcado: **1** · AUTO_INCREMENT siguiente: 28 · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_hcps_consecutivo`(consecutivo)
- **Índices:** `fk_hcps_historiaid`(historia_id); `hcps_citas_FK`(cit_id); `hcps_pacientes_FK`(paciente_id); `hcps_saas_ciasedes_FK`(saas_ciasede_id); `hcps_saas_cias_FK`(saas_cia_id); `hcps_seg_usuarios_FK`(seg_usuario_id); `idx_hcps_mdxid`(mdx_id); `idx_hcps_mdxid1`(mdxid1); `idx_hcps_mdxid2`(mdxid2); `idx_hcps_mdxid3`(mdxid3); `idx_hcps_medid`(medico_id); `idx_hcps_pacsvid`(pacsv_id); `idx_hcps_plahcid`(plantilla_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `hcp_id` | int | ✔ |  | **PK** AI |
| `historia_id` | int |  | NULL | FK→`historias.historia_id` |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `saas_ciasede_id` | int |  | NULL | FK→`saas_ciasedes.saas_ciasede_id` |
| `plantilla_id` | int |  | NULL | FK→`plantillas.plantilla_id` |
| `consecutivo` | varchar(20) | ✔ |  | Lo genera `trg_hcp_before_insert`. Formato `<cia><codsede><LPAD(n,8,'0')>` ✅. |
| `medico_id` | int |  | NULL | FK→`medicos.medico_id` |
| `paciente_id` | int |  | NULL | FK→`pacientes.paciente_id` |
| `fecha` | datetime | ✔ | current_timestamp() |  |
| `tipodx` | varchar(10) |  | NULL | Catálogo `tipodx` ✅: 1 impresión diagnóstica (presuntivo), 2 confirmado nuevo (definitivo), 3 confirmado repetido. |
| `mdx_id` | int |  | NULL | FK→`mdxs.mdx_id`; Diagnóstico principal → `mdxs`. |
| `mdxid1` | int |  | NULL |  |
| `mdxid2` | int |  | NULL |  |
| `mdxid3` | int |  | NULL |  |
| `impreso` | tinyint |  | 0 |  |
| `edad` | int |  | NULL |  |
| `causaexterna` | varchar(2) |  | NULL | Catálogo `causaexterna` (1–15; 13 = Enfermedad general ✅, valor del ejemplo). |
| `finalidad` | varchar(2) |  | NULL | Catálogo `finalidad` (1 Diagnóstico … 5 Detección temprana de enfermedad laboral). |
| `activo` | smallint |  | 1 | 1 = vigente; `vwm_historia` solo muestra `activo=1`. |
| `cit_id` | int |  | NULL | FK→`citas.cit_id` |
| `pacsv_id` | int |  | NULL | FK→`pacsvs.pacsv_id` |
| `seg_usuario_id` | int |  | NULL | FK→`seg_usuarios.seg_usuario_id` |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 1 (columnas NULL omitidas)
hcp_id: 27
historia_id: 3
saas_cia_id: 1
saas_ciasede_id: 1
plantilla_id: 2
consecutivo: 10100000013
medico_id: 3
paciente_id: 4
fecha: "2026-10-03 20:46:31"
tipodx: 1
mdx_id: 28846
impreso: 0
causaexterna: 13
finalidad: 1
activo: 1
cit_id: 151
seg_usuario_id: 1
```

#### `hcpds`
**Campos de Historia Clínica.** **Campos materializados de un registro de HC** (copia de la definición de la plantilla + el valor diligenciado). Una fila por campo: `campo`, `desccampo`, `tipocampo`, `secuencia` y el valor en **una** de las columnas `alfanumerico` / `fecha` / `memo` / `numerico` / `lista` según `tipocampo` ✅ (mapeo de `vwm_historia`, §7.3). Es la tabla de mayor crecimiento (≈72 filas por consulta de optometría ✅). En el volcado todas las filas son «esqueleto» **sin valores**.
- PK: `hcpd_id` · Filas en el volcado: **72** · AUTO_INCREMENT siguiente: 2937 · Sin auditoría estándar
- **Índices:** `idx_hcpds_hcpid`(hcp_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `hcpd_id` | int | ✔ |  | **PK** AI |
| `hcp_id` | int |  | NULL | FK→`hcps.hcp_id` ⚠️CASCADE |
| `secuencia` | decimal(10,4) |  | NULL | Orden del campo (decimal(10,4)); único por plantilla en el volcado ✅ (no garantizado por restricción). |
| `tipocampo` | varchar(20) |  | NULL | Catálogo `tipocampo` (1–19, §7.2); decide la columna de valor (§7.3). |
| `campo` | varchar(20) |  | NULL |  |
| `desccampo` | varchar(50) |  | NULL |  |
| `alfanumerico` | varchar(255) |  | NULL |  |
| `fecha` | datetime |  | NULL |  |
| `memo` | longtext |  | NULL |  |
| `numerico` | double |  | NULL |  |
| `lista` | varchar(456) |  | NULL | Valor seleccionado en campos tipo select (6) ✅. |
| `obs` | longtext |  | NULL |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 72 (columnas NULL omitidas)
hcpd_id: 2865
hcp_id: 27
secuencia: 100.0000
tipocampo: 18
campo: ANAMNESIS
desccampo: ANAMNESIS
---
# fila 2 de 72
hcpd_id: 2866
hcp_id: 27
secuencia: 200.0000
tipocampo: 10
campo: NOMACOM
desccampo: Nombre del acompañante
```
*… 70 filas más en el volcado.*

#### `hcpdls`
**Valores de lista de Historia Clínica.** Opciones de lista de un campo de HC (`valormostrar`/`valorlista`); `checkm=1` marca la opción elegida en campos de selección múltiple (tipos 1 checkbox y 15 radio) ✅ (`fn_valoresHcpdl` las concatena).
- PK: `hcpdl_id` · Filas en el volcado: **2** · AUTO_INCREMENT siguiente: 5 · Sin auditoría estándar
- **Índices:** `hcpdls_hcps_FK`(hcp_id); `idx_hcpdls_hcpdid`(hcpd_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `hcpdl_id` | int | ✔ |  | **PK** AI |
| `hcp_id` | int |  | NULL | FK→`hcps.hcp_id` |
| `hcpd_id` | int |  | NULL | FK→`hcpds.hcpd_id` ⚠️CASCADE |
| `valormostrar` | varchar(200) |  | NULL |  |
| `valorlista` | varchar(100) |  | NULL |  |
| `checkm` | tinyint |  | 0 | 1 = opción marcada (checkbox/radio). |

**Ejemplo de datos** (anonimizado):

| hcpdl_id | hcp_id | hcpd_id | valormostrar | valorlista | checkm |
|---|---|---|---|---|---|
| 3 | 27 | 2936 | Ejemplo de valor 1 | VALOR1 | 0 |
| 4 | 27 | 2936 | Ejemplo de valor 1 | VALOR2 | 0 |

#### `antecedentes`
**Encabezado, información general de antecedentes.** Encabezado de **antecedentes del paciente** (HC especial con plantilla `PLTANTECEDENTES`). Se crea junto con `historias` al insertar el paciente ✅.
- PK: `antecedente_id` · Filas en el volcado: **1** · AUTO_INCREMENT siguiente: 4 · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `antecedentes_saas_cias_FK`(saas_cia_id); `antecedentes_seg_usuarios_FK`(seg_usuario_id); `idx_antecedentes_historiaid`(historia_id); `idx_antecedentes_medicoid`(medico_id); `idx_antecedentes_pacienteid`(paciente_id); `idx_antecedentes_plantillaid`(plantilla_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `antecedente_id` | int | ✔ |  | **PK** AI |
| `historia_id` | int |  | NULL | FK→`historias.historia_id` |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `consecutivo` | varchar(20) | ✔ |  |  |
| `plantilla_id` | int |  | NULL | FK→`plantillas.plantilla_id` |
| `paciente_id` | int |  | NULL | FK→`pacientes.paciente_id` |
| `medico_id` | int |  | NULL | FK→`medicos.medico_id` |
| `fechaapertura` | datetime | ✔ | current_timestamp() |  |
| `activo` | smallint |  | 1 |  |
| `seg_usuario_id` | int |  | NULL | FK→`seg_usuarios.seg_usuario_id` |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 1 (columnas NULL omitidas)
antecedente_id: 3
historia_id: 3
saas_cia_id: 1
consecutivo: 10100000012
plantilla_id: 3
paciente_id: 4
medico_id: 2
fechaapertura: "2026-11-06 11:14:15"
activo: 1
seg_usuario_id: 1
```

#### `antcampos`
**Campos de Antecedentes.** Campos de antecedentes (misma mecánica que `hcpds`). ✅ Rev. 3: `created_at/updated_at` ahora `timestamp` estándar (UTC).
- PK: `antcampo_id` · Filas en el volcado: **15** · AUTO_INCREMENT siguiente: 46 · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `antcampos_seg_usuarios_FK`(seg_usuario_id); `idx_antcampos_antecedenteid`(antecedente_id); `idx_antcampos_medicoid`(medico_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `antcampo_id` | int | ✔ |  | **PK** AI |
| `antecedente_id` | int |  | NULL | FK→`antecedentes.antecedente_id` ⚠️CASCADE |
| `medico_id` | int |  | NULL | FK→`medicos.medico_id` |
| `fechaantecedente` | datetime |  | current_timestamp() |  |
| `secuencia` | decimal(10,4) |  | NULL |  |
| `tipocampo` | varchar(20) |  | NULL |  |
| `campo` | varchar(20) |  | NULL |  |
| `desccampo` | varchar(50) |  | NULL |  |
| `alfanumerico` | varchar(255) |  | NULL |  |
| `memo` | longtext |  | NULL |  |
| `numerico` | double |  | NULL |  |
| `lista` | varchar(456) |  | NULL |  |
| `obs` | longtext |  | NULL |  |
| `modified` | tinyint |  | 0 |  |
| `seg_usuario_id` | int |  | NULL | FK→`seg_usuarios.seg_usuario_id` |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 15 (columnas NULL omitidas)
antcampo_id: 31
antecedente_id: 3
medico_id: 2
fechaantecedente: "2026-11-06 11:14:15"
secuencia: 100.0000
tipocampo: 18
campo: ANTFAMILIA
desccampo: Antecedentes Familiares
modified: 0
seg_usuario_id: 1
---
# fila 2 de 15
antcampo_id: 32
antecedente_id: 3
medico_id: 2
fechaantecedente: "2026-11-06 11:14:15"
secuencia: 200.0000
tipocampo: 6
campo: DBTFAM
desccampo: Diabetes
modified: 0
seg_usuario_id: 1
```
*… 13 filas más en el volcado.*

#### `antvalorlistas`
**Campos de Antecedentes.** Opciones de lista de los campos de antecedentes. ⚠️ `antecedente_id` **sin FK** declarada.
- PK: `antvalorlista_id` · Filas en el volcado: **18** · AUTO_INCREMENT siguiente: 68 · Sin auditoría estándar
- **Índices:** `idx_antvalorlistas_antcampoid`(antcampo_id); `idx_antvalorlistas_antecedenteid`(antecedente_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `antvalorlista_id` | int | ✔ |  | **PK** AI |
| `antecedente_id` | int |  | NULL |  |
| `antcampo_id` | int |  | NULL | FK→`antcampos.antcampo_id` ⚠️CASCADE |
| `valormostrar` | varchar(200) |  | NULL |  |
| `valorlista` | varchar(100) | ✔ |  |  |
| `checkm` | tinyint |  | 0 |  |

**Ejemplo de datos** (anonimizado):

| antvalorlista_id | antecedente_id | antcampo_id | valormostrar | valorlista | checkm |
|---|---|---|---|---|---|
| 50 | 3 | 32 | Si | SI | 0 |
| 51 | 3 | 32 | No | NO | 0 |
| 52 | 3 | 33 | Si | SI | 0 |
| 53 | 3 | 33 | No | NO | 0 |
| 54 | 3 | 34 | Si | SI | 0 |
| 55 | 3 | 34 | No | NO | 0 |

*… 12 filas más en el volcado.*

#### `omes`
**Ordenes médicas.** **Órdenes médicas** (encabezado) por paciente, médico y tipo de orden (`omtipo_id`), con totales y consecutivo único.
- PK: `ome_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_omes_consome`(consecutivo)
- **Índices:** `idx_ome_med`(medico_id); `idx_ome_pacid`(paciente_id); `idx_ome_pacsvid`(pacsv_id); `omes_omtipos_FK`(omtipo_id); `omes_saas_cias_FK`(saas_cia_id); `omes_seg_usuarios_FK`(seg_usuario_id); `omes_terceros_FK`(tercero_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `ome_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `medico_id` | int |  | NULL | FK→`medicos.medico_id` |
| `consecutivo` | varchar(20) | ✔ |  |  |
| `fechaome` | datetime | ✔ | current_timestamp() |  |
| `omtipo_id` | int |  | NULL | FK→`omtipos.omtipo_id` |
| `tercero_id` | int |  | NULL | FK→`terceros.tercero_id` |
| `fecharesultados` | datetime |  | NULL |  |
| `causaexterna` | varchar(2) |  | NULL |  |
| `ambito` | varchar(2) |  | NULL |  |
| `finalidad` | varchar(2) |  | NULL |  |
| `urgencia` | tinyint |  | 0 |  |
| `imprimedx` | tinyint |  | 0 |  |
| `impreso` | tinyint |  | 0 |  |
| `paciente_id` | int |  | NULL | FK→`pacientes.paciente_id` |
| `pacsv_id` | int |  | NULL | FK→`pacsvs.pacsv_id` |
| `edad` | int |  | NULL |  |
| `vlrtottotal` | decimal(14,2) |  | 0.00 |  |
| `vlrtotdescuento` | decimal(14,2) |  | 0.00 |  |
| `vlrtotiva` | decimal(14,2) |  | 0.00 |  |
| `vlrtotneto` | decimal(14,2) |  | 0.00 |  |
| `vlrtotcosto` | decimal(14,2) |  | 0.00 |  |
| `seg_usuario_id` | int |  | NULL | FK→`seg_usuarios.seg_usuario_id` |

#### `omeds`
**Detalle de orden médica.** Detalle de la orden: servicios, cantidades, valores y `resultado` (texto). ✅ Rev. 3: `fecharesultados` (antes `fecharessultados`), ahora igual que `omes.fecharesultados`.
- PK: `omed_id` · Filas en el volcado: **0** · Sin auditoría estándar
- **Índices:** `idx_omeds_omeid`(ome_id); `idx_omeds_serid`(servicio_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `omed_id` | int | ✔ |  | **PK** AI |
| `ome_id` | int |  | NULL | FK→`omes.ome_id` ⚠️CASCADE |
| `noitem` | int |  | NULL |  |
| `fechaitem` | datetime |  | current_timestamp() |  |
| `servicio_id` | int |  | NULL | FK→`servicios.servicio_id` |
| `fecharesultados` | datetime |  | NULL |  |
| `resultado` | mediumtext |  | NULL |  |
| `cantidad` | smallint |  | NULL |  |
| `porcdescuento` | decimal(4,2) |  | 0.00 |  |
| `porciva` | decimal(4,2) |  | 0.00 |  |
| `vlrunitario` | decimal(14,2) |  | 0.00 |  |
| `vlriva` | decimal(14,2) |  | 0.00 |  |
| `vlrdescuento` | decimal(14,2) |  | 0.00 |  |
| `vlrtotal` | decimal(14,2) |  | 0.00 |  |
| `vlrcosto` | decimal(14,2) |  | 0.00 |  |
| `comentarios` | mediumtext |  | NULL |  |
| `impreso` | tinyint |  | 0 |  |

#### `incs`
**Incapacidades.** **Incapacidades** (días, contingencia, diagnóstico, estado/anulación). `saas_cia_id` **sin FK**.
- PK: `inc_id` · Filas en el volcado: **0** · AUTO_INCREMENT siguiente: 2 · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_incs_consinc`(consecutivo)
- **Índices:** `idx_incs_mdxid`(mdx_id); `idx_incs_medid`(medico_id); `idx_incs_pacid`(paciente_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `inc_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL |  |
| `consecutivo` | varchar(20) | ✔ |  |  |
| `medico_id` | int |  | NULL | FK→`medicos.medico_id` |
| `paciente_id` | int |  | NULL | FK→`pacientes.paciente_id` |
| `mdx_id` | int |  | NULL | FK→`mdxs.mdx_id` |
| `fechaincapacidad` | datetime |  | current_timestamp() |  |
| `dias` | smallint |  | 1 |  |
| `contingencia` | varchar(4) |  | NULL | Catálogo `contingencia`: AT, EC, EP, LM ✅. |
| `detalle` | varchar(500) |  | NULL |  |
| `estado` | varchar(2) |  | '1' |  |
| `motivoanula` | varchar(255) |  | NULL |  |

#### `gddocs`
**Gestión documental.** Gestión documental genérica: documento asociado a cualquier entidad vía (`contexto`,`identificador`). Sin FK a la entidad (polimórfico). ⚠️ Columna `seg_usuaroalta_id` (typo) sin FK.
- PK: `gddoc_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_gddocs_identificador`(identificador, contexto)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `gddoc_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL |  |
| `contexto` | varchar(20) |  | NULL |  |
| `identificador` | int | ✔ |  |  |
| `fechadocumento` | datetime |  | NULL |  |
| `fechavence` | datetime |  | NULL |  |
| `numreferencia` | varchar(20) |  | NULL |  |
| `descripcion` | varchar(100) |  | NULL |  |
| `obs` | mediumtext |  | NULL |  |
| `fechaalta` | datetime | ✔ | current_timestamp() |  |
| `seg_usuaroalta_id` | int |  | NULL |  |

#### `gddocds`
**Detalle Gestión Documental.** Ficheros (BLOB) de un documento de `gddocs`.
- PK: `gddocd_id` · Filas en el volcado: **0** · Sin auditoría estándar
- **Índices:** `idx_gddocd_docid`(gddoc_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `gddocd_id` | int | ✔ |  | **PK** AI |
| `gddoc_id` | int | ✔ |  | FK→`gddocs.gddoc_id` ⚠️CASCADE |
| `nomfichero` | varchar(500) |  | NULL |  |
| `imagenfichero` | longblob |  | NULL |  |

### D10 · Atención y facturación
*Atenciones/prestaciones a facturar, facturas, anulaciones, conceptos y resoluciones DIAN.*

#### `atds`
**Atención de pacientes.** **Atenciones** a pacientes (`noatencion` único). Agrupa los ítems a facturar de `atdsdets`.
- PK: `atd_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_atd_consatd`(noatencion)
- **Índices:** `idx_atd_ciaid`(saas_cia_id); `idx_atd_medid`(medico_id); `idx_atd_pacid`(paciente_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `atd_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `noatencion` | varchar(20) | ✔ |  |  |
| `paciente_id` | int |  | NULL | FK→`pacientes.paciente_id` |
| `medico_id` | int |  | NULL | FK→`medicos.medico_id` |
| `fechainicial` | datetime | ✔ | current_timestamp() |  |
| `fechafinal` | datetime |  | NULL |  |
| `iddx` | varchar(10) |  | NULL |  |
| `pvez` | tinyint |  | 0 |  |
| `tratamiento` | smallint |  | 0 |  |
| `estado` | smallint |  | 0 |  |
| `comentarios` | varchar(4000) |  | NULL |  |

#### `atdsdets`
**Detalles de atención de pacientes (Items para facturar).** Ítems de una atención listos para facturar: servicio, cantidad, valores, autorización (`numautorizacion`), RIPS (`ambito`, `finalidad`, `causaexterna`, `idconceptorips`, `personal_at`), contrato (`tercid` → `tercnts`). ✅ **Corregido rev. 2:** `noatencion` ya **no es UNIQUE** (índice normal `idx_atdsdets_consatd`), de modo que una atención puede tener varios ítems.
- PK: `atdsdet_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_atdsdets_atdid`(atd_id); `idx_atdsdets_consatd`(noatencion); `idx_atdsdets_mdxid`(mdx_id); `idx_atdsdets_medid`(medico_id); `idx_atdsdets_pacid`(paciente_id); `idx_atdsdets_terceroid`(tercero_id); `idx_atdsdets_tercid`(tercid)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `atdsdet_id` | int | ✔ |  | **PK** AI |
| `atd_id` | int |  | NULL | FK→`atds.atd_id` |
| `noatencion` | varchar(20) | ✔ |  |  |
| `noitem` | smallint |  | NULL |  |
| `servicio_id` | int |  | NULL |  |
| `cantidad` | smallint |  | NULL |  |
| `valor` | decimal(14,2) |  | NULL |  |
| `valorcopa` | decimal(14,2) |  | NULL |  |
| `valorexcedente` | decimal(14,2) |  | NULL |  |
| `numautorizacion` | varchar(20) |  | NULL |  |
| `fechaautorizacion` | datetime |  | NULL |  |
| `idreferencia` | varchar(20) |  | NULL |  |
| `tiporeferencia` | varchar(10) |  | NULL |  |
| `idconceptorips` | varchar(4) |  | NULL |  |
| `personal_at` | varchar(2) |  | NULL |  |
| `ambito` | varchar(2) |  | NULL |  |
| `finalidad` | varchar(2) |  | NULL |  |
| `causaexterna` | varchar(2) |  | NULL |  |
| `nofactura` | varchar(20) |  | NULL |  |
| `facturada` | smallint |  | 0 |  |
| `claborencaja` | smallint |  | 0 |  |
| `tratamiento` | smallint |  | 0 |  |
| `comentarios` | varchar(4000) |  | NULL |  |
| `tercero_id` | int |  | NULL | FK→`terceros.tercero_id` |
| `tercnt_id` | int |  | NULL | FK→`tercnts.tercnt_id`; FK → `tercnts.tercnt_id` (contrato). |
| `paciente_id` | int |  | NULL | FK→`pacientes.paciente_id` |
| `medico_id` | int |  | NULL | FK→`medicos.medico_id` |
| `mdx_id` | int |  | NULL | FK→`mdxs.mdx_id` |

#### `cfas`
**Conceptos de facturación.** Conceptos de facturación (`codconcepto` único **global**).
- PK: `cfa_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_cfas_idconcepto`(codconcepto)
- **Índices:** `cfas_saas_cias_FK`(saas_cia_id); `idx_cfas_descripcion`(nomconcepto)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `cfa_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `codconcepto` | varchar(10) | ✔ |  |  |
| `nomconcepto` | varchar(45) |  | NULL |  |

#### `facturas`
**Facturas.** **Facturas.** `numFactura` (única global; ✅ rev. 3 con F mayúscula) y `nunFacturaDian` (⚠️ typo «nun» persiste: número DIAN), `tercero_id` (cliente) + `tercid` (contrato), totales (`valorbase`, `valoriva`, `valortotal`, `valorcopago`, `valorpagado`, `valorsaldo`), `anulada`, `tipofactura` (catálogo C/S). ⚠️ `citas.numfactura` sigue en minúsculas.
- PK: `factura_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_nofactura`(numFactura)
- **Índices:** `facturas_saas_cias_FK`(saas_cia_id); `facturas_seg_usuarios_FK`(seg_usuario_id); `idx_facturas_cfaid`(cfa_id); `idx_facturas_tercid`(tercid); `idx_facturas_terid`(tercero_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `factura_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL | FK→`saas_cias.saas_cia_id` |
| `factura` | varchar(20) |  | NULL |  |
| `facturaDian` | varchar(20) |  | NULL |  |
| `fecha` | datetime | ✔ | current_timestamp() |  |
| `fechainicial` | date |  | NULL |  |
| `fechafinal` | date |  | NULL |  |
| `fechavencimiento` | date |  | NULL |  |
| `tercero_id` | int |  | NULL | FK→`terceros.tercero_id` |
| `tercnt_id` | int |  | NULL | FK→`tercnts.tercnt_id`; FK → `tercnts.tercnt_id` (contrato). |
| `cfa_id` | int |  | NULL | FK→`cfas.cfa_id` |
| `valorbase` | decimal(14,2) |  | 0.00 |  |
| `valoriva` | decimal(14,2) |  | 0.00 |  |
| `valortotal` | decimal(14,2) |  | 0.00 |  |
| `costototal` | decimal(14,2) |  | 0.00 |  |
| `valorcopago` | decimal(14,2) |  | 0.00 |  |
| `valorpagado` | decimal(14,2) |  | 0.00 |  |
| `valorsaldo` | decimal(14,2) |  | 0.00 |  |
| `anulada` | tinyint |  | 0 |  |
| `obs` | mediumtext |  | NULL |  |
| `tipofactura` | varchar(10) |  | NULL | Catálogo `tipofactura`: C comercial / S salud ✅. |
| `seg_usuario_id` | int |  | NULL | FK→`seg_usuarios.seg_usuario_id` |

#### `facturads`
**Detalles de factura.** Detalle de factura (FK con **ON DELETE CASCADE** a `facturas`) ✅. `estado` 1=Facturado, 2=Anulado ✅ (comentario del DDL).
- PK: `facturad_id` · Filas en el volcado: **0** · Sin auditoría estándar
- **Índices:** `facturads_servicios_FK`(servicio_id); `idx_facd_cfaid`(cfa_id); `idx_facd_facid`(factura_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `facturad_id` | int | ✔ |  | **PK** AI |
| `factura_id` | int |  | NULL | FK→`facturas.factura_id` ⚠️CASCADE |
| `item` | int |  | NULL |  |
| `cfa_id` | int |  | NULL | FK→`cfas.cfa_id` |
| `servicio_id` | int |  | NULL | FK→`servicios.servicio_id`; Código del servicio cobrado |
| `descreferencia` | varchar(600) |  | NULL | Nombre del servicio cobrado |
| `cantidad` | int |  | NULL |  |
| `valorunitario` | decimal(14,2) |  | 0.00 |  |
| `vlrbase` | decimal(14,2) |  | 0.00 |  |
| `vlriva` | decimal(14,2) |  | 0.00 |  |
| `valortotal` | decimal(14,2) |  | 0.00 |  |
| `valorcopago` | decimal(14,2) |  | 0.00 |  |
| `porcentajeiva` | decimal(14,2) |  | 0.00 |  |
| `vlrcosto` | decimal(14,2) |  | 0.00 |  |
| `estado` | tinyint |  | 1 | 1-Facturado 2-Anulado |
| `obs` | longtext |  | NULL |  |
| `cobid` | int |  | NULL |  |

#### `facanuls`
**Facturas anuladas.** Registro de facturas anuladas (valores reversados).
- PK: `facanul_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_facanuls_cfaid`(cfa_id); `idx_facanuls_cobid`(cobid); `idx_facanuls_facid`(factura_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `facanul_id` | int | ✔ |  | **PK** AI |
| `factura_id` | int |  | NULL | FK→`facturas.factura_id` |
| `cfa_id` | int |  | NULL | FK→`cfas.cfa_id` |
| `cobid` | int |  | NULL |  |
| `valorbase` | decimal(14,2) |  | 0.00 |  |
| `valoriva` | decimal(14,2) |  | 0.00 |  |
| `valortotal` | decimal(14,2) |  | 0.00 |  |
| `costototal` | decimal(14,2) |  | 0.00 |  |
| `valorcopago` | decimal(14,2) |  | 0.00 |  |

#### `dianresols`
**Consecutivos resoluciones Dian.** Resoluciones de numeración DIAN: rango (`numinicial`–`numfinal`), vigencia (`fechaini`, `fechavencimiento`), `prefijo`, `tiporesolucion`, `msgresolucion`. ✅ Rev. 3: PK renombrada a `dianresol_id` (antes `diasresol_id`) y **sin FK**: la relación es ahora inversa y por convención (`consecutivos.dianresol_id` → `dianresols.dianresol_id`, sin constraint). Auditoría `datetime` (única tabla que no usa `timestamp`).
- PK: `dianresol_id` · Filas en el volcado: **0** · Auditoría `datetime` (ver columnas)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `dianresol_id` | int | ✔ |  | **PK** AI |
| `msgresolucion` | varchar(500) |  | NULL |  |
| `fechaini` | date |  | NULL |  |
| `fechavencimiento` | date |  | NULL |  |
| `numinicial` | int |  | NULL |  |
| `numfinal` | int |  | NULL |  |
| `activo` | tinyint |  | 1 |  |
| `prefijo` | varchar(4) |  | NULL |  |
| `tiporesolucion` | varchar(2) |  | NULL |  |
| `created_at` | TIMESTAMP |  | current_timestamp() |  |
| `updated_at` | TIMESTAMP |  | current_timestamp() ON UPDATE current_timestamp() |  |

### D11 · Caja y recaudo
*Cajas, cajeros, aperturas/cierres, recibos de caja y transacciones.*

#### `cajas`
**Cajas.** Cajas (`codcaja` único por compañía).
- PK: `caja_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_cajas_codcaja`(codcaja, saas_cia_id)
- **Índices:** `idx_cajas_estado`(estado)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `caja_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL |  |
| `codcaja` | varchar(20) |  | NULL |  |
| `nomcaja` | varchar(50) |  | NULL |  |
| `estado` | smallint |  | 0 |  |
| `seg_usuario_id` | int |  | NULL |  |

#### `cajeros`
**Cajeros.** Asignación cajero (`user_id`, **sin FK**) ↔ caja. Único por (`caja_id`,`user_id`).
- PK: `cajero_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_cajeros_cajid`(caja_id, user_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `cajero_id` | int | ✔ |  | **PK** AI |
| `caja_id` | int |  | NULL | FK→`cajas.caja_id` |
| `seg_usuario_id` | int |  | NULL |  |

#### `cajaaps`
**Aperturas de caja.** Aperturas/cierres de caja con totales (inicial, ingresos, egresos, final) y `abierta`. `user_id` y `saas_ciasede_id` **sin FK**.
- PK: `cajaap_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_cajaaps_cajid`(caja_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `cajaap_id` | int | ✔ |  | **PK** AI |
| `caja_id` | int |  | NULL | FK→`cajas.caja_id` |
| `seg_usuario_id` | int |  | NULL |  |
| `saas_ciasede_id` | int |  | NULL |  |
| `fechaapertura` | datetime | ✔ | current_timestamp() |  |
| `fechacierre` | datetime |  | NULL |  |
| `vlrinicial` | decimal(14,2) |  | 0.00 |  |
| `vlringresos` | decimal(14,2) |  | 0.00 |  |
| `vlregresos` | decimal(14,2) |  | 0.00 |  |
| `vlrfinal` | decimal(14,2) |  | 0.00 |  |
| `abierta` | tinyint |  | 0 |  |

#### `cajaccs`
**Conceptos de Caja.** Conceptos de caja (`tipomovimiento` ingreso/egreso 🔎). **Sin FK** en `saas_cia_id`.
- PK: `cajacc_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_cajaccs_codcaja`(codconcepto, saas_cia_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `cajacc_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL |  |
| `codconcepto` | varchar(20) |  | NULL |  |
| `nomconcepto` | varchar(50) |  | NULL |  |
| `tipomovimiento` | varchar(10) |  | NULL |  |

#### `cajarcs`
**Recibo de caja.** Recibos de caja (`numrecibo`, `vlrrecibo`).
- PK: `cajarc_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_cajarcs_cajid`(caja_id); `idx_cajarcs_ccaid`(caja_ccaid)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `cajarc_id` | int | ✔ |  | **PK** AI |
| `caja_id` | int |  | NULL | FK→`cajas.caja_id` |
| `saas_ciasede_id` | int |  | NULL |  |
| `numrecibo` | varchar(20) |  | NULL |  |
| `fecharecibo` | datetime | ✔ | current_timestamp() |  |
| `caja_ccaid` | int |  | NULL |  |
| `vlrrecibo` | decimal(14,2) |  | 0.00 |  |
| `seg_usuario_id` | int |  | NULL |  |

#### `cajarcds`
**Detalles de Recibo de Caja.** Detalle del recibo: transacciones saldadas (`transaccion_id`, `vlritem`).
- PK: `cajarcd_id` · Filas en el volcado: **0** · Sin auditoría estándar
- **Índices:** `idx_cajarcds_rcaid`(cajarc_id); `idx_cajarcds_traid`(transaccion_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `cajarcd_id` | int | ✔ |  | **PK** AI |
| `cajarc_id` | int |  | NULL | FK→`cajarcs.cajarc_id` ⚠️CASCADE |
| `transaccion_id` | int |  | NULL | FK→`transacciones.transaccion_id` |
| `vlritem` | decimal(14,2) |  | 0.00 |  |

#### `transacciones`
**Transacciones para recibos de caja.** Transacciones (documentos por cobrar/pagar) de un tercero; `traoriginal` autorreferencia (transacción origen). ✅ Rev. 3: ahora usa la auditoría estándar `created_at`/`updated_at` (antes `fechaalta`).
- PK: `transaccion_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_tra_estado`(estado); `idx_tra_fechatransaccion`(fechatransaccion); `idx_tra_terid`(tercero_id); `idx_tra_traoriginal`(traoriginal)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `transaccion_id` | int | ✔ |  | **PK** AI |
| `saas_cia_id` | int |  | NULL |  |
| `tercero_id` | int |  | NULL | FK→`terceros.tercero_id` |
| `numdocumento` | varchar(20) |  | NULL |  |
| `traoriginal` | int |  | NULL | FK→`transacciones.transaccion_id` |
| `fechatransaccion` | date |  | NULL |  |
| `fechavence` | date |  | NULL |  |
| `obs` | mediumtext |  | NULL |  |
| `vlrtotal` | decimal(16,2) |  | 0.00 |  |
| `vlriva` | decimal(16,2) |  | 0.00 |  |
| `vlrabonos` | decimal(16,2) |  | 0.00 |  |
| `estado` | smallint |  | 0 |  |
| `seg_usuario_id` | int | ✔ | 0 |  |

#### `transacciondets`
**Detalles de Transacciones.** Detalle de transacciones por servicio.
- PK: `transacciondet_id` · Filas en el volcado: **0** · Sin auditoría estándar
- **Índices:** `idx_trad_serid`(servicio_id); `idx_trad_traid`(transaccion_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `transacciondet_id` | int | ✔ |  | **PK** AI |
| `transaccion_id` | int |  | NULL | FK→`transacciones.transaccion_id` |
| `servicio_id` | int |  | NULL | FK→`servicios.servicio_id` |
| `cantidad` | int |  | NULL |  |
| `vlrunitario` | decimal(16,2) |  | 0.00 |  |
| `obs` | mediumtext |  | NULL |  |

### D12 · RIPS (envíos de información a terceros pagadores)
*Generación de archivos RIPS por tercero/contrato: cabecera de envío, facturas incluidas y archivos AF, AD, US, AN y detalle de servicios.*

#### `rencrs`
**Conceptos para RIPS.** Catálogo de conceptos RIPS (`codconceptorips`, `nomconcepto`; ambos únicos).
- PK: `rencr_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_rencr_descconcepto`(nomconcepto); `idx_rencr_idconceptorips`(codconceptorips)
- **Índices:** `idx_rencr_ciaid`(saas_ciasede_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `rencr_id` | int | ✔ |  | **PK** AI |
| `saas_ciasede_id` | int |  | NULL | FK→`saas_ciasedes.saas_ciasede_id` |
| `codconceptorips` | varchar(2) | ✔ |  |  |
| `nomconcepto` | varchar(40) |  | NULL |  |
| `archivorips` | varchar(2) |  | NULL |  |

#### `rens`
**Envío de Rips por Tercero.** **Envío RIPS** por contrato (`tercnt_id`): `idenvio` único, rango de fechas, `capitado`, `enviado`. `fac_id` **sin FK**.
- PK: `ren_id` · Filas en el volcado: **0** · Auditoría ✔ (`created_at`, `updated_at`)
- **UNIQUE:** `idx_ren_idenvio`(idenvio)
- **Índices:** `idx_ren_ciaid`(saas_ciasede_id); `idx_ren_facid`(fac_id); `idx_ren_tercid`(tercnt_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `ren_id` | int | ✔ |  | **PK** AI |
| `saas_ciasede_id` | int |  | NULL | FK→`saas_ciasedes.saas_ciasede_id` |
| `idenvio` | varchar(20) | ✔ |  |  |
| `fechaenvio` | datetime |  | NULL |  |
| `capitado` | tinyint |  | NULL |  |
| `fechainicial` | datetime |  | NULL |  |
| `fechafinal` | datetime |  | NULL |  |
| `enviado` | varchar(1) |  | NULL |  |
| `tercnt_id` | int |  | NULL | FK→`tercnts.tercnt_id` |
| `factura_id` | int |  | NULL |  |

#### `rends`
**Detalle de envíos.** Facturas incluidas en un envío RIPS.
- PK: `rend_id` · Filas en el volcado: **0** · Sin auditoría estándar
- **Índices:** `idx_rend_facid`(factura_id); `idx_rend_renid`(ren_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `rend_id` | int | ✔ |  | **PK** AI |
| `ren_id` | int |  | NULL | FK→`rens.ren_id` ⚠️CASCADE |
| `factura_id` | int |  | NULL | FK→`facturas.factura_id` |

#### `renrs`
**Información archivos Rips detalles.** Detalle genérico de servicios del envío (`archivorips` = AC/AP/AM/AT/… 🔎): 43 columnas con diagnósticos, valores, autorización, etc.
- PK: `renr_id` · Filas en el volcado: **0** · Sin auditoría estándar
- **Índices:** `idx_renr_renid`(ren_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `renr_id` | int | ✔ |  | **PK** AI |
| `ren_id` | int |  | NULL | FK→`rens.ren_id` ⚠️CASCADE |
| `tabla` | varchar(10) |  | NULL |  |
| `identificador` | int |  | NULL |  |
| `item` | int unsigned zerofill |  | NULL |  |
| `codconceptorips` | int |  | NULL |  |
| `archivorips` | varchar(2) |  | NULL |  |
| `nofactura` | varchar(16) |  | NULL |  |
| `tipodoc` | varchar(3) |  | NULL |  |
| `docidafiliado` | varchar(20) |  | NULL |  |
| `fecha` | datetime |  | NULL |  |
| `fechaingreso` | datetime |  | NULL |  |
| `fechaingresohora` | datetime |  | NULL |  |
| `noautorizacion` | varchar(45) |  | NULL |  |
| `fechaegreso` | datetime |  | NULL |  |
| `fechaegresohora` | datetime |  | NULL |  |
| `idservicio` | varchar(20) |  | NULL |  |
| `tipo` | varchar(2) |  | NULL |  |
| `nomgenerico` | varchar(60) |  | NULL |  |
| `forma` | varchar(20) |  | NULL |  |
| `concentracion` | varchar(20) |  | NULL |  |
| `umedida` | varchar(20) |  | NULL |  |
| `cantidad` | int |  | NULL |  |
| `ambito` | varchar(1) |  | NULL |  |
| `finalidad` | varchar(2) |  | NULL |  |
| `viaingreso` | varchar(1) |  | NULL |  |
| `personalat` | varchar(2) |  | NULL |  |
| `iddx` | varchar(10) |  | NULL |  |
| `tipodx` | varchar(10) |  | NULL |  |
| `dxsalida` | varchar(10) |  | NULL |  |
| `dxr1` | varchar(10) |  | NULL |  |
| `dxr2` | varchar(10) |  | NULL |  |
| `dxr3` | varchar(10) |  | NULL |  |
| `complicacion` | varchar(10) |  | NULL |  |
| `formarealizacion` | varchar(1) |  | NULL |  |
| `causaext` | varchar(3) |  | NULL |  |
| `causamuerte` | varchar(10) |  | NULL |  |
| `destino` | varchar(1) |  | NULL |  |
| `estadosalida` | smallint |  | NULL |  |
| `valor` | decimal(14,2) |  | NULL |  |
| `valoritem` | decimal(14,2) |  | NULL |  |
| `valorcopa` | decimal(14,2) |  | NULL |  |
| `vrneto` | decimal(14,2) |  | NULL |  |

#### `renrads`
**Archivo AD Resumen de archivos Rips.** Archivo RIPS **AD** (resumen por factura/concepto).
- PK: `renrad_id` · Filas en el volcado: **0** · Sin auditoría estándar
- **Índices:** `idx_renrad_renid`(ren_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `renrad_id` | int | ✔ |  | **PK** AI |
| `ren_id` | int |  | NULL | FK→`rens.ren_id` ⚠️CASCADE |
| `nofactura` | varchar(16) | ✔ |  |  |
| `idprestador` | varchar(10) |  | NULL |  |
| `codconceptorips` | varchar(2) | ✔ |  |  |
| `cantidad` | int |  | NULL |  |
| `valorunitario` | decimal(14,2) |  | NULL |  |
| `valortotal` | decimal(14,2) |  | NULL |  |

#### `renrafs`
**Archvo AF Facturas Rips.** Archivo RIPS **AF** (facturas/transacciones). `tipo_id` **sin FK**.
- PK: `renraf_id` · Filas en el volcado: **0** · Sin auditoría estándar
- **Índices:** `idx_renraf_renid`(ren_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `renraf_id` | int | ✔ |  | **PK** AI |
| `ren_id` | int |  | NULL | FK→`rens.ren_id` ⚠️CASCADE |
| `idprestador` | varchar(10) |  | NULL |  |
| `razonsocial` | varchar(60) |  | NULL |  |
| `tipo_id` | varchar(2) |  | NULL |  |
| `numidentificacion` | varchar(20) |  | NULL |  |
| `nofactura` | varchar(16) | ✔ |  |  |
| `fechaexpedicion` | datetime |  | NULL |  |
| `fechainicio` | datetime |  | NULL |  |
| `fechafinal` | datetime |  | NULL |  |
| `identidadadm` | varchar(6) |  | NULL |  |
| `razonsocialadm` | varchar(60) |  | NULL |  |
| `nocontrato` | varchar(15) |  | NULL |  |
| `planbeneficios` | varchar(30) |  | NULL |  |
| `nopoliza` | varchar(10) |  | NULL |  |
| `valorcopa` | decimal(14,2) |  | NULL |  |
| `valorcomision` | decimal(14,2) |  | NULL |  |
| `valordescuento` | decimal(14,2) |  | NULL |  |
| `valorneto` | decimal(14,2) |  | NULL |  |

#### `renrans`
**Archivo AN Recién Nacidos.** Archivo RIPS **AN** (recién nacidos).
- PK: `renran_id` · Filas en el volcado: **0** · Sin auditoría estándar
- **Índices:** `idx_renran_renid`(ren_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `renran_id` | int | ✔ |  | **PK** AI |
| `ren_id` | int |  | NULL | FK→`rens.ren_id` ⚠️CASCADE |
| `nofactura` | varchar(16) |  | NULL |  |
| `idprestador` | varchar(10) |  | NULL |  |
| `tipoidmadre` | varchar(2) |  | NULL |  |
| `docidmadre` | varchar(20) |  | NULL |  |
| `fechanacimiento` | datetime |  | NULL |  |
| `fechanacimientohora` | datetime |  | NULL |  |
| `edadgestacional` | varchar(2) |  | NULL |  |
| `controlprenatal` | varchar(1) |  | NULL |  |
| `sexo` | varchar(1) |  | NULL |  |
| `peso` | varchar(4) |  | NULL |  |
| `coddxreciennacido` | varchar(4) |  | NULL |  |
| `causamuerte` | varchar(4) |  | NULL |  |
| `fechamuerte` | datetime |  | NULL |  |
| `fechamuerte_hora` | datetime |  | NULL |  |

#### `renrusrs`
**Archivo Rips US Usuarios Pacientes atendidos.** Archivo RIPS **US** (usuarios/pacientes atendidos). ✅ Rev. 3: `tipodoc` (antes `tipo_doc`), igual que en las demás tablas.
- PK: `renrusr_id` · Filas en el volcado: **0** · Sin auditoría estándar
- **Índices:** `idx_renrus_renid`(ren_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `renrusr_id` | int | ✔ |  | **PK** AI |
| `ren_id` | int |  | NULL | FK→`rens.ren_id` ⚠️CASCADE |
| `tipodoc` | varchar(2) |  | NULL |  |
| `docidpaciente` | varchar(20) |  | NULL |  |
| `identidadadm` | varchar(6) |  | NULL |  |
| `tipousuario` | varchar(1) |  | NULL | Catálogo `tipodeusuario` (1 Contributivo … 8) 🔎. |
| `papellido` | varchar(30) |  | NULL |  |
| `sapellido` | varchar(30) |  | NULL |  |
| `pnombre` | varchar(20) |  | NULL |  |
| `snombre` | varchar(20) |  | NULL |  |
| `edad` | varchar(3) |  | NULL |  |
| `umedidaedad` | varchar(1) |  | NULL |  |
| `sexo` | varchar(1) |  | NULL |  |
| `depto` | varchar(2) |  | NULL |  |
| `municipio` | varchar(3) |  | NULL |  |
| `zona` | varchar(1) |  | NULL | Catálogo `tipozona` (R/U) 🔎. |

#### `seg_menus`
**Catálogo jerárquico de menús del sistema médico.** Menús del sistema (Construcción de menús dinámicos): **nunca exponer, usada para dibujar el menú de usuarios**. Fila de ejemplo es de prueba.
- PK: `seg_menu_id` · Filas en el volcado: **2** · AUTO_INCREMENT siguiente: 1 · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_parent_id`(parent_id); `idx_sort_order`(sort_order)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `seg_menu_id` | int | ✔ |  | **PK** AI |
| `parent_id` | int |  | NULL | FK→`seg_menus.fk_menu_parent` |
| `label` | varchar(150) |  | NULL |  |
| `icon` | varchar(100) |  | NULL |  |
| `route` | varchar(255) |  | NULL |  |
| `sort_order` | int |  | NULL |  |
| `is_active` | int |  | NULL | (1 = Habilitado/Visible, 0 = Deshabilitado (Soft Delete)) |
| `created_at` | TIMESTAMP |  | current_timestamp() |  |
| `updated_at` | TIMESTAMP |  | current_timestamp() ON UPDATE current_timestamp() |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 2 (columnas NULL omitidas)
seg_menu_id: 1
label: "FARMACIA"
icon: "fa-user-md"
route: "/pacientes/buscar"
sort_order: 1
is_active: 1
created_at: "2026-11-06 11:14:15"
updated_at: "2026-11-06 11:14:15"
```
```yaml
# fila 2 de 2 (columnas NULL omitidas)
seg_menu_id: 2
label: "Pedidos de Farmacia"
parent_id: 1
icon: "fa-pill-md"
route: "/farmacia/pedidos"
sort_order: 2
is_active: 1
created_at: "2026-11-06 11:14:15"
updated_at: "2026-11-06 11:14:15"
```

#### `seg_menu_permission`
**Asignación (Muchos a Muchos) de permisos de menús por Role.** Permisos de acceso a Menús del sistema para diferentes roles: **nunca exponer, usada para dibujar el menú de usuarios**. Fila de ejemplo es de prueba.
- - PK: `seg_role_id`, `seg_menu_id`·  Filas en el volcado: **2**·
- **Índices:** `fk_rm_menu`(seg_menu_id).

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `seg_role_id` | int |  | NULL | FK→`seg_menus.fk_rm_role` |
| `seg_menu_id` | int |  | NULL | FK→`seg_menus.fk_rm_menu` |
| `permisoactivo` | int |  | 0 | (1 - Menú permitido para el Role; 0 - Menú NO permitido para el Role) |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 2 (columnas NULL omitidas)
seg_role_id: 1
seg_menu_id: 1
permisoactivo: 0
```
```yaml
# fila 2 de 2 (columnas NULL omitidas)
seg_role_id: 1
seg_menu_id: 2
permisoactivo: 0
```

#### `seg_usuarios_roles`
**Asignación (Muchos a Muchos) de Roles por Usuario.** Roles asignados a usuarios del sistema: **nunca exponer**. Fila de ejemplo es de prueba.
- PK: `seg_usuarios_roles_id` · Filas en el volcado: **1** · AUTO_INCREMENT siguiente: 1 · Auditoría ✔ (`created_at`, `updated_at`)
- **Índices:** `idx_usuario_role`(seg_usuario_id,seg_role_id); `idx_ur_role`(seg_role_id); `idx_ur_usuario`(seg_usuario_id)

| Columna | Tipo | NN | Defecto | Notas |
|---|---|:-:|---|---|
| `seg_usuarios_roles_id` | int | ✔ |  | **PK** AI |
| `seg_usuario_id` | int |  | NULL | FK→`seg_usuarios.idx_ur_usuario` |
| `seg_role_id` | int |  | NULL | FK→`seg_roles.idx_ur_role` |
| `is_active` | int |  | NULL | (1 = Habilitado/Visible, 0 = Deshabilitado (Soft Delete)) |
| `created_at` | TIMESTAMP |  | current_timestamp() |  |
| `updated_at` | TIMESTAMP |  | current_timestamp() ON UPDATE current_timestamp() |  |

**Ejemplo de datos** (anonimizado):

```yaml
# fila 1 de 2 (columnas NULL omitidas)
seg_usuarios_roles_id: 1
seg_usuario_id: 1
seg_role_id: 1
is_active: 1
created_at: "2026-11-06 11:14:15"
updated_at: "2026-11-06 11:14:15"
```

---

## 11. Recetario SQL validado

Todas las consultas se ejecutaron sin error contra el volcado (MariaDB 10.11). Sustituye los literales por parámetros enlazados.

**Q1. Buscar un paciente por documento (con entidad responsable y edad)**  
Siempre filtra por compañía. Existe `UNIQUE (saas_cia_id, tipodoc, docidpaciente)`; aun así consulta antes de insertar.
```sql
SELECT p.paciente_id,
       CONCAT_WS(' ', p.pnombre, p.snombre, p.papellido, p.sapellido) AS nombre_completo,
       p.tipodoc, p.docidpaciente, p.sexo, p.fechanacimiento,
       TIMESTAMPDIFF(YEAR, p.fechanacimiento, CURDATE()) AS edad,
       t.razonsocial AS entidad_responsable
FROM pacientes p
LEFT JOIN terceros t ON t.tercero_id = p.tercero_id
WHERE p.saas_cia_id = 1
  AND p.tipodoc = 'CC'
  AND p.docidpaciente = '1010101001010'
  AND p.activo = 1;
```

**Q2. Responsables del paciente (JSON → filas)**  
`responsables` es JSON; `JSON_TABLE` lo expande.
```sql
SELECT p.paciente_id, j.respnombre, j.respparentesco, j.resptelefono
FROM pacientes p,
     JSON_TABLE(p.responsables, '$[*]' COLUMNS (
        respnombre     VARCHAR(80) PATH '$.respnombre',
        respparentesco VARCHAR(30) PATH '$.respparentesco',
        resptelefono   VARCHAR(20) PATH '$.resptelefono'
     )) j
WHERE p.paciente_id = 1;
```

**Q3. Antecedentes de un paciente**  
Campos de antecedentes creados por el trigger de pacientes.
```sql
SELECT a.antecedente_id, c.secuencia, c.campo, c.desccampo, c.tipocampo, c.alfanumerico, c.memo, c.lista
FROM antecedentes a
JOIN antcampos c ON c.antecedente_id = a.antecedente_id
WHERE a.paciente_id = 4 AND a.activo = 1
ORDER BY c.secuencia;
```

**Q4. Citas de un médico en un rango de fechas**  
Rango semiabierto; recuerda que `fechacita` es hora local.
```sql
SELECT c.cit_id, c.fechacita,
       CONCAT_WS(' ', p.pnombre, p.papellido) AS paciente,
       m.nombre AS medico, s.nomservicio, mt.desctipocita, c.estado, c.cumplida
FROM citas c
JOIN pacientes p       ON p.paciente_id = c.paciente_id
JOIN medicos m         ON m.medico_id   = c.medico_id
LEFT JOIN servicios s  ON s.servicio_id = c.servicio_id
LEFT JOIN mtcs mt      ON mt.mtc_id     = c.mtc_id
WHERE c.saas_cia_id = 1
  AND c.medico_id = 1
  AND c.fechacita >= '2026-11-01' AND c.fechacita < '2026-12-01'
ORDER BY c.fechacita;
```

**Q5. Agenda semanal del médico (JSON → filas)**  
`medages.dias`; `dia` 1 = lunes.
```sql
SELECT m.nombre AS medico, a.fechavigencia, j.dia, j.nombre AS dia_nombre,
       j.horainicio, j.horafin, j.intervalo_min, j.horasexcluidas
FROM medages a
JOIN medicos m ON m.medico_id = a.medico_id,
     JSON_TABLE(a.dias, '$[*]' COLUMNS (
        dia            VARCHAR(2)  PATH '$.dia',
        nombre         VARCHAR(20) PATH '$.nombre',
        horainicio     VARCHAR(2)  PATH '$.horainicio',
        horafin        VARCHAR(2)  PATH '$.horafin',
        intervalo_min  INT         PATH '$.intervalo',
        horasexcluidas VARCHAR(50) PATH '$.horasexcluidas'
     )) j
WHERE a.saas_cia_id = 1
ORDER BY a.medico_id, j.dia;
```

**Q6. Festivos de un año (JSON → filas)**  
`festivos.diasfestivos`.
```sql
SELECT f.anio, j.fecha, j.dia, j.mes
FROM festivos f,
     JSON_TABLE(f.diasfestivos, '$[*]' COLUMNS (
        fecha DATE        PATH '$.fecha',
        dia   VARCHAR(2)  PATH '$.dia',
        mes   VARCHAR(2)  PATH '$.mes'
     )) j
WHERE f.saas_cia_id = 1 AND f.anio = 2026;
```

**Q7. Diagnóstico principal de cada registro de HC de un paciente**  
`mdxs` es catálogo CIE-10 global.
```sql
SELECT h.hcp_id, h.consecutivo, h.fecha, d.coddx, d.nomdx, h.tipodx
FROM hcps h
LEFT JOIN mdxs d ON d.mdx_id = h.mdx_id
WHERE h.paciente_id = 4 AND h.activo = 1
ORDER BY h.fecha DESC;
```

**Q8. Campos diligenciados de la HC (vista aplanada)**  
Siempre con filtro por paciente/HC. En el volcado devuelve 0 filas porque la HC está sin diligenciar.
```sql
SELECT h.hcp_id, h.consecutivo, h.fecha, h.campo, h.desccampo, h.valor
FROM vwm_historia h
WHERE h.paciente_id = 4
  AND h.valor IS NOT NULL AND h.valor <> ''
ORDER BY h.fecha, h.hcp_id, h.secuencia;
```

**Q9. Opciones de lista de un registro de HC**  
Une `hcpdls` con su campo en `hcpds`.
```sql
SELECT d.campo, d.desccampo, l.valormostrar, l.valorlista, l.checkm
FROM hcpdls l
JOIN hcpds d ON d.hcpd_id = l.hcpd_id
WHERE l.hcp_id = 27
ORDER BY d.secuencia, l.hcpdl_id;
```

**Q10. Definición de una plantilla (JSON → filas)**  
Ver §7: lista los 72 campos de OPTOMETRIA en orden.
```sql
SELECT j.secuencia, j.campo, j.desccampo, j.tipocampo, j.requerido
FROM plantillas p,
     JSON_TABLE(p.campos, '$[*]' COLUMNS (
        secuencia VARCHAR(50) PATH '$.secuencia',
        campo     VARCHAR(20) PATH '$.campo',
        desccampo VARCHAR(50) PATH '$.desccampo',
        tipocampo VARCHAR(20) PATH '$.tipocampo',
        requerido VARCHAR(2)  PATH '$.requerido'
     )) j
WHERE p.codplantillahc = 'OPTOMETRIA'
ORDER BY CAST(j.secuencia AS DECIMAL(10,4));
```

**Q11. Buscar diagnósticos CIE-10**  
Prefiere búsquedas por `coddx` (único) o prefijo `LIKE 'texto%'`.
```sql
SELECT mdx_id, coddx, nomdx, sexo, reporteobligatorio
FROM mdxs
WHERE coddx LIKE 'A00%' OR nomdx LIKE '%FIEBRE%'
ORDER BY coddx
LIMIT 20;
```

**Q12. Médicos activos, especialidad y registros médicos**  
`JSON_EXTRACT` sobre `especialidades`.
```sql
SELECT m.medico_id, m.nombre, m.sigla, e.descripcion AS especialidad_principal,
       JSON_EXTRACT(m.especialidades, '$[*].registromedico') AS registros
FROM medicos m
LEFT JOIN mesps e ON e.mesp_id = m.mesp_id
WHERE m.saas_cia_id = 1 AND m.activo = 1;
```

**Q13. Valor de cada servicio por tarifa**  
`valorunitario` incluye IVA; base + IVA suma 1 peso más en 2 filas por redondeo (§12.1).
```sql
SELECT s.codservicio, s.nomservicio, t.codtarifa, t.nomtarifa,
       td.valorunitario, td.porcentajeiva, td.valorunidadbase, td.valorunidadiva
FROM tarifadets td
JOIN tarifas t   ON t.tarifa_id   = td.tarifa_id
JOIN servicios s ON s.servicio_id = td.servicio_id
WHERE t.saas_cia_id = 1
ORDER BY s.codservicio, t.codtarifa;
```

**Q14. Contratos de terceros y servicios pactados**  
Los contratos no tienen `saas_cia_id`: se aíslan por `terceros`.
```sql
SELECT te.razonsocial AS tercero, c.idcontrato, c.descripcion, c.valor AS valor_contrato,
       s.codservicio, s.nomservicio, d.vlrservicio, d.valorbase, d.valoriva
FROM tercnts c
JOIN terceros te   ON te.tercero_id = c.tercero_id
LEFT JOIN tercntdets d ON d.tercnt_id = c.tercnt_id AND d.activo = 1
LEFT JOIN servicios s  ON s.servicio_id = d.servicio_id
WHERE te.saas_cia_id = 1 AND c.activo = 1;
```

**Q15. Terceros por tipo (ej. EPS)**  
Puente `tercerotipos`.
```sql
SELECT t.tercero_id, t.nit, t.razonsocial, t.idsgsss, tt.tipotercero, tt.descripcion
FROM terceros t
JOIN tercerotipos x ON x.tercero_id = t.tercero_id
JOIN tertipos tt    ON tt.tertipo_id = x.tertipo_id
WHERE t.saas_cia_id = 1 AND t.activo = 1 AND tt.tipotercero = 'EPS'
ORDER BY t.razonsocial;
```

**Q16. Signos vitales de un paciente**  
Sin filas en el volcado.
```sql
SELECT s.fechatoma, v.idvariable, v.descvariable, s.valor1, s.valor2, v.unidadmedida
FROM pacsvs s
JOIN vsvitales v ON v.vsvital_id = s.vsvital_id
WHERE s.paciente_id = 4
ORDER BY s.fechatoma DESC, v.idvariable;
```

**Q17. Facturas vigentes con número de ítems**  
Sin filas en el volcado; estructura verificada.
```sql
SELECT f.factura_id, f.numFactura, f.fecha, t.razonsocial AS cliente,
       f.valorbase, f.valoriva, f.valortotal, f.valorpagado, f.valorsaldo, f.anulada,
       COUNT(d.facturad_id) AS items
FROM facturas f
JOIN terceros t        ON t.tercero_id = f.tercero_id
LEFT JOIN facturads d  ON d.factura_id = f.factura_id
WHERE f.saas_cia_id = 1 AND f.anulada = 0
GROUP BY f.factura_id
ORDER BY f.fecha DESC;
```

**Q18. Estado de los consecutivos por sede**  
Solo lectura. **No uses `fn_genconsecutivo` salvo petición expresa del desarrollador** (R5).
```sql
SELECT c.saas_cia_id, s.codsede, c.prefijo, c.consecutivo
FROM consecutivos c
JOIN saas_ciasedes s ON s.saas_ciasede_id = c.saas_ciasede_id
WHERE c.saas_cia_id = 1;
```

**Q19. Leer variables del sistema**  
Recuerda que `codvariable` es único global.
```sql
SELECT codvariable, nomvariable, tipovariable, dato, texto
FROM variables
WHERE saas_cia_id = 1 AND codvariable IN ('MEDICOSISTEMA','PLTANTECEDENTES','@sedeingreso');
```

**Q20. Ciudad → departamento → país**  
Catálogos DANE.
```sql
SELECT c.ciudad_id, c.codciudad, c.nomciudad, d.nomdepartamento, p.nompais
FROM ciudades c
JOIN deptos d  ON d.depto_id = c.depto_id
LEFT JOIN paises p ON p.pais_id = d.pais_id
WHERE c.nomciudad LIKE 'Med%';
```

**Q21. Catálogo de tipos de documento**  
`tgedets` grupo `General`.
```sql
SELECT d.codigo, d.descripcion, d.valor1 AS orden_rips, d.dato1 AS aplica_a
FROM tgedets d
JOIN tges g ON g.tge_id = d.tge_id
WHERE g.tabla = 'General' AND d.campo = 'tipodocumento'
ORDER BY d.descripcion;
```

**Q22. Catálogo de tipos de campo de plantilla**  
`tgedets` grupo 1 (tipos 1–19).
```sql
SELECT d.codigo AS tipocampo, d.descripcion AS control_html
FROM tgedets d
WHERE d.tge_id = 1 AND d.campo = 'tipocampo'
ORDER BY CAST(d.codigo AS UNSIGNED);
```

**Q23. Leer cualquier catálogo de `tgedets` por nombre**  
Cambia el valor de `campo` (ambito, finalidad, tipodeusuario, tipoafiliado, personal_at, estadocivil…). Ver §8.1.
```sql
SELECT d.codigo, d.descripcion
FROM tgedets d
JOIN tges g ON g.tge_id = d.tge_id
WHERE g.tabla = 'General' AND d.campo = 'causaexterna'   -- ambito, finalidad, tipodeusuario, tipoafiliado, personal_at…
ORDER BY d.tgedid;
```

**Escritura segura (patrón).** Alta de paciente (el trigger crea historia y antecedentes):
```sql
START TRANSACTION;
INSERT INTO pacientes (saas_cia_id, saas_ciasede_id, seg_usuario_id, papellido, pnombre, tipodoc, docidpaciente, fechanacimiento, sexo)
VALUES (1, 1, 1, 'APELLIDO', 'NOMBRE', 'CC', '1234567890', '1990-01-31', 'F');
SET @pid = LAST_INSERT_ID();
-- Verificar efectos del trigger antes de confirmar:
SELECT (SELECT COUNT(*) FROM historias     WHERE paciente_id = @pid) AS historias,
       (SELECT COUNT(*) FROM antecedentes  WHERE paciente_id = @pid) AS antecedentes;
COMMIT;  -- o ROLLBACK;
```

**Consecutivos.** Para consultar el estado usa Q18 (solo lectura). `fn_genconsecutivo(cia, sede, prefijo)` **solo se invoca cuando el desarrollador lo solicita expresamente** (R5) porque incrementa el contador de forma persistente; los triggers de `pacientes` y `hcps` ya la usan al insertar.

---

## 12. Calidad de datos y anomalías conocidas

### 12.1 Pendientes vigentes (verificados ✅)
| # | Hallazgo | Impacto / recomendación |
|---|---|---|
| 1 | `sp_creaCamposHC` **no es idempotente**: sobre un registro que ya tiene campos los duplica (`hcpds` de `hcp_id=27`: 72 → 144) | No ejecutarlo sobre HC creadas por `INSERT` (el trigger ya materializa los campos); hacerlo idempotente (`NOT EXISTS`) o eliminarlo. |
| 2 | `sp_creaHistoriaAtecedentes` duplica historia y antecedentes si el paciente ya los tiene (1 → 2) | Validar existencia dentro del procedimiento o antes de llamarlo. |
| 3 | `sp_fill_date_dimension` falla (`ERROR 1136`, 12 valores vs 14 columnas) | **En desuso; se eliminará** (indicación del equipo). `time_dimension` queda sin mecanismo de carga; no la uses. |
| 4 | `consecutivos` **no tiene PK** (solo `UNIQUE (saas_cia_id, saas_ciasede_id, prefijo)`) y `dianresol_id` no tiene FK | Funciona (el `UNIQUE` sobre columnas `NOT NULL` cumple el rol), pero ninguna otra tabla puede referenciarla por FK y algunas herramientas/ORM exigen PK. Valorar una PK compuesta o sustituta, y una FK `consecutivos.dianresol_id → dianresols`. |
| 5 | `fn_genconsecutivo`: política de uso restringida (solo a solicitud) y `consecutivo` es `int` mientras la función devuelve `BIGINT` | Respetar R5; sin riesgo práctico de desbordamiento hasta 2 147 483 647. |
| 6 | `tarifadets` ids 3 y 4: base 37 816 + IVA 7 185 = **45 001** frente a `valorunitario = 45000` (IVA exacto 7 184,03) | Diferencia de 1 peso por redondeo; validar con tolerancia al conciliar. |
| 7 | `OPTOMETRIA` y las listas siguen uniendo por `secuencia`/`campo`; son únicos en el volcado pero **sin restricción** que lo garantice | No usarlos como clave sin validar unicidad al editar plantillas. |
| 8 | `medages.dias` y `plantillas.propiedadesadi` (JSON) **sin CHECK**; las otras 6 columnas JSON sí lo tienen | Validar con `JSON_VALID` antes de escribir. |
| 9 | Sin FK desde las tablas operativas hacia `tgedets` | Validar códigos en la aplicación (§12.4). |
| 10 | Nombres heredados inconsistentes: `tercnts.tar_id`, `tercid`, `user_id`, `fac_id`, `seg_usuaroalta_id`, `encamezado3`, `nunFacturaDian`, `citas.numfactura` (vs `facturas.numFactura`) | No «corregirlos» en el SQL (R9). |
| 11 | 13 columnas siguen en `latin1` (6 en `seg_usuarios`, 2 en `terceros`, 5 en `tertipos`); `dianresols` es la única tabla con auditoría `datetime` | Evitar caracteres fuera de latin1 en ellas; homogeneizar si se desea. |
| 12 | 22 columnas `*_id` sin FK (incluye `consecutivos.dianresol_id`, nueva) | Ver 12.4. |

### 12.2 FKs sin declarar (columnas `*_id` sin `FOREIGN KEY`) ✅
`antvalorlistas.antecedente_id` · `atdsdets.servicio_id` · `consecutivos.dianresol_id` (nueva) · `cajaaps.user_id, saas_ciasede_id` · `cajaccs.saas_cia_id` · `cajarcs.saas_ciasede_id, user_id` · `cajas.saas_cia_id` · `cajeros.user_id` · `citas.factura_id` · `gddocs.saas_cia_id, seg_usuaroalta_id` · `impuestos.seg_usuario_id` · `incs.saas_cia_id` · `renrafs.tipo_id` · `rens.fac_id` · `saas_cueusus.user_id` · `tercnts.tar_id, cfa_id` · `transacciones.saas_cia_id, seg_usuario_id`. Tampoco hay FK desde las tablas operativas hacia `tgedets` (los códigos son por convención).

### 12.3 Coherencia de los datos de ejemplo con los catálogos de `tgedets` ✅
En la revisión 3 **todas** las columnas con catálogo que tienen datos usan códigos válidos (comprobado): `citas.tiposolicitud = '1'`, `pacientes.estadocivil ∈ {C,S}`, `tipozona = U`, `tipoafiliado = C`, `grupoetnico = 6`, `gruposanguineo = O+`, `sexo ∈ {M,F}`, `tipodoc = CC`, `tercnts.tipocontrato = E`, `hcps.tipodx = 1`, `finalidad = 1`, `causaexterna = 13`, `medicos.tipo = Medico`. Las diferencias de la revisión 2 están en 12.2. Como no hay FK, la integridad por código depende de la aplicación o de una validación previa.

## 13. Alcance del volcado y límites del conocimiento

- **Catálogos completos:** la revisión 3 trae `tgedets` (218), `ciudades` (1 122), `deptos` (33), `paises` (240), `mesps` (75), `ocups` (107), `mdxs` (12 417) y `unidades` (21). No hay catálogos truncados. (Las cifras `~` de HeidiSQL son estimaciones del motor y pueden diferir de las filas reales, p. ej. `mdxs` ~12 041 frente a 12 417.)
- **Sin datos** en facturación, caja, RIPS, órdenes, incapacidades, signos vitales, documentos, eventos, contratos de copago, tablas SaaS de planes/monedas, etc. Su semántica está inferida del esquema (🔎).
- **Los campos clínicos están vacíos:** el único registro de HC (`hcps.hcp_id=27`) y su `hcpds` son esqueletos sin diligenciar.
- Los datos parecen de **prueba/desarrollo** (pacientes con `obs='Paciente de pruebas'`, compañía «WWWWW», usuario «eee»). No extrapolar como estadística real.
- **No incluye:** usuarios/privilegios de BD, `DEFINER` reales (la vista usa `SQL SECURITY DEFINER` con definer no listado), eventos programados ni el código de la aplicación. Los catálogos RIPS básicos (ámbito, finalidad, causa externa, tipo de usuario…) **sí** están en `tgedets`; no así CUPS, DANE ni países completos.
- Las fechas de los datos van de **2020-12** a **2026-11** (altas y pruebas).

---

## 14. Glosario del dominio

| Término | Significado |
|---|---|
| **IPS** | Institución Prestadora de Servicios de Salud (el cliente final del software) |
| **EPS / aseguradora** | Entidad pagadora; se modela como *tercero* con contrato |
| **SGSSS** | Sistema General de Seguridad Social en Salud (Colombia) |
| **HC** | Historia clínica |
| **RIPS** | Registro Individual de Prestación de Servicios de Salud: archivos de reporte al pagador (AF facturas, AD resumen, US usuarios, AN recién nacidos, AC consultas, AP procedimientos, AM medicamentos, AT otros) |
| **CIE-10** | Clasificación Internacional de Enfermedades, 10.ª revisión (`mdxs`) |
| **CUPS** | Clasificación Única de Procedimientos en Salud (probable origen de `servicios.codservicio`) 🔎 |
| **DANE / DIVIPOLA** | Códigos oficiales de departamento (2 dígitos) y municipio (5 dígitos) |
| **DIAN** | Autoridad tributaria; autoriza la numeración de facturas (`dianresols`) |
| **PYP** | Promoción y prevención |
| **Copago / cuota moderadora** | Valores que paga el usuario según nivel/régimen (`tercops`, `citas.vlrcopago/vlrcuotamo`) |
| **Ámbito** | Lugar de atención (ambulatorio, hospitalario, urgencias); variable `@ambitoCE` = consulta externa |
| **Finalidad / causa externa** | Códigos RIPS de propósito de la atención y origen del evento |
| **Capitado** | Contrato con pago fijo por población (`rens.capitado`) |
| **Tenant** | Compañía (`saas_cia`) cuyos datos deben permanecer aislados |

---

## Apéndice A — FKs con `ON DELETE CASCADE`
| Hija | Padre | Efecto |
|---|---|---|
| `antcampos.antecedente_id` | `antecedentes.antecedente_id` | Borrar el padre borra la hija |
| `antvalorlistas.antcampo_id` | `antcampos.antcampo_id` | Borrar el padre borra la hija |
| `cajarcds.cajarc_id` | `cajarcs.cajarc_id` | Borrar el padre borra la hija |
| `facturads.factura_id` | `facturas.factura_id` | Borrar el padre borra la hija |
| `gddocds.gddoc_id` | `gddocs.gddoc_id` | Borrar el padre borra la hija |
| `hcpdls.hcpd_id` | `hcpds.hcpd_id` | Borrar el padre borra la hija |
| `hcpds.hcp_id` | `hcps.hcp_id` | Borrar el padre borra la hija |
| `medages.medico_id` | `medicos.medico_id` | Borrar el padre borra la hija |
| `medmdxs.medico_id` | `medicos.medico_id` | Borrar el padre borra la hija |
| `medsers.medico_id` | `medicos.medico_id` | Borrar el padre borra la hija |
| `omeds.ome_id` | `omes.ome_id` | Borrar el padre borra la hija |
| `plantillasers.plantilla_id` | `plantillas.plantilla_id` | Borrar el padre borra la hija |
| `rends.ren_id` | `rens.ren_id` | Borrar el padre borra la hija |
| `renrads.ren_id` | `rens.ren_id` | Borrar el padre borra la hija |
| `renrafs.ren_id` | `rens.ren_id` | Borrar el padre borra la hija |
| `renrans.ren_id` | `rens.ren_id` | Borrar el padre borra la hija |
| `renrs.ren_id` | `rens.ren_id` | Borrar el padre borra la hija |
| `renrusrs.ren_id` | `rens.ren_id` | Borrar el padre borra la hija |
| `saas_ciasedes.saas_cia_id` | `saas_cias.saas_cia_id` | Borrar el padre borra la hija |
| `saas_cueusus.saas_cuenta_id` | `saas_cuentas.saas_cuenta_id` | Borrar el padre borra la hija |
| `saas_plndets.saas_plan_id` | `saas_planes.saas_plan_id` | Borrar el padre borra la hija |
| `sernotas.servicio_id` | `servicios.servicio_id` | Borrar el padre borra la hija |
| `tarifadets.tarifa_id` | `tarifas.tarifa_id` | Borrar el padre borra la hija |
| `tercerotipos.tercero_id` | `terceros.tercero_id` | Borrar el padre borra la hija |
| `tercntdets.tercnt_id` | `tercnts.tercnt_id` | Borrar el padre borra la hija |
| `tercops.tercnt_id` | `tercnts.tercnt_id` | Borrar el padre borra la hija |
| `tereves.tercero_id` | `terceros.tercero_id` | Borrar el padre borra la hija |
| `seg_menu_permission.seg_role_id` | `seg_roles.seg_role_id` | Borrar el padre borra la hija |
| `seg_menu_permission.seg_menu_id` | `seg_menus.seg_menu_id` | Borrar el padre borra la hija |
| `seg_usuarios_roles.seg_role_id` | `seg_roles.seg_role_id` | Borrar el padre borra la hija |
| `seg_usuarios_roles.seg_usuario_id` | `seg_usuarios.seg_usuario_id` | Borrar el padre borra la hija |
