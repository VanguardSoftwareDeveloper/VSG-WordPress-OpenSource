<?php
/**
 * POS V1 (docs/48 §1 M1, §11) — catálogo de caja R8-71.
 *
 * Solo vendibles FÍSICOS activos de fichas publicadas (D-205: sin
 * digitales, servicios ni citas). Búsqueda por fragmento del nombre o por
 * SKU exacto, que es también el código leído con el lector como teclado.
 *
 * Precio y disponibilidad son informativos: R8-72 los recalcula bajo la
 * fila ancla al cobrar. El precio efectivo se resuelve aquí una sola vez
 * (`effectivePrice`) para que la caja no muestre una cifra distinta de la
 * que cobrará el servidor.
 */
declare(strict_types=1);

namespace PeruCommerce;

if (!\defined('ABSPATH')) { exit; }

final class Pos_Catalog
{
    private const LABEL_META = '_pc_variant_labels';
    /**
     * Límites de PosCatalogItem en OpenAPI 0.13.0-draft, iguales a los del
     * catálogo: el nombre admite 240, la etiqueta 180 y el SKU los 100 de
     * `pc_sellables.sku`, que es también el máximo del parámetro `q`.
     */
    private const NAME_MAX = 240;
    private const SKU_MAX = 100;

    /**
     * R8-71: rol, capacidad y puerta de lectura. No concede recurso: la
     * consulta filtra en SQL por tipo, actividad y estado de publicación.
     */
    public static function guard(array $context, ?string $role): array
    {
        if (!\in_array($role, ['A','O'], true)
            || $role !== Access_Roles::currentRole()
            || !\current_user_can('perucommerce_pos_sell')
            || (int) \get_current_user_id() < 1
            || !\function_exists('get_current_blog_id')
            || (int) \get_current_blog_id() < 1
            || (\function_exists('is_network_admin') && \is_network_admin())
            || !Module_Gates::allows('pos','read')) {
            return [];
        }
        return [
            'authorized' => true,
            'same_site' => true,
            'resource_checked' => true,
            'state_checked' => true,
            'field_checked' => true,
        ];
    }

    /**
     * @param array<string,mixed> $query
     * @return array{items:list<array<string,mixed>>,page:int,per_page:int,has_more:bool}
     */
    public static function page(array $query): array
    {
        $window = Rest_Pagination::window($query);
        $term = self::term($query);

        return Transaction::run(static function (Transaction_Context $tx) use (
            $window, $term
        ): array {
            // D-216: `pos.enabled` es regla de negocio, no puerta de
            // seguridad. Se comprueba dentro de la transacción y sin
            // bloquear la fila: esta lectura no abre ninguna sesión.
            $settings = Settings_Store::readWithin($tx)['settings'];
            if (true !== (Settings_Store::posState($settings)['enabled'] ?? false)) {
                throw new Transaction_Failure('pc_pos_disabled');
            }
            $rows = self::searchWithin($tx, $window, $term);
            return Rest_Pagination::envelope(self::projectWithin($tx, $rows), $window);
        });
    }

    /**
     * Precio efectivo POS de una fila de pc_sellables ya leída: el MISMO
     * algoritmo del canal web (Money::effectiveUnitPrice), para que la
     * caja no muestre una cifra distinta de la que revalida R8-72.
     *
     * D-213 admite una línea de precio 0 cuando el total deja R ≥ 10, pero
     * publicar exige precio efectivo mayor que 0 en toda variante activa
     * (Catalog_Service::requirePublishReady), y R8-71/R8-72 solo aceptan
     * vendibles publicados: un 0 aquí es catálogo corrupto, no una venta
     * gratuita, y no se vende.
     *
     * @param array<string,mixed> $row
     */
    public static function effectivePrice(array $row): int
    {
        if (!\in_array((string) ($row['sale_active'] ?? ''), ['0','1'], true)) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        try {
            return Money::effectiveUnitPrice(
                Money::fromApi((string) $row['price_cents']),
                null === ($row['sale_price_cents'] ?? null)
                    ? null : Money::fromApi((string) $row['sale_price_cents']),
                '1' === (string) $row['sale_active']
            );
        } catch (\Throwable $ignored) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
    }

