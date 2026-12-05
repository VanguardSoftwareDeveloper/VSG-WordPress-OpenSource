import { Component, computed, inject, input, output, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButton } from '@angular/material/button';
import { ApiFailure, PcApi } from './api';
import type { AdminBootstrap } from './dto';
import { centsAsSoles, validSqlId } from './admin-finance-contract';
import type { MutationResult } from './admin-finance-contract';
import {
  type CashMovementCreate, type CashSessionCloseResult,
  type CashSessionDetail, type CashSessionForceClose, type CashSessionPage,
  type CashSessionStatus, type CashSessionSummary, type MovementKind,
  SESSION_REASON_MAX, boundedReason, failureText, isUncertain,
  movementLabel, nonceExpired, posCents, registerCode,
} from './pos-contract';

/** Cada intento conserva su cuerpo y su clave hasta un resultado firme. */
interface ReviewAttempt {
  readonly kind: 'movement' | 'force';
  readonly sessionId: string;
  readonly body: CashMovementCreate | CashSessionForceClose;
}

const STATES: {value: '' | CashSessionStatus; label: string}[] = [
  {value: '', label: 'Todas las sesiones'},
  {value: 'open', label: 'Abiertas'},
  {value: 'closed', label: 'Cerradas por su titular'},
  {value: 'force_closed', label: 'Cerradas por un administrador'},
];

/**
 * P4 — R8-77, R8-78 y R8-79 (docs/48 §5, §7). Solo A con
 * `cash_session_review`: aquí sí viajan el esperado y la diferencia, que el
 * arqueo ciego oculta a quien cuenta.
 *
 * El cierre forzado es la excepción, no el atajo: deja constancia del
 * motivo y, sin conteo declarado, el contado y la diferencia quedan en
 * null pendientes de revisión.
 */
@Component({
  selector: 'pc-pos-review',
  standalone: true,
  imports: [FormsModule, MatButton],
  templateUrl: './pos-review.html',
})
export class PosReview {
  readonly employee = input.required<AdminBootstrap>();
  readonly pendingChange = output<boolean>();

  private readonly api = inject(PcApi);
  readonly money = centsAsSoles;
  readonly states = STATES;

  readonly canReview = computed(() => 'A' === this.employee().role_label
    && this.employee().ui_capabilities
      .includes('perucommerce_cash_session_review'));

  readonly items = signal<CashSessionSummary[]>([]);
  readonly page = signal(1);
  readonly hasMore = signal(false);
  readonly detail = signal<CashSessionDetail | null>(null);
  readonly closed = signal<CashSessionCloseResult | null>(null);
  readonly loading = signal(false);
  readonly busy = signal(false);
  readonly error = signal('');
  readonly notice = signal('');
  readonly uncertain = signal<ReviewAttempt | null>(null);

  readonly movementLabel = movementLabel;

  state: '' | CashSessionStatus = '';
  register = '';
  businessDate = '';
  forceReason = '';
  forceCounted = '';
  movementKind: 'pay_in' | 'pay_out' = 'pay_in';
  movementAmount = '';
  movementReason = '';
  movementOrderId = '';

  /** R8-75 es A con `cash_movements_record`, sobre cualquier sesión abierta. */
  readonly canMove = computed(() => 'A' === this.employee().role_label
    && this.employee().ui_capabilities
      .includes('perucommerce_cash_movements_record'));

  readonly blocked = computed(() =>
    this.busy() || this.loading() || null !== this.uncertain());

