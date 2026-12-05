import {
  Component, computed, inject, input, OnDestroy, output, signal,
} from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButton } from '@angular/material/button';
import { ApiFailure, PcApi, queryValue } from './api';
import type { AdminBootstrap } from './dto';
import { centsAsSoles, validSqlId } from './admin-finance-contract';
import {
  type CashSession, type PosCatalogItem, type PosCatalogPage,
  type PosOperationReceipt, type PosSaleCommit, type PosSaleResult,
  MAX_LINES, MAX_UNITS,
  aboveHighAmount, addCents, atLeast, availabilityLabel, cashRounding,
  failureText, isUncertain, multiplyCents, nonceExpired, posCents,
  subtractCents, unitsCeiling,
} from './pos-contract';

interface CartLine {
  readonly item: PosCatalogItem;
  quantity: number;
}

/**
 * P4 — caja presencial: R8-71 catálogo, R8-72 cobro en efectivo y R8-82
 * constancia. El navegador no decide precio, disponibilidad ni redondeo:
 * los muestra, los envía como esperados y el servidor los recalcula bajo
 * la fila bloqueada (docs/48 §11, §12, §13).
 *
 * Tres reglas que no se pueden relajar en esta pantalla:
 *
 * 1. La disponibilidad se lee de `track_stock`, nunca de un 0. Sin control
 *    de existencias no hay tope y la venta es válida; agotado es un 0 CON
 *    control, y entonces R8-72 responde 409.
 * 2. La clave de idempotencia nace al pulsar «Cobrar» y muere al cambiar
 *    el carrito. Un resultado incierto conserva clave y carrito: se
 *    reintenta con la MISMA clave, que devuelve la venta ya escrita.
 * 3. Un fallo de impresión no repite la venta: se reimprime con R8-82.
 */
@Component({
  selector: 'pc-pos-sale',
  standalone: true,
  imports: [FormsModule, MatButton],
  templateUrl: './pos-sale.html',
})
export class PosSale implements OnDestroy {
  readonly employee = input.required<AdminBootstrap>();
  readonly session = input.required<CashSession | null>();
  readonly pendingChange = output<boolean>();
  readonly sessionStale = output<void>();

  private readonly api = inject(PcApi);
  readonly money = centsAsSoles;
  readonly availability = availabilityLabel;
  readonly ceiling = unitsCeiling;
  readonly maxUnits = MAX_UNITS;

  readonly canSell = computed(() =>
    this.employee().ui_capabilities.includes('perucommerce_pos_sell'));
  readonly canReadOrders = computed(() =>
    this.employee().ui_capabilities.includes('perucommerce_orders_read'));

  readonly results = signal<PosCatalogItem[]>([]);
  readonly page = signal(1);
  readonly hasMore = signal(false);
  readonly cart = signal<CartLine[]>([]);
  readonly searching = signal(false);
  readonly charging = signal(false);
  readonly printing = signal(false);
  readonly error = signal('');
  readonly notice = signal('');
  readonly confirmClear = signal(false);
  /** Resultado confirmado por el servidor, nunca uno supuesto. */
  readonly sale = signal<PosSaleResult | null>(null);
  readonly receipt = signal<PosOperationReceipt | null>(null);
  /** Intento congelado: mismo cuerpo y misma clave hasta un resultado. */
  readonly uncertain = signal<PosSaleCommit | null>(null);

  term = '';
  tendered = '';
  reprintId = '';

  private readonly keys = (event: KeyboardEvent): void => this.shortcut(event);

  constructor() {
    document.addEventListener('keydown', this.keys);
  }

  ngOnDestroy(): void {
    document.removeEventListener('keydown', this.keys);
  }

  /**
   * docs/48 §13: atajos visibles para cobrar y para vaciar el carrito. El
   * vaciado pide confirmación porque un carrito perdido se vuelve a armar
   * a mano, y el cajero no debe descubrirlo al cobrar.
   */
  private shortcut(event: KeyboardEvent): void {
    if (event.key === 'F9') {
      event.preventDefault();
      void this.charge();
      return;
    }
    if (event.key === 'F8') {
      event.preventDefault();
      if (this.confirmClear()) { this.clearCart(); } else { this.confirmClear.set(true); }
      return;
    }
    if (event.key === 'F2') {
      event.preventDefault();
      this.focusSearch();
    }
  }

  /** El lector de códigos actúa como teclado: el foco vuelve al buscador. */
  private focusSearch(): void {
    const field = document.getElementById('pc-pos-search');
    if (field instanceof HTMLInputElement) {
      field.focus();
      field.select();
    }
  }

