<?php

use Dedoc\Scramble\Http\Middleware\RestrictedDocsAccess;

return [
    /*
     * Which routes to document. String or array form; use Scramble::routes() for custom selection.
     *
     * 'api_path' => [
     *     'include' => 'api',
     *     'exclude' => ['api/internal'],
     * ],
     *
     * Without *, patterns match path segments (api matches api and api/users, not apiary).
     * With *, Str::is is used (e.g. api/v*).
     *
     * One static include → default server is /{include} and paths are stripped (/users).
     * Multiple includes or wildcards → server defaults to / and paths stay full (/api/users).
     * Override with `servers`, or use Scramble::registerApi() for separate bases.
     */
    'api_path' => 'api',

    /*
     * Your API domain. By default, app domain is used. This is also a part of the default API routes
     * matcher, so when implementing your own, make sure you use this config if needed.
     */
    'api_domain' => null,

    /*
     * The path where your OpenAPI specification will be exported.
     */
    /* Se exporta a la carpeta docs/ del repositorio —donde vive el resto de
       la documentación— y con el nombre que esperan las herramientas de
       visualización (jsoncrack y similares), en lugar de dejar un api.json
       suelto en la raíz del backend.

       Se resuelve con base_path() y no con una ruta relativa, porque una ruta
       relativa se interpreta contra el directorio desde el que se invoca el
       comando y escribiría el archivo en otro sitio según quién lo ejecute. */
    'export_path' => base_path('../docs/openapi.json'),

    /*
     * Cache configuration for the generated OpenAPI document.
     *
     * Use `scramble:cache` to warm the cache and `scramble:clear` to invalidate it.
     */
    'cache' => [
        'key' => 'scramble.openapi',
        'store' => 'file',
    ],

    'info' => [
        /*
         * API version.
         */
        'version' => env('API_VERSION', '0.10.0'),

        /*
         * Description rendered on the home page of the API documentation (`/docs/api`).
         */
        'description' => '',
    ],

    'ui' => [
        'title' => null,
    ],

    /*
     * Load Scramble's development tools on documentation pages. An explicit
     * SCRAMBLE_DEV_TOOLS value takes precedence over APP_DEBUG.
     */
    'dev_tools' => [
        'enabled' => env('SCRAMBLE_DEV_TOOLS', env('APP_DEBUG', false)),
    ],

    'renderer' => 'elements',

    'renderers' => [
        /*
         * Stoplight Elements config options: https://docs.stoplight.io/docs/elements/b074dc47b2826-elements-configuration-options
         */
        'elements' => [
            'view' => 'scramble::docs',
            'theme' => 'light',
            'hideTryIt' => false,
            'hideSchemas' => false,
            'logo' => '',
            'tryItCredentialsPolicy' => 'include',
            'layout' => 'responsive',
            'router' => 'hash',
        ],
        /*
         * Scalar API reference config options: https://scalar.com/products/api-references/configuration
         */
        'scalar' => [
            'view' => 'scramble::scalar',
            'cdn' => 'https://cdn.jsdelivr.net/npm/@scalar/api-reference',
            'theme' => 'laravel',
            'proxyUrl' => 'https://proxy.scalar.com',
            'darkMode' => false,
            'showDeveloperTools' => 'never',
            'agent' => ['disabled' => true],
            'credentials' => 'include',
        ],
    ],

    /*
     * The list of servers of the API. By default, when `null`, server URL will be created from
     * `scramble.api_path` and `scramble.api_domain` config variables. When providing an array, you
     * will need to specify the local server URL manually (if needed).
     *
     * Example of non-default config (final URLs are generated using Laravel `url` helper):
     *
     * ```php
     * 'servers' => [
     *     'Live' => 'api',
     *     'Prod' => 'https://scramble.dedoc.co/api',
     * ],
     * ```
     */
    'servers' => null,

    /**
     * Determines how Scramble stores the descriptions of enum cases.
     * Available options:
     * - 'description' – Case descriptions are stored as the enum schema's description using table formatting.
     * - 'extension' – Case descriptions are stored in the `x-enumDescriptions` enum schema extension.
     *
     *    @see https://redocly.com/docs-legacy/api-reference-docs/specification-extensions/x-enum-descriptions
     * - false - Case descriptions are ignored.
     */
    'enum_cases_description_strategy' => 'description',

    /**
     * Determines how Scramble stores the names of enum cases.
     * Available options:
     * - 'names' – Case names are stored in the `x-enumNames` enum schema extension.
     * - 'varnames' - Case names are stored in the `x-enum-varnames` enum schema extension.
     * - false - Case names are not stored.
     */
    'enum_cases_names_strategy' => false,

    /**
     * When Scramble encounters deep objects in query parameters, it flattens the parameters so the generated
     * OpenAPI document correctly describes the API. Flattening deep query parameters is relevant until
     * OpenAPI 3.2 is released and query string structure can be described properly.
     *
     * For example, this nested validation rule describes the object with `bar` property:
     * `['foo.bar' => ['required', 'int']]`.
     *
     * When `flatten_deep_query_parameters` is `true`, Scramble will document the parameter like so:
     * `{"name":"foo[bar]", "schema":{"type":"int"}, "required":true}`.
     *
     * When `flatten_deep_query_parameters` is `false`, Scramble will document the parameter like so:
     *  `{"name":"foo", "schema": {"type":"object", "properties":{"bar":{"type": "int"}}, "required": ["bar"]}, "required":true}`.
     */
    'flatten_deep_query_parameters' => true,

    'middleware' => [
        'web',
        RestrictedDocsAccess::class,
    ],

    /*
     | ¿La documentación interactiva es pública?
     |--------------------------------------------------------------------------
     |
     | `RestrictedDocsAccess` deja pasar siempre en `local`; fuera de ahí
     | consulta la autorización `viewApiDocs`, que AppServiceProvider resuelve
     | con este valor. En falso, /docs/api y /docs/v1 responden 403.
     |
     | EL VALOR POR OMISIÓN ES `true`, Y ES UNA DECISIÓN
     |
     | Lo normal sería cerrar por omisión y abrir donde haga falta. Aquí es al
     | revés porque el objetivo declarado de este servicio es que otros
     | proyectos lo consuman, y una API que no se puede leer no se puede
     | consumir. Con el valor por omisión en falso, publicar la documentación
     | dependía de acordarse de declarar una variable en el panel del
     | proveedor; es decir, lo más probable era que siguiera cerrada.
     |
     | Para cerrarla basta declarar `SCRAMBLE_DOCUMENTACION_PUBLICA=false`.
     | El ayudante `env()` convierte esa cadena en el booleano, así que la
     | variable funciona tal cual se escribe en el `.env`.
     |
     | QUÉ SE ACEPTA AL ABRIRLA
     |
     | No abre ningún endpoint: lo que exige token lo sigue exigiendo. Lo que
     | sí hace es enseñar el mapa completo de rutas, administración incluida.
     | Eso no es una vulnerabilidad, pero sí le ahorra trabajo a quien quiera
     | buscar una. Es el intercambio que se acepta aquí, a propósito y por
     | escrito.
     |
     | Ver app/Providers/AppServiceProvider.php::decidirQuienVeLaDocumentacion.
     */
    'documentacion_publica' => (bool) env('SCRAMBLE_DOCUMENTACION_PUBLICA', true),

    'extensions' => [],

    /*
     * Automatically document API security (OpenAPI `security` / `securitySchemes`) based on route
     * middleware.
     *
     * Disabled by default. Uncomment the line below to enable `MiddlewareAuthSecurityStrategy`.
     * When at least one documented route uses middleware matching the configured patterns (by default
     * `auth` and `auth:*`), bearer auth is applied globally. Routes without matching middleware are
     * marked as public (`security: []`).
     *
     * Set to `null` explicitly to disable. If you already configure security manually via
     * `afterOpenApiGenerated` / `extendOpenApi`, keep this disabled to avoid duplicate schemes.
     *
     * Customize with a class-string or [class, options]:
     *
     * 'security_strategy' => [
     *     \Dedoc\Scramble\SecurityDocumentation\MiddlewareAuthSecurityStrategy::class,
     *     [
     *         'middleware' => ['auth', 'auth:*'],
     *         'scheme' => \Dedoc\Scramble\Support\Generator\SecurityScheme::http('bearer'),
     *     ],
     * ],
     */
    /* Se activa la estrategia por middleware: el documento declara el esquema
       Bearer y marca como públicas (`security: []`) las rutas que no pasan por
       `auth`. Sin esto, un consumidor externo no puede distinguir en el
       documento qué necesita token y qué no, y lo averigua a base de 401.

       La seguridad no se configura a mano en otro sitio, así que no hay riesgo
       de duplicar esquemas. */
    'security_strategy' => \Dedoc\Scramble\SecurityDocumentation\MiddlewareAuthSecurityStrategy::class,
];