  /** R8-77: filtros declarados del contrato, ninguno inventado. */
  async load(page = 1): Promise<void> {
    if (!this.canReview() || this.blocked()) { return; }
    let query = 'page=' + page + '&per_page=20';
    try {
      if (this.state) { query += '&state=' + this.state; }
      const code = this.register.trim();
      if (code) { query += '&register_code=' + registerCode(code); }
      const date = this.businessDate.trim();
      if (date) {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) {
          throw new Error('La fecha comercial se escribe como AAAA-MM-DD.');
        }
        query += '&business_date=' + date;
      }
    } catch (error) { this.error.set(failureText(error)); return; }
    this.loading.set(true);
    this.error.set('');
    try {
      const reply = await this.api.json<CashSessionPage>(
        'GET', 'admin/pos/sessions?' + query
      );
      this.items.set(reply.body.items);
      this.page.set(reply.body.page);
      this.hasMore.set(reply.body.has_more);
      if (!reply.body.items.length) {
        this.notice.set('Ninguna sesión coincide con el filtro.');
      } else {
        this.notice.set('');
      }
    } catch (error) {
      this.error.set(failureText(error));
    } finally {
      this.loading.set(false);
    }
  }

  /** R8-78: detalle con sus movimientos, inmutables una vez registrados. */
  async open(summary: CashSessionSummary): Promise<void> {
    if (this.blocked()) { return; }
    await this.reload(summary.id);
  }

  /**
   * Relee el detalle. Tras un movimiento la fila avanza de versión, así que
   * un segundo movimiento con la versión anterior sería 409: el detalle
   * vuelve a leerse en lugar de recordar una versión caduca.
   */
  private async reload(sessionId: string): Promise<void> {
    this.loading.set(true);
    this.error.set('');
    this.closed.set(null);
    this.forceReason = '';
    this.forceCounted = '';
    this.movementAmount = '';
    this.movementReason = '';
    this.movementOrderId = '';
    try {
      const reply = await this.api.json<CashSessionDetail>(
        'GET', 'admin/pos/sessions/' + sessionId
      );
      this.detail.set(reply.body);
    } catch (error) {
      this.detail.set(null);
      this.error.set(failureText(error));
    } finally {
      this.loading.set(false);
    }
  }

  close(): void {
    this.detail.set(null);
    this.uncertain.set(null);
  }

  /**
   * R8-75: ingreso o retiro justificado de al menos 1 céntimo (D-213) sobre
   * una sesión ABIERTA. No vincula cobros de Mercado Pago, redondeos ni
   * correcciones financieras: para eso están sus propias operaciones.
   */
  async recordMovement(): Promise<void> {
    const current = this.detail();
    if (!current || !this.canMove() || this.blocked()
      || 'open' !== current.status) { return; }
    let body: CashMovementCreate;
    try {
      const order = this.movementOrderId.trim();
      if (order && !validSqlId(order)) {
        throw new Error('El identificador de pedido no es válido.');
      }
      body = {
        kind: this.movementKind,
        amount_cents: posCents(this.movementAmount, false),
        reason: boundedReason(this.movementReason, SESSION_REASON_MAX),
        ...(order ? {order_id: order} : {}),
        expected_version: current.row_version,
        idempotency_key: crypto.randomUUID(),
      };
    } catch (error) { this.error.set(failureText(error)); return; }
    await this.send({kind: 'movement', sessionId: current.id, body});
  }

  /** R8-79: cierre de una sesión ajena; el conteo es opcional. */
  async forceClose(): Promise<void> {
    const current = this.detail();
    if (!current || this.blocked() || 'open' !== current.status) { return; }
    let body: CashSessionForceClose;
    try {
      const counted = this.forceCounted.trim();
      body = {
        reason: boundedReason(this.forceReason, SESSION_REASON_MAX),
        ...(counted ? {counted_cents: posCents(counted, true)} : {}),
        expected_version: current.row_version,
        idempotency_key: crypto.randomUUID(),
      };
    } catch (error) { this.error.set(failureText(error)); return; }
    await this.send({kind: 'force', sessionId: current.id, body});
  }

  async retry(): Promise<void> {
    const pending = this.uncertain();
    if (!pending || this.busy()) { return; }
    await this.send(pending, true);
  }

  private async send(
    attempt: ReviewAttempt, retrying = false,
  ): Promise<void> {
    const force = 'force' === attempt.kind;
    this.busy.set(true);
    this.pendingChange.emit(true);
    this.error.set('');
    this.notice.set(retrying
      ? 'Reintentando con la misma clave.'
      : force ? 'Cerrando la sesión ajena.' : 'Registrando el movimiento.');
    let renewed = false;
    for (;;) {
      try {
        const reply = await this.api.json<CashSessionCloseResult | MutationResult>(
          'POST', 'admin/pos/sessions/' + attempt.sessionId
            + (force ? '/force-close' : '/movements'),
          attempt.body
        );
        if (200 !== reply.status) {
          throw new ApiFailure(reply.status, 'pc_result_invalid', false);
        }
        this.uncertain.set(null);
        if (force) {
          this.closed.set(reply.body as CashSessionCloseResult);
          this.detail.set(null);
          this.notice.set('Sesión cerrada con constancia del motivo.');
        } else {
          this.movementAmount = '';
          this.movementReason = '';
          this.movementOrderId = '';
          this.notice.set('Movimiento registrado en la sesión.');
        }
        this.busy.set(false);
        this.pendingChange.emit(false);
        if (!force) { await this.reload(attempt.sessionId); return; }
        await this.load(this.page());
        return;
      } catch (error) {
        const failure = error instanceof ApiFailure ? error : null;
        if (failure && !renewed && nonceExpired(failure.status, failure.code)) {
          renewed = true;
          if (await this.api.renewNonce()) { continue; }
        }
        if (failure && isUncertain(failure.status, failure.code)) {
          this.uncertain.set(attempt);
          this.error.set(force
            ? 'Resultado incierto: la sesión PUEDE estar cerrada. Reintenta'
              + ' con la misma clave o revisa la lista antes de repetirlo.'
            : 'Resultado incierto: el movimiento PUEDE estar registrado.'
              + ' Reintenta con la misma clave o revisa los movimientos'
              + ' antes de repetirlo.');
        } else {
          this.uncertain.set(null);
          this.error.set(failureText(error));
          if (failure && 409 === failure.status) {
            this.detail.set(null);
            this.busy.set(false);
            this.pendingChange.emit(false);
            await this.load(this.page());
            return;
          }
        }
        this.busy.set(false);
        this.pendingChange.emit(false);
        return;
      }
    }
  }
}
