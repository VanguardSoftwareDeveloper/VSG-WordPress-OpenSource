<?php
/**
 * POS V1 (docs/48 §7, D-205/D-212) — R8-83: devolución o anulación
 * presencial de un pedido POS, en UNA sola transacción.
 *
 * Un expediente `pos_return_after_delivery` en fase `closed_returned` por
 * operación (UQ case_type + source_operation_id), sus líneas en
 * `pc_pos_return_lines`, el reingreso de las unidades aptas con
 * `source_type = case`, el `external_refund` en efectivo por F sobre el
 * `initial_charge` y, si se indica una caja abierta, el `refund_cash` de
 * −F. La línea sigue ENTREGADO y el pedido FINALIZADO: F-10 sigue
 * prohibido y la devolución vive en el expediente (O-07, D-89).
 *
 * Los límites son ACUMULADOS sobre todos los expedientes del pedido y se
 * comprueban bajo el bloqueo del pedido y de sus líneas: unidades por
 * línea (§7.3) y reembolso contra R, el efectivo recibido (§7.5). El
 * ajuste `cash_rounding` nunca se reembolsa, porque el límite lo impone
 * el importe del `initial_charge`.
 *
 * @package PeruCommerce
 */

declare(strict_types=1);

namespace PeruCommerce;

if (!\defined('ABSPATH')) {
    exit;
}

final class Pos_Returns
{
    private const OP = 'pos_return';
    private const TYPE = 'pos_return_after_delivery';
    private const PHASE = 'closed_returned';
    private const REASON = 'pos_return';
    private const EVENT = 'pos_return_recorded';
    private const CAPABILITIES = [
        'perucommerce_orders_read',
        'perucommerce_refunds_record_external',
        'perucommerce_stock_manage',
    ];
    private const INSPECTIONS = ['fit_for_sale', 'not_fit', 'warranty_external'];
    private const MAX_LINES = 100;
    private const MAX_UNITS = 9999;

    /**
     * R8-83: solo A con las tres capacidades. D-216: disponible aunque el
     * POS esté desactivado, porque resuelve algo ya vendido.
     *
     * @param array<string,mixed> $context
     * @return array<string,bool>
     */
    public static function guard(array $context, ?string $role): array
    {
        if (!self::permitted($role) || !Module_Gates::allows('pos', 'write')) {
            return [];
        }
        return [
            'authorized' => true, 'same_site' => true,
            'resource_checked' => true, 'state_checked' => true,
            'field_checked' => true,
        ];
    }

