<?php

/*
 * Fotos de productos subidas desde el panel.
 *
 * En Render el disco del contenedor es efímero: lo que se guarda en
 * storage/app/public desaparece en cada despliegue y el producto queda
 * apuntando a un archivo que ya no existe. Por eso, si hay un bucket
 * configurado, las fotos van a Cloudflare R2 (o a S3) y en la base se guarda su
 * URL pública absoluta. Sin bucket se usa el disco `public` de siempre, que
 * basta en desarrollo.
 *
 * R2 necesita además R2_PUBLIC_URL (dominio propio o r2.dev del bucket): sin
 * ella el SDK devolvería la URL privada de la API, que el navegador no puede
 * abrir, así que se prefiere seguir en local antes que guardar URLs rotas.
 */
$usaR2 = filled(env('R2_BUCKET')) && filled(env('R2_PUBLIC_URL'));
$usaS3 = ! $usaR2 && filled(env('AWS_BUCKET'));
$endpointR2 = env('R2_ENDPOINT') ?: (filled(env('R2_ACCOUNT_ID'))
    ? 'https://'.env('R2_ACCOUNT_ID').'.r2.cloudflarestorage.com'
    : null);

return [

    /*
    | Disco donde ProductoController guarda las fotos subidas. Lo lee
    | App\Services\Catalogo\AlmacenImagenesProductos; las fotos versionadas del
    | catálogo siguen en el disco `public` (viajan dentro de la imagen Docker).
    */
    'disco_imagenes_productos' => $usaR2 || $usaS3 ? 'productos_nube' : 'public',

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

        /*
        | Sin 'visibility': R2 no admite ACL por objeto y los buckets S3 nuevos
        | las traen desactivadas; mandar `x-amz-acl` haría fallar la subida. La
        | lectura pública se configura en el bucket (dominio público en R2,
        | política de bucket en S3). 'throw' => true para que una subida fallida
        | sea un error visible y no una ruta vacía guardada en el producto.
        */
        'productos_nube' => $usaR2 ? [
            'driver' => 's3',
            'key' => env('R2_ACCESS_KEY_ID'),
            'secret' => env('R2_SECRET_ACCESS_KEY'),
            'region' => env('R2_REGION', 'auto'),
            'bucket' => env('R2_BUCKET'),
            'endpoint' => $endpointR2,
            'url' => rtrim((string) env('R2_PUBLIC_URL'), '/'),
            // R2 acepta ambos estilos; con path-style no hace falta DNS por bucket.
            'use_path_style_endpoint' => (bool) env('R2_USE_PATH_STYLE_ENDPOINT', true),
            'throw' => true,
            'report' => true,
        ] : [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => (bool) env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => true,
            'report' => true,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
