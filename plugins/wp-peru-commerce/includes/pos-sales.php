<?php
/**
 * POS V1 (docs/48 §6, §9, §11) — venta presencial R8-72 y constancia R8-82.
 *
 * Coordinador HERMANO del checkout (§9, D-208): ejecuta la transición O-10
 * para el personal con su propia ranura de verificación en
 * Orders_Persistence, sin ampliar `prepareWithin`. Así un pedido web nunca
 * puede autorizarse con la prueba POS ni al contrario.
 *
 * Todo en UNA transacción (A-206/A-207): cotización del servidor, pedido
 * `pos` CONFIRMADO con sus líneas, compromiso y salida de stock por recojo
 * en tienda, `initial_charge` por R, `cash_rounding` por el ajuste, el
 * movimiento `sale_cash` de la sesión propia y O-07. Si cualquier paso
 * falla no queda pedido, stock, evento ni movimiento.
 *
 * El redondeo (§6, D-207) lo calcula SIEMPRE el servidor: T del catálogo,
 * ajuste = T mod 10 y R = T − ajuste. Los importes del cliente solo se
 * comparan; si no coinciden responde 409 sin escribir.
 *
 * @package PeruCommerce
 */

declare(strict_types=1);

namespace PeruCommerce;

if (!\defined('ABSPATH')) {
    exit;
}

final class Pos_Sales
{
    private const SALE_OP = 'pos_sale';
    private const MAX_LINES = 100;
    private const MAX_UNITS = 9999;
    /**
     * Límite del nombre del producto en el catálogo. El de la línea
     * congelada es `Domain_Validation::FROZEN_TITLE_MAX`, menor, y el
     * cálculo compartido recorta el nombre para respetarlo.
     */
    private const CATALOG_TITLE_MAX = 240;
    /** D-206: la constancia no es comprobante de pago ni desglosa IGV. */
    private const LEGEND = 'Este documento no es un comprobante de pago';
    private const REMINDER = 'Emita el comprobante de pago en su sistema de emisión';

    /** @var \WeakMap<Transaction_Context,array<string,mixed>>|null */
    private static ?\WeakMap $prepared = null;

    public static function register(): void
    {
        if (null !== self::$prepared) {
            return;
        }
        self::$prepared = new \WeakMap();
        Orders_Persistence::registerPosVerifier(
            static function (
                Transaction_Context $tx, Event_Actor $actor,
                string $operationId, array $verified
            ): bool {
                if (null === self::$prepared || !isset(self::$prepared[$tx])) {
                    return false;
                }
                $expected = self::$prepared[$tx];
                return $expected['actor'] === $actor
                    && $expected['operation_id'] === $operationId
                    && $expected['order'] === $verified;
            }
        );
    }

    /**
     * R8-72: vendedor con su PROPIA sesión abierta, comprobada en servidor.
     * Ni A vende en la caja de otra persona; el cierre forzado de una
     * sesión ajena es R8-79 y el ingreso o retiro ajeno R8-75.
     *
     * @param array<string,mixed> $context
     * @return array<string,bool>
     */
    public static function guardSale(array $context, ?string $role): array
    {
        if (!self::seller($role) || !Module_Gates::allows('pos', 'write')) {
            return [];
        }
        try {
            $sessionId = Domain_Validation::sqlId(
                (string) ($context['body']['cash_session_id'] ?? '')
            );
        } catch (\Throwable $ignored) {
            return [];
        }
        $user = (string) \get_current_user_id();
        try {
            $own = Transaction::run(
                static function (Transaction_Context $tx) use ($sessionId, $user): bool {
                    $rows = $tx->rows(
                        'SELECT opened_by, status FROM %i WHERE id = %s LIMIT 2',
                        [Orders_Domain::table('pc_cash_sessions'), $sessionId]
                    );
                    return 1 === \count($rows)
                        && 'open' === (string) $rows[0]['status']
                        && (string) $rows[0]['opened_by'] === $user;
                }
            );
        } catch (\Throwable $ignored) {
            return [];
        }
        return $own ? self::proof(['pos_own_open_session' => true]) : [];
    }