    /**
     * @param array<string,mixed> $body PosReturnRecord
     * @return array<string,mixed> PosReturnResult
     */
    public static function record(string $orderId, array $body): array
    {
        self::admin();
        $orderId = Domain_Validation::sqlId($orderId);
        $input = self::input($body);
        $refund = $input['refund_cents'];
        $sessionId = $input['cash_session_id'] ?? null;
        // §7.7: el cajón solo se mueve si hay reembolso. Declarar una caja
        // para una devolución sin dinero es una instrucción contradictoria.
        if (null !== $sessionId && $refund < 1) {
            throw new Transaction_Failure('pc_pos_refund_cash_not_applicable');
        }
        $actor = Event_Actor::staff(self::CAPABILITIES);
        $scope = [
            'actor_kind' => 'staff',
            'actor_ref' => (string) \get_current_user_id(),
            'resource_kind' => 'order',
            'resource_id' => $orderId,
            'purpose' => self::OP,
        ];
        $payload = \array_merge(['order_id' => $orderId], $input);

        return Transaction::run(static function (Transaction_Context $tx) use (
            $orderId, $input, $refund, $sessionId, $actor, $scope, $payload
        ): array {
            $claim = Idempotency::claimWithin(
                $tx, $scope, self::OP, $input['idempotency_key'], $payload
            );
            if (!\in_array($claim['status'], ['new', 'replay'], true)) {
                throw new Transaction_Failure('pc_pos_conflict');
            }
            if ('replay' === $claim['status']) {
                return self::replayWithin($tx, $claim, $orderId);
            }
            $operationId = $claim['operation_id'];
            // §5/§12: la sesión (etapa 15) antes del pedido (20). A puede
            // devolver el efectivo desde cualquier caja abierta, también
            // cuando la sesión original ya se cerró.
            if (null !== $sessionId) {
                Pos_Cash_Sessions::openForLinkWithin($tx, $sessionId);
            }
            $order = $tx->lockOrder($orderId);
            if (null === $order['pos_session_id']) {
                // D-212/§4: un pedido web se corrige con R8-25 o R8-27.
                throw new Transaction_Failure('pc_pos_channel_required');
            }
            if ('cash' !== (string) $order['payment_method']
                || 'FINALIZADO' !== (string) $order['status']) {
                throw new Transaction_Failure('pc_pos_conflict');
            }
            if ((string) $order['row_version'] !== $input['expected_version']) {
                throw new Transaction_Failure('pc_pos_conflict');
            }

            $already = self::returnedUnitsWithin($tx, $orderId);
            $restock = [];
            $lines = [];
            $restocked = 0;
            foreach ($input['lines'] as $entry) {
                $lineId = $entry['line_id'];
                $line = $tx->lockOrderLine($orderId, $lineId);
                $sellableId = Domain_Validation::sqlId((string) $line['sellable_id']);
                if ('physical' !== (string) $line['kind']
                    || 'ENTREGADO' !== (string) $line['fulfillment_state']) {
                    // Solo lo entregado se devuelve (D-89); nada más puede
                    // existir en un pedido POS.
                    throw new Transaction_Failure('pc_pos_invariant_invalid');
                }
                $delivered = self::deliveredWithin($tx, $line, $sellableId);
                $pending = $delivered - ($already[$lineId] ?? 0);
                if ($pending < 0) {
                    throw new Transaction_Failure('pc_pos_invariant_invalid');
                }
                if ($entry['returned_units'] > $pending) {
                    throw new Transaction_Failure('pc_pos_return_units_exceeded');
                }
                // §7.5: el reembolso de la línea no supera lo cobrado por
                // las unidades que vuelven. El precio es el congelado al
                // vender, no el del catálogo de hoy.
                if ($entry['refund_cents'] > Money::lineSubtotal(
                    self::unitPriceWithin($tx, $orderId, $lineId),
                    $entry['returned_units']
                )) {
                    throw new Transaction_Failure('pc_pos_refund_sum_invalid');
                }
                if ($entry['restock_units'] > 0) {
                    $restock[$sellableId] = ($restock[$sellableId] ?? 0)
                        + $entry['restock_units'];
                    $restocked += $entry['restock_units'];
                }
                $lines[] = [$lineId, $sellableId, $entry['returned_units'],
                    $entry['restock_units'], $entry['inspection'],
                    $entry['refund_cents']];
            }

            $caseId = self::openCaseWithin(
                $tx, $orderId, $operationId, $input, $refund, $restocked
            );
            $tx->lockCaseForOrder($orderId, $caseId);
            foreach ($lines as $line) {
                if (1 !== $tx->execute(
                    'INSERT INTO %i (case_id,order_id,order_line_id,sellable_id,'
                        . 'returned_units,restocked_units,inspection,refund_cents,'
                        . 'created_at) VALUES (%s,%s,%s,%s,%d,%d,%s,%s,'
                        . 'UTC_TIMESTAMP(6))',
                    [Orders_Domain::table('pc_pos_return_lines'), $caseId,
                        $orderId, $line[0], $line[1], $line[2], $line[3],
                        $line[4], (string) $line[5]]
                )) {
                    throw new Transaction_Failure('pc_pos_invariant_invalid');
                }
            }
            // Las unidades y el reembolso por línea viven en la tabla del
            // expediente (D-212): el evento no las repite.
            Event_Journal::caseWithin(
                $tx, $actor, $operationId, $caseId, self::EVENT,
                null, self::REASON
            );

            if ([] !== $restock) {
                // §7.4: reingreso solo de lo apto, con el expediente como
                // origen. PHP convierte una clave numérica en entero, así
                // que los ids vuelven a cadena: `lockSellables` las exige
                // y ya bloquea en orden numérico real (etapa 50).
                $sellables = \array_map('strval', \array_keys($restock));
                $tx->lockSellables($sellables);
                foreach ($sellables as $sellableId) {
                    Inventory_Reservations::restockFromCaseWithin(
                        $tx, $actor, $operationId, $caseId, $sellableId,
                        $restock[$sellableId]
                    );
                }
            }

            if ($refund > 0) {
                // El evento comprueba por sí mismo el acumulado contra R.
                $eventId = External_Refunds::appendPosReturnWithin(
                    $tx, $actor, $operationId, $orderId, $caseId, $refund
                );
                if (null !== $sessionId) {
                    Pos_Cash_Sessions::movementWithin(
                        $tx, $sessionId, 'refund_cash', -$refund, $operationId,
                        ['order_id' => $orderId, 'payment_event_id' => $eventId,
                            'case_id' => $caseId]
                    );
                }
            }
            // La devolución no cambia el estado del pedido ni de su línea;
            // avanza su versión para que el siguiente expediente parta de
            // una lectura fresca, igual que R8-27 en el canal web.
            $version = $tx->advanceVersion(
                'pc_orders', $orderId, $input['expected_version']
            );
            Event_Journal::auditWithin(
                $tx, $actor, $operationId, 'order', $orderId,
                'pos_return_registered', self::REASON,
                \hash('sha256', \implode(':', [
                    $orderId, $input['expected_version'],
                    (string) \count($input['lines']),
                ])),
                \hash('sha256', \implode(':', [
                    $caseId, $version, (string) $refund, (string) $restocked,
                    null === $sessionId ? 'no_cash' : $sessionId,
                ]))
            );
            Idempotency::completeLocalWithin(
                $tx, $operationId, 'case', $caseId, 201
            );
            return [
                'operation_id' => $operationId,
                'order_id' => $orderId,
                'case_id' => $caseId,
                'refund_cents' => Money::toApi($refund),
                'restocked_units' => $restocked,
                'row_version' => $version,
            ];
        }, true);
    }

