# Recuperación local del catálogo tras pérdida del historial

Paz y Salvo conserva la autoridad sobre sus roles y permisos. La recuperación consulta
`GET /api/integrations/v1/applications/pazysalvo/roles` mediante `AaudOauthClient`,
con el token Client Credentials y la configuración `aaud-oauth` existentes. No requiere
Docker, acceso a la base de AAUD AUTH, credenciales SQL ni nuevos scopes o dependencias.
El comando continúa limitado a `local/testing`; no cambia OIDC, sesiones ni la entrega de accesos.

## Contrato verificado

Contrato contrastado con [AAUD AUTH PR #17](https://github.com/yonielvegas/aaud-oauth/pull/17),
commit fusionado `793779d7859ae5fb12cf870e37f094a3275983c1`, servicio
`portal/app/Services/ApplicationManagedAccess.php::readCatalog`, controlador, rutas y pruebas.
El despliegue productivo fue informado por el solicitante; esta tarea no accede a producción.

- Bearer técnico con `roles.write`, misma aplicación y registro técnico activos.
- Respuesta 200: `data: {application_code, version, initialized, roles_synced_at, roles}`.
- Roles completos, incluidos inactivos e históricos: `code`, `name`, `description`, `active`,
  `deleted_at_source`. El GET no pagina ni limita el historial a 1000 filas.
- Nunca inicializado: versión 0, initialized=false, fecha null, roles vacíos. Un catálogo
  inicializado vacío tiene versión positiva, initialized=true y fecha persistida ISO 8601 UTC.
- Versión y roles pertenecen a una misma vista del receptor. No reserva una versión ni acredita
  el UUID de una operación anterior. `roles_synced_at` no es la fecha de observación local.
- 401/403, 429, 503, timeout, fallos de conexión, redirecciones y respuestas inválidas detienen
  la lectura. Nunca se interpretan como catálogo vacío o versión cero.

`RemoteRoleCatalog` valida aplicación, tipos, rango de versión, coherencia de inicialización,
fecha, códigos únicos y estados. Solo los roles `deleted_at_source=true` se excluyen al
comparar con el catálogo local; los inactivos siguen formando parte de él. La lectura no
crea ni modifica roles locales. TLS, CA, timeouts, rechazo de redirecciones y saneamiento de
errores se reutilizan del cliente técnico. No se almacenan tokens en la evidencia.

La API no devuelve conteos de asignaciones. El plan declara `remote_assignment_counts_available=false` y muestra las omisiones completas sin
inventar esos conteos ni afirmar que no existen concesiones. Aprobar una omisión autoriza
sus efectos conforme al PUT existente: desactivar/eliminar en origen ese rol y retirar sus
asignaciones en esta aplicación. El operador debe revisar esas omisiones explícitamente.

## Previsualización y aprobación

Con `AAUD_OAUTH_ENABLED=true` y configuración técnica del entorno local:

```bash
php artisan aaud-oauth:recover-catalog --expect-version=2
```

Realiza la petición de token y el GET autenticado, además de SELECT locales. No envía PUT,
no prepara operaciones ni persiste observaciones. Muestra catálogo local, versión remota y
candidata, roles omitidos y UUID/versión/hash de accesos detenidos; genera `approval_hash`.
El valor 2 es un ejemplo: indicar la versión esperada real, incluyendo 0 si nunca se inicializó.
No reutilizar hashes o evidencia de incidentes anteriores.

Tras revisar y aprobar los efectos exactos, con integración automática habilitada:

```bash
php artisan aaud-oauth:recover-catalog --expect-version=2 --approved-by=ID_ADMIN --plan=SHA256_APROBADO --execute
```

Se exige administrador local activo con permiso de gestión de usuarios. Flujo:

1. Repite el GET fuera de transacción y comprueba versión, catálogo y hash del plan aprobado.
2. Bajo la transacción administrativa comprueba nuevamente los roles locales y exige historial
   local inicial vacío, sin reservas ni operaciones pendientes/inciertas. No sustituye una
   operación anterior por observar contenido coincidente.
3. Registra la observación HTTP completa y su aprobación en AuditLogger/CatalogOutbox.
   `observed_at` es la hora local de recepción, con vigencia de 30 segundos al reconciliar;
   la fuente es `aaud_roles_api`. No fabrica un recibo ni `last_confirmed_at`.
4. Si el catálogo coincide, usa esa evidencia separada sin crear una operación. Si difiere,
   reserva versión observada + 1 mediante el Outbox existente, con UUID, payload y hash durables.
   Un origen sin inicializar se publica en versión 1. El agotamiento del rango bloquea la preparación.
5. Tras commit, entrega mediante el PUT existente. 409 o timeout conservan la operación y
   detienen la recuperación de accesos. No incrementa versiones a ciegas para eludir conflictos.
6. Repite el GET: versión y catálogo deben coincidir con lo aprobado antes de reanudar accesos.
7. Reanuda solo targets needs_review con operación pending, cero intentos, sin recibo,
   incertidumbre, error, concesión o revocación pendiente. Verifica hash, estado deseado y rol.
   Conserva UUID, versión, payload y hash del acceso; usa AccessDelivery y sus garantías actuales.

El resultado JSON separa versión del catálogo y sincronización actual de cada target.
Un target false requiere revisar el error persistido.

## Entrega posterior por scheduler

Si la entrega queda incierta, conservar su UUID/payload y usar las reglas existentes de
reintento/reconciliación; nunca volver a inicializar para sustituirla. Cuando el catálogo
esté realmente confirmado, generar otro plan con su versión real. Para reanudar únicamente
el acceso pendiente conservado:

```bash
php artisan aaud-oauth:recover-catalog --expect-version=3
php artisan aaud-oauth:recover-catalog --expect-version=3 --approved-by=ID_ADMIN --plan=NUEVO_SHA256 --execute --resume-target=ID_USUARIO
```

No desbloquea operaciones failed/uncertain/processing ni abandona revocaciones pendientes.
Las observaciones auditadas antiguas siguen siendo legibles: no se eliminan tablas ni historia.

## Validación local

`RoleCatalogReadTest` cubre transporte/autenticación, estados vacíos, roles activos/inactivos/
eliminados, historial completo, errores y respuestas inválidas. `CatalogRecoveryTest` prueba
recuperación por igualdad/diferencia, versión 0, cambio de plan, permisos, fallos, inmutabilidad
y rechazo de operaciones inciertas. Las regresiones de Outbox, accesos, OIDC y sesiones se
verifican con HTTP simulado y PostgreSQL temporal exclusivo terminado en `_testing`.

Validación del cambio: **582 pruebas, 5.367 aserciones**, aprobadas; incluye las 40 pruebas
del GET y 18 de recuperación. Pint, lint PHP, `git diff --check` y compilación Vite aprobados.
Selección ejecutada: `tests/Unit/Integrations/AaudOauth`, `tests/Feature/Integrations/AaudOauth`,
`tests/Feature/Oidc`, `SessionSecurityTest` y `LocalLoginPolicyTest`. Base temporal
`pazsalvo_catalog_api_testing`, sin conexiones al SSO real ni a producción.