    /**
     * Etiquetas de variante por ficha, verificadas contra su contrato.
     * Compartido con el cobro POS para que la constancia y la línea del
     * pedido usen exactamente la etiqueta mostrada en la caja.
     *
     * @param list<string> $productIds
     * @return array<string,array<string,string>>
     */
    public static function labelsWithin(Transaction_Context $tx, array $productIds): array
    {
        if ([] === $productIds) { return []; }
        global $wpdb;
        if (!$wpdb instanceof \wpdb) {
            throw new Transaction_Failure('pc_transaction_unavailable');
        }
        $ids = [];
        foreach ($productIds as $productId) {
            $ids[] = Domain_Validation::sqlId((string) $productId);
        }
        $marks = \implode(',', \array_fill(0, \count($ids), '%s'));
        $rows = $tx->rows(
            'SELECT post_id, meta_value FROM %i WHERE post_id IN ('
                . $marks . ') AND meta_key = %s LOCK IN SHARE MODE',
            \array_merge([$wpdb->postmeta], $ids, [self::LABEL_META])
        );
        $result = [];
        foreach ($rows as $row) {
            $postId = Domain_Validation::sqlId((string) $row['post_id']);
            if (isset($result[$postId])) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            try {
                $labels = \json_decode((string) $row['meta_value'],
                    true, 16, \JSON_THROW_ON_ERROR);
            } catch (\Throwable $ignored) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            if (!\is_array($labels) || (\array_is_list($labels) && [] !== $labels)
                || \count($labels) > 100) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            $clean = [];
            foreach ($labels as $sellableId => $label) {
                $sellableId = Domain_Validation::sqlId((string) $sellableId);
                if (!\is_string($label) || '' === \trim($label)
                    || !\mb_check_encoding($label, 'UTF-8')
                    || \mb_strlen($label, 'UTF-8') > 180
                    || \preg_match('/[\x00-\x1F\x7F<>]/', $label)) {
                    throw new Transaction_Failure('pc_pos_invariant_invalid');
                }
                $clean[$sellableId] = $label;
            }
            $result[$postId] = $clean;
        }
        // IMP-15 crea la meta también para la ficha simple: su ausencia es
        // catálogo corrupto, no una ficha sin variantes.
        foreach ($ids as $productId) {
            if (!\array_key_exists($productId, $result)) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
        }
        return $result;
    }