    /**
     * Expediente cerrado en el acto: la devolución ya ocurrió en el local.
     * `resolved_at` se fija aquí porque O-07 solo considera terminado un
     * expediente resuelto (docs/48 §7.8).
     *
     * @param array<string,mixed> $input
     */
    private static function openCaseWithin(
        Transaction_Context $tx,
        string $orderId,
        string $operationId,
        array $input,
        int $refund,
        int $restocked
    ): string {
        $snapshot = self::encode([
            'purpose' => self::TYPE,
            'reason' => $input['reason'],
            'evidence_ref' => $input['evidence'],
            'refund_cents' => (string) $refund,
            'restocked_units' => $restocked,
            'returned_lines' => \count($input['lines']),
            'cash_session_id' => $input['cash_session_id'] ?? null,
            'order_id' => $orderId,
        ], 8000);
        try {
            $written = $tx->execute(
                'INSERT INTO %i (order_id,order_line_id,case_type,source_operation_id,'
                    . 'case_phase,reason_code,created_by,assigned_to,evidence_snapshot,'
                    . 'opened_at,resolved_at,row_version) VALUES '
                    . '(%s,NULL,%s,%s,%s,%s,%s,NULL,%s,UTC_TIMESTAMP(6),'
                    . 'UTC_TIMESTAMP(6),1)',
                [Orders_Domain::table('pc_cases'), $orderId, self::TYPE,
                    $operationId, self::PHASE, self::REASON,
                    (string) \get_current_user_id(), $snapshot]
            );
        } catch (Transaction_Failure $error) {
            // La UQ (case_type, source_operation_id) impone un expediente
            // por operación: la carrera es conflicto, no fallo interno.
            throw 'pc_unique_conflict' === $error->getMessage()
                ? new Transaction_Failure('pc_pos_conflict') : $error;
        }
        if (1 !== $written) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        return self::lastId($tx);
    }

