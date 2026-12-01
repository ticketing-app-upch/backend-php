# HU-32: integración de login con reCAPTCHA v2

`POST /api/auth/login` con `Content-Type: application/json` exige ahora `recaptchaToken`:

```json
{
  "email": "usuario@example.com",
  "password": "contraseña-de-ejemplo",
  "recaptchaToken": "token-generado-por-el-widget"
}
```

El token es transitorio. Laravel lo verifica con Google antes de validar las credenciales y no lo incorpora al JWT ni al usuario devuelto. Los demás campos admitidos por el login conservan su comportamiento.

| Caso | HTTP | Respuesta |
|---|---:|---|
| Token ausente, mal formado o rechazado por Google, incluido vencido/reutilizado | 400 | `{"message":"Verificación reCAPTCHA no válida. Inténtalo de nuevo"}` |
| Google inaccesible, error HTTP o respuesta incompleta/ambigua; clave secreta ausente o rechazada | 503 | `{"message":"No pudimos validar el reCAPTCHA. Inténtalo en unos minutos"}` |
| CAPTCHA válido y credenciales incorrectas | 401 | Se conserva `{"message":"Credenciales inválidas."}` |
| CAPTCHA válido y cuenta inactiva con contraseña correcta | 403 | Se conserva el mensaje de desactivación actual |
| CAPTCHA y credenciales válidos | 200 | Se conserva `{ "token": "...", "user": { ... "role": "CLIENT|ORGANIZER|ADMIN" } }` |

Después de cualquier intento fallido, Angular debe limpiar el token y pedir al usuario que resuelva nuevamente el widget, también al vencer el token. Google permite verificarlo una sola vez y su vigencia es de dos minutos. La integración visual del widget en español, su ubicación, el botón deshabilitado, el reinicio, y la redirección por rol corresponden al equipo frontend. Angular utiliza únicamente la clave pública del sitio; la clave secreta vive en PHP.

## Configuración privada

Configurar `RECAPTCHA_SECRET_KEY` en el entorno privado del backend, con una clave v2 para el ambiente correspondiente. En Google reCAPTCHA Admin, mantener habilitada la validación de dominios y registrar los dominios desde los que se resuelve el widget. Para desarrollo local, usar una clave separada con `localhost` autorizado; no usar la clave de producción como clave de pruebas. Esta implementación confía en la validación de dominios de Google y exige que su respuesta válida incluya `hostname` y `challenge_ts`; no mantiene una lista local de hosts. Si se desactiva la validación de dominios en Google, debe incorporarse una validación propia antes de usar esa configuración.

Compose carga `.env` mediante `env_file` para `app` (`ticketing_backend`). Tras añadir la variable privada, recrear solo `app` con `docker compose up -d --no-deps --force-recreate app` y ejecutar `docker compose exec app php artisan config:clear` (o regenerar `config:cache` si el ambiente usa caché). No sobrescribir `.env` ni las claves existentes. Las pruebas usan una clave ficticia en configuración y `Http::fake`; no requieren Google ni claves reales.

## Coordinación de despliegue

Al integrar este backend, el login empieza a exigir `recaptchaToken` incluso para llamadas directas a la API. Coordinar el despliegue con el equipo frontend para que el login Angular actual no quede bloqueado por omitirlo. Queda pendiente la comprobación real con Google y dominios autorizados de cada ambiente.

Fuentes oficiales: [verificación](https://developers.google.com/recaptcha/docs/verify), [validación de dominios](https://developers.google.com/recaptcha/docs/domain_validation).