    /**
     * R8-82: solo constancias de pedidos POS; O las de su propia sesión y A
     * las de todas (§13). D-216: disponible aunque el POS esté desactivado.
     *
     * @param array<string,mixed> $context
     * @return array<string,bool>
     */
    public static function guardReceipt(array $context, ?string $role): array
    {
        if (!self::seller($role)
            || !\current_user_can('perucommerce_orders_read')
            || !Module_Gates::allows('pos', 'read')) {
            return [];
        }
        try {
            $orderId = Domain_Validation::sqlId($context['path']['id'] ?? '');
        } catch (\Throwable $ignored) {
            return [];
        }
        $user = (string) \get_current_user_id();
        try {
            $own = Transaction::run(
                static function (Transaction_Context $tx) use ($orderId, $user): ?bool {
                    $rows = $tx->rows(
                        'SELECT s.opened_by FROM %i o INNER JOIN %i s '
                            . 'ON s.id = o.pos_session_id WHERE o.id = %s LIMIT 2',
                        [Orders_Domain::table('pc_orders'),
                            Orders_Domain::table('pc_cash_sessions'), $orderId]
                    );
                    // null: no es un pedido POS legible, y no se delata
                    // la existencia de un pedido web por esta ruta.
                    return 1 === \count($rows)
                        ? (string) $rows[0]['opened_by'] === $user : null;
                }
            );
        } catch (\Throwable $ignored) {
            return [];
        }
        if (null === $own) {
            return [];
        }
        return self::proof([
            'pos_order_verified' => true,
            'pos_own_session' => $own,
        ]);
    }

