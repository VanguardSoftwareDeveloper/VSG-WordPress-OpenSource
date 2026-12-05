<?php
/**
 * IMP-52 — R8-64, referencias documentales EXTERNAS e inmutables.
 * No emite ni valida CPE, no acredita dinero, no contacta SUNAT y no
 * reescribe el documento base tras una nota de crédito.
 * POS V1 (docs/48 §8): R8-80 lista los comprobantes POS pendientes y R8-81
 * registra el de un pedido POS; R8-64 queda para los pedidos web.
 */
declare(strict_types=1);

namespace PeruCommerce;

if (!\defined('ABSPATH')) { exit; }

final class External_Documents
{
    private const OP = 'external_document_record';
    private const KINDS = ['boleta','factura','rhe','ticket','nota_credito','guia'];
    /** docs/48 §8: R8-81 registra el comprobante externo de un pedido POS. */
    private const POS_OP = 'pos_external_document_record';
    private const POS_KINDS = ['boleta','factura','ticket','nota_credito'];
    private const POS_FIELDS = [
        'document_kind','series','number','issued_at','total_cents',
        'rounding_cents','payable_cents','buyer_id_type','case_id',
        'external_reference','expected_version','idempotency_key',
    ];
    private const BUYER_ID_TYPES = ['dni','ce','ruc','pasaporte','otro','none'];
    /** Prueba P-C externa; las opciones declaradas no acreditan al emisor. */
    private static $documentVerifier=null;

    public static function registerDocumentVerifier(callable $verifier):void
    {
        if (null!==self::$documentVerifier) {
            throw new \LogicException('pc_external_document_verifier_duplicate');
        }
        self::$documentVerifier=$verifier;
    }


    public static function guard(array $context, ?string $role): array
    {
        if (!self::staffAllowed($role)) { return []; }
        try {
            $orderId = Domain_Validation::sqlId($context['path']['id'] ?? '');
            $data = self::input($context['body'] ?? null);
            $exists = Transaction::run(static function (Transaction_Context $tx) use ($orderId, $data): bool {
                $order = $tx->rows(
                    'SELECT id FROM %i WHERE id=%s LIMIT 2',
                    [Orders_Domain::table('pc_orders'), $orderId]
                );
                if (\count($order) !== 1) { return false; }
                if (isset($data['source_document_id'])) {
                    $src = $tx->rows(
                        'SELECT id FROM %i WHERE id=%s AND order_id=%s LIMIT 2',
                        [Orders_Domain::table('pc_external_documents'), $data['source_document_id'], $orderId]
                    );
                    if (\count($src) !== 1) { return false; }
                }
                return true;
            });
            return $exists ? [
                'authorized'=>true, 'same_site'=>true,
                'resource_checked'=>true, 'state_checked'=>true, 'field_checked'=>true
            ] : [];
        } catch (\Throwable $ignored) { return []; }
    }

