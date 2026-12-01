# Preferencias de código:

## Preferencias Generales de código

- Prioriza simplicidad: código fácil de leer, funciones pequeñas, sin duplicación (DRY).
- No añadas `Dependencias Externas`. Excepto si es estrictamente necesario para el correcto funcionamiento del proyecto o las que el usuario autorice.
- El código `HTML` debe ser semántico.
- El código `HTML` y el Código `Javascript` deben estar el archivos separados siempre que sea posible.  `NO` realices mesclas de código `HTML` y `Javascript` a menos que sea útil y además necesario.
- No uses alert, confirm, prompt, todo el feedback debe ser visual en el DOM.
- No uses `innerHTML`, todo el contenido debe ser insertado con `appendChild`, o previamente creando un elemento con `document.createElement`.
- Debes prevenir el default de los eventos en `submits` o `clicks`.
- Código en inglés (nombres de variables, funciones, clases, todo).
- Todos los textos visibles y de Interfaz Gráfica de Usuarios, deben estar en Español.
- Comentarios en español y sólo cuando aporten valor.  El código debe ser auto-documentado en lo posible.
- Sin magia: evita expresiones crípticas o complejas, prioriza claridad ante todo.
- Buenas prácticas de `Seguridad` cuando corresponda.
- Sanitiza entradas de datos.
- Protege y enmascara datos sensibles como números documento, teléfono, correo y demás datos que sean considerados sensibles y deban ser protegidos.
- Guarda en Memoria Caché los resultados cuando sea posible y necesario.
- Crea `Componentes Reutilizables` para cualquier elemento que se repita.
- Sigue principios SOLID donde aplique.
- Incluye la navegación por teclado.

## Preferencias de código específicas de Javascript

- Utiliza Javascript moderno.
- Utiliza `const` siempre que sea posible.
- Utiliza `let` cuando sea necesario.
- Prioriza `functions` y `arrows functions`.

## Preferencias de código específicas de PHP

- Usa las funciones nativas `password_hash()` y `password_verify()`, con `Argon2id` como algoritmo preferido, para guardar y verificar los campos password en `seg_usuarios.password` y `saas_cuentas.password`.