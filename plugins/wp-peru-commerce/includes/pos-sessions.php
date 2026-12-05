<?php
/**
 * POS V1 (docs/48 §5, §11) — sesiones de caja R8-73…R8-79.
 *
 * Una sesión abierta por caja y por persona (UQ open_register_code y
 * open_user_id). El esperado se calcula SIEMPRE desde los movimientos, no
 * desde contadores, y la diferencia se deriva al leer: tras el cierre no
 * puede contradecir a sus términos porque no se almacena.
 *
 * Arqueo ciego (D-204): O declara el efectivo contado sin ver el esperado;
 * solo `cash_session_review` (A) recibe esperado y diferencia.
 */
declare(strict_types=1);

namespace PeruCommerce;

if (!\defined('ABSPATH')) { exit; }

final class Pos_Sessions
{
    private const OPEN_OP = 'pos_session_open';
    private const MOVEMENT_OP = 'pos_cash_movement';
    private const CLOSE_OP = 'pos_session_close';
    private const FORCE_OP = 'pos_session_force_close';
    private const ENTITY = 'cash_session';
    /** Movimientos devueltos en R8-78; el DTO acota la lista a 500. */
    private const MAX_MOVEMENTS = 500;

    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) { return; }
        Bootstrap::loadEvents();
        self::$registered = true;
    }

    /**
     * Rol y capacidad de operación propia. No concede recurso: cada
     * operación comprueba además la sesión concreta bajo bloqueo.
     */
    private static function operatorAllowed(?string $role): bool
    {
        return \in_array($role, ['A','O'], true)
            && $role === Access_Roles::currentRole()
            && \current_user_can('perucommerce_cash_session_operate')
            && (int) \get_current_user_id() > 0
            && (int) \get_current_blog_id() > 0
            && !(\function_exists('is_network_admin') && \is_network_admin());
    }

    /** `cash_session_review` es exclusiva de A (D-204): nunca se amplía. */
    private static function reviewerAllowed(?string $role): bool
    {
        return 'A' === $role
            && $role === Access_Roles::currentRole()
            && \current_user_can('perucommerce_cash_session_review')
            && (int) \get_current_user_id() > 0
            && (int) \get_current_blog_id() > 0
            && !(\function_exists('is_network_admin') && \is_network_admin());
    }

    /** R8-75: ingresos y retiros solo A con `cash_movements_record`. */
    private static function recorderAllowed(?string $role): bool
    {
        return 'A' === $role
            && $role === Access_Roles::currentRole()
            && \current_user_can('perucommerce_cash_movements_record')
            && (int) \get_current_user_id() > 0
            && (int) \get_current_blog_id() > 0
            && !(\function_exists('is_network_admin') && \is_network_admin());
    }

    /** @return array<string,bool> */
    private static function proof(array $extra = []): array
    {
        return $extra + [
            'authorized' => true, 'same_site' => true,
            'resource_checked' => true, 'state_checked' => true,
            'field_checked' => true,
        ];
    }

    /**
     * R8-73: la apertura es siempre para quien llama. No comprueba aquí
     * `pos.enabled` ni la caja: son regla de negocio y se resuelven en la
     * transacción, con la fila de ajustes bloqueada (§4, D-216).
     */
    public static function guardOpen(array $context, ?string $role): array
    {
        if (!self::operatorAllowed($role)
            || !Module_Gates::allows('pos','sessions')) {
            return [];
        }
        return self::proof(['pos_self_open' => true]);
    }

    /** R8-74: lectura de la propia sesión, sin esperado ni diferencia. */
    public static function guardCurrent(array $context, ?string $role): array
    {
        // `current()` consulta por `open_user_id`, de modo que el alcance
        // es siempre quien llama: no hay recurso ajeno que comprobar y la
        // ausencia de sesión abierta responde 404, no la de otra persona.
        return self::operatorAllowed($role) && Module_Gates::allows('pos','read')
            ? self::proof(['pos_self_scope' => true]) : [];
    }

    /** R8-76: cierre de la PROPIA sesión abierta, comprobado en servidor. */
    public static function guardClose(array $context, ?string $role): array
    {
        if (!self::operatorAllowed($role)
            || !Module_Gates::allows('pos','sessions')) {
            return [];
        }
        try {
            $sessionId = Domain_Validation::sqlId($context['path']['id'] ?? '');
        } catch (\Throwable $ignored) {
            return [];
        }
        $user = (string) \get_current_user_id();
        try {
            $own = Transaction::run(
                static function (Transaction_Context $tx) use ($sessionId,$user): bool {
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
        // El cierre forzado de una sesión ajena es R8-79, nunca R8-76.
        return $own ? self::proof(['pos_own_open_session' => true]) : [];
    }

    /** R8-77/R8-78: revisión de sesiones ajenas, solo A y solo lectura. */
    public static function guardReview(array $context, ?string $role): array
    {
        return self::reviewerAllowed($role) && Module_Gates::allows('pos', 'read')
            ? self::proof() : [];
    }

    /**
     * R8-79: el cierre forzado de una sesión ajena escribe en la caja, así
     * que exige la misma puerta `pos.sessions` que declara
     * `Rest_Router::GATES` para su ruta, no la de lectura. El contexto de
     * la petición no incluye el método, de modo que no se deriva de él.
     */
    public static function guardForceClose(array $context, ?string $role): array
    {
        return self::reviewerAllowed($role) && Module_Gates::allows('pos', 'sessions')
            ? self::proof() : [];
    }

    /** R8-75: A registra en cualquier sesión ABIERTA de la instalación. */
    public static function guardMovement(array $context, ?string $role): array
    {
        return self::recorderAllowed($role) && Module_Gates::allows('pos','sessions')
            ? self::proof() : [];
    }

    /**
     * R8-73 (§5, §12): fila de ajustes FOR UPDATE -> comprobación de
     * `pos.enabled` y de la caja -> inserción. Las UQ de apertura traducen
     * la carrera a `pos_register_busy` o `pos_session_already_open`.
     *
     * @param array<string,mixed> $body CashSessionOpen
     * @return array<string,mixed> CashSession
     */
    public static function open(array $body): array
    {
        $role = Access_Roles::currentRole();
        if (!self::operatorAllowed($role)) {
            throw new Rest_Failure('pc_access_denied', 403);
        }
        $body = self::openInput($body);
        $float = Money::fromApi($body['opening_float_cents']);
        $actor = Event_Actor::staff(['perucommerce_cash_session_operate']);
        $user = (string) \get_current_user_id();
        $scope = [
            'actor_kind' => 'staff', 'actor_ref' => $user,
            'resource_kind' => 'settings', 'resource_id' => '0',
            'purpose' => self::OPEN_OP,
        ];
        return Transaction::run(static function (Transaction_Context $tx) use (
            $body, $float, $actor, $user, $scope
        ): array {
            $claim = Idempotency::claimWithin(
                $tx, $scope, self::OPEN_OP, $body['idempotency_key'], $body
            );
            if ('replay' === $claim['status']) {
                // D-214: el reintento confirmado devuelve la misma sesión
                // aunque ya se haya cerrado o el POS se haya desactivado.
                return self::replaySession($tx, $claim, $user);
            }
            if ('new' !== $claim['status']) {
                throw new Transaction_Failure('pc_pos_conflict');
            }
            // §12: la fila de ajustes se bloquea ANTES de cualquier sesión,
            // así una apertura no se cuela durante una desactivación R8-46.
            $settings = Settings_Store::readWithin($tx, true)['settings'];
            if (!Settings_Store::posRegisterActive($settings, $body['register_code'])) {
                throw new Transaction_Failure('pc_pos_disabled');
            }
            // §12: bloquear las dos UQ de apertura antes de insertar, para
            // devolver la causa exacta en lugar de un 1062 indistinguible.
            // La caja ocupada prevalece como causa, con independencia del
            // orden de los ids: una misma persona puede además tener abierta
            // otra caja, y ambas razones son ciertas.
            $slots = $tx->lockOpenCashSessionSlots($body['register_code'], $user);
            foreach ($slots as $open) {
                if ((string) $open['register_code'] === $body['register_code']) {
                    throw new Transaction_Failure('pc_pos_register_busy');
                }
            }
            if ([] !== $slots) {
                throw new Transaction_Failure('pc_pos_session_already_open');
            }
            $date = Business_Time::dateInBusinessZone(
                Business_Time::nowUtc(), 'America/Lima'
            );
            if (1 !== $tx->execute(
                'INSERT INTO %i (register_code,status,open_register_code,open_user_id,'
                    . 'opened_by,opening_float_cents,business_date,opened_at,'
                    . 'created_at,updated_at,row_version) VALUES '
                    . '(%s,%s,%s,%s,%s,%s,%s,UTC_TIMESTAMP(6),'
                    . 'UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),1)',
                [Orders_Domain::table('pc_cash_sessions'), $body['register_code'],
                    'open', $body['register_code'], $user, $user,
                    (string) $float, $date]
            )) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            $sessionId = self::lastId($tx);
            // Bloquear la fila recién creada deja la sesión en la etapa 15
            // con los mismos prerequisitos que una venta o un cierre.
            $session = $tx->lockCashSession($sessionId);
            if (null === $session || 'open' !== (string) $session['status']) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            Event_Journal::auditWithin(
                $tx, $actor, $claim['operation_id'], self::ENTITY, $sessionId,
                'pos_session_opened', 'pos_session_open'
            );
            Idempotency::completeLocalWithin(
                $tx, $claim['operation_id'], self::ENTITY, $sessionId, 201
            );
            return self::sessionView($tx, $session, $user);
        });
    }

    /**
     * R8-74 (§4): la sesión abierta de quien llama. Sin sesión abierta
     * responde 404 para no revelar sesiones de otras personas.
     *
     * @return array<string,mixed> CashSession
     */
    public static function current(): array
    {
        $role = Access_Roles::currentRole();
        if (!self::operatorAllowed($role)) {
            throw new Rest_Failure('pc_access_denied', 403);
        }
        $user = (string) \get_current_user_id();
        $view = Transaction::run(
            static function (Transaction_Context $tx) use ($user): ?array {
                $rows = $tx->rows(
                    'SELECT id, register_code, status, opened_by, '
                        . 'opening_float_cents, business_date, opened_at, row_version '
                        . 'FROM %i WHERE open_user_id = %s LIMIT 2',
                    [Orders_Domain::table('pc_cash_sessions'), $user]
                );
                if (1 !== \count($rows)) {
                    return null;
                }
                return self::sessionView($tx, $rows[0], $user);
            }
        );
        if (null === $view) {
            throw new Rest_Failure('pc_not_found', 404);
        }
        return $view;
    }

    /**
     * R8-75 (§5): `pay_in` o `pay_out` con motivo, de al menos 1 céntimo
     * (D-213). A puede registrar en cualquier sesión ABIERTA; una sesión
     * cerrada nunca admite movimientos.
     *
     * @param array<string,mixed> $body CashMovementCreate
     * @return array<string,mixed> MutationResult
     */
    public static function movement(string $sessionId, array $body): array
    {
        $role = Access_Roles::currentRole();
        if (!self::recorderAllowed($role)) {
            throw new Rest_Failure('pc_access_denied', 403);
        }
        $sessionId = Domain_Validation::sqlId($sessionId);
        $body = self::movementInput($body);
        $amount = Money::fromApi($body['amount_cents']);
        $actor = Event_Actor::staff(['perucommerce_cash_movements_record']);
        $scope = [
            'actor_kind' => 'staff', 'actor_ref' => (string) \get_current_user_id(),
            'resource_kind' => self::ENTITY, 'resource_id' => $sessionId,
            'purpose' => self::MOVEMENT_OP,
        ];
        return Transaction::run(static function (Transaction_Context $tx) use (
            $sessionId, $body, $amount, $actor, $scope
        ): array {
            $claim = Idempotency::claimWithin(
                $tx, $scope, self::MOVEMENT_OP, $body['idempotency_key'], $body
            );
            if ('replay' === $claim['status']) {
                return self::replayMutation($tx, $claim, $sessionId);
            }
            if ('new' !== $claim['status']) {
                throw new Transaction_Failure('pc_pos_conflict');
            }
            $session = $tx->lockCashSession($sessionId);
            if (null === $session) {
                throw new Transaction_Failure('pc_pos_not_found');
            }
            if ('open' !== (string) $session['status']) {
                throw new Transaction_Failure('pc_pos_session_closed');
            }
            if ((string) $session['row_version'] !== $body['expected_version']) {
                throw new Transaction_Failure('pc_version_conflict');
            }
            $links = ['reason' => $body['reason']];
            if (\array_key_exists('order_id', $body)) {
                // El pedido citado es trazabilidad del motivo (por ejemplo un
                // vuelto omitido), no un asiento del libro de ese pedido.
                $links['order_id'] = self::citedOrder($tx, $body['order_id']);
            }
            $movement = Pos_Cash_Sessions::movementWithin(
                $tx, $sessionId, $body['kind'],
                'pay_out' === $body['kind'] ? -$amount : $amount,
                $claim['operation_id'], $links
            );
            Event_Journal::auditWithin(
                $tx, $actor, $claim['operation_id'], self::ENTITY, $sessionId,
                'pos_cash_movement_recorded', $body['kind'],
                null, \hash('sha256', $movement['movement_id'])
            );
            Idempotency::completeLocalWithin(
                $tx, $claim['operation_id'], self::ENTITY, $sessionId, 200
            );
            return [
                'operation_id' => $claim['operation_id'],
                'entity_id' => $sessionId,
                'row_version' => $movement['row_version'],
                'result' => 'pos_cash_movement_recorded',
            ];
        });
    }

    /**
     * R8-76 (§5): arqueo ciego de la propia sesión. El servidor fija
     * `expected_cents` y `counted_cents`, inmutables tras el cierre.
     *
     * @param array<string,mixed> $body CashSessionClose
     * @return array<string,mixed> CashSessionCloseResult
     */
    public static function close(string $sessionId, array $body): array
    {
        $role = Access_Roles::currentRole();
        if (!self::operatorAllowed($role)) {
            throw new Rest_Failure('pc_access_denied', 403);
        }
        return self::closeWithin(
            $sessionId, self::closeInput($body, false), false,
            Event_Actor::staff(['perucommerce_cash_session_operate'])
        );
    }

    /**
     * R8-79 (§5): A cierra una sesión ajena con motivo y, si lo tiene, el
     * conteo. Sin conteo, `counted_cents` queda NULL y la diferencia queda
     * pendiente de revisión; nunca se reabre la sesión cerrada.
     *
     * @param array<string,mixed> $body CashSessionForceClose
     * @return array<string,mixed> CashSessionCloseResult
     */
    public static function forceClose(string $sessionId, array $body): array
    {
        $role = Access_Roles::currentRole();
        if (!self::reviewerAllowed($role)) {
            throw new Rest_Failure('pc_access_denied', 403);
        }
        return self::closeWithin(
            $sessionId, self::closeInput($body, true), true,
            Event_Actor::staff(['perucommerce_cash_session_review'])
        );
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    private static function closeWithin(
        string $sessionId, array $body, bool $forced, Event_Actor $actor
    ): array {
        $sessionId = Domain_Validation::sqlId($sessionId);
        $operation = $forced ? self::FORCE_OP : self::CLOSE_OP;
        $user = (string) \get_current_user_id();
        $scope = [
            'actor_kind' => 'staff', 'actor_ref' => $user,
            'resource_kind' => self::ENTITY, 'resource_id' => $sessionId,
            'purpose' => $operation,
        ];
        return Transaction::run(static function (Transaction_Context $tx) use (
            $sessionId, $body, $forced, $operation, $actor, $user, $scope
        ): array {
            $claim = Idempotency::claimWithin(
                $tx, $scope, $operation, $body['idempotency_key'], $body
            );
            if ('replay' === $claim['status']) {
                // D-214: devuelve el resultado del cierre ya confirmado,
                // nunca vuelve a cerrar ni reinterpreta el conteo.
                return self::replayClose($tx, $claim, $sessionId);
            }
            if ('new' !== $claim['status']) {
                throw new Transaction_Failure('pc_pos_conflict');
            }
            $session = $tx->lockCashSession($sessionId);
            if (null === $session) {
                throw new Transaction_Failure('pc_pos_not_found');
            }
            if ('open' !== (string) $session['status']) {
                throw new Transaction_Failure('pc_pos_session_closed');
            }
            if (!$forced && (string) $session['opened_by'] !== $user) {
                // R8-76 cierra solo la propia; la ajena exige R8-79.
                throw new Transaction_Failure('pc_pos_denied');
            }
            if ((string) $session['row_version'] !== $body['expected_version']) {
                throw new Transaction_Failure('pc_version_conflict');
            }
            $version = (string) $session['row_version'];
            $expected = self::expectedWithin($tx, $sessionId, $session);
            $counted = \array_key_exists('counted_cents', $body)
                ? Money::fromApi($body['counted_cents']) : null;
            $status = $forced ? 'force_closed' : 'closed';
            $columns = 'status = %s, closed_at = UTC_TIMESTAMP(6), closed_by = %s, '
                . 'expected_cents = %s, counted_cents = NULLIF(%s,%s), '
                . 'close_reason = NULLIF(%s,%s), open_register_code = NULL, '
                . 'open_user_id = NULL, updated_at = UTC_TIMESTAMP(6)';
            if (1 !== $tx->execute(
                'UPDATE %i SET ' . $columns
                    . ' WHERE id = %s AND status = %s AND row_version = %s',
                [Orders_Domain::table('pc_cash_sessions'), $status, $user,
                    (string) $expected, null === $counted ? '' : (string) $counted, '',
                    $body['reason'] ?? '', '',
                    $sessionId, 'open', $version]
            )) {
                throw new Transaction_Failure('pc_version_conflict');
            }
            $tx->advanceVersion('pc_cash_sessions', $sessionId, $version);
            $pending = External_Documents::pendingCountWithin($tx, $sessionId);
            Event_Journal::auditWithin(
                $tx, $actor, $claim['operation_id'], self::ENTITY, $sessionId,
                $forced ? 'pos_session_force_closed' : 'pos_session_closed',
                $forced ? 'pos_session_force_close' : 'pos_session_close',
                null,
                \hash('sha256', $status . ':' . $expected . ':'
                    . (null === $counted ? 'null' : (string) $counted))
            );
            Idempotency::completeLocalWithin(
                $tx, $claim['operation_id'], self::ENTITY, $sessionId, 200
            );
            return self::closeView(
                $sessionId, $status, $counted, $expected, $pending
            );
        });
    }

    /**
     * R8-77 (§4): listado con esperado y diferencia, solo A. Calcula el
     * esperado de las sesiones abiertas y conserva el almacenado en las
     * cerradas, que es inmutable.
     *
     * @param array<string,mixed> $query
     * @return array<string,mixed> CashSessionPage
     */
    public static function page(array $query): array
    {
        if (!self::reviewerAllowed(Access_Roles::currentRole())) {
            throw new Rest_Failure('pc_access_denied', 403);
        }
        $window = Rest_Pagination::window($query);
        $state = $query['state'] ?? null;
        $register = $query['register_code'] ?? null;
        $date = $query['business_date'] ?? null;
        if (null !== $state && !\in_array($state, ['open','closed','force_closed'], true)) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'state');
        }
        if (null !== $register
            && (!\is_string($register)
                || 1 !== \preg_match('/\A[a-z0-9_-]{1,32}\z/D', $register))) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'register_code');
        }
        if (null !== $date) {
            if (!\is_string($date)) {
                throw new Rest_Failure('pc_field_invalid', 422, false, 'business_date');
            }
            $date = Business_Time::localDate($date);
        }
        $sql = 'SELECT id, register_code, status, opened_by, opening_float_cents, '
            . 'business_date, opened_at, closed_at, counted_cents, expected_cents '
            . 'FROM %i';
        $args = [Orders_Domain::table('pc_cash_sessions')];
        $where = [];
        if (null !== $state) { $where[] = 'status = %s'; $args[] = $state; }
        if (null !== $register) { $where[] = 'register_code = %s'; $args[] = $register; }
        if (null !== $date) { $where[] = 'business_date = %s'; $args[] = $date; }
        if ([] !== $where) {
            $sql .= ' WHERE ' . \implode(' AND ', $where);
        }
        $sql .= ' ORDER BY opened_at DESC, id DESC LIMIT %d OFFSET %d';
        \array_push($args, $window['fetch'], $window['offset']);
        $rows = Transaction::run(
            static function (Transaction_Context $tx) use ($sql, $args, $window): array {
                $records = $tx->rows($sql, $args);
                $items = [];
                foreach ($records as $index => $row) {
                    if ($index >= $window['per_page']) {
                        // Centinela de has_more; no se serializa.
                        $items[] = [];
                        break;
                    }
                    $items[] = self::summaryWithin($tx, $row);
                }
                return $items;
            }
        );
        return Rest_Pagination::envelope($rows, $window);
    }

    /**
     * R8-78 (§4): detalle con esperado, diferencia y movimientos, solo A.
     *
     * @return array<string,mixed> CashSessionDetail
     */
    public static function detail(string $sessionId): array
    {
        if (!self::reviewerAllowed(Access_Roles::currentRole())) {
            throw new Rest_Failure('pc_access_denied', 403);
        }
        $sessionId = Domain_Validation::sqlId($sessionId);
        $view = Transaction::run(
            static function (Transaction_Context $tx) use ($sessionId): ?array {
                $rows = $tx->rows(
                    'SELECT id, register_code, status, opened_by, opening_float_cents, '
                        . 'business_date, opened_at, closed_at, closed_by, counted_cents, '
                        . 'expected_cents, close_reason, row_version '
                        . 'FROM %i WHERE id = %s LIMIT 2',
                    [Orders_Domain::table('pc_cash_sessions'), $sessionId]
                );
                if (1 !== \count($rows)) {
                    return null;
                }
                $row = $rows[0];
                $detail = self::summaryWithin($tx, $row);
                $detail['opening_float_cents'] = Orders_Domain::money(
                    (string) $row['opening_float_cents']
                );
                $detail['row_version'] = Orders_Domain::id((string) $row['row_version']);
                $detail['close_reason'] = null === $row['close_reason']
                    ? null : (string) $row['close_reason'];
                $detail['closed_by_user_id'] = null === $row['closed_by']
                    ? null : Orders_Domain::id((string) $row['closed_by']);
                $detail['pending_documents_count'] =
                    External_Documents::pendingCountWithin($tx, $sessionId);
                $detail['movements'] = self::movementsWithin($tx, $sessionId);
                // El esperado del detalle no es opcional: una sesión abierta
                // lo calcula y una cerrada conserva el inmutable.
                if (!\is_string($detail['expected_cents'] ?? null)) {
                    throw new Transaction_Failure('pc_pos_invariant_invalid');
                }
                return $detail;
            }
        );
        if (null === $view) {
            throw new Rest_Failure('pc_not_found', 404);
        }
        return $view;
    }

    /**
     * §5: esperado = fondo + Σ movimientos, calculado en el servidor sobre
     * la sesión ya bloqueada. Nunca se deriva de un contador almacenado.
     *
     * @param array<string,mixed> $session
     */
    public static function expectedWithin(
        Transaction_Context $tx, string $sessionId, array $session
    ): int {
        $rows = $tx->rows(
            'SELECT COUNT(*) AS movements, COALESCE(SUM(amount_cents),0) AS total '
                . 'FROM %i WHERE session_id = %s',
            [Orders_Domain::table('pc_cash_session_movements'), $sessionId]
        );
        if (1 !== \count($rows)
            || !\is_string($rows[0]['total'] ?? null)
            || !\is_string($rows[0]['movements'] ?? null)) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        if ((int) $rows[0]['movements'] > self::MAX_MOVEMENTS) {
            // Una sesión con más movimientos de los que el contrato puede
            // proyectar se revisa por expediente, no se resume a medias.
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        $expected = Money::addChecked(
            Money::fromApi((string) $session['opening_float_cents']),
            Money::fromSignedLedger((string) $rows[0]['total'])
        );
        if ($expected < 0) {
            // El cajón no puede deber efectivo: un esperado negativo es una
            // violación de I5 que resuelve la conciliación (R8-29/30).
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        return $expected;
    }

    /**
     * CashSession: sin esperado ni diferencia, para cualquier actor (§4).
     *
     * @param array<string,mixed> $session
     * @return array<string,mixed>
     */
    private static function sessionView(
        Transaction_Context $tx, array $session, string $user
    ): array {
        $sessionId = Orders_Domain::id((string) $session['id']);
        return [
            'id' => $sessionId,
            'register_code' => self::registerCode((string) $session['register_code']),
            'status' => self::status((string) $session['status']),
            'opened_by_self' => (string) $session['opened_by'] === $user,
            'opening_float_cents' => Orders_Domain::money(
                (string) $session['opening_float_cents']
            ),
            'business_date' => Business_Time::localDate((string) $session['business_date']),
            'opened_at' => Orders_Domain::utc((string) $session['opened_at']),
            'row_version' => Orders_Domain::id((string) $session['row_version']),
            'pending_documents_count' =>
                External_Documents::pendingCountWithin($tx, $sessionId),
        ];
    }

    /**
     * CashSessionSummary (R8-77) y base de CashSessionDetail (R8-78): la
     * diferencia se deriva al leer y es NULL sin conteo declarado.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function summaryWithin(Transaction_Context $tx, array $row): array
    {
        $sessionId = Orders_Domain::id((string) $row['id']);
        $open = 'open' === (string) $row['status'];
        if ($open !== (null === $row['closed_at'])) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        $expected = $open
            ? self::expectedWithin($tx, $sessionId, $row)
            : (\is_string($row['expected_cents'] ?? null)
                ? Money::fromApi((string) $row['expected_cents']) : null);
        $counted = null === $row['counted_cents']
            ? null : Money::fromApi((string) $row['counted_cents']);
        $summary = [
            'id' => $sessionId,
            'register_code' => self::registerCode((string) $row['register_code']),
            'status' => self::status((string) $row['status']),
            'opened_by_user_id' => Orders_Domain::id((string) $row['opened_by']),
            'business_date' => Business_Time::localDate((string) $row['business_date']),
            'opened_at' => Orders_Domain::utc((string) $row['opened_at']),
            'closed_at' => null === $row['closed_at']
                ? null : Orders_Domain::utc((string) $row['closed_at']),
            'counted_cents' => null === $counted ? null : Money::toApi($counted),
            'difference_cents' => null === $counted || null === $expected
                ? null : Money::toLedger($counted - $expected),
        ];
        if (null !== $expected) {
            $summary['expected_cents'] = Money::toApi($expected);
        }
        return $summary;
    }

    /**
     * Movimientos inmutables de la sesión, en orden de inserción (ix_1).
     *
     * @return list<array<string,mixed>>
     */
    private static function movementsWithin(
        Transaction_Context $tx, string $sessionId
    ): array {
        $rows = $tx->rows(
            'SELECT id, kind, amount_cents, order_id, case_id, reason, '
                . 'tendered_cents, change_cents, actor_user_id, occurred_at '
                . 'FROM %i WHERE session_id = %s ORDER BY id LIMIT %d',
            [Orders_Domain::table('pc_cash_session_movements'), $sessionId,
                self::MAX_MOVEMENTS + 1]
        );
        if (\count($rows) > self::MAX_MOVEMENTS) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        $movements = [];
        foreach ($rows as $row) {
            $kind = (string) $row['kind'];
            if (!\in_array($kind, [
                'sale_cash','web_cash_in','pay_in','pay_out','refund_cash',
            ], true)) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            $movement = [
                'id' => Orders_Domain::id((string) $row['id']),
                'kind' => $kind,
                'amount_cents' => Money::toLedger(
                    Money::fromSignedLedger((string) $row['amount_cents'])
                ),
                'actor_user_id' => Orders_Domain::id((string) $row['actor_user_id']),
                'occurred_at' => Orders_Domain::utc((string) $row['occurred_at']),
            ];
            foreach (['order_id' => 'order_id', 'case_id' => 'case_id'] as $column => $field) {
                if (null !== $row[$column]) {
                    $movement[$field] = Orders_Domain::id((string) $row[$column]);
                }
            }
            if (null !== $row['reason']) {
                $movement['reason'] = (string) $row['reason'];
            }
            foreach (['tendered_cents','change_cents'] as $column) {
                if (null !== $row[$column]) {
                    $movement[$column] = Orders_Domain::money((string) $row[$column]);
                }
            }
            $movements[] = $movement;
        }
        return $movements;
    }

    /**
     * El pedido citado en el motivo existe en esta instalación. No crea
     * vínculo financiero: `pay_in`/`pay_out` nunca llevan evento de pago.
     */
    private static function citedOrder(Transaction_Context $tx, string $orderId): string
    {
        $orderId = Domain_Validation::sqlId($orderId);
        $rows = $tx->rows(
            'SELECT id FROM %i WHERE id = %s LIMIT 2',
            [Orders_Domain::table('pc_orders'), $orderId]
        );
        if (1 !== \count($rows)) {
            throw new Transaction_Failure('pc_pos_not_found');
        }
        return $orderId;
    }

    /**
     * @param array{operation_id:string,entity_type:?string,entity_id:?string,response_code:?int} $claim
     * @return array<string,mixed>
     */
    private static function replaySession(
        Transaction_Context $tx, array $claim, string $user
    ): array {
        $sessionId = self::replayEntity($claim, 201);
        $rows = $tx->rows(
            'SELECT id, register_code, status, opened_by, opening_float_cents, '
                . 'business_date, opened_at, row_version FROM %i WHERE id = %s LIMIT 2',
            [Orders_Domain::table('pc_cash_sessions'), $sessionId]
        );
        if (1 !== \count($rows)) {
            throw new Transaction_Failure('pc_pos_conflict');
        }
        return self::sessionView($tx, $rows[0], $user);
    }

    /**
     * @param array{operation_id:string,entity_type:?string,entity_id:?string,response_code:?int} $claim
     * @return array<string,mixed>
     */
    private static function replayMutation(
        Transaction_Context $tx, array $claim, string $sessionId
    ): array {
        if (self::replayEntity($claim, 200) !== $sessionId) {
            throw new Transaction_Failure('pc_pos_conflict');
        }
        $rows = $tx->rows(
            'SELECT m.id, s.row_version FROM %i m INNER JOIN %i s '
                . 'ON s.id = m.session_id WHERE m.idempotency_id = %s '
                . 'AND m.session_id = %s ORDER BY m.id LIMIT 2',
            [Orders_Domain::table('pc_cash_session_movements'),
                Orders_Domain::table('pc_cash_sessions'),
                $claim['operation_id'], $sessionId]
        );
        if (1 !== \count($rows)) {
            throw new Transaction_Failure('pc_pos_conflict');
        }
        return [
            'operation_id' => $claim['operation_id'],
            'entity_id' => $sessionId,
            'row_version' => Orders_Domain::id((string) $rows[0]['row_version']),
            'result' => 'pos_cash_movement_recorded',
        ];
    }

    /**
     * @param array{operation_id:string,entity_type:?string,entity_id:?string,response_code:?int} $claim
     * @return array<string,mixed>
     */
    private static function replayClose(
        Transaction_Context $tx, array $claim, string $sessionId
    ): array {
        if (self::replayEntity($claim, 200) !== $sessionId) {
            throw new Transaction_Failure('pc_pos_conflict');
        }
        $rows = $tx->rows(
            'SELECT status, counted_cents, expected_cents FROM %i '
                . 'WHERE id = %s LIMIT 2',
            [Orders_Domain::table('pc_cash_sessions'), $sessionId]
        );
        if (1 !== \count($rows)
            || !\in_array((string) $rows[0]['status'], ['closed','force_closed'], true)
            || !\is_string($rows[0]['expected_cents'] ?? null)) {
            throw new Transaction_Failure('pc_pos_conflict');
        }
        return self::closeView(
            $sessionId, (string) $rows[0]['status'],
            null === $rows[0]['counted_cents']
                ? null : Money::fromApi((string) $rows[0]['counted_cents']),
            Money::fromApi((string) $rows[0]['expected_cents']),
            External_Documents::pendingCountWithin($tx, $sessionId)
        );
    }

    /**
     * @param array{entity_type:?string,entity_id:?string,response_code:?int} $claim
     */
    private static function replayEntity(array $claim, int $code): string
    {
        if (self::ENTITY !== ($claim['entity_type'] ?? null)
            || $code !== ($claim['response_code'] ?? null)) {
            throw new Transaction_Failure('pc_pos_conflict');
        }
        try {
            return Domain_Validation::sqlId((string) $claim['entity_id']);
        } catch (\Throwable $ignored) {
            throw new Transaction_Failure('pc_pos_conflict');
        }
    }

    /**
     * §4: el esperado y la diferencia solo viajan a quien tiene
     * `cash_session_review`. A O se le devuelve su conteo declarado.
     *
     * @return array<string,mixed>
     */
    private static function closeView(
        string $sessionId, string $status, ?int $counted, int $expected, int $pending
    ): array {
        $view = [
            'session_id' => $sessionId,
            'status' => $status,
            'counted_cents' => null === $counted ? null : Money::toApi($counted),
            'pending_documents_count' => $pending,
        ];
        if (\current_user_can('perucommerce_cash_session_review')) {
            $view['expected_cents'] = Money::toApi($expected);
            $view['difference_cents'] = null === $counted
                ? null : Money::toLedger($counted - $expected);
        }
        return $view;
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array<string,mixed>
     */
    private static function openInput(mixed $body): array
    {
        if (!\is_array($body) || \array_is_list($body)) {
            throw new Rest_Failure('pc_field_invalid', 422);
        }
        self::requireFields($body, ['register_code','opening_float_cents','idempotency_key'], []);
        if (!\is_string($body['register_code'])
            || 1 !== \preg_match('/\A[a-z0-9_-]{1,32}\z/D', $body['register_code'])) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'register_code');
        }
        if (!\is_string($body['opening_float_cents'])) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'opening_float_cents');
        }
        try {
            // D-213: el fondo inicial sí puede ser 0.
            Money::requireNonnegative(Money::fromApi($body['opening_float_cents']));
        } catch (\Throwable $ignored) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'opening_float_cents');
        }
        self::requireKey($body['idempotency_key']);
        return $body;
    }

    /**
     * @return array<string,mixed>
     */
    private static function movementInput(mixed $body): array
    {
        if (!\is_array($body) || \array_is_list($body)) {
            throw new Rest_Failure('pc_field_invalid', 422);
        }
        self::requireFields(
            $body,
            ['kind','amount_cents','reason','expected_version','idempotency_key'],
            ['order_id']
        );
        if (!\in_array($body['kind'] ?? null, ['pay_in','pay_out'], true)) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'kind');
        }
        // D-213: un ingreso o retiro es de al menos 1 céntimo.
        if (!\is_string($body['amount_cents'])
            || 1 !== \preg_match('/\A[1-9][0-9]*\z/D', $body['amount_cents'])) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'amount_cents');
        }
        try {
            Money::fromApi($body['amount_cents']);
        } catch (\Throwable $ignored) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'amount_cents');
        }
        if (!\is_string($body['reason']) || '' === \trim($body['reason'])
            || !\mb_check_encoding($body['reason'], 'UTF-8')
            || \mb_strlen($body['reason'], 'UTF-8') > 500) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'reason');
        }
        self::requireVersion($body['expected_version']);
        self::requireKey($body['idempotency_key']);
        if (\array_key_exists('order_id', $body)) {
            if (!\is_string($body['order_id'])) {
                throw new Rest_Failure('pc_field_invalid', 422, false, 'order_id');
            }
            try {
                Domain_Validation::sqlId($body['order_id']);
            } catch (\Throwable $ignored) {
                throw new Rest_Failure('pc_field_invalid', 422, false, 'order_id');
            }
        }
        return $body;
    }

    /**
     * @return array<string,mixed>
     */
    private static function closeInput(mixed $body, bool $forced): array
    {
        if (!\is_array($body) || \array_is_list($body)) {
            throw new Rest_Failure('pc_field_invalid', 422);
        }
        $required = $forced
            ? ['reason','expected_version','idempotency_key']
            : ['counted_cents','expected_version','idempotency_key'];
        $optional = $forced ? ['counted_cents'] : [];
        self::requireFields($body, $required, $optional);
        if (\array_key_exists('counted_cents', $body)) {
            if (!\is_string($body['counted_cents'])) {
                throw new Rest_Failure('pc_field_invalid', 422, false, 'counted_cents');
            }
            try {
                // D-213: el efectivo contado sí puede ser 0.
                Money::requireNonnegative(Money::fromApi($body['counted_cents']));
            } catch (\Throwable $ignored) {
                throw new Rest_Failure('pc_field_invalid', 422, false, 'counted_cents');
            }
        }
        if ($forced
            && (!\is_string($body['reason']) || '' === \trim($body['reason'])
                || !\mb_check_encoding($body['reason'], 'UTF-8')
                || \mb_strlen($body['reason'], 'UTF-8') > 500)) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'reason');
        }
        self::requireVersion($body['expected_version']);
        self::requireKey($body['idempotency_key']);
        return $body;
    }

    /**
     * @param array<string,mixed> $body
     * @param list<string> $required
     * @param list<string> $optional
     */
    private static function requireFields(array $body, array $required, array $optional): void
    {
        $keys = \array_keys($body);
        if ([] !== \array_diff($required, $keys)
            || [] !== \array_diff($keys, \array_merge($required, $optional))) {
            throw new Rest_Failure('pc_field_invalid', 422);
        }
    }

    private static function requireVersion(mixed $value): void
    {
        if (!\is_string($value)) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'expected_version');
        }
        try {
            Domain_Validation::sqlId($value);
        } catch (\Throwable $ignored) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'expected_version');
        }
    }

    private static function requireKey(mixed $value): void
    {
        if (!\is_string($value) || \strlen($value) < 16 || \strlen($value) > 128) {
            throw new Rest_Failure('pc_field_invalid', 422, false, 'idempotency_key');
        }
    }

    private static function registerCode(string $code): string
    {
        if (1 !== \preg_match('/\A[a-z0-9_-]{1,32}\z/D', $code)) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        return $code;
    }

    private static function status(string $status): string
    {
        if (!\in_array($status, ['open','closed','force_closed'], true)) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        return $status;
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