    public static function record(string $orderId, array $body): array
    {
        if (!self::staffAllowed(Access_Roles::currentRole())) {
            throw new Rest_Failure('pc_access_denied', 403);
        }
        $orderId = Domain_Validation::sqlId($orderId);
        $body = self::input($body);
        $actor = Event_Actor::staff([
            'perucommerce_settings_manage','perucommerce_orders_read'
        ]);
        $scope = [
            'actor_kind'=>'staff',
            'actor_ref'=>(string)\get_current_user_id(),
            'resource_kind'=>'order','resource_id'=>$orderId,
            'purpose'=>self::OP,
        ];
        return Transaction::run(static function (Transaction_Context $tx) use ($orderId,$body,$actor,$scope): array {
            $claim = Idempotency::claimWithin(
                $tx, $scope, self::OP, $body['idempotency_key'], $body
            );
            if ('replay' === $claim['status']) {
                if ('external_document' !== ($claim['entity_type'] ?? null)
                    || 201 !== ($claim['response_code'] ?? null)) {
                    throw new Transaction_Failure('pc_document_conflict');
                }
                $id = Domain_Validation::sqlId((string)$claim['entity_id']);
                $found = $tx->rows(
                    'SELECT id FROM %i WHERE id=%s AND order_id=%s AND idempotency_id=%s LIMIT 2',
                    [Orders_Domain::table('pc_external_documents'),$id,$orderId,$claim['operation_id']]
                );
                if (1 !== \count($found)) {
                    throw new Transaction_Failure('pc_document_conflict');
                }
                return self::result($claim['operation_id'],$id);
            }
            if ('new' !== $claim['status']) {
                throw new Transaction_Failure('pc_document_conflict');
            }

            $order = $tx->lockOrder($orderId);
            if ((string)$order['row_version'] !== $body['expected_version']) {
                throw new Transaction_Failure('pc_document_conflict');
            }
            // docs/48 §8: los pedidos POS registran su comprobante por R8-81.
            if (null !== $order['pos_session_id']) {
                throw new Transaction_Failure('pc_pos_web_channel_required');
            }
            $settings = Settings_Store::readWithin($tx)['settings'];
            $regime = self::allowedRegime($settings['fiscal'] ?? null, $body['document_kind']);
            $sourceId = $body['source_document_id'] ?? null;
            if ('nota_credito' === $body['document_kind']) {
                if (null === $sourceId || !isset($body['evidence_ref'])
                    || !isset($body['amount_cents'])) {
                    throw new Transaction_Failure('pc_document_field_invalid');
                }
                $sources = $tx->rows(
                    'SELECT id,document_kind FROM %i WHERE id=%s AND order_id=%s LIMIT 2',
                    [Orders_Domain::table('pc_external_documents'),$sourceId,$orderId]
                );
                if (1 !== \count($sources)
                    || !\in_array($sources[0]['document_kind'],['boleta','factura','ticket'],true)) {
                    throw new Transaction_Failure('pc_document_ineligible');
                }
            } elseif (null !== $sourceId) {
                throw new Transaction_Failure('pc_document_source_invalid');
            }

            // Configurar régimen no prueba la actividad ni la referencia.
            if (null===self::$documentVerifier) {
                throw new Transaction_Failure('pc_document_not_ready');
            }
            try {
                $legitimate=(self::$documentVerifier)(
                    $tx,$orderId,$body,$regime,(string)$order['status']
                );
                if (true!==$legitimate) {
                    throw new Transaction_Failure('pc_document_ineligible');
                }
            } catch (Transaction_Failure $error) {
                throw $error;
            } catch (\Throwable $ignored) {
                throw new Transaction_Failure('pc_document_not_ready');
            }

            $identity = (string)\get_current_blog_id() . '|' . $regime . '|'
                . $body['document_kind'] . '|'
                . \strtolower($body['series'] ?? '') . '|'
                . \strtolower($body['number'] ?? '') . '|'
                . \strtolower($body['external_reference'] ?? '');
            $dedup = \hash('sha256',$identity);
            $previous = $tx->rows(
                'SELECT id FROM %i WHERE event_dedup_hash=UNHEX(%s) LIMIT 2',
                [Orders_Domain::table('pc_external_documents'),$dedup]
            );
            if ([] !== $previous) {
                throw new Transaction_Failure('pc_document_conflict');
            }
            $date = Business_Time::toDatabase(
                Business_Time::fromApi($body['issued_at'])
            );
            if ($date > Business_Time::toDatabase(Business_Time::nowUtc())) {
                throw new Transaction_Failure('pc_document_issued_at_invalid');
            }
            // Transaction_Context no acepta NULL como parámetro SQL.
            // Omitir columnas opcionales preserva los DEFAULT NULL del DDL.
            $columns=[
                'order_id','idempotency_id','issuer_tax_regime',
                'document_kind','issued_at','event_dedup_hash',
                'status_note','recorded_by','recorded_at'
            ];
            $placeholders=[
                '%s','%s','%s','%s','%s','UNHEX(%s)',
                '%s','%s','UTC_TIMESTAMP(6)'
            ];
            $args=[
                Orders_Domain::table('pc_external_documents'),
                $orderId,$claim['operation_id'],$regime,
                $body['document_kind'],$date,$dedup,
                'external_only',(string)\get_current_user_id()
            ];
            foreach (['source_document_id','series','number','external_reference','amount_cents'] as $optional) {
                if (isset($body[$optional])) {
                    $columns[]=$optional;
                    $placeholders[]='%s';
                    $args[]=$body[$optional];
                }
            }
            $sql='INSERT INTO %i ('.\implode(',',$columns).') VALUES ('
                .\implode(',',$placeholders).')';
            $saved=$tx->execute($sql,$args);
            if (1 !== $saved) {
                throw new Transaction_Failure('pc_document_write_failed');
            }
            $generated = $tx->rows('SELECT LAST_INSERT_ID() AS id');
            if (1 !== \count($generated)) {
                throw new Transaction_Failure('pc_document_write_failed');
            }
            $recordId = Domain_Validation::sqlId((string)$generated[0]['id']);
            if (1 !== $tx->execute(
                'UPDATE %i SET row_version=row_version+1,updated_at=UTC_TIMESTAMP(6) '
                    . 'WHERE id=%s AND row_version=%s',
                [Orders_Domain::table('pc_orders'),$orderId,$body['expected_version']]
            )) {
                throw new Transaction_Failure('pc_document_conflict');
            }
            $auditable=\hash('sha256',\json_encode([
                'site'=>(string)\get_current_blog_id(),
                'order'=>$orderId,
                'document_id'=>$recordId,
                'type'=>$body['document_kind'],
                'reference_digest'=>$dedup,
                'evidence_digest'=>\hash('sha256',$body['evidence_ref']??''),
                'amount_cents'=>$body['amount_cents']??null,
            ],\JSON_THROW_ON_ERROR));
            Event_Journal::auditWithin(
                $tx,$actor,$claim['operation_id'],'external_document',$recordId,
                'external_document_registered',null,null,$auditable
            );
            Idempotency::completeLocalWithin(
                $tx,$claim['operation_id'],'external_document',$recordId,201
            );
            return self::result($claim['operation_id'],$recordId);
        }, true);
    }