  readonly total = computed<string>(() => {
    try {
      return this.cart().reduce(
        (sum, line) => addCents(sum, multiplyCents(line.item.price_cents, line.quantity)),
        '0');
    } catch { return '0'; }
  });
  readonly rounding = computed(() => {
    try { return cashRounding(this.total()).rounding; } catch { return 0; }
  });
  readonly cashDue = computed(() => {
    try { return cashRounding(this.total()).cashDue; } catch { return '0'; }
  });
  readonly tenderedCents = computed<string | null>(() => {
    if (!this.tendered.trim()) { return null; }
    try { return posCents(this.tendered, false); } catch { return null; }
  });
  readonly change = computed<string | null>(() => {
    const given = this.tenderedCents();
    if (null === given) { return null; }
    try { return subtractCents(given, this.cashDue()); } catch { return null; }
  });
  readonly highAmount = computed(() => aboveHighAmount(this.cashDue()));
  readonly belowMinimum = computed(() =>
    this.cart().length > 0 && this.cashDue() === '0');
  readonly busy = computed(() => this.charging() || this.printing());
  readonly ready = computed(() => {
    const open = this.session();
    return this.canSell() && !!open && open.status === 'open'
      && this.cart().length > 0 && this.cart().length <= MAX_LINES
      && !this.belowMinimum() && null !== this.change() && !this.busy()
      && null === this.uncertain();
  });

  async search(): Promise<void> {
    if (this.searching() || !this.canSell()) { return; }
    const term = this.term.trim();
    if (term.length > 100) {
      this.error.set('La búsqueda admite hasta 100 caracteres.');
      return;
    }
    this.searching.set(true);
    this.error.set('');
    try {
      const query = 'page=' + this.page() + '&per_page=20'
        + (term ? '&q=' + queryValue(term) : '');
      const reply = await this.api.json<PosCatalogPage>(
        'GET', 'admin/pos/catalog?' + query);
      this.results.set(reply.body.items ?? []);
      this.hasMore.set(reply.body.has_more === true);
      this.notice.set(this.results().length
        ? this.results().length + ' resultado(s) en la página ' + this.page() + '.'
        : 'Sin resultados para esa búsqueda.');
    } catch (error) {
      this.results.set([]);
      this.hasMore.set(false);
      this.error.set(failureText(error));
    } finally {
      this.searching.set(false);
      this.focusSearch();
    }
  }

  async searchFirstPage(): Promise<void> {
    this.page.set(1);
    await this.search();
  }

  async turnPage(delta: number): Promise<void> {
    const next = this.page() + delta;
    if (next < 1 || (delta > 0 && !this.hasMore())) { return; }
    this.page.set(next);
    await this.search();
  }

  add(item: PosCatalogItem): void {
    if (!validSqlId(item.sellable_id)) { return; }
    const limit = unitsCeiling(item);
    if (limit < 1) {
      this.error.set('Ese producto está agotado: el servidor rechazaría la venta.');
      return;
    }
    const lines = [...this.cart()];
    const found = lines.findIndex(line => line.item.sellable_id === item.sellable_id);
    if (found >= 0) {
      if (lines[found].quantity >= limit) {
        this.error.set('No quedan más unidades disponibles de ese producto.');
        return;
      }
      lines[found] = {item, quantity: lines[found].quantity + 1};
    } else {
      if (lines.length >= MAX_LINES) {
        this.error.set('Una venta admite hasta ' + MAX_LINES + ' líneas.');
        return;
      }
      lines.push({item, quantity: 1});
    }
    this.cart.set(lines);
    this.cartChanged();
    this.focusSearch();
  }

  setQuantity(sellableId: string, raw: string): void {
    const value = Number.parseInt(raw, 10);
    const lines = this.cart().map(line => {
      if (line.item.sellable_id !== sellableId) { return line; }
      const limit = unitsCeiling(line.item);
      const quantity = Number.isSafeInteger(value)
        ? Math.min(Math.max(value, 1), limit) : line.quantity;
      return {item: line.item, quantity};
    });
    this.cart.set(lines);
    this.cartChanged();
  }

  remove(sellableId: string): void {
    this.cart.set(this.cart().filter(line => line.item.sellable_id !== sellableId));
    this.cartChanged();
  }

  clearCart(): void {
    this.cart.set([]);
    this.tendered = '';
    this.confirmClear.set(false);
    this.cartChanged();
    this.notice.set('Carrito vacío.');
    this.focusSearch();
  }

  /**
   * Editar el carrito invalida la clave de la venta (docs/48 §12): la
   * siguiente pulsación de «Cobrar» genera otra, de modo que un cuerpo
   * distinto nunca viaja con una clave ya usada.
   */
  private cartChanged(): void {
    this.confirmClear.set(false);
    if (null !== this.uncertain()) { return; }
    this.sale.set(null);
    this.receipt.set(null);
  }