    /**
     * Unidades realmente entregadas de la línea. Se leen del compromiso,
     * que es donde vive la historia física, y se exige que coincidan con
     * la cantidad vendida: en POS la venta entrega todo (I4).
     *
     * @param array<string,mixed> $line fila bloqueada de pc_order_lines
     */
    private static function deliveredWithin(
        Transaction_Context $tx,
        array $line,
        string $sellableId
    ): int {
        $lineId = Domain_Validation::sqlId((string) $line['id']);
        $quantity = Orders_Domain::quantity((string) $line['quantity']);
        // Lectura simple: la línea ya está bloqueada FOR UPDATE y ninguna
        // escritura toca su compromiso sin ese bloqueo previo.
        $rows = $tx->rows(
            'SELECT committed_units, fulfilled_units, released_units FROM %i '
                . 'WHERE order_line_id = %s AND sellable_id = %s LIMIT 2',
            [Orders_Domain::table('pc_stock_commitments'), $lineId, $sellableId]
        );
        if (1 !== \count($rows)) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        $fulfilled = Orders_Domain::quantity((string) $rows[0]['fulfilled_units']);
        if ($fulfilled !== $quantity
            || Orders_Domain::quantity((string) $rows[0]['committed_units'])
                !== $quantity
            || '0' !== (string) $rows[0]['released_units']) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        return $fulfilled;
    }

    /** Precio congelado de la línea, ya bloqueada por esta transacción. */
    private static function unitPriceWithin(
        Transaction_Context $tx,
        string $orderId,
        string $lineId
    ): int {
        $rows = $tx->rows(
            'SELECT unit_price_cents FROM %i WHERE id = %s AND order_id = %s '
                . 'LIMIT 2',
            [Orders_Domain::table('pc_order_lines'), $lineId, $orderId]
        );
        if (1 !== \count($rows)) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        try {
            return Money::fromApi((string) $rows[0]['unit_price_cents']);
        } catch (\Throwable $ignored) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
    }

    /**
     * Unidades ya devueltas por línea en expedientes anteriores del mismo
     * pedido. La tabla es inmutable y el pedido está bloqueado, así que
     * dos devoluciones simultáneas no pueden superar el límite.
     *
     * @return array<string,int>
     */
    private static function returnedUnitsWithin(
        Transaction_Context $tx,
        string $orderId
    ): array {
        $rows = $tx->rows(
            'SELECT order_line_id, SUM(returned_units) AS units FROM %i '
                . 'WHERE order_id = %s GROUP BY order_line_id LIMIT %d',
            [Orders_Domain::table('pc_pos_return_lines'), $orderId,
                self::MAX_LINES + 1]
        );
        if (\count($rows) > self::MAX_LINES) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        $units = [];
        foreach ($rows as $row) {
            $units[Domain_Validation::sqlId((string) $row['order_line_id'])]
                = Orders_Domain::quantity((string) $row['units']);
        }
        return $units;
    }