    /**
     * D-216: R8-80/R8-81 dependen de pos.read/pos.write, cuya disponibilidad
     * no exige pos.enabled; un POS desactivado conserva así la vía segura de
     * resolver sus comprobantes pendientes. La nota de crédito registra el
     * resultado externo de una devolución: exige además A y la capacidad de
     * reembolsos externos.
     */
    private static function posAllowed(?string $role, bool $creditNote, string $action): bool
    {
        return \in_array($role,['A','O'],true)
            && $role === Access_Roles::currentRole()
            && \current_user_can('perucommerce_external_documents_record')
            && (!$creditNote || ('A' === $role
                && \current_user_can('perucommerce_refunds_record_external')))
            && (int)\get_current_blog_id()>0
            && !(\function_exists('is_network_admin') && \is_network_admin())
            && Module_Gates::allows('pos',$action);
    }

    /** R8-81: A cualquier pedido; O solo los de sus propias sesiones. */
    public static function guardPos(array $context, ?string $role): array
    {
        $body = $context['body'] ?? null;
        $creditNote = \is_array($body)
            && 'nota_credito' === ($body['document_kind'] ?? null);
        if (!self::posAllowed($role,$creditNote,'write')) { return []; }
        try {
            $orderId = Domain_Validation::sqlId($context['path']['id'] ?? '');
            $user = (string)\get_current_user_id();
            $allowed = Transaction::run(static function (Transaction_Context $tx) use ($orderId,$role,$user): bool {
                $rows = $tx->rows(
                    'SELECT o.id, o.pos_session_id, s.opened_by FROM %i o '
                        . 'LEFT JOIN %i s ON s.id = o.pos_session_id WHERE o.id = %s LIMIT 2',
                    [Orders_Domain::table('pc_orders'),Orders_Domain::table('pc_cash_sessions'),$orderId]
                );
                if (1 !== \count($rows)) { return false; }
                // A recibe la prueba también en pedidos web: el servicio
                // responde entonces pos_channel_required.
                return 'A' === $role
                    || (null !== $rows[0]['pos_session_id'] && '0' !== $user
                        && (string)$rows[0]['opened_by'] === $user);
            });
            return $allowed ? [
            'authorized'=>true, 'same_site'=>true,
            'resource_checked'=>true, 'state_checked'=>true, 'field_checked'=>true,
            'pos_document_scope_verified'=>true, 'pos_credit_note'=>$creditNote
        ] : [];
        } catch (\Throwable $ignored) { return []; }
    }

    /** R8-80: el servicio filtra la cola por rol y sesiones propias. */
    public static function guardPending(array $context, ?string $role): array
    {
        return self::posAllowed($role,false,'read') ? [
            'authorized'=>true, 'same_site'=>true,
            'resource_checked'=>true, 'state_checked'=>true, 'field_checked'=>true,
            'pos_queue_scope_verified'=>true
        ] : [];
    }

