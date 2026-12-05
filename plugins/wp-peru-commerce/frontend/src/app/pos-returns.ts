import { Component, computed, inject, input, output, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButton } from '@angular/material/button';
import { ApiFailure, PcApi } from './api';
import type { AdminBootstrap } from './dto';
import { centsAsSoles, checkReason, validSqlId } from './admin-finance-contract';
import type { AdminOrder, AdminOrderLine } from './admin-orders-contract';
import {
  MAX_LINES, MAX_UNITS, type CashSession, type PosReturnLine,
  type PosReturnRecord, type PosReturnResult, type ReturnInspection,
  RETURN_INSPECTIONS, addCents, failureText, isUncertain, multiplyCents,
  nonceExpired, posCents, returnEvidence,
} from './pos-contract';

/** Una fila por línea del pedido; solo las marcadas viajan en el cuerpo. */
interface ReturnDraft {
  readonly line: AdminOrderLine;
  chosen: boolean;
  /** Los campos numéricos vienen de un `input[type=number]`: pueden llegar
   * vacíos (null), así que se validan con `Number` antes de enviarlos. */
  returned: number;
  restock: number;
  inspection: ReturnInspection;
  refund: string;
}

/**
 * P4 — R8-83 (docs/48 §9): devolución o anulación presencial de un pedido
 * POS. Solo A, y con tres capacidades a la vez (`orders_read`,
 * `refunds_record_external`, `stock_manage`): el servidor las exige y la
 * pantalla no finge tenerlas.
 *
 * El dinero no se devuelve por API de nadie: esta operación REGISTRA una
 * devolución hecha en el local. El reembolso total es la suma de las
 * líneas (D-212), el redondeo del efectivo nunca se reembolsa y el
 * reembolso acumulado no puede superar el efectivo recibido; cuando se
 * excede, el servidor responde 422 `refund_exceeds_cash`.
 */
@Component({
  selector: 'pc-pos-returns',
  standalone: true,
  imports: [FormsModule, MatButton],
  templateUrl: './pos-returns.html',
})
export class PosReturns {
  readonly employee = input.required<AdminBootstrap>();
  readonly session = input.required<CashSession | null>();
  readonly pendingChange = output<boolean>();
  readonly recorded = output<void>();

  private readonly api = inject(PcApi);
  readonly money = centsAsSoles;
  readonly inspections = RETURN_INSPECTIONS;
  readonly maxUnits = MAX_UNITS;

  /** R8-83 exige las tres capacidades; en V1 solo las reúne A. */
  readonly canRecord = computed(() => {
    const caps = this.employee().ui_capabilities;
    return 'A' === this.employee().role_label
      && caps.includes('perucommerce_orders_read')
      && caps.includes('perucommerce_refunds_record_external')
      && caps.includes('perucommerce_stock_manage');
  });
  readonly openSession = computed(() => {
    const current = this.session();
    return current && 'open' === current.status ? current : null;
  });

  readonly order = signal<AdminOrder | null>(null);
  readonly drafts = signal<ReturnDraft[]>([]);
  readonly loading = signal(false);
  readonly busy = signal(false);
  readonly error = signal('');
  readonly notice = signal('');
  readonly result = signal<PosReturnResult | null>(null);
  readonly uncertain = signal<PosReturnRecord | null>(null);

  orderId = '';
  reason = '';
  evidence = '';
  refundInCash = false;

  readonly blocked = computed(() =>
    this.busy() || this.loading() || null !== this.uncertain());

  /** Tope visible: salidas de stock de la línea, sin las devoluciones ya
   * registradas en expedientes anteriores, que el DTO no publica. El
   * servidor impone el tope real y responde `return_units_exceeded`. */
  ceiling(line: AdminOrderLine): number {
    const out = line.physical_quantities?.stock_out_units;
    const units = 'number' === typeof out && out > 0 ? out : line.quantity;
    return units > MAX_UNITS ? MAX_UNITS : units;
  }

  /** Suma de los reembolsos marcados: es el `refund_cents` del cuerpo. */
  refundTotal(): string {
    let total = '0';
    for (const draft of this.drafts()) {
      if (!draft.chosen) { continue; }
      try { total = addCents(total, posCents(draft.refund, true)); }
      catch { return ''; }
    }
    return total;
  }

  chosenCount(): number {
    return this.drafts().filter(draft => draft.chosen).length;
  }

  /** Tope del reembolso de la línea: precio unitario × unidades devueltas. */
  refundCeiling(draft: ReturnDraft): string {
    const units = Number(draft.returned);
    if (!Number.isSafeInteger(units) || units < 1) { return '0'; }
    try { return multiplyCents(draft.line.unit_price_cents, units); }
    catch { return '0'; }
  }

