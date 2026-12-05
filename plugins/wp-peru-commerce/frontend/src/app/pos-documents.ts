import {
  Component, OnInit, computed, inject, input, output, signal,
} from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButton } from '@angular/material/button';
import { ApiFailure, PcApi } from './api';
import type { AdminBootstrap } from './dto';
import { centsAsSoles } from './admin-finance-contract';
import type { AdminOrder } from './admin-orders-contract';
import { labelLocal } from './admin-agenda-contract';
import {
  BUYER_ID_TYPES, type BuyerIdType, type C2312Response,
  type PosDocumentKind, type PosDocumentPendingItem,
  type PosDocumentPendingPage, type PosExternalDocumentRecord,
  centsToInput, documentText, failureText, isUncertain, nonceExpired,
  posCents, utcInstant, utcNowMinute,
} from './pos-contract';

const SALE_KINDS: {value: PosDocumentKind; label: string}[] = [
  {value: 'boleta', label: 'Boleta'},
  {value: 'factura', label: 'Factura'},
  {value: 'ticket', label: 'Ticket'},
];

/**
 * P4 — R8-80 y R8-81 (docs/48 §8). Registra la REFERENCIA de un
 * comprobante emitido fuera de PeruCommerce: no emite, no valida ni
 * consulta SUNAT, y nunca pide el número de documento del comprador, solo
 * su tipo.
 *
 * Los importes no son libres. En una venta el total es el del pedido y el
 * redondeo es 0 o el ajuste ya registrado; en una nota de crédito el
 * pagadero es el reembolso del expediente y el total admite hasta nueve
 * céntimos más, sin pasar del valor devuelto. La pantalla ofrece solo esas
 * combinaciones y muestra las tres cifras antes de registrar; el servidor
 * las vuelve a comprobar y responde 422 `document_amount_mismatch` si no
 * cuadran.
 */
@Component({
  selector: 'pc-pos-documents',
  standalone: true,
  imports: [FormsModule, MatButton],
  templateUrl: './pos-documents.html',
})
export class PosDocuments implements OnInit {
  readonly employee = input.required<AdminBootstrap>();
  readonly pendingChange = output<boolean>();
  /**
   * Aviso persistente del anfitrión: hay pendientes, no cuántos. R8-80
   * pagina y no publica un total, así que la pantalla no inventa una
   * cifra.
   */
  readonly hasPending = output<boolean>();

  private readonly api = inject(PcApi);
  readonly money = centsAsSoles;
  readonly buyerIdTypes = BUYER_ID_TYPES;

  readonly canRecord = computed(() => this.employee().ui_capabilities
    .includes('perucommerce_external_documents_record'));
  /** Una nota de crédito exige además la capacidad de reembolso (solo A). */
  readonly canCreditNote = computed(() => this.employee().ui_capabilities
    .includes('perucommerce_refunds_record_external'));

  readonly items = signal<PosDocumentPendingItem[]>([]);
  readonly page = signal(1);
  readonly hasMore = signal(false);
  readonly loading = signal(false);
  readonly busy = signal(false);
  readonly error = signal('');
  readonly notice = signal('');
  readonly selected = signal<PosDocumentPendingItem | null>(null);
  readonly version = signal<string | null>(null);
  readonly uncertain = signal<PosExternalDocumentRecord | null>(null);

  kind: PosDocumentKind = 'boleta';
  series = '';
  number = '';
  issuedUtc = '';
  buyerIdType: BuyerIdType = 'none';
  reference = '';
  /** Venta: el papel aplica el redondeo (pagadero R) o no (pagadero T). */
  applyRounding = true;
  /** Nota de crédito: total impreso, de F a min(F + 9, V). */
  creditTotal = '';

  ngOnInit(): void { void this.load(1); }