    /**
     * R8-81 (docs/48 §8): comprobante EXTERNO de un pedido POS en efectivo.
     * Venta: total igual al del pedido y redondeo 0 o el ajuste registrado.
     * Nota de crédito: devolución POS cerrada con reembolso F>0, pagadero F
     * y total entre F y min(F+9, valor devuelto). No emite ni valida CPE.
     *
     * @return array{operation_id:string,record_id:string,external_only:true}
     */
    public static function recordPos(string $orderId, array $body): array
    {
        $role = Access_Roles::currentRole();
        if (!self::posAllowed($role,false,'write')) {
            throw new Rest_Failure('pc_access_denied',403);
        }
        $orderId = Domain_Validation::sqlId($orderId);
        $body = self::posInput($body);
        $creditNote = 'nota_credito' === $body['document_kind'];
        if ($creditNote && !self::posAllowed($role,true,'write')) {
            throw new Rest_Failure('pc_access_denied',403);
        }
        $total = Money::fromApi($body['total_cents']);
        $payable = Money::fromApi($body['payable_cents']);
        $rounding = $body['rounding_cents'];
        $issuedAt = Business_Time::toDatabase(Business_Time::fromApi($body['issued_at']));
        $actor = Event_Actor::staff($creditNote
            ? ['perucommerce_external_documents_record','perucommerce_refunds_record_external']
            : ['perucommerce_external_documents_record']);
        $user = (string)\get_current_user_id();
        $scope = [
            'actor_kind'=>'staff','actor_ref'=>$user,
            'resource_kind'=>'order','resource_id'=>$orderId,
            'purpose'=>self::POS_OP,
        ];
        return Transaction::run(static function (Transaction_Context $tx) use (
            $orderId,$body,$creditNote,$total,$payable,$rounding,$issuedAt,$actor,$user,$role,$scope
        ): array {
            $claim = Idempotency::claimWithin(
                $tx,$scope,self::POS_OP,$body['idempotency_key'],$body
            );
            if ('replay' === $claim['status']) {
                // D-213: la operación confirmada se recupera aunque la sesión
                // de caja se haya cerrado o el POS esté desactivado.
                if ('external_document' !== ($claim['entity_type'] ?? null)
                    || 201 !== ($claim['response_code'] ?? null)) {
                    throw new Transaction_Failure('pc_pos_conflict');
                }
                try {
                    $id = Domain_Validation::sqlId((string)$claim['entity_id']);
                } catch (\Throwable $ignored) {
                    throw new Transaction_Failure('pc_pos_conflict');
                }
                $found = $tx->rows(
                    'SELECT id FROM %i WHERE id=%s AND order_id=%s AND idempotency_id=%s LIMIT 2',
                    [Orders_Domain::table('pc_external_documents'),$id,$orderId,$claim['operation_id']]
                );
                if (1 !== \count($found)) {
                    throw new Transaction_Failure('pc_pos_conflict');
                }
                return self::result($claim['operation_id'],$id);
            }
            if ('new' !== $claim['status']) {
                throw new Transaction_Failure('pc_pos_conflict');
            }

            $documents = Orders_Domain::table('pc_external_documents');
            // Lectura previa: lockOrder no distingue un pedido inexistente.
            $owner = $tx->rows(
                'SELECT o.id, o.pos_session_id, s.opened_by FROM %i o '
                    . 'LEFT JOIN %i s ON s.id = o.pos_session_id WHERE o.id = %s LIMIT 2',
                [Orders_Domain::table('pc_orders'),Orders_Domain::table('pc_cash_sessions'),$orderId]
            );
            if (1 !== \count($owner)) {
                throw new Transaction_Failure('pc_pos_not_found');
            }
            if (null === $owner[0]['pos_session_id']) {
                throw new Transaction_Failure('pc_pos_channel_required');
            }
            if ('A' !== $role && ('0' === $user
                || (string)$owner[0]['opened_by'] !== $user)) {
                throw new Transaction_Failure('pc_pos_denied');
            }
            $order = $tx->lockOrder($orderId);
            if ((string)$order['row_version'] !== $body['expected_version']) {
                throw new Transaction_Failure('pc_pos_conflict');
            }
            if (null === $order['pos_session_id']) {
                throw new Transaction_Failure('pc_pos_channel_required');
            }
            if ('cash' !== (string)$order['payment_method']) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            $totals = $tx->rows(
                'SELECT total_cents, currency FROM %i WHERE id = %s FOR UPDATE',
                [Orders_Domain::table('pc_orders'),$orderId]
            );
            if (1 !== \count($totals) || 'PEN' !== $totals[0]['currency']) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            try {
                $orderTotal = Money::fromSignedLedger((string)$totals[0]['total_cents']);
            } catch (\Throwable $ignored) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }

            // §6: cobro inicial R en efectivo y, a lo sumo, un ajuste
            // cash_rounding 1..9; juntos suman el total T del pedido.
            $events = $tx->rows(
                'SELECT kind, provider, amount_cents, payment_attempt_id, source_payment_event_id '
                    . 'FROM %i WHERE order_id = %s AND kind IN (%s, %s) '
                    . 'ORDER BY recorded_at, id LOCK IN SHARE MODE',
                [Orders_Domain::table('pc_payment_events'),$orderId,'initial_charge','cash_rounding']
            );
            $charge = null;
            $adjustment = null;
            foreach ($events as $event) {
                try {
                    $amount = Money::fromSignedLedger((string)$event['amount_cents']);
                } catch (\Throwable $ignored) {
                    throw new Transaction_Failure('pc_pos_invariant_invalid');
                }
                if ('cash' !== $event['provider']) {
                    throw new Transaction_Failure('pc_pos_invariant_invalid');
                }
                if ('initial_charge' === $event['kind'] && null === $charge && $amount >= 1) {
                    $charge = $amount;
                } elseif ('cash_rounding' === $event['kind'] && null === $adjustment
                    && null === $event['payment_attempt_id']
                    && null === $event['source_payment_event_id']
                    && $amount >= 1 && $amount <= 9) {
                    $adjustment = $amount;
                } else {
                    throw new Transaction_Failure('pc_pos_invariant_invalid');
                }
            }
            $adjustment ??= 0;
            if (null === $charge || $charge + $adjustment !== $orderTotal) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }

            if (!$creditNote) {
                if ($total !== $orderTotal
                    || (0 !== $rounding && $rounding !== -$adjustment)) {
                    throw new Transaction_Failure('pc_pos_document_amount_mismatch');
                }
                // Lectura con bloqueo: actual aun bajo REPEATABLE READ.
                $sale = $tx->rows(
                    'SELECT id FROM %i WHERE order_id = %s AND case_id IS NULL '
                        . 'AND document_kind IN (%s, %s, %s) LIMIT 2 LOCK IN SHARE MODE',
                    [$documents,$orderId,'boleta','factura','ticket']
                );
                if ([] !== $sale) {
                    throw new Transaction_Failure('pc_pos_document_already_recorded');
                }
            } else {
                $caseId = $body['case_id'];
                // Lectura previa: lockCaseForOrder no distingue un caso ajeno.
                $known = $tx->rows(
                    'SELECT id FROM %i WHERE id = %s AND order_id = %s AND case_type = %s LIMIT 2',
                    [Orders_Domain::table('pc_cases'),$caseId,$orderId,'pos_return_after_delivery']
                );
                if (1 !== \count($known)) {
                    throw new Transaction_Failure('pc_pos_not_found');
                }
                $case = $tx->lockCaseForOrder($orderId,$caseId);
                if ('pos_return_after_delivery' !== $case['case_type']
                    || 'closed_returned' !== $case['case_phase']) {
                    throw new Transaction_Failure('pc_pos_invariant_invalid');
                }
                // R8-83 confirma las líneas junto con el caso; son inmutables.
                $returned = $tx->rows(
                    'SELECT COUNT(*) AS line_count, SUM(rl.refund_cents) AS refund_cents, '
                        . 'SUM(ol.unit_price_cents * rl.returned_units) AS value_cents '
                        . 'FROM %i rl JOIN %i ol ON ol.id = rl.order_line_id AND ol.order_id = rl.order_id '
                        . 'WHERE rl.case_id = %s AND rl.order_id = %s',
                    [
                        Orders_Domain::table('pc_pos_return_lines'),
                        Orders_Domain::table('pc_order_lines'),$caseId,$orderId,
                    ]
                );
                if (1 !== \count($returned)
                    || !\is_string($returned[0]['line_count'])
                    || 1 !== \preg_match('/\A[1-9][0-9]{0,5}\z/D',$returned[0]['line_count'])) {
                    throw new Transaction_Failure('pc_pos_invariant_invalid');
                }
                try {
                    $refund = Money::fromSignedLedger((string)$returned[0]['refund_cents']);
                    $value = Money::fromSignedLedger((string)$returned[0]['value_cents']);
                } catch (\Throwable $ignored) {
                    throw new Transaction_Failure('pc_pos_invariant_invalid');
                }
                if ($refund < 0 || $value < $refund) {
                    throw new Transaction_Failure('pc_pos_invariant_invalid');
                }
                if (0 === $refund) {
                    throw new Transaction_Failure('pc_pos_credit_note_not_required');
                }
                if ($payable !== $refund || $total > \min($refund + 9,$value)) {
                    throw new Transaction_Failure('pc_pos_document_amount_mismatch');
                }
                $issued = $tx->rows(
                    'SELECT id FROM %i WHERE case_id = %s AND order_id = %s '
                        . 'AND document_kind = %s LIMIT 2 LOCK IN SHARE MODE',
                    [$documents,$caseId,$orderId,'nota_credito']
                );
                if ([] !== $issued) {
                    throw new Transaction_Failure('pc_pos_document_already_recorded');
                }
            }

            // Identidad del comprobante POS en la instalación; la carrera la
            // resuelve el UNIQUE de event_dedup_hash (pc_unique_conflict).
            $dedup = \hash('sha256',(string)\get_current_blog_id().'|pos|'
                .$body['document_kind'].'|'
                .\mb_strtolower($body['series'],'UTF-8').'|'
                .\mb_strtolower($body['number'],'UTF-8'));
            $previous = $tx->rows(
                'SELECT id FROM %i WHERE event_dedup_hash = UNHEX(%s) LIMIT 2 LOCK IN SHARE MODE',
                [$documents,$dedup]
            );
            if ([] !== $previous) {
                throw new Transaction_Failure('pc_pos_document_already_recorded');
            }
            // Transaction_Context no acepta NULL: las columnas opcionales se
            // omiten y conservan el DEFAULT NULL del DDL.
            $columns = [
                'order_id','idempotency_id','document_kind','series','number',
                'issued_at','event_dedup_hash','status_note','amount_cents',
                'rounding_cents','buyer_id_type','recorded_by','recorded_at',
            ];
            $holders = [
                '%s','%s','%s','%s','%s','%s','UNHEX(%s)','%s','%s','%d','%s','%s',
                'UTC_TIMESTAMP(6)',
            ];
            $args = [
                $documents,$orderId,$claim['operation_id'],$body['document_kind'],
                $body['series'],$body['number'],$issuedAt,$dedup,'external_only',
                (string)$total,$rounding,$body['buyer_id_type'],$user,
            ];
            foreach (['case_id','external_reference'] as $optional) {
                if (\array_key_exists($optional,$body)) {
                    $columns[] = $optional;
                    $holders[] = '%s';
                    $args[] = $body[$optional];
                }
            }
            if (1 !== $tx->execute('INSERT INTO %i ('.\implode(', ',$columns).') VALUES ('
                .\implode(', ',$holders).')',$args)) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            $generated = $tx->rows('SELECT LAST_INSERT_ID() AS id');
            if (1 !== \count($generated)) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            try {
                $recordId = Domain_Validation::sqlId((string)$generated[0]['id']);
            } catch (\Throwable $ignored) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            $tx->advanceVersion('pc_orders',$orderId,$body['expected_version']);
            $auditable = \hash('sha256',\json_encode([
                'site'=>(string)\get_current_blog_id(),
                'order'=>$orderId,
                'document_id'=>$recordId,
                'type'=>$body['document_kind'],
                'channel'=>'pos',
                'case'=>$body['case_id'] ?? null,
                'reference_digest'=>$dedup,
                'external_reference_digest'=>\hash('sha256',$body['external_reference'] ?? ''),
                'total_cents'=>Money::toApi($total),
                'rounding_cents'=>$rounding,
                'payable_cents'=>Money::toApi($payable),
                'buyer_id_type'=>$body['buyer_id_type'],
            ],\JSON_THROW_ON_ERROR));
            Event_Journal::auditWithin(
                $tx,$actor,$claim['operation_id'],'external_document',$recordId,
                'external_document_registered',null,null,$auditable
            );
            Idempotency::completeLocalWithin(
                $tx,$claim['operation_id'],'external_document',$recordId,201
            );
            return self::result($claim['operation_id'],$recordId);
        }, true);
    }

    /**
     * R8-80 (docs/48 §8): pedidos POS sin comprobante de venta y, para A con
     * reembolsos externos, devoluciones POS con reembolso y sin nota de
     * crédito. O solo ve las ventas de sus propias sesiones.
     *
     * @return array{items:list<array<string,string>>,page:int,per_page:int,has_more:bool}
     */
    public static function pendingPage(array $query): array
    {
        $role = Access_Roles::currentRole();
        if (!self::posAllowed($role,false,'read')) {
            throw new Rest_Failure('pc_access_denied',403);
        }
        $window = Rest_Pagination::window($query);
        $user = (string)\get_current_user_id();
        if ('A' !== $role && '0' === $user) {
            throw new Rest_Failure('pc_access_denied',403);
        }
        $credit = 'A' === $role
            && \current_user_can('perucommerce_refunds_record_external');
        $documents = Orders_Domain::table('pc_external_documents');
        $orders = Orders_Domain::table('pc_orders');
        $sql = 'SELECT o.id AS order_id, o.order_number, o.created_at, o.total_cents, '
            . '(SELECT pe.amount_cents FROM %i pe WHERE pe.order_id = o.id AND pe.kind = %s '
            . 'ORDER BY pe.recorded_at, pe.id LIMIT 1) AS payable_cents, '
            . '%s AS pending_kind, NULL AS case_id '
            . 'FROM %i o JOIN %i s ON s.id = o.pos_session_id WHERE ';
        $args = [
            Orders_Domain::table('pc_payment_events'),'initial_charge','sale',
            $orders,Orders_Domain::table('pc_cash_sessions'),
        ];
        if ('A' !== $role) {
            $sql .= 's.opened_by = %s AND ';
            $args[] = $user;
        }
        $sql .= 'NOT EXISTS (SELECT 1 FROM %i d WHERE d.order_id = o.id AND d.case_id IS NULL '
            . 'AND d.document_kind IN (%s, %s, %s))';
        \array_push($args,$documents,'boleta','factura','ticket');
        if ($credit) {
            $sql .= ' UNION ALL SELECT o.id, o.order_number, c.opened_at, '
                . 'SUM(ol.unit_price_cents * rl.returned_units), SUM(rl.refund_cents), %s, c.id '
                . 'FROM %i c JOIN %i o ON o.id = c.order_id '
                . 'JOIN %i rl ON rl.case_id = c.id AND rl.order_id = c.order_id '
                . 'JOIN %i ol ON ol.id = rl.order_line_id AND ol.order_id = rl.order_id '
                . 'WHERE o.pos_session_id IS NOT NULL AND c.case_type = %s AND c.case_phase = %s '
                . 'AND NOT EXISTS (SELECT 1 FROM %i n WHERE n.case_id = c.id AND n.document_kind = %s) '
                . 'GROUP BY c.id, o.id, o.order_number, c.opened_at '
                . 'HAVING SUM(rl.refund_cents) > 0';
            \array_push(
                $args,'credit_note',Orders_Domain::table('pc_cases'),$orders,
                Orders_Domain::table('pc_pos_return_lines'),Orders_Domain::table('pc_order_lines'),
                'pos_return_after_delivery','closed_returned',$documents,'nota_credito'
            );
        }
        $sql = 'SELECT q.order_id, q.order_number, q.created_at, q.total_cents, '
            . 'q.payable_cents, q.pending_kind, q.case_id FROM (' . $sql . ') AS q '
            . 'ORDER BY q.created_at, q.order_id, q.case_id LIMIT %d OFFSET %d';
        \array_push($args,$window['fetch'],$window['offset']);
        $rows = Transaction::run(
            static fn (Transaction_Context $tx): array => $tx->rows($sql,$args)
        );
        $items = [];
        foreach ($rows as $index => $row) {
            if ($index >= $window['per_page']) {
                // Centinela: Rest_Pagination solo la usa para has_more.
                $items[] = [];
                break;
            }
            $kind = $row['pending_kind'] ?? null;
            $case = $row['case_id'] ?? null;
            $number = $row['order_number'] ?? null;
            if (!\in_array($kind,['sale','credit_note'],true)
                || ('credit_note' === $kind) !== (null !== $case)
                || !\is_string($row['payable_cents'] ?? null)
                || !\is_string($number) || '' === $number || \strlen($number) > 40) {
                throw new Transaction_Failure('pc_pos_invariant_invalid');
            }
            $item = [
                'order_id'=>Orders_Domain::id((string)$row['order_id']),
                'order_number'=>$number,
                'created_at'=>Orders_Domain::utc((string)$row['created_at']),
                'total_cents'=>Orders_Domain::money((string)$row['total_cents']),
                'payable_cents'=>Orders_Domain::money($row['payable_cents']),
                'pending_kind'=>$kind,
            ];
            if (null !== $case) {
                $item['case_id'] = Orders_Domain::id((string)$case);
            }
            $items[] = $item;
        }
        return Rest_Pagination::envelope($items,$window);
    }

    /**
     * PROPUESTO (docs/48, R8-76): comprobantes pendientes atribuibles a la
     * sesión: ventas suyas sin comprobante y devoluciones POS con reembolso
     * sin nota de crédito, del pedido de la sesión o reembolsadas en su
     * caja. El recuento es informativo y no impide el cierre.
     */
    public static function pendingCountWithin(Transaction_Context $tx, string $sessionId): int
    {
        try {
            $sessionId = Domain_Validation::sqlId($sessionId);
        } catch (\Throwable $ignored) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        $orders = Orders_Domain::table('pc_orders');
        $documents = Orders_Domain::table('pc_external_documents');
        $rows = $tx->rows(
            'SELECT (SELECT COUNT(*) FROM %i o WHERE o.pos_session_id = %s '
                . 'AND NOT EXISTS (SELECT 1 FROM %i d WHERE d.order_id = o.id AND d.case_id IS NULL '
                . 'AND d.document_kind IN (%s, %s, %s))) '
                . '+ (SELECT COUNT(*) FROM %i c JOIN %i o2 ON o2.id = c.order_id '
                . 'WHERE c.case_type = %s AND c.case_phase = %s AND o2.pos_session_id IS NOT NULL '
                . 'AND (o2.pos_session_id = %s OR EXISTS (SELECT 1 FROM %i m WHERE m.session_id = %s '
                . 'AND m.kind = %s AND m.case_id = c.id)) '
                . 'AND NOT EXISTS (SELECT 1 FROM %i n WHERE n.case_id = c.id AND n.document_kind = %s) '
                . 'AND (SELECT COALESCE(SUM(rl.refund_cents), 0) FROM %i rl '
                . 'WHERE rl.case_id = c.id AND rl.order_id = c.order_id) > 0) AS pending_count',
            [
                $orders,$sessionId,$documents,'boleta','factura','ticket',
                Orders_Domain::table('pc_cases'),$orders,
                'pos_return_after_delivery','closed_returned',
                $sessionId,Orders_Domain::table('pc_cash_session_movements'),$sessionId,'refund_cash',
                $documents,'nota_credito',Orders_Domain::table('pc_pos_return_lines'),
            ]
        );
        if (1 !== \count($rows) || !\is_string($rows[0]['pending_count'] ?? null)
            || 1 !== \preg_match('/\A(?:0|[1-9][0-9]{0,8})\z/D',$rows[0]['pending_count'])) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        return (int)$rows[0]['pending_count'];
    }

    /**
     * PosExternalDocumentRecord (docs/48 §8): total, redondeo y pagadero se
     * contrastan entre sí antes de leer el pedido.
     *
     * @return array<string,mixed>
     */
    private static function posInput(mixed $value): array
    {
        if (!\is_array($value) || \array_is_list($value)
            || [] !== \array_diff(\array_keys($value),self::POS_FIELDS)) {
            throw new Rest_Failure('pc_field_invalid',422);
        }
        foreach ([
            'document_kind','series','number','issued_at','total_cents',
            'payable_cents','buyer_id_type','expected_version','idempotency_key',
        ] as $name) {
            if (!\is_string($value[$name] ?? null)) {
                throw new Rest_Failure('pc_field_invalid',422,false,$name);
            }
        }
        if (!\in_array($value['document_kind'],self::POS_KINDS,true)) {
            throw new Rest_Failure('pc_field_invalid',422,false,'document_kind');
        }
        if (!\in_array($value['buyer_id_type'],self::BUYER_ID_TYPES,true)) {
            throw new Rest_Failure('pc_field_invalid',422,false,'buyer_id_type');
        }
        foreach (['series'=>30,'number'=>64,'external_reference'=>200] as $field=>$limit) {
            if (!\array_key_exists($field,$value)) { continue; }
            $text = $value[$field];
            if (!\is_string($text) || !\mb_check_encoding($text,'UTF-8')
                || '' === \trim($text) || \mb_strlen($text,'UTF-8') > $limit
                || 1 === \preg_match('/[\x00-\x1F\x7F]/',$text)) {
                throw new Rest_Failure('pc_field_invalid',422,false,$field);
            }
            $value[$field] = \trim($text);
        }
        if (('nota_credito' === $value['document_kind'])
            !== \array_key_exists('case_id',$value)) {
            throw new Rest_Failure('pc_field_invalid',422,false,'case_id');
        }
        try {
            $issued = Business_Time::fromApi($value['issued_at']);
        } catch (\Throwable $ignored) {
            throw new Rest_Failure('pc_field_invalid',422,false,'issued_at');
        }
        if (Business_Time::toDatabase($issued)
            > Business_Time::toDatabase(Business_Time::nowUtc())) {
            throw new Rest_Failure('pc_field_invalid',422,false,'issued_at');
        }
        $rounding = \array_key_exists('rounding_cents',$value) ? $value['rounding_cents'] : 0;
        if (!\is_int($rounding) || $rounding < -9 || $rounding > 0) {
            throw new Rest_Failure('pc_field_invalid',422,false,'rounding_cents');
        }
        $amounts = [];
        foreach (['total_cents','payable_cents'] as $name) {
            try {
                $amounts[$name] = Money::fromApi($value[$name]);
            } catch (\Throwable $ignored) {
                throw new Rest_Failure('pc_field_invalid',422,false,$name);
            }
        }
        if ($amounts['payable_cents'] !== $amounts['total_cents'] + $rounding) {
            throw new Rest_Failure('pc_field_invalid',422,false,'payable_cents');
        }
        foreach (['case_id','expected_version'] as $name) {
            if (!\array_key_exists($name,$value)) { continue; }
            try {
                $value[$name] = Domain_Validation::sqlId($value[$name]);
            } catch (\Throwable $ignored) {
                throw new Rest_Failure('pc_field_invalid',422,false,$name);
            }
        }
        $key = $value['idempotency_key'];
        if (!\mb_check_encoding($key,'UTF-8')
            || \mb_strlen($key,'UTF-8') < 16 || \mb_strlen($key,'UTF-8') > 128
            || 1 === \preg_match('/[\x00-\x20\x7F]/',$key)) {
            throw new Rest_Failure('pc_field_invalid',422,false,'idempotency_key');
        }
        $value['rounding_cents'] = $rounding;
        return $value;
    }

    private static function allowedRegime(mixed $fiscal, string $kind): string
    {
        if (!\is_array($fiscal)
            || !\is_string($fiscal['regime'] ?? null)
            || !\is_array($fiscal['external_document_types'] ?? null)) {
            throw new Transaction_Failure('pc_document_not_ready');
        }
        $regime = $fiscal['regime'];
        $types = $fiscal['external_document_types'];
        $permitted = match ($regime) {
            'new_rus' => ['boleta','ticket','guia'],
            'rer','rmt','general' => ['boleta','factura','ticket','nota_credito','guia'],
            'fourth_category' => ['rhe'],
            default => [],
        };
        if (!\in_array($kind,$permitted,true)
            || (\in_array($kind,['boleta','factura','ticket','rhe'],true)
                && !\in_array($kind,$types,true))) {
            throw new Transaction_Failure('pc_document_kind_ineligible');
        }
        return $regime;
    }

    private static function input(mixed $value): array
    {
        if (!\is_array($value) || \array_is_list($value)) {
            throw new Rest_Failure('pc_field_invalid',422);
        }
        foreach (['document_kind','issued_at','expected_version','idempotency_key'] as $name) {
            if (!\is_string($value[$name] ?? null)) {
                throw new Rest_Failure('pc_field_invalid',422,false,$name);
            }
        }
        if (!\in_array($value['document_kind'],self::KINDS,true)) {
            throw new Rest_Failure('pc_field_invalid',422,false,'document_kind');
        }
        try {
            Business_Time::fromApi($value['issued_at']);
            $value['expected_version'] = Domain_Validation::sqlId($value['expected_version']);
            if (isset($value['source_document_id'])) {
                $value['source_document_id'] = Domain_Validation::sqlId($value['source_document_id']);
            }
            foreach (['series'=>30,'number'=>64,'external_reference'=>255,'evidence_ref'=>500] as $field=>$limit) {
                if (!isset($value[$field])) { continue; }
                if (!\is_string($value[$field]) || '' === \trim($value[$field])
                    || \mb_strlen($value[$field],'UTF-8') > $limit
                    || \preg_match('/[\x00-\x1F\x7F]/',$value[$field])) {
                    throw new \InvalidArgumentException();
                }
                $value[$field] = \trim($value[$field]);
            }
            if ((!isset($value['series']) || !isset($value['number']))
                && !isset($value['external_reference'])) {
                throw new \InvalidArgumentException();
            }
            if (isset($value['amount_cents'])) {
                $value['amount_cents'] = Money::toApi(Money::fromApi($value['amount_cents']));
            }
            $key=$value['idempotency_key'];
            if (\strlen($key)<16 || \strlen($key)>128
                || \preg_match('/[\x00-\x20\x7F]/',$key)) {
                throw new \InvalidArgumentException();
            }
        } catch (\Throwable $ignored) {
            throw new Rest_Failure('pc_field_invalid',422);
        }
        return $value;
    }

    private static function staffAllowed(?string $role): bool
    {
        return 'A' === $role && 'A' === Access_Roles::currentRole()
            && \current_user_can('perucommerce_settings_manage')
            && \current_user_can('perucommerce_orders_read')
            && (int)\get_current_blog_id()>0
            && !(\function_exists('is_network_admin') && \is_network_admin())
            && Module_Gates::allows('documents','write');
    }

    private static function result(string $operationId, string $recordId): array
    {
        return [
            'operation_id'=>$operationId,
            'record_id'=>$recordId,
            'external_only'=>true,
        ];
    }
}