    /**
     * R8-72. El cuerpo ya pasó el esquema OpenAPI; aquí se comprueba la
     * semántica y se recalcula todo contra el catálogo publicado.
     *
     * @param array<string,mixed> $body PosSaleCommit
     * @return array<string,mixed> PosSaleResult
     */
    public static function commit(array $body): array
    {
        if (!self::seller(Access_Roles::currentRole())
            || !Module_Gates::allows('pos', 'write')) {
            throw new Rest_Failure('pc_access_denied', 403);
        }
        $input = self::saleInput($body);
        $actor = Event_Actor::staff(['perucommerce_pos_sell']);
        $user = (string) \get_current_user_id();
        // La clave nace al pulsar Cobrar: su raíz NO incluye la caja, para
        // que la misma clave con otra sesión sea conflicto de carga y no
        // una segunda venta (§11).
        $scope = [
            'actor_kind' => 'staff',
            'actor_ref' => $user,
            'resource_kind' => 'checkout',
            'resource_id' => '0',
            'purpose' => self::SALE_OP,
        ];

        return Transaction::run(static function (Transaction_Context $tx) use (
            $input, $actor, $user, $scope
        ): array {
            $claim = Idempotency::claimWithin(
                $tx, $scope, self::SALE_OP, $input['idempotency_key'], $input
            );
            if (!\in_array($claim['status'], ['new', 'replay'], true)) {
                throw new Transaction_Failure('pc_pos_conflict');
            }
            // D-214/§11: la reclamación y la reproducción PRECEDEN a las
            // comprobaciones de sesión, estado y `pos.enabled`; un
            // reintento confirmado devuelve el mismo pedido aunque la caja
            // ya esté cerrada o el POS desactivado.
            if ('replay' === $claim['status']) {
                return self::replayWithin($tx, $claim);
            }
            $operationId = $claim['operation_id'];

            // §12: R8-72 bloquea la fila de la SESIÓN (etapa 15), nunca la
            // de ajustes; R8-46 y R8-73 bloquean ajustes antes que
            // cualquier sesión, de modo que los dos órdenes no se cruzan.
            $session = Pos_Cash_Sessions::openForLinkWithin(
                $tx, $input['cash_session_id']
            );
            if ((string) $session['opened_by'] !== $user) {
                // Abierta, pero de otra persona: no es «mi sesión abierta».
                throw new Transaction_Failure('pc_pos_session_not_open');
            }
            $register = (string) $session['register_code'];
            // D-216: regla de negocio comprobada DENTRO de la transacción,
            // no puerta de seguridad.
            $settings = Settings_Store::readWithin($tx)['settings'];
            if (!Settings_Store::posRegisterActive($settings, $register)) {
                throw new Transaction_Failure('pc_pos_disabled');
            }

            $quote = self::quoteWithin($tx, $input['lines']);
            $total = $quote['total_cents'];
            $rounding = $total % 10;
            $due = $total - $rounding;
            // D-213: el efectivo siempre se redondea a la decena inferior;
            // un total menor que 10 céntimos no es cobrable en caja.
            if ($due < 10) {
                throw new Transaction_Failure('pc_pos_cash_total_below_minimum');
            }
            // D-207: el cliente solo confirma los importes que mostró. Al
            // coincidir los tres, `tendered >= R` ya quedó comprobado
            // contra `expected_cash_due_cents` fuera de la transacción.
            if ($input['expected_total_cents'] !== $total
                || $input['expected_rounding_cents'] !== $rounding
                || $input['expected_cash_due_cents'] !== $due) {
                throw new Transaction_Failure('pc_pos_quote_changed');
            }
            $change = $input['tendered_cents'] - $due;
            if ($change < 0) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }

            $order = [
                'payment_method' => 'cash',
                'status' => 'CONFIRMADO',
                'currency' => 'PEN',
                'buyer_email' => null,
                'buyer_phone' => null,
                'recipient' => null,
                'policy_version_id' => null,
                'privacy_version_id' => null,
                'quote_fingerprint' => self::fingerprint(
                    $input['cash_session_id'], $register, $quote, $rounding, $due
                ),
                'delivery' => ['mode' => 'pickup', 'fee_cents' => '0'],
                'lines' => $quote['lines'],
                'pos_session_id' => $input['cash_session_id'],
            ];
            self::$prepared[$tx] = [
                'actor' => $actor,
                'operation_id' => $operationId,
                'order' => $order,
            ];
            try {
                $created = Orders_Persistence::insertWithin(
                    $tx, $actor, $operationId, $order
                );
            } finally {
                // La prueba vale para ESTE alta y nada más: ni un segundo
                // pedido en la misma transacción la reutiliza.
                unset(self::$prepared[$tx]);
            }
            $orderId = $created['id'];
            if ((string) $tx->lockedOrder($orderId)['pos_session_id']
                !== $input['cash_session_id']) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            self::deliverWithin($tx, $actor, $operationId, $orderId, $quote);

            // §9: el dinero después de los recursos y antes de O-07.
            $eventId = Cash_Payments::appendPosSaleWithin(
                $tx, $actor, $operationId, $orderId, $due, $rounding
            );
            Pos_Cash_Sessions::movementWithin(
                $tx,
                $input['cash_session_id'],
                'sale_cash',
                $due,
                $operationId,
                ['order_id' => $orderId, 'payment_event_id' => $eventId,
                    'tendered_cents' => $input['tendered_cents'],
                    'change_cents' => $change]
            );
            $version = Orders_Finalization::afterWithin(
                $tx, $actor, $operationId, $orderId
            );
            // D-208: la venta presencial nace FINALIZADA o no existe.
            if (null === $version) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            Event_Journal::auditWithin(
                $tx, $actor, $operationId, 'order', $orderId,
                'pos_sale_confirmed', 'pos_sale', null,
                \hash('sha256', \implode(':', [
                    $orderId, $register, (string) $total, (string) $rounding,
                    (string) $due, (string) $input['tendered_cents'],
                    (string) $change,
                ]))
            );
            Idempotency::completeLocalWithin(
                $tx, $operationId, 'order', $orderId, 201
            );
            return [
                'operation_id' => $operationId,
                'order_id' => $orderId,
                'order_number' => $created['order_number'],
                'total_cents' => Money::toApi($total),
                'rounding_cents' => $rounding,
                'cash_due_cents' => Money::toApi($due),
                'tendered_cents' => Money::toApi($input['tendered_cents']),
                'change_cents' => Money::toApi($change),
                'row_version' => $version,
            ];
        }, true);
    }

    /**
     * R8-82. Reimpresión desde los hechos persistidos: no recalcula
     * precios ni reabre la caja. Sirve además para comprobar una venta
     * tras un resultado incierto (§11).
     *
     * @return array<string,mixed> PosOperationReceipt
     */
    public static function receipt(string $orderId): array
    {
        if (!self::seller(Access_Roles::currentRole())
            || !\current_user_can('perucommerce_orders_read')
            || !Module_Gates::allows('pos', 'read')) {
            throw new Rest_Failure('pc_access_denied', 403);
        }
        $orderId = Domain_Validation::sqlId($orderId);
        return Transaction::run(
            static function (Transaction_Context $tx) use ($orderId): array {
                $facts = self::factsWithin($tx, $orderId);
                return [
                    'order_id' => $orderId,
                    'order_number' => $facts['order_number'],
                    'issued_at' => $facts['issued_at'],
                    'register_code' => $facts['register_code'],
                    'lines' => $facts['lines'],
                    'total_cents' => Money::toApi($facts['total_cents']),
                    'rounding_cents' => $facts['rounding_cents'],
                    'cash_due_cents' => Money::toApi($facts['cash_due_cents']),
                    'tendered_cents' => Money::toApi($facts['tendered_cents']),
                    'change_cents' => Money::toApi($facts['change_cents']),
                    'legend' => self::LEGEND,
                    'reminder' => self::REMINDER,
                ];
            }
        );
    }

    /**
     * Cotización del servidor sobre el catálogo publicado. Devuelve las
     * líneas en el formato que `insertWithin` revalida bajo FOR UPDATE,
     * con el título crudo de la ficha: el mismo que allí se compara.
     *
     * @param list<array{sellable_id:string,quantity:int}> $requested
     * @return array{total_cents:int,lines:list<array<string,mixed>>}
     */
    private static function quoteWithin(Transaction_Context $tx, array $requested): array
    {
        global $wpdb;
        if (!$wpdb instanceof \wpdb) {
            throw new Transaction_Failure('pc_transaction_unavailable');
        }
        $ids = \array_column($requested, 'sellable_id');
        $rows = $tx->rows(
            'SELECT s.id, s.product_post_id, s.variant_key, s.kind, '
                . 's.price_cents, s.sale_price_cents, s.sale_active, s.active, '
                . 'p.post_title FROM %i s INNER JOIN %i p '
                . 'ON p.ID = s.product_post_id '
                . 'WHERE s.id IN (' . \implode(',', \array_fill(0, \count($ids), '%s'))
                . ') AND s.active = 1 AND s.kind = %s '
                . 'AND p.post_type = %s AND p.post_status = %s '
                . 'ORDER BY s.id ASC LOCK IN SHARE MODE',
            \array_merge(
                [Orders_Domain::table('pc_sellables'), $wpdb->posts],
                $ids,
                ['physical', Catalog_Controller::POST_TYPE, 'publish']
            )
        );
        // D-205: solo variantes físicas, activas y publicadas. Una retirada,
        // oculta o de otro tipo no se vende en caja: 409 sin escribir.
        if (\count($rows) !== \count($ids)) {
            throw new Transaction_Failure('pc_pos_quote_changed');
        }
        $byId = [];
        $products = [];
        foreach ($rows as $row) {
            $byId[Domain_Validation::sqlId((string) $row['id'])] = $row;
            $productId = Domain_Validation::sqlId(
                (string) $row['product_post_id']
            );
            $products[$productId] = $productId;
        }
        // La etiqueta de variante forma parte del título congelado, igual
        // que en el canal web: sin ella la constancia imprime la misma
        // línea para dos tallas del mismo producto. Misma lectura que
        // R8-71, en esta transacción y con las fichas ya bloqueadas.
        $labels = Pos_Catalog::labelsWithin($tx, \array_values($products));
        $lines = [];
        $subtotals = [];
        foreach ($requested as $entry) {
            $row = $byId[$entry['sellable_id']] ?? null;
            if (null === $row) {
                throw new Transaction_Failure('pc_pos_quote_changed');
            }
            $title = (string) $row['post_title'];
            // El título y la etiqueta se congelan en el pedido y viajan a
            // la constancia. El catálogo admite 240 caracteres de nombre y
            // la línea 200: el cálculo compartido recorta el nombre para
            // que la etiqueta quepa, en vez de dejar invendible en caja un
            // producto que el catálogo publica y muestra R8-71.
            if (!\mb_check_encoding($title, 'UTF-8')
                || '' === \trim($title)
                || \mb_strlen($title, 'UTF-8') > self::CATALOG_TITLE_MAX
                || 1 === \preg_match('/[\x00-\x1F\x7F<>]/', $title)) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            $label = null;
            if ('base' !== (string) $row['variant_key']) {
                // `labelsWithin` ya validó cada etiqueta contra su
                // contrato: aquí solo puede faltar, y faltar es corrupción.
                $label = $labels[Domain_Validation::sqlId(
                    (string) $row['product_post_id']
                )][$entry['sellable_id']] ?? null;
                if (!\is_string($label)) {
                    throw new Transaction_Failure('pc_pos_invariant_invalid');
                }
            }
            $frozen = Domain_Validation::frozenLineTitle($title, $label);
            if (null === $frozen) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            try {
                $price = Pos_Catalog::effectivePrice($row);
                $subtotals[] = Money::lineSubtotal($price, $entry['quantity']);
            } catch (Transaction_Failure $failure) {
                throw $failure;
            } catch (\Throwable $ignored) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            $lines[] = [
                'sellable_id' => $entry['sellable_id'],
                'quantity' => $entry['quantity'],
                'unit_price_cents' => Money::toApi($price),
                'catalog_snapshot' => [
                    'title' => $frozen,
                    'kind' => 'physical',
                    'product_id' => Domain_Validation::sqlId(
                        (string) $row['product_post_id']
                    ),
                    'variant_key' => (string) $row['variant_key'],
                ],
            ];
        }
        try {
            $total = Money::orderTotal($subtotals, 0);
        } catch (\Throwable $ignored) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        return ['total_cents' => $total, 'lines' => $lines];
    }

    /**
     * F-01 → F-03 → F-05 de cada línea con salida de stock por recojo en
     * tienda. No usa R8-22: esa ruta exige su propia clave idempotente y
     * evidencia de despacho, y aquí la entrega es el acto de la venta.
     *
     * Las líneas se recorren en id ascendente porque `lockStockCommitment`
     * es la etapa 55 por línea; `insertWithin` ya las dejó bloqueadas y
     * recordadas, así que se usan `lockedOrderLine` y `refreshOrderLine`.
     *
     * @param array{total_cents:int,lines:list<array<string,mixed>>} $quote
     */
    private static function deliverWithin(
        Transaction_Context $tx,
        Event_Actor $actor,
        string $operationId,
        string $orderId,
        array $quote
    ): void {
        $persisted = $tx->rows(
            'SELECT id FROM %i WHERE order_id = %s ORDER BY id ASC LIMIT 101',
            [Orders_Domain::table('pc_order_lines'), $orderId]
        );
        if (\count($persisted) !== \count($quote['lines'])
            || \count($persisted) > self::MAX_LINES) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        foreach ($persisted as $index => $entry) {
            $lineId = Domain_Validation::sqlId((string) $entry['id']);
            $expected = $quote['lines'][$index];
            $line = $tx->lockedOrderLine($lineId);
            $sellableId = Domain_Validation::sqlId((string) $line['sellable_id']);
            if ((string) $line['order_id'] !== $orderId
                || 'physical' !== (string) $line['kind']
                || 'PENDIENTE' !== (string) $line['fulfillment_state']
                || $sellableId !== $expected['sellable_id']
                || Orders_Domain::quantity((string) $line['quantity'])
                    !== $expected['quantity']) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            $before = (string) $line['row_version'];
            // Compromiso en efectivo: el mismo que usa la contraentrega,
            // con stock real comprobado. Avanza la versión de la línea.
            Inventory_Reservations::commitCashWithin(
                $tx, $actor, $operationId, $orderId, $lineId, $sellableId
            );
            self::stateWithin($tx, $orderId, $lineId, 'PENDIENTE', 'LISTO');
            $version = Inventory_Reservations::stockOutWithin(
                $tx, $actor, $operationId, $orderId, $lineId, $sellableId,
                'pickup', (string) $tx->lockedOrderLine($lineId)['row_version']
            );
            self::stateWithin(
                $tx, $orderId, $lineId, 'LISTO', 'ENTREGADO', $version
            );
            // O-07 exige exactamente UN asiento `physical_delivered` por
            // línea entregada (docs/48 §9, E-01): sin él la venta no
            // cerraría y el POS dejaría pedidos CONFIRMADOS abiertos.
            Event_Journal::auditWithin(
                $tx, $actor, $operationId, 'order_line', $lineId,
                'physical_delivered', 'pos_sale',
                \hash('sha256', 'PENDIENTE:' . $before),
                \hash('sha256', \implode(':', [
                    'ENTREGADO',
                    (string) $tx->lockedOrderLine($lineId)['row_version'],
                    $sellableId,
                    (string) $expected['quantity'],
                ]))
            );
        }
    }

    /**
     * Transición de una línea bajo su propio CAS. Avanza la versión cuando
     * el paso no la movió ya (F-03) y relee la fila bloqueada, porque
     * `advanceVersion` solo refresca la versión recordada, no el estado.
     */
    private static function stateWithin(
        Transaction_Context $tx,
        string $orderId,
        string $lineId,
        string $from,
        string $to,
        ?string $version = null
    ): void {
        $version ??= $tx->advanceVersion(
            'pc_order_lines',
            $lineId,
            (string) $tx->lockedOrderLine($lineId)['row_version']
        );
        if (1 !== $tx->execute(
            'UPDATE %i SET fulfillment_state = %s WHERE id = %s '
                . 'AND order_id = %s AND kind = %s AND fulfillment_state = %s '
                . 'AND row_version = %s',
            [Orders_Domain::table('pc_order_lines'), $to, $lineId, $orderId,
                'physical', $from, $version]
        )) {
            throw new Transaction_Failure('pc_pos_conflict');
        }
        if ((string) $tx->refreshOrderLine($lineId)['fulfillment_state'] !== $to) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
    }

    /**
     * Hechos persistidos de una venta POS: pedido, caja, líneas y los tres
     * importes. Única fuente de la constancia R8-82 y de la reproducción de
     * R8-72, para que ambas cuenten la misma operación.
     *
     * @return array<string,mixed>
     */
    private static function factsWithin(Transaction_Context $tx, string $orderId): array
    {
        $orders = $tx->rows(
            'SELECT o.order_number, o.total_cents, o.confirmed_at, '
                . 'o.row_version, s.register_code FROM %i o INNER JOIN %i s '
                . 'ON s.id = o.pos_session_id WHERE o.id = %s LIMIT 2',
            [Orders_Domain::table('pc_orders'),
                Orders_Domain::table('pc_cash_sessions'), $orderId]
        );
        // Un pedido web no tiene constancia POS y no se delata como
        // existente: la misma respuesta que un id inexistente.
        if (1 !== \count($orders)) {
            throw new Transaction_Failure('pc_pos_not_found');
        }
        $order = $orders[0];
        if (!\is_string($order['confirmed_at']) || '' === $order['confirmed_at']) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        $total = self::money((string) $order['total_cents']);

        $events = $tx->rows(
            'SELECT kind, amount_cents FROM %i WHERE order_id = %s '
                . 'AND provider = %s AND kind IN (%s,%s) ORDER BY id LIMIT 3',
            [Orders_Domain::table('pc_payment_events'), $orderId, 'cash',
                'initial_charge', 'cash_rounding']
        );
        $due = null;
        $rounding = 0;
        foreach ($events as $event) {
            try {
                $amount = Money::fromSignedLedger((string) $event['amount_cents']);
            } catch (\Throwable $ignored) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            if ('initial_charge' === (string) $event['kind']) {
                if (null !== $due) {
                    throw new Transaction_Failure('pc_pos_invariant_invalid');
                }
                $due = $amount;
            } elseif (0 !== $rounding) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            } else {
                $rounding = $amount;
            }
        }
        $movements = $tx->rows(
            'SELECT amount_cents, tendered_cents, change_cents FROM %i '
                . 'WHERE order_id = %s AND kind = %s ORDER BY id LIMIT 2',
            [Orders_Domain::table('pc_cash_session_movements'), $orderId,
                'sale_cash']
        );
        if (null === $due || 1 !== \count($movements)
            || !\is_string($movements[0]['tendered_cents'])
            || !\is_string($movements[0]['change_cents'])) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        $tendered = self::money((string) $movements[0]['tendered_cents']);
        $change = self::money((string) $movements[0]['change_cents']);
        // §6: initial_charge + cash_rounding = T, y entregado − vuelto = R.
        if ($rounding < 0 || $rounding > 9 || $due < 10 || 0 !== $due % 10
            || $due + $rounding !== $total
            || self::money((string) $movements[0]['amount_cents']) !== $due
            || $tendered - $change !== $due) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }

        return [
            'order_number' => self::orderNumber((string) $order['order_number']),
            'issued_at' => self::issuedAt((string) $order['confirmed_at']),
            'register_code' => self::registerCode((string) $order['register_code']),
            'row_version' => Domain_Validation::sqlId((string) $order['row_version']),
            'total_cents' => $total,
            'rounding_cents' => $rounding,
            'cash_due_cents' => $due,
            'tendered_cents' => $tendered,
            'change_cents' => $change,
            'lines' => self::receiptLinesWithin($tx, $orderId),
        ];
    }

    /**
     * Líneas imprimibles del pedido, con el título congelado al vender.
     *
     * @return list<array<string,mixed>>
     */
    private static function receiptLinesWithin(
        Transaction_Context $tx,
        string $orderId
    ): array {
        $rows = $tx->rows(
            'SELECT quantity, unit_price_cents, subtotal_cents, catalog_snapshot '
                . 'FROM %i WHERE order_id = %s AND kind = %s ORDER BY id LIMIT 101',
            [Orders_Domain::table('pc_order_lines'), $orderId, 'physical']
        );
        if ([] === $rows || \count($rows) > self::MAX_LINES) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        $lines = [];
        foreach ($rows as $row) {
            $snapshot = Orders_Domain::catalogSnapshot(
                (string) $row['catalog_snapshot'], 'physical'
            );
            $name = \trim((string) $snapshot['title']);
            $quantity = Orders_Domain::quantity((string) $row['quantity']);
            $unit = self::money((string) $row['unit_price_cents']);
            $subtotal = self::money((string) $row['subtotal_cents']);
            if ('' === $name || $quantity < 1 || $quantity > self::MAX_UNITS
                || $unit * $quantity !== $subtotal) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            $lines[] = [
                'name' => $name,
                'quantity' => $quantity,
                'unit_price_cents' => Money::toApi($unit),
                'line_total_cents' => Money::toApi($subtotal),
            ];
        }
        return $lines;
    }

    /**
     * Reproducción de R8-72: el mismo PosSaleResult reconstruido de los
     * hechos, nunca un cuerpo guardado. `row_version` es la versión ACTUAL
     * del pedido, que es la que sirve para operar después sobre él.
     *
     * @param array<string,mixed> $claim
     * @return array<string,mixed>
     */
    private static function replayWithin(Transaction_Context $tx, array $claim): array
    {
        if ('order' !== ($claim['entity_type'] ?? null)
            || 201 !== ($claim['response_code'] ?? null)) {
            throw new Transaction_Failure('pc_pos_conflict');
        }
        $orderId = Domain_Validation::sqlId((string) ($claim['entity_id'] ?? ''));
        $facts = self::factsWithin($tx, $orderId);
        return [
            'operation_id' => $claim['operation_id'],
            'order_id' => $orderId,
            'order_number' => $facts['order_number'],
            'total_cents' => Money::toApi($facts['total_cents']),
            'rounding_cents' => $facts['rounding_cents'],
            'cash_due_cents' => Money::toApi($facts['cash_due_cents']),
            'tendered_cents' => Money::toApi($facts['tendered_cents']),
            'change_cents' => Money::toApi($facts['change_cents']),
            'row_version' => $facts['row_version'],
        ];
    }

    /**
     * Huella de la cotización presencial, calculada por el servidor con la
     * caja, las variantes y sus datos de catálogo. No interviene el
     * efectivo entregado, que no forma parte del precio pactado.
     *
     * @param array{total_cents:int,lines:list<array<string,mixed>>} $quote
     */
    private static function fingerprint(
        string $sessionId,
        string $register,
        array $quote,
        int $rounding,
        int $due
    ): string {
        $parts = ['pc-pos-sale-v1', $sessionId, $register,
            (string) $quote['total_cents'], (string) $rounding, (string) $due];
        foreach ($quote['lines'] as $line) {
            $parts[] = \implode('|', [
                $line['sellable_id'],
                (string) $line['quantity'],
                $line['unit_price_cents'],
                $line['catalog_snapshot']['product_id'],
                $line['catalog_snapshot']['variant_key'],
                $line['catalog_snapshot']['title'],
            ]);
        }
        return \hash('sha256', \implode("\0", $parts));
    }

    /**
     * Semántica que el esquema no cubre: una variante por línea, importes
     * enteros comparables y efectivo suficiente para el debido mostrado.
     * El esquema ya acotó tipos, rangos y campos desconocidos.
     *
     * @return array<string,mixed>
     */
    private static function saleInput(mixed $body): array
    {
        $fields = ['cash_session_id', 'lines', 'expected_total_cents',
            'expected_rounding_cents', 'expected_cash_due_cents',
            'tendered_cents', 'idempotency_key'];
        if (!\is_array($body)
            || [] !== \array_diff(\array_keys($body), $fields)
            || [] !== \array_diff($fields, \array_keys($body))
            || !\is_string($body['cash_session_id'])
            || !\is_array($body['lines'])
            || !\array_is_list($body['lines'])
            || [] === $body['lines']
            || \count($body['lines']) > self::MAX_LINES
            || !\is_int($body['expected_rounding_cents'])
            || $body['expected_rounding_cents'] < 0
            || $body['expected_rounding_cents'] > 9
            || !\is_string($body['idempotency_key'])
            || \strlen($body['idempotency_key']) < 16
            || \strlen($body['idempotency_key']) > 128
            || !\mb_check_encoding($body['idempotency_key'], 'UTF-8')
            || 1 === \preg_match('/[\x00-\x20\x7F]/', $body['idempotency_key'])) {
            throw new Rest_Failure('pc_field_invalid', 422);
        }
        try {
            $sessionId = Domain_Validation::sqlId($body['cash_session_id']);
        } catch (\Throwable $ignored) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'cash_session_id');
        }
        $input = [
            'cash_session_id' => $sessionId,
            'expected_rounding_cents' => $body['expected_rounding_cents'],
            'idempotency_key' => $body['idempotency_key'],
        ];
        foreach (['expected_total_cents', 'expected_cash_due_cents',
            'tendered_cents'] as $field) {
            if (!\is_string($body[$field])) {
                throw new Rest_Failure('pc_field_invalid', 422, false, $field);
            }
            try {
                $input[$field] = Money::fromApi($body[$field]);
            } catch (\Throwable $ignored) {
                throw new Rest_Failure('pc_field_invalid', 422, false, $field);
            }
        }
        // El efectivo entregado no puede ser menor que el debido mostrado.
        // Se comprueba FUERA de la transacción para poder nombrar el campo:
        // dentro, solo Transaction_Failure sobrevive al rollback.
        if ($input['tendered_cents'] < $input['expected_cash_due_cents']) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'tendered_cents');
        }
        $lines = [];
        $seen = [];
        foreach ($body['lines'] as $line) {
            if (!\is_array($line)
                || [] !== \array_diff(\array_keys($line), ['sellable_id', 'quantity'])
                || !\is_string($line['sellable_id'] ?? null)
                || !\is_int($line['quantity'] ?? null)
                || $line['quantity'] < 1
                || $line['quantity'] > self::MAX_UNITS) {
                throw new Rest_Failure('pc_field_invalid', 422, false, 'lines');
            }
            try {
                $id = Domain_Validation::sqlId($line['sellable_id']);
            } catch (\Throwable $ignored) {
                throw new Rest_Failure('pc_field_invalid', 422, false, 'lines');
            }
            // Una variante repetida llega con su cantidad ya sumada: la
            // caja no decide cómo agrupar lo que el servidor cobra.
            if (isset($seen[$id])) {
                throw new Rest_Failure('pc_field_invalid', 422, false, 'lines');
            }
            $seen[$id] = true;
            $lines[] = ['sellable_id' => $id, 'quantity' => $line['quantity']];
        }
        $input['lines'] = $lines;
        return $input;
    }

    /** Rol vendedor comprobado en servidor; A y O venden en su caja. */
    private static function seller(?string $role): bool
    {
        return \in_array($role, ['A', 'O'], true)
            && $role === Access_Roles::currentRole()
            && \current_user_can('perucommerce_pos_sell')
            && (int) \get_current_user_id() > 0
            && \function_exists('get_current_blog_id')
            && (int) \get_current_blog_id() > 0
            && !(\function_exists('is_network_admin') && \is_network_admin());
    }

    /**
     * @param array<string,bool> $extra
     * @return array<string,bool>
     */
    private static function proof(array $extra = []): array
    {
        return $extra + [
            'authorized' => true, 'same_site' => true,
            'resource_checked' => true, 'state_checked' => true,
            'field_checked' => true,
        ];
    }

    /** Importe persistido ilegible: dependencia inconsistente, no 422. */
    private static function money(string $value): int
    {
        try {
            return Money::fromApi($value);
        } catch (\Throwable $ignored) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
    }

    private static function issuedAt(string $raw): string
    {
        try {
            return Business_Time::toApi(Business_Time::fromDatabase($raw));
        } catch (\Throwable $ignored) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
    }

    private static function orderNumber(string $value): string
    {
        if (1 !== \preg_match('/\A[A-Za-z0-9-]{1,40}\z/D', $value)) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        return $value;
    }

    private static function registerCode(string $code): string
    {
        if (1 !== \preg_match('/\A[a-z0-9_-]{1,32}\z/D', $code)) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        return $code;
    }
}