  readonly kinds = computed(() => 'credit_note' === this.selected()?.pending_kind
    ? [{value: 'nota_credito' as PosDocumentKind, label: 'Nota de crédito'}]
    : SALE_KINDS);
  readonly blocked = computed(() =>
    this.busy() || this.loading() || null !== this.uncertain());

  /** R8-80: O solo ve los pendientes de su propia sesión; A, todos. */
  async load(page = 1): Promise<void> {
    if (!this.canRecord() || this.loading() || this.busy()) { return; }
    this.loading.set(true);
    this.error.set('');
    try {
      const reply = await this.api.json<PosDocumentPendingPage>(
        'GET', 'admin/pos/documents/pending?page=' + page + '&per_page=20'
      );
      this.items.set(reply.body.items);
      this.page.set(reply.body.page);
      this.hasMore.set(reply.body.has_more);
      if (1 === page) {
        this.hasPending.emit(
          reply.body.items.length > 0 || reply.body.has_more
        );
        if (!reply.body.items.length) {
          this.notice.set('No hay comprobantes pendientes de registrar.');
        }
      }
    } catch (error) {
      this.error.set(failureText(error));
    } finally {
      this.loading.set(false);
    }
  }

  /**
   * R8-21 entrega `row_version` del pedido, que es el `expected_version`
   * que R8-81 exige. No existe otra operación que lo publique, y no se
   * inventa ninguna: O ya tiene `orders_read` sobre sus propios pedidos.
   */
  async select(item: PosDocumentPendingItem): Promise<void> {
    if (this.blocked()) { return; }
    this.selected.set(item);
    this.version.set(null);
    this.error.set('');
    this.notice.set('');
    const credit = 'credit_note' === item.pending_kind;
    this.kind = credit ? 'nota_credito' : 'boleta';
    this.series = '';
    this.number = '';
    this.reference = '';
    this.buyerIdType = 'none';
    this.issuedUtc = utcNowMinute();
    this.applyRounding = true;
    this.creditTotal = credit ? centsToInput(item.payable_cents) : '';
    this.loading.set(true);
    try {
      const reply = await this.api.json<AdminOrder>(
        'GET', 'admin/orders/' + item.order_id
      );
      this.version.set(reply.body.row_version);
    } catch (error) {
      this.error.set(failureText(error));
      this.selected.set(null);
    } finally {
      this.loading.set(false);
    }
  }

  cancel(): void {
    this.selected.set(null);
    this.version.set(null);
    this.uncertain.set(null);
  }

  /** El ajuste del pedido es T − R, de 0 a 9 céntimos. */
  adjustment(item: PosDocumentPendingItem): number {
    return Number(BigInt(item.total_cents) - BigInt(item.payable_cents));
  }

  /** Tope del total impreso de la nota: min(F + 9, V). */
  creditLimit(item: PosDocumentPendingItem): string {
    const refund = BigInt(item.payable_cents) + 9n;
    const value = BigInt(item.total_cents);
    return (refund < value ? refund : value).toString();
  }

  /** Las tres cifras que se enviarán, o null si el total aún no es válido. */
  amounts(): {total: string; rounding: number; payable: string} | null {
    const item = this.selected();
    if (!item) { return null; }
    if ('sale' !== item.pending_kind) {
      let total: string;
      try { total = posCents(this.creditTotal, false); } catch { return null; }
      const payable = item.payable_cents;
      return {
        total,
        rounding: Number(BigInt(payable) - BigInt(total)),
        payable,
      };
    }
    const adjustment = this.adjustment(item);
    const rounding = this.applyRounding && adjustment > 0 ? -adjustment : 0;
    return {
      total: item.total_cents,
      rounding,
      payable: (BigInt(item.total_cents) + BigInt(rounding)).toString(),
    };
  }

  issuedInLima(): string {
    return /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(this.issuedUtc.trim())
      ? labelLocal(this.issuedUtc.trim() + ':00Z', 'America/Lima')
      : 'Indica el instante en UTC';
  }