    /** @param array<string,mixed> $query */
    private static function term(array $query): ?string
    {
        $raw = $query['q'] ?? null;
        if (null === $raw) {
            return null;
        }
        if (!\is_string($raw) || !\mb_check_encoding($raw, 'UTF-8')) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'q');
        }
        $term = \trim(\sanitize_text_field($raw));
        // Una búsqueda que al normalizarse queda vacía no es «todo el
        // catálogo»: se rechaza en lugar de responder otra consulta.
        if ('' === $term || \mb_strlen($term, 'UTF-8') > 100) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'q');
        }
        return $term;
    }

    /**
     * @param array{page:int,per_page:int,offset:int,fetch:int} $window
     * @return list<array<string,mixed>>
     */
    private static function searchWithin(
        Transaction_Context $tx, array $window, ?string $term
    ): array {
        global $wpdb;
        if (!$wpdb instanceof \wpdb) {
            throw new Transaction_Failure('pc_transaction_unavailable');
        }
        $filter = '';
        $order = '';
        $args = [
            Orders_Domain::table('pc_sellables'), $wpdb->posts,
            Domain_Validation::sellableKind('physical'),
            Catalog_Controller::POST_TYPE, 'publish',
        ];
        if (null !== $term) {
            // El SKU se compara completo con la colación de la columna, que
            // es la misma de su UNIQUE: no hay dos SKU «exactos» distintos.
            $filter = 'AND (s.sku = %s OR p.post_title LIKE %s) ';
            $order = '(s.sku = %s) DESC, ';
            $args[] = $term;
            $args[] = '%' . $wpdb->esc_like($term) . '%';
            $args[] = $term;
        }
        $args[] = $window['fetch'];
        $args[] = $window['offset'];

        // Mismo orden de bloqueo que el catálogo público (ficha y vendibles
        // antes de la meta) y en modo compartido: Inventory_Balance exige
        // las filas ya bloqueadas para agregar reservas sin N+1.
        return $tx->rows(
            'SELECT s.id, s.product_post_id, s.variant_key, s.sku, s.kind, '
                . 's.price_cents, s.sale_price_cents, s.sale_active, s.active, '
                . 's.track_stock, s.stock_on_hand, p.post_title '
                . 'FROM %i s INNER JOIN %i p ON p.ID = s.product_post_id '
                . 'WHERE s.kind = %s AND s.active = 1 '
                . 'AND p.post_type = %s AND p.post_status = %s ' . $filter
                . 'ORDER BY ' . $order . 's.id ASC '
                . 'LIMIT %d OFFSET %d LOCK IN SHARE MODE',
            $args
        );
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private static function projectWithin(Transaction_Context $tx, array $rows): array
    {
        if ([] === $rows) { return []; }
        $products = [];
        foreach ($rows as $row) {
            $productId = Domain_Validation::sqlId((string) $row['product_post_id']);
            $products[$productId] = $productId;
        }
        $labels = self::labelsWithin($tx, \array_values($products));
        $available = Inventory_Balance::availableUnitsWithin($tx, $rows);

        $items = [];
        $seen = [];
        foreach ($rows as $row) {
            $id = Domain_Validation::sqlId((string) $row['id']);
            $productId = Domain_Validation::sqlId((string) $row['product_post_id']);
            if (isset($seen[$id]) || !\array_key_exists($id, $available)) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            $seen[$id] = true;
            $name = \trim(\sanitize_text_field((string) $row['post_title']));
            if ('' === $name || !\mb_check_encoding($name, 'UTF-8')) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            // `track_stock` es el único campo que distingue «sin control
            // de existencias» de «agotado»: sin él un 0 sería ambiguo y la
            // caja bloquearía una venta que R8-72 acepta. La ausencia de
            // `available_units` significa que no hay cantidad que mostrar,
            // no cero. Ambas fuentes salen de la misma fila bloqueada, así
            // que discrepar es catálogo corrupto.
            $tracked = '1' === (string) $row['track_stock'];
            if ($tracked !== (null !== $available[$id])) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            $item = [
                'sellable_id' => $id,
                'name' => self::clip($name, self::NAME_MAX),
                'price_cents' => Money::toApi(self::effectivePrice($row)),
                'track_stock' => $tracked,
            ];
            if ($tracked) {
                $item['available_units'] = (string) $available[$id];
            }
            if ('base' !== (string) $row['variant_key']) {
                $label = $labels[$productId][$id] ?? null;
                // `labelsWithin` ya rechaza una etiqueta de más de 180, el
                // límite del DTO: aquí no hay nada que recortar.
                if (!\is_string($label)) {
                    throw new Transaction_Failure('pc_pos_invariant_invalid');
                }
                $item['variant_label'] = $label;
            }
            $sku = (string) ($row['sku'] ?? '');
            // La columna admite 100 y el DTO también, así que un valor que
            // no quepa es catálogo corrupto; se omite, igual que uno con
            // caracteres que `sanitize_text_field` cambiaría, porque un SKU
            // saneado sería otro código.
            if ('' !== $sku && $sku === \sanitize_text_field($sku)
                && \mb_strlen($sku, 'UTF-8') <= self::SKU_MAX) {
                $item['sku'] = $sku;
            }
            $items[] = $item;
        }
        return $items;
    }

    /**
     * Recorta al límite del DTO marcando el corte. Con el nombre alineado
     * en 240 solo alcanza a un título que el catálogo no pudo guardar: se
     * recorta en lugar de romper la página entera de la caja.
     */
    private static function clip(string $text, int $max): string
    {
        return \mb_strlen($text, 'UTF-8') > $max
            ? \mb_substr($text, 0, $max - 1, 'UTF-8') . '…'
            : $text;
    }
}