  /** R8-21: líneas, precios y `row_version` del pedido, sin inventar nada. */
  async lookup(): Promise<void> {
    if (!this.canRecord() || this.blocked()) { return; }
    const id = this.orderId.trim();
    if (!validSqlId(id)) {
      this.error.set('Escribe el identificador numérico del pedido.');
      return;
    }
    this.loading.set(true);
    this.error.set('');
    this.notice.set('');
    this.result.set(null);
    try {
      const reply = await this.api.json<AdminOrder>('GET', 'admin/orders/' + id);
      const order = reply.body;
      this.order.set(order);
      this.drafts.set(order.lines
        .filter(line => 'physical' === line.kind)
        .slice(0, MAX_LINES)
        .map(line => ({
          line, chosen: false, returned: 1, restock: 0,
          inspection: 'fit_for_sale' as ReturnInspection, refund: '0',
        })));
      this.reason = '';
      this.evidence = '';
      this.refundInCash = false;
      const physical = order.lines
        .filter(line => 'physical' === line.kind).length;
      if (!this.drafts().length) {
        this.notice.set('El pedido no tiene líneas físicas que devolver.');
      } else if (physical > MAX_LINES) {
        this.notice.set('El pedido tiene ' + physical + ' líneas físicas y una'
          + ' devolución admite ' + MAX_LINES + ': aquí aparecen las primeras.'
          + ' Las demás se devuelven en otra operación.');
      }
    } catch (error) {
      this.order.set(null);
      this.drafts.set([]);
      this.error.set(failureText(error));
    } finally {
      this.loading.set(false);
    }
  }

  async record(): Promise<void> {
    const order = this.order();
    if (!order || !this.canRecord() || this.blocked()) { return; }
    let body: PosReturnRecord;
    try {
      const lines: PosReturnLine[] = [];
      for (const draft of this.drafts()) {
        if (!draft.chosen) { continue; }
        const returned = Number(draft.returned);
        const restock = Number(draft.restock);
        if (!Number.isSafeInteger(returned) || returned < 1
          || returned > this.maxUnits) {
          throw new Error('Las unidades devueltas de «' + draft.line.title
            + '» van de 1 a ' + this.maxUnits + '.');
        }
        if (!Number.isSafeInteger(restock) || restock < 0
          || restock > returned) {
          throw new Error('Las unidades que reingresan al stock de «'
            + draft.line.title + '» no pueden superar las devueltas.');
        }
        if (restock > 0 && 'fit_for_sale' !== draft.inspection) {
          throw new Error('Solo reingresa al stock lo declarado apto para la'
            + ' venta: revisa «' + draft.line.title + '».');
        }
        const refund = posCents(draft.refund, true);
        if (BigInt(refund) > BigInt(this.refundCeiling(draft))) {
          throw new Error('El reembolso de «' + draft.line.title + '» no'
            + ' puede superar el precio unitario por las unidades devueltas.');
        }
        lines.push({
          line_id: draft.line.line_id,
          returned_units: returned,
          restock_units: restock,
          inspection: draft.inspection,
          refund_cents: refund,
        });
      }
      if (!lines.length) {
        throw new Error('Marca al menos una línea devuelta.');
      }
      const refundTotal = this.refundTotal();
      if (!refundTotal) {
        throw new Error('Revisa los importes de reembolso de las líneas.');
      }
      const cash = this.openSession();
      if (this.refundInCash && (!cash || '0' === refundTotal)) {
        throw new Error('El reembolso en efectivo exige una sesión de caja'
          + ' abierta y un importe mayor que cero.');
      }
      body = {
        lines,
        refund_cents: refundTotal,
        ...(this.refundInCash && cash ? {cash_session_id: cash.id} : {}),
        reason: checkReason(this.reason),
        evidence: returnEvidence(this.evidence),
        expected_version: order.row_version,
        idempotency_key: crypto.randomUUID(),
      };
    } catch (error) { this.error.set(failureText(error)); return; }
    await this.send(order.id, body);
  }

  async retry(): Promise<void> {
    const order = this.order();
    const body = this.uncertain();
    if (!order || !body || this.busy()) { return; }
    await this.send(order.id, body, true);
  }

  private async send(
    orderId: string, body: PosReturnRecord, retrying = false,
  ): Promise<void> {
    this.busy.set(true);
    this.pendingChange.emit(true);
    this.error.set('');
    this.notice.set(retrying
      ? 'Reintentando con la misma clave.'
      : 'Registrando la devolución presencial.');
    let renewed = false;
    for (;;) {
      try {
        const reply = await this.api.json<PosReturnResult>(
          'POST', 'admin/pos/orders/' + orderId + '/returns', body
        );
        if (201 !== reply.status) {
          throw new ApiFailure(reply.status, 'pc_result_invalid', false);
        }
        this.uncertain.set(null);
        this.result.set(reply.body);
        this.order.set(null);
        this.drafts.set([]);
        this.notice.set('Devolución registrada. Si hubo reembolso, registra'
          + ' después la nota de crédito que emita tu sistema.');
        this.busy.set(false);
        this.pendingChange.emit(false);
        this.recorded.emit();
        return;
      } catch (error) {
        const failure = error instanceof ApiFailure ? error : null;
        if (failure && !renewed && nonceExpired(failure.status, failure.code)) {
          renewed = true;
          if (await this.api.renewNonce()) { continue; }
        }
        if (failure && isUncertain(failure.status, failure.code)) {
          // Una devolución registrada dos veces devolvería stock y dinero
          // dos veces: la misma clave devuelve el mismo expediente.
          this.uncertain.set(body);
          this.error.set('Resultado incierto: la devolución PUEDE estar'
            + ' registrada. Reintenta con la misma clave o revisa el pedido'
            + ' antes de repetirla.');
        } else {
          this.uncertain.set(null);
          this.error.set(failureText(error));
          if (failure && 409 === failure.status) {
            this.notice.set('El pedido cambió: vuelve a buscarlo antes de'
              + ' registrar la devolución.');
            this.order.set(null);
            this.drafts.set([]);
          }
        }
        this.busy.set(false);
        this.pendingChange.emit(false);
        return;
      }
    }
  }
}
