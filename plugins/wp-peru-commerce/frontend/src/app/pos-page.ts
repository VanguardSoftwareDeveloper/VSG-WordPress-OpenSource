import {
  Component, OnDestroy, OnInit, computed, inject, input, output, signal,
} from '@angular/core';
import { MatButton } from '@angular/material/button';
import { MatProgressBar } from '@angular/material/progress-bar';
import { ApiFailure, PcApi } from './api';
import type { AdminBootstrap } from './dto';
import { PosSale } from './pos-sale';
import { PosSession } from './pos-session';
import { PosDocuments } from './pos-documents';
import { PosReturns } from './pos-returns';
import { PosReview } from './pos-review';
import {
  LONG_SESSION_MS, type CashSession, failureText,
} from './pos-contract';

type PosView = 'sale' | 'session' | 'documents' | 'returns' | 'review';

/**
 * P4 — anfitrión del POS presencial (docs/48 §13). Lee R8-74 una vez y la
 * reparte: la venta, la caja y la devolución necesitan saber si hay una
 * sesión abierta propia, y ninguna la consulta por su cuenta.
 *
 * Aquí viven los avisos persistentes que el contrato exige: sin sesión
 * abierta, comprobantes pendientes y sesión abierta más de 24 horas. El de
 * «más de S/700» es del carrito y vive en la pantalla de venta.
 *
 * Sin conexión el POS se bloquea con un mensaje claro: no hay modo fuera
 * de línea, porque una venta sin servidor no es una venta.
 */
@Component({
  selector: 'pc-pos-page',
  standalone: true,
  imports: [MatButton, MatProgressBar, PosSale, PosSession, PosDocuments,
    PosReturns, PosReview],
  templateUrl: './pos-page.html',
})
export class PosPage implements OnInit, OnDestroy {
  readonly employee = input.required<AdminBootstrap>();
  readonly pendingChange = output<boolean>();

  private readonly api = inject(PcApi);

  readonly session = signal<CashSession | null>(null);
  readonly loading = signal(false);
  readonly error = signal('');
  readonly view = signal<PosView>('sale');
  readonly online = signal(true);
  readonly documentsPending = signal(false);

  readonly salePending = signal(false);
  readonly sessionPending = signal(false);
  readonly documentsBusy = signal(false);
  readonly returnsPending = signal(false);
  readonly reviewPending = signal(false);

  readonly sessionVisited = signal(false);
  readonly documentsVisited = signal(false);
  readonly returnsVisited = signal(false);
  readonly reviewVisited = signal(false);

  private readonly onOnline = (): void => this.setOnline(true);
  private readonly onOffline = (): void => this.setOnline(false);

  readonly caps = computed(() => this.employee().ui_capabilities);
  readonly isAdmin = computed(() => 'A' === this.employee().role_label);
  readonly canSell = computed(() =>
    this.caps().includes('perucommerce_pos_sell'));
  readonly canOperate = computed(() =>
    this.caps().includes('perucommerce_cash_session_operate'));
  readonly canRecordDocuments = computed(() =>
    this.caps().includes('perucommerce_external_documents_record'));
  readonly canReturn = computed(() => this.isAdmin()
    && this.caps().includes('perucommerce_orders_read')
    && this.caps().includes('perucommerce_refunds_record_external')
    && this.caps().includes('perucommerce_stock_manage'));
  readonly canReview = computed(() => this.isAdmin()
    && this.caps().includes('perucommerce_cash_session_review'));

  /** Ninguna pantalla cambia mientras una operación sigue en vuelo. */
  readonly pending = computed(() => this.salePending() || this.sessionPending()
    || this.documentsBusy() || this.returnsPending() || this.reviewPending());

  readonly open = computed(() => {
    const current = this.session();
    return current && 'open' === current.status ? current : null;
  });

  /**
   * docs/48 §13: aviso persistente de comprobantes pendientes. La cifra
   * sale de R8-74, que ya la trae para la sesión propia; no hace falta una
   * segunda llamada. Cuando A abre «Comprobantes», R8-80 puede revelar
   * pendientes de otras sesiones y entonces el aviso se mantiene.
   */
  readonly pendingDocuments = computed(() =>
    this.open()?.pending_documents_count ?? 0);

  /** docs/48 §13: aviso persistente con la sesión abierta más de 24 horas. */
  readonly longSession = computed(() => {
    const current = this.open();
    if (!current) { return false; }
    const opened = new Date(current.opened_at).getTime();
    return !Number.isNaN(opened) && Date.now() - opened > LONG_SESSION_MS;
  });

  ngOnInit(): void {
    this.setOnline(navigator.onLine);
    window.addEventListener('online', this.onOnline);
    window.addEventListener('offline', this.onOffline);
    if (!this.canSell() && this.canOperate()) { this.show('session'); }
    if (!this.canSell() && !this.canOperate() && this.canRecordDocuments()) {
      this.show('documents');
    }
    if (!this.canSell() && !this.canOperate() && !this.canRecordDocuments()
      && this.canReview()) {
      this.show('review');
    }
    void this.refresh();
  }

  ngOnDestroy(): void {
    window.removeEventListener('online', this.onOnline);
    window.removeEventListener('offline', this.onOffline);
  }

  show(view: PosView): void {
    if (this.pending()) { return; }
    this.view.set(view);
    if ('session' === view) { this.sessionVisited.set(true); }
    if ('documents' === view) { this.documentsVisited.set(true); }
    if ('returns' === view) { this.returnsVisited.set(true); }
    if ('review' === view) { this.reviewVisited.set(true); }
  }

  /**
   * R8-74. Sin sesión abierta el servidor responde 404: eso no es un
   * fallo, es el estado normal antes de abrir la caja.
   */
  async refresh(): Promise<void> {
    if (!this.canOperate() || this.loading()) { return; }
    this.loading.set(true);
    this.error.set('');
    try {
      const reply = await this.api.json<CashSession>(
        'GET', 'admin/pos/sessions/current'
      );
      this.session.set(reply.body);
    } catch (error) {
      if (error instanceof ApiFailure && 404 === error.status) {
        this.session.set(null);
      } else {
        this.session.set(null);
        this.error.set(failureText(error));
      }
    } finally {
      this.loading.set(false);
    }
  }

  private setOnline(value: boolean): void {
    this.online.set(value);
    if (!value) {
      this.error.set('Sin conexión con el servidor. El POS no vende fuera de'
        + ' línea: espera a recuperarla y vuelve a comprobar la caja.');
    } else if (this.error().startsWith('Sin conexión')) {
      this.error.set('');
    }
  }
}