    /**
     * Reproducción de R8-83: se reconstruye del expediente y de sus
     * líneas, nunca de un cuerpo guardado. No repite reingreso, evento ni
     * movimiento, y no exige que la caja siga abierta.
     *
     * @param array<string,mixed> $claim
     * @return array<string,mixed>
     */
    private static function replayWithin(
        Transaction_Context $tx,
        array $claim,
        string $orderId
    ): array {
        if ('case' !== ($claim['entity_type'] ?? null)
            || 201 !== ($claim['response_code'] ?? null)) {
            throw new Transaction_Failure('pc_pos_conflict');
        }
        $caseId = Domain_Validation::sqlId((string) ($claim['entity_id'] ?? ''));
        $cases = $tx->rows(
            'SELECT source_operation_id, case_phase FROM %i WHERE id = %s '
                . 'AND order_id = %s AND case_type = %s LIMIT 2',
            [Orders_Domain::table('pc_cases'), $caseId, $orderId, self::TYPE]
        );
        if (1 !== \count($cases)
            || (string) $cases[0]['source_operation_id'] !== $claim['operation_id']
            || self::PHASE !== (string) $cases[0]['case_phase']) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        $rows = $tx->rows(
            'SELECT returned_units, restocked_units, refund_cents FROM %i '
                . 'WHERE case_id = %s AND order_id = %s ORDER BY id LIMIT %d',
            [Orders_Domain::table('pc_pos_return_lines'), $caseId, $orderId,
                self::MAX_LINES + 1]
        );
        if ([] === $rows || \count($rows) > self::MAX_LINES) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        $refund = 0;
        $restocked = 0;
        foreach ($rows as $row) {
            $returned = Orders_Domain::quantity((string) $row['returned_units']);
            $units = Orders_Domain::quantity((string) $row['restocked_units']);
            if ($returned < 1 || $units > $returned) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            $refund = Money::addChecked(
                $refund, Money::fromApi((string) $row['refund_cents'])
            );
            $restocked += $units;
        }
        $orders = $tx->rows(
            'SELECT row_version FROM %i WHERE id = %s LIMIT 2',
            [Orders_Domain::table('pc_orders'), $orderId]
        );
        if (1 !== \count($orders)) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        return [
            'operation_id' => $claim['operation_id'],
            'order_id' => $orderId,
            'case_id' => $caseId,
            'refund_cents' => Money::toApi($refund),
            'restocked_units' => $restocked,
            'row_version' => Domain_Validation::sqlId(
                (string) $orders[0]['row_version']
            ),
        ];
    }