  async charge(): Promise<void> {
    if (null !== this.uncertain()) {
      await this.retryUncertain();
      return;
    }
    if (!this.ready()) { return; }
    const open = this.session();
    const given = this.tenderedCents();
    if (!open || null === given) { return; }
    let body: PosSaleCommit;
    try {
      const total = this.total();
      const {rounding, cashDue} = cashRounding(total);
      if (!atLeast(given, cashDue)) {
        throw new Error('El importe entregado no cubre el efectivo a cobrar.');
      }
      body = {
        cash_session_id: open.id,
        lines: this.cart().map(line => ({
          sellable_id: line.item.sellable_id, quantity: line.quantity,
        })),
        expected_total_cents: total,
        expected_rounding_cents: rounding,
        expected_cash_due_cents: cashDue,
        tendered_cents: given,
        idempotency_key: crypto.randomUUID(),
      };
    } catch (error) {
      this.error.set(failureText(error));
      return;
    }
    await this.commit(body, true);
  }

  /** Mismo cuerpo y misma clave: devuelve la venta escrita, no otra. */
  async retryUncertain(): Promise<void> {
    const body = this.uncertain();
    if (!body || this.busy()) { return; }
    await this.commit(body, false);
  }

  private async commit(body: PosSaleCommit, first: boolean): Promise<void> {
    this.charging.set(true);
    this.pendingChange.emit(true);
    this.error.set('');
    this.notice.set(first
      ? 'Cobrando. No cierres ni recargues la pantalla.'
      : 'Reintentando con la misma clave. Si la venta ya se escribió, se devuelve esa.');
    let renewed = false;
    for (;;) {
      try {
        const reply = await this.api.json<PosSaleResult>(
          'POST', 'admin/pos/sales', body);
        this.uncertain.set(null);
        this.sale.set(reply.body);
        this.cart.set([]);
        this.tendered = '';
        this.notice.set('Venta ' + reply.body.order_number
          + ' registrada. Vuelto ' + centsAsSoles(reply.body.change_cents) + '.');
        this.charging.set(false);
        this.pendingChange.emit(false);
        await this.loadReceipt(reply.body.order_id);
        this.focusSearch();
        return;
      } catch (error) {
        const failure = error instanceof ApiFailure ? error : null;
        if (failure && !renewed
          && nonceExpired(failure.status, failure.code)) {
          // Turno largo: se renueva el nonce del núcleo y se reintenta UNA
          // vez con la misma clave, sin perder el carrito (docs/48 §12).
          renewed = true;
          if (await this.api.renewNonce()) { continue; }
        }
        if (failure && isUncertain(failure.status, failure.code)) {
          this.uncertain.set(body);
          this.error.set('Resultado incierto: la venta PUEDE estar registrada.'
            + ' No cambies el carrito ni cobres de nuevo; reintenta con la'
            + ' misma clave o revisa la caja antes de repetir.');
        } else {
          this.uncertain.set(null);
          this.error.set(failureText(error));
          if (failure && 409 === failure.status) {
            this.sessionStale.emit();
          }
        }
        this.charging.set(false);
        this.pendingChange.emit(false);
        return;
      }
    }
  }

  /** R8-82: la constancia se arma con los hechos del pedido, no con la vista. */
  async loadReceipt(orderId: string): Promise<void> {
    if (!validSqlId(orderId) || !this.canReadOrders()) { return; }
    this.printing.set(true);
    try {
      const reply = await this.api.json<PosOperationReceipt>(
        'GET', 'admin/pos/orders/' + orderId + '/receipt');
      this.receipt.set(reply.body);
    } catch (error) {
      this.receipt.set(null);
      this.error.set('La venta está registrada, pero la constancia no se pudo'
        + ' leer: ' + failureText(error) + ' Reimprímela con el número de pedido.');
    } finally {
      this.printing.set(false);
    }
  }

  async reprint(): Promise<void> {
    const id = this.reprintId.trim();
    if (!validSqlId(id)) {
      this.error.set('Escribe el identificador del pedido de caja.');
      return;
    }
    this.error.set('');
    this.sale.set(null);
    await this.loadReceipt(id);
    if (null !== this.receipt()) {
      this.notice.set('Constancia reimpresa desde los hechos del pedido.');
    }
  }

  /** Imprime solo la constancia: el CSS de impresión oculta el resto. */
  print(): void {
    if (null === this.receipt()) { return; }
    window.print();
  }
}