  async record(): Promise<void> {
    const item = this.selected();
    const version = this.version();
    if (!item || !version || this.blocked()) { return; }
    let body: PosExternalDocumentRecord;
    try {
      if ('nota_credito' === this.kind && !this.canCreditNote()) {
        throw new Error('Registrar una nota de crédito exige la capacidad de'
          + ' reembolso externo: pídela a un administrador.');
      }
      const amounts = this.amounts();
      if (!amounts) {
        throw new Error('Escribe el total impreso del comprobante.');
      }
      if (amounts.rounding < -9 || amounts.rounding > 0) {
        throw new Error('El total impreso no cuadra con el importe pagadero:'
          + ' el redondeo solo puede restar de 0 a 9 céntimos.');
      }
      // El servidor exige total ≤ min(F + 9, V); el tramo que el redondeo
      // no cubre es V, y la pantalla ya anuncia el tope.
      if ('nota_credito' === this.kind
        && BigInt(amounts.total) > BigInt(this.creditLimit(item))) {
        throw new Error('El total impreso no puede pasar de '
          + this.money(this.creditLimit(item)) + '.');
      }
      const reference = this.reference.trim();
      body = {
        document_kind: this.kind,
        series: documentText(this.series, 30),
        number: documentText(this.number, 64),
        issued_at: utcInstant(this.issuedUtc),
        total_cents: amounts.total,
        rounding_cents: amounts.rounding,
        payable_cents: amounts.payable,
        buyer_id_type: this.buyerIdType,
        ...(item.case_id ? {case_id: item.case_id} : {}),
        ...(reference ? {external_reference: documentText(reference, 200)} : {}),
        expected_version: version,
        idempotency_key: crypto.randomUUID(),
      };
    } catch (error) { this.error.set(failureText(error)); return; }
    await this.send(item, body);
  }

  async retry(): Promise<void> {
    const item = this.selected();
    const body = this.uncertain();
    if (!item || !body || this.busy()) { return; }
    await this.send(item, body, true);
  }

  private async send(
    item: PosDocumentPendingItem,
    body: PosExternalDocumentRecord,
    retrying = false,
  ): Promise<void> {
    this.busy.set(true);
    this.pendingChange.emit(true);
    this.error.set('');
    this.notice.set(retrying
      ? 'Reintentando con la misma clave.'
      : 'Registrando la referencia del comprobante.');
    let renewed = false;
    for (;;) {
      try {
        const reply = await this.api.json<C2312Response>(
          'POST', 'admin/pos/orders/' + item.order_id + '/external-documents',
          body
        );
        if (201 !== reply.status) {
          throw new ApiFailure(reply.status, 'pc_result_invalid', false);
        }
        this.uncertain.set(null);
        this.selected.set(null);
        this.version.set(null);
        this.notice.set('Referencia registrada (' + reply.body.record_id
          + '). El comprobante sigue siendo del emisor: PeruCommerce solo'
          + ' guarda su referencia.');
        this.busy.set(false);
        this.pendingChange.emit(false);
        await this.load(1);
        return;
      } catch (error) {
        const failure = error instanceof ApiFailure ? error : null;
        if (failure && !renewed && nonceExpired(failure.status, failure.code)) {
          renewed = true;
          if (await this.api.renewNonce()) { continue; }
        }
        if (failure && isUncertain(failure.status, failure.code)) {
          // Puede estar registrado: la misma clave devuelve el mismo
          // registro, otra clave crearía un segundo documento o chocaría
          // con `document_already_recorded`.
          this.uncertain.set(body);
          this.error.set('Resultado incierto: la referencia PUEDE estar'
            + ' registrada. Reintenta con la misma clave o revisa la lista'
            + ' antes de volver a escribirla.');
        } else {
          this.uncertain.set(null);
          this.error.set(failureText(error));
          if (failure && 409 === failure.status) {
            // Versión del pedido o documento ya registrado: se relee.
            this.selected.set(null);
            this.version.set(null);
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
