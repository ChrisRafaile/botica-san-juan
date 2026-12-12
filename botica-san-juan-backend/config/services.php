<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    /* El paquete resend-laravel lee primero config('resend.api_key') y cae a
       esta entrada. Se apunta a la MISMA variable para que no existan dos
       nombres distintos para la misma clave: con dos nombres, definir el que
       no se lee da un fallo que parece de red y es de configuracion. */
    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Acceso con Google (OAuth 2.0)
    |--------------------------------------------------------------------------
    |
    | `redirect` tiene que coincidir EXACTAMENTE con uno de los «URI de
    | redireccionamiento autorizados» del cliente de OAuth en Google Cloud
    | Console: Google compara la cadena completa, sin tolerancia. Una barra de
    | más al final, `localhost` donde se registró `127.0.0.1`, o http donde se
    | registró https, y la respuesta es redirect_uri_mismatch.
    |
    | Apunta a la API, no al portal: es la API la que tiene el secreto del
    | cliente y la que puede canjear el código por el perfil.
    |
    | Ver docs/GOOGLE-OAUTH.md para los valores de cada entorno.
    |
    */
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
     |--------------------------------------------------------------------------
     | Izipay (plataforma Lyra / micuentaweb)
     |--------------------------------------------------------------------------
     |
     | 'mode' = 'simulado' resuelve las operaciones localmente y permite probar
     | el flujo completo sin credenciales; 'api' invoca al proveedor real.
     |
     | Se manejan DOS claves de firma distintas, tal como exige la plataforma:
     |   - sha256_key: valida el 'kr-hash' que devuelve el navegador.
     |   - password:   valida el 'kr-hash' de la notificacion servidor a
     |                 servidor (IPN).
     |
     | Ninguna de las dos sale nunca del backend. Solo 'public_key' se entrega
     | al frontend.
     */
    'izipay' => [
        'mode' => env('IZIPAY_MODE', 'simulado'),
        'base_url' => env('IZIPAY_BASE_URL', 'https://api.micuentaweb.pe'),
        'username' => env('IZIPAY_USERNAME'),
        'password' => env('IZIPAY_PASSWORD'),
        'public_key' => env('IZIPAY_PUBLIC_KEY'),
        'sha256_key' => env('IZIPAY_SHA256_KEY'),
        'webhook_path' => env('IZIPAY_WEBHOOK_PATH', 'cambia-este-segmento-secreto'),
        // URL completa de notificacion que se envia en cada operacion
        // (campo ipnTargetUrl, maximo 255 caracteres). Incluye el segmento
        // secreto, de modo que el punto de entrada no sea adivinable.
        'ipn_url' => env('IZIPAY_IPN_URL'),
        // Dominio desde el que el navegador carga el cliente JavaScript y el
        // tema del formulario embebido. Es publico por naturaleza: no es una
        // credencial, solo la ubicacion de un recurso estatico.
        'client_url' => env('IZIPAY_CLIENT_URL', 'https://static.micuentaweb.pe'),
        // Tema visual del formulario. La plataforma publica varios; el par
        // hoja de estilos + script debe corresponder al mismo tema.
        'client_theme' => env('IZIPAY_CLIENT_THEME', 'neon'),
        'currency' => env('IZIPAY_CURRENCY', 'PEN'),
        'timeout' => env('IZIPAY_TIMEOUT', 20),
    ],

    /* Avisos de Yape y Plin que reenvía el celular de la botica (MacroDroid)
       a POST /api/webhooks/pagos-moviles. El secreto viaja en la cabecera
       X-Webhook-Token. Sin secreto configurado el webhook rechaza todo: nunca
       se acepta una notificación sin autenticar. */
    'pagos_moviles' => [
        'webhook_secret' => env('PAGOS_MOVILES_WEBHOOK_SECRET'),
        // Ventana que el POS mira para ofrecer pagos recién llegados.
        'ventana_minutos' => (int) env('PAGOS_MOVILES_VENTANA_MINUTOS', 15),
    ],

    /* Consulta de DNI (RENIEC) y RUC (SUNAT) para autocompletar clientes.
       Decolecta es el servicio que antes se llamaba apis.net.pe; el token se
       genera en decolecta.com/profile. Sin token la consulta responde 503 y
       el cliente se digita a mano. Ver App\Services\ConsultaDocumentos. */
    'decolecta' => [
        'token' => env('DECOLECTA_TOKEN'),
        'url' => env('DECOLECTA_URL', 'https://api.decolecta.com'),
        'timeout' => (int) env('DECOLECTA_TIMEOUT', 8),
    ],

    'sunat' => [
        /* simulado | beta | produccion | api (historico). `base_url` es la del
           microservicio OSE-Greenter, nunca la de SUNAT. Ver SunatClient. */
        'mode' => env('SUNAT_MODE', 'simulado'),
        /* Solo en modo simulado: porcentaje de comprobantes que se rechazan al azar. */
        'tasa_rechazo_simulado' => (int) env('SUNAT_TASA_RECHAZO_SIMULADO', 12),
        'base_url' => env('SUNAT_BASE_URL'),
        'token' => env('SUNAT_TOKEN'),
        /* 30 s: el firmante vive en el plan gratuito de Render y se duerme.
           Un arranque en frío más la firma con la SUNAT beta llegó a 29 s y,
           con el tope anterior de 20 s, la B001-14 quedó pendiente aunque el
           microservicio sí respondió. La caja ya espera 60 s (offline.ts). */
        'timeout' => env('SUNAT_TIMEOUT', 30),
        'connect_timeout' => env('SUNAT_CONNECT_TIMEOUT', 30),

        /* Credenciales del emisor para el envio directo. El usuario tiene que
           ser SECUNDARIO: con el principal el servicio rechaza la peticion
           por politica. Ver app/Services/Sunat/CredencialesSunat.php. */
        'sol_usuario' => env('SUNAT_SOL_USUARIO'),
        'sol_clave' => env('SUNAT_SOL_CLAVE'),

        /* Endpoint del servicio. En beta se puede probar el empaquetado
           completo sin certificado; produccion exige firma digital. */
        'endpoint' => env(
            'SUNAT_ENDPOINT',
            'https://e-beta.sunat.gob.pe/ol-ti-itcpfegem-beta/billService'
        ),
    ],

];
