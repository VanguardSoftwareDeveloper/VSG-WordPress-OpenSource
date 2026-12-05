<?php
/**
 * POS V1 (docs/48 §5) — vínculo del efectivo físico con una sesión de caja.
 *
 * Servicio interno sin REST propio: R8-24, R8-27 y los servicios POS lo
 * invocan dentro de su transacción. Solo resuelve la pertenencia de la
 * sesión y el asiento del libro de caja; cada operación conserva su
 * permission_callback, sus capacidades y sus comprobaciones de recurso.
 */
declare(strict_types=1);

namespace PeruCommerce;

if (!\defined('ABSPATH')) { exit; }

final class Pos_Cash_Sessions
{
    /** Signo que exige el CHECK de pc_cash_session_movements. */
    private const SIGNS = [
        'sale_cash' => 1,
        'web_cash_in' => 1,
        'pay_in' => 1,
        'pay_out' => -1,
        'refund_cash' => -1,
    ];

    private const LINKS = [
        'order_id', 'case_id', 'payment_event_id', 'reason',
        'tendered_cents', 'change_cents',
    ];

    /**
     * D-214/§5: bloquea (etapa 15, antes del pedido) una sesión abierta en
     * la que la persona actual puede registrar efectivo: O solo la propia,
     * A cualquiera de la instalación. Una sesión cerrada nunca admite
     * movimientos.
     *
     * @return array<string,mixed>
     */
    public static function openForLinkWithin(
        Transaction_Context $tx,string $sessionId
    ): array {
        $session=$tx->lockCashSession($sessionId);
        if (null===$session) {
            throw new Transaction_Failure('pc_pos_not_found');
        }
        $role=Access_Roles::currentRole();
        $user=(string)\get_current_user_id();
        if ('A'!==$role
            && ('O'!==$role || '0'===$user
                || (string)$session['opened_by']!==$user)) {
            throw new Transaction_Failure('pc_pos_denied');
        }
        if ('open'!==(string)$session['status']) {
            throw new Transaction_Failure('pc_pos_session_closed');
        }
        return $session;
    }

    /**
     * Asiento append-only del libro de caja en una sesión ya bloqueada y
     * abierta en esta transacción. Avanza la versión de la sesión: R8-75,
     * R8-76 y R8-79 comparan su versión esperada con cada movimiento.
     *
     * @param array<string,string|int|null> $links
     * @return array{movement_id:string,row_version:string}
     */
    public static function movementWithin(
        Transaction_Context $tx,string $sessionId,string $kind,int $amount,
        string $operationId,array $links=[]
    ): array {
        $session=$tx->lockedCashSession($sessionId);
        $sessionId=Domain_Validation::sqlId($sessionId);
        $operationId=Domain_Validation::sqlId($operationId);
        $user=(int)\get_current_user_id();
        if ('open'!==(string)$session['status']) {
            throw new Transaction_Failure('pc_pos_session_closed');
        }
        if ($user<1) {
            throw new Transaction_Failure('pc_pos_denied');
        }
        $sign=self::SIGNS[$kind]??0;
        if ([]!==\array_diff(\array_keys($links),self::LINKS)
            || 0===$sign || $amount*$sign<=0) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        $links+=\array_fill_keys(self::LINKS,null);
        $manual=\in_array($kind,['pay_in','pay_out'],true);
        $tendered=$links['tendered_cents'];
        $change=$links['change_cents'];
        if (($manual && (!\is_string($links['reason'])
                || ''===\trim($links['reason'])
                || \mb_strlen($links['reason'],'UTF-8')>500
                || null!==$links['payment_event_id']))
            || (!$manual && (null===$links['payment_event_id']
                || null===$links['order_id']))
            || ('sale_cash'===$kind && (!\is_int($tendered)
                || !\is_int($change) || $change<0
                || $tendered-$change!==$amount))
            || ('sale_cash'!==$kind
                && (null!==$tendered || null!==$change))) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }

        $columns=['session_id','kind','amount_cents','idempotency_id',
            'actor_user_id','occurred_at'];
        $holders=['%s','%s','%s','%s','%s','UTC_TIMESTAMP(6)'];
        $args=[$sessionId,$kind,(string)$amount,$operationId,(string)$user];
        foreach (['order_id','case_id','payment_event_id'] as $column) {
            if (null!==$links[$column]) {
                $columns[]=$column;
                $holders[]='%s';
                $args[]=Domain_Validation::sqlId((string)$links[$column]);
            }
        }
        if (null!==$links['reason']) {
            $columns[]='reason';
            $holders[]='%s';
            $args[]=(string)$links['reason'];
        }
        if ('sale_cash'===$kind) {
            \array_push($columns,'tendered_cents','change_cents');
            \array_push($holders,'%s','%s');
            \array_push($args,(string)$tendered,(string)$change);
        }
        $query='INSERT INTO %i ('.\implode(', ',$columns).') VALUES ('
            .\implode(', ',$holders).')';
        if (1!==$tx->execute($query,\array_merge(
            [Orders_Domain::table('pc_cash_session_movements')],$args
        ))) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        $id=$tx->rows('SELECT LAST_INSERT_ID() AS movement_id');
        if (1!==\count($id)
            || (!\is_string($id[0]['movement_id'])
                && !\is_int($id[0]['movement_id']))) {
            throw new Transaction_Failure('pc_pos_invariant_invalid');
        }
        $movementId=Domain_Validation::sqlId((string)$id[0]['movement_id']);
        $version=$tx->advanceVersion(
            'pc_cash_sessions',$sessionId,(string)$session['row_version']
        );
        return ['movement_id'=>$movementId,'row_version'=>$version];
    }
}