    /**
     * Semántica que el esquema no cubre: una línea del pedido a lo sumo
     * una vez, unidades repuestas solo de lo apto, y el reembolso del
     * cuerpo igual a la suma de sus líneas (§7.5).
     *
     * @return array<string,mixed>
     */
    private static function input(mixed $body): array
    {
        $expected = ['lines', 'refund_cents', 'reason', 'evidence',
            'expected_version', 'idempotency_key'];
        if (!\is_array($body) || \array_is_list($body)) {
            throw new Rest_Failure('pc_field_invalid', 422);
        }
        if (\array_key_exists('cash_session_id', $body)) {
            $expected[] = 'cash_session_id';
        }
        $keys = \array_keys($body);
        \sort($keys, \SORT_STRING);
        \sort($expected, \SORT_STRING);
        if ($keys !== $expected
            || !\is_array($body['lines'])
            || !\array_is_list($body['lines'])
            || [] === $body['lines']
            || \count($body['lines']) > self::MAX_LINES
            || !self::reason($body['reason'])
            || !self::opaqueRef($body['evidence'])
            || !\is_string($body['idempotency_key'])
            || \strlen($body['idempotency_key']) < 16
            || \strlen($body['idempotency_key']) > 128
            || !\mb_check_encoding($body['idempotency_key'], 'UTF-8')
            || 1 === \preg_match('/[\x00-\x20\x7F]/', $body['idempotency_key'])) {
            throw new Rest_Failure('pc_field_invalid', 422);
        }
        $input = [
            'reason' => $body['reason'],
            'evidence' => $body['evidence'],
            'idempotency_key' => $body['idempotency_key'],
        ];
        try {
            $input['expected_version'] = Domain_Validation::sqlId(
                (string) $body['expected_version']
            );
        } catch (\Throwable $ignored) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'expected_version');
        }
        if (\array_key_exists('cash_session_id', $body)) {
            try {
                $input['cash_session_id'] = Domain_Validation::sqlId(
                    (string) $body['cash_session_id']
                );
            } catch (\Throwable $ignored) {
                throw new Rest_Failure(
                    'pc_field_invalid', 422, false, 'cash_session_id'
                );
            }
        }
        if (!\is_string($body['refund_cents'])) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'refund_cents');
        }
        try {
            $input['refund_cents'] = Money::fromApi($body['refund_cents']);
        } catch (\Throwable $ignored) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'refund_cents');
        }

        $lines = [];
        $seen = [];
        $sum = 0;
        foreach ($body['lines'] as $line) {
            if (!\is_array($line)
                || [] !== \array_diff(\array_keys($line), ['line_id',
                    'returned_units', 'restock_units', 'inspection',
                    'refund_cents'])
                || !\is_string($line['line_id'] ?? null)
                || !\is_int($line['returned_units'] ?? null)
                || !\is_int($line['restock_units'] ?? null)
                || $line['returned_units'] < 1
                || $line['returned_units'] > self::MAX_UNITS
                || $line['restock_units'] < 0
                || $line['restock_units'] > $line['returned_units']
                || !\in_array($line['inspection'] ?? null, self::INSPECTIONS, true)
                // §7.3: lo no apto y la garantía externa no vuelven al
                // stock vendible, aunque el cliente lo pida.
                || ($line['restock_units'] > 0
                    && 'fit_for_sale' !== $line['inspection'])
                || !\is_string($line['refund_cents'] ?? null)) {
                throw new Rest_Failure('pc_field_invalid', 422, false, 'lines');
            }
            try {
                $id = Domain_Validation::sqlId($line['line_id']);
                $refund = Money::fromApi($line['refund_cents']);
            } catch (\Throwable $ignored) {
                throw new Rest_Failure('pc_field_invalid', 422, false, 'lines');
            }
            if (isset($seen[$id])) {
                throw new Rest_Failure('pc_field_invalid', 422, false, 'lines');
            }
            $seen[$id] = true;
            $sum = Money::addChecked($sum, $refund);
            $lines[] = [
                'line_id' => $id,
                'returned_units' => $line['returned_units'],
                'restock_units' => $line['restock_units'],
                'inspection' => $line['inspection'],
                'refund_cents' => $refund,
            ];
        }
        if ($sum !== $input['refund_cents']) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'refund_cents');
        }
        // Las líneas se bloquean en orden ascendente de id (etapa 30).
        \usort($lines, static fn (array $a, array $b): int
            => \strlen($a['line_id']) <=> \strlen($b['line_id'])
                ?: \strcmp($a['line_id'], $b['line_id']));
        $input['lines'] = $lines;
        return $input;
    }

    /** Motivo del comerciante: texto, sin controles ni cadena vacía. */
    private static function reason(mixed $text): bool
    {
        return \is_string($text)
            && \mb_check_encoding($text, 'UTF-8')
            && '' !== \trim($text)
            && \mb_strlen($text, 'UTF-8') <= 1000
            && 1 !== \preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text);
    }

    /**
     * Constancia externa como referencia opaca, igual que R8-27: el
     * plugin no custodia el documento ni admite una URL o un relato.
     */
    private static function opaqueRef(mixed $text): bool
    {
        return \is_string($text)
            && \strlen($text) >= 8 && \strlen($text) <= 500
            && 1 === \preg_match('/\A[A-Za-z0-9._:-]+\z/D', $text);
    }

    private static function permitted(?string $role): bool
    {
        if ('A' !== $role || 'A' !== Access_Roles::currentRole()
            || (int) \get_current_user_id() < 1
            || !\function_exists('get_current_blog_id')
            || (int) \get_current_blog_id() < 1
            || (\function_exists('is_network_admin') && \is_network_admin())) {
            return false;
        }
        foreach (self::CAPABILITIES as $capability) {
            if (!\current_user_can($capability)) {
                return false;
            }
        }
        return true;
    }

    private static function admin(): void
    {
        if (!self::permitted(Access_Roles::currentRole())
            || !Module_Gates::allows('pos', 'write')) {
            throw new Rest_Failure('pc_access_denied', 403);
        }
    }

    /** @param array<string,mixed> $data */
    private static function encode(array $data, int $limit): string
    {
        $json = \json_encode($data,
            \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
        if (!\is_string($json) || \strlen($json) > $limit) {
            throw new Transaction_Failure('pc_pos_input_invalid');
        }
        return $json;
    }

    private static function lastId(Transaction_Context $tx): string
    {
        $rows = $tx->rows('SELECT LAST_INSERT_ID() AS id');
        if (1 !== \count($rows)) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        return Domain_Validation::sqlId((string) $rows[0]['id']);
    }
}
