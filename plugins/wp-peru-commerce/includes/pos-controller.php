<?php
/**
 * POS V1 (docs/48 §4, §11, D-215) — rutas REST R8-71…R8-79, R8-82 y R8-83.
 *
 * Declara las tres puertas de seguridad del POS y enlaza las operaciones
 * del catálogo, la venta, las sesiones de caja, la constancia y la
 * devolución. R8-80 y R8-81 pertenecen al servicio de comprobantes
 * externos y los enlaza su propio controlador con estas mismas puertas.
 *
 * Las puertas son de seguridad, no de negocio: `pos.enabled` y la caja
 * configurada (D-216) se comprueban dentro de cada transacción. Si una
 * puerta no acredita su entorno, `Rest_Router` ni siquiera registra la
 * ruta: el POS queda cerrado, no a medias.
 *
 * @package PeruCommerce
 */

declare(strict_types=1);

namespace PeruCommerce;

if (!\defined('ABSPATH')) {
    exit;
}

final class Pos_Controller
{
    private static bool $gates = false;
    private static bool $registered = false;

    public static function registerGates(): void
    {
        if (self::$gates) {
            return;
        }
        self::$gates = true;
        // Leer el catálogo presencial recorre el CPT publicado; las
        // lecturas de caja no necesitan nada más.
        Module_Gates::registerOperation(
            'pos', 'read', [self::class, 'catalogReadable']
        );
        // Vender y devolver escriben pedido, stock y dinero en la misma
        // transacción, con filas de `wp_posts` bloqueadas en modo
        // compartido: sin motor transaccional ahí no hay POS.
        Module_Gates::registerOperation(
            'pos', 'write', [self::class, 'commerceTransactional']
        );
        // Abrir, cerrar y mover efectivo solo toca tablas propias.
        Module_Gates::registerOperation('pos', 'sessions', static fn (): bool => true);
    }

    public static function catalogReadable(): bool
    {
        return \post_type_exists(Catalog_Controller::POST_TYPE);
    }

    public static function commerceTransactional(): bool
    {
        if (!self::catalogReadable()) {
            return false;
        }
        Bootstrap::loadCatalog();
        return Catalog_Service::wordpressTablesTransactional();
    }

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        Bootstrap::loadPos();
        // El verificador hermano del checkout se instala una vez, antes
        // de que exista cualquier petición de venta.
        Pos_Sales::register();
        Pos_Sessions::register();

        Rest_Router::bind(
            'R8-71',
            static fn (array $ctx, \WP_REST_Request $_request): array => [
                'status' => 200,
                'body' => Pos_Catalog::page($ctx['query']),
            ],
            [Pos_Catalog::class, 'guard']
        );
        Rest_Router::bind(
            'R8-72',
            static fn (array $ctx, \WP_REST_Request $_request): array => [
                'status' => 201,
                'body' => Pos_Sales::commit($ctx['body']),
            ],
            [Pos_Sales::class, 'guardSale']
        );
        Rest_Router::bind(
            'R8-73',
            static fn (array $ctx, \WP_REST_Request $_request): array => [
                'status' => 201,
                'body' => Pos_Sessions::open($ctx['body']),
            ],
            [Pos_Sessions::class, 'guardOpen']
        );
        Rest_Router::bind(
            'R8-74',
            static fn (array $ctx, \WP_REST_Request $_request): array => [
                'status' => 200,
                'body' => Pos_Sessions::current(),
            ],
            [Pos_Sessions::class, 'guardCurrent']
        );
        Rest_Router::bind(
            'R8-75',
            static fn (array $ctx, \WP_REST_Request $_request): array => [
                'status' => 200,
                'body' => Pos_Sessions::movement(
                    $ctx['path']['id'], $ctx['body']
                ),
            ],
            [Pos_Sessions::class, 'guardMovement']
        );
        Rest_Router::bind(
            'R8-76',
            static fn (array $ctx, \WP_REST_Request $_request): array => [
                'status' => 200,
                'body' => Pos_Sessions::close($ctx['path']['id'], $ctx['body']),
            ],
            [Pos_Sessions::class, 'guardClose']
        );
        Rest_Router::bind(
            'R8-77',
            static fn (array $ctx, \WP_REST_Request $_request): array => [
                'status' => 200,
                'body' => Pos_Sessions::page($ctx['query']),
            ],
            [Pos_Sessions::class, 'guardReview']
        );
        Rest_Router::bind(
            'R8-78',
            static fn (array $ctx, \WP_REST_Request $_request): array => [
                'status' => 200,
                'body' => Pos_Sessions::detail($ctx['path']['id']),
            ],
            [Pos_Sessions::class, 'guardReview']
        );
        Rest_Router::bind(
            'R8-79',
            static fn (array $ctx, \WP_REST_Request $_request): array => [
                'status' => 200,
                'body' => Pos_Sessions::forceClose(
                    $ctx['path']['id'], $ctx['body']
                ),
            ],
            [Pos_Sessions::class, 'guardForceClose']
        );
        Rest_Router::bind(
            'R8-82',
            static fn (array $ctx, \WP_REST_Request $_request): array => [
                'status' => 200,
                'body' => Pos_Sales::receipt($ctx['path']['id']),
            ],
            [Pos_Sales::class, 'guardReceipt']
        );
        Rest_Router::bind(
            'R8-83',
            static fn (array $ctx, \WP_REST_Request $_request): array => [
                'status' => 201,
                'body' => Pos_Returns::record($ctx['path']['id'], $ctx['body']),
            ],
            [Pos_Returns::class, 'guard']
        );
    }
}
