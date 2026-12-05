import { Component, computed, inject, input, output, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButton } from '@angular/material/button';
import { MatFormField, MatHint, MatLabel } from '@angular/material/form-field';
import { MatInput } from '@angular/material/input';
import { ApiFailure, PcApi } from './api';
import type { AdminBootstrap } from './dto';
import { centsAsSoles } from './admin-finance-contract';
import {
  type CashSession, type CashSessionClose, type CashSessionCloseResult,
  type CashSessionOpen,
  failureText, isUncertain, nonceExpired, posCents, registerCode,
} from './pos-contract';

interface SessionAttempt {
  readonly kind: 'open' | 'close';
  readonly resource: string;
  readonly body: CashSessionOpen | CashSessionClose;
}

/**
 * P4 — la caja propia: R8-73 apertura y R8-76 cierre con arqueo (docs/48
 * §5). Los ingresos y retiros manuales (R8-75) son del administrador y
 * viven en la revisión de cajas, donde puede registrarlos sobre cualquier
 * sesión abierta; aquí no se repiten.
 *
 * El arqueo es ciego: a quien cuenta el servidor no le devuelve el
 * esperado ni la diferencia, así que la pantalla no los muestra cuando
 * faltan en lugar de suponer un 0. Un resultado incierto conserva cuerpo y
 * clave; el cierre no se reintenta con otra clave, porque una caja cerrada
 * dos veces no existe.
 */
@Component({
  selector: 'pc-pos-session',
  standalone: true,
  imports: [FormsModule, MatButton, MatFormField, MatLabel, MatHint,
    MatInput],
  templateUrl: './pos-session.html',
})
export class PosSession {
  readonly employee = input.required<AdminBootstrap>();
  readonly session = input.required<CashSession | null>();
  readonly pendingChange = output<boolean>();
  readonly sessionChange = output<void>();

  private readonly api = inject(PcApi);
  readonly money = centsAsSoles;

  readonly canOperate = computed(() => this.employee().ui_capabilities
    .includes('perucommerce_cash_session_operate'));
  readonly open = computed(() => {
    const current = this.session();
    return current && 'open' === current.status ? current : null;
  });

  /**
   * Cajas configuradas que R8-19 publica a quien opera caja. El
   * código ya no se teclea: el servidor rechaza una caja que no está
   * configurada y el arqueo se agrupa por ese código, así que una
   * errata obligaba a cerrar la sesión equivocada.
   */
  readonly registers = computed(() => this.employee().pos_registers ?? []);

  readonly busy = signal(false);
  readonly attempt = signal<SessionAttempt | null>(null);
  readonly error = signal('');
  readonly notice = signal('');
  readonly closed = signal<CashSessionCloseResult | null>(null);

  register = '';
  float = '0';
  counted = '';

  readonly blocked = computed(() => this.busy() || null !== this.attempt());

  /** R8-73: una sesión por actor y por caja; las UQ del esquema lo imponen. */
  async openSession(): Promise<void> {
    if (!this.canOperate() || this.blocked() || null !== this.open()) { return; }
    let body: CashSessionOpen;
    try {
      body = {
        register_code: registerCode(this.register),
        opening_float_cents: posCents(this.float, true),
        idempotency_key: crypto.randomUUID(),
      };
    } catch (error) { this.error.set(failureText(error)); return; }
    await this.send({kind: 'open', resource: 'admin/pos/sessions', body}, 201);
  }

  /** R8-76: cierre con conteo declarado; el efectivo contado sí puede ser 0. */
  async closeSession(): Promise<void> {
    const current = this.open();
    if (!this.canOperate() || !current || this.blocked()) { return; }
    let body: CashSessionClose;
    try {
      body = {
        counted_cents: posCents(this.counted, true),
        expected_version: current.row_version,
        idempotency_key: crypto.randomUUID(),
      };
    } catch (error) { this.error.set(failureText(error)); return; }
    await this.send({
      kind: 'close',
      resource: 'admin/pos/sessions/' + current.id + '/close',
      body,
    }, 200);
  }

  /** Mismo cuerpo y misma clave hasta que haya un resultado definitivo. */
  async retry(): Promise<void> {
    const pending = this.attempt();
    if (!pending || this.busy()) { return; }
    await this.send(pending, 'open' === pending.kind ? 201 : 200, true);
  }

  private async send(
    attempt: SessionAttempt, expected: 200 | 201, retrying = false,
  ): Promise<void> {
    this.busy.set(true);
    this.pendingChange.emit(true);
    this.error.set('');
    this.notice.set(retrying
      ? 'Reintentando con la misma clave.'
      : 'Enviando. El servidor revalida caja, versión y permisos.');
    let renewed = false;
    for (;;) {
      try {
        const reply = await this.api.json<CashSession | CashSessionCloseResult>(
          'POST', attempt.resource, attempt.body
        );
        if (reply.status !== expected) {
          throw new ApiFailure(reply.status, 'pc_result_invalid', false);
        }
        this.attempt.set(null);
        this.after(attempt, reply.body);
        this.busy.set(false);
        this.pendingChange.emit(false);
        this.sessionChange.emit();
        return;
      } catch (error) {
        const failure = error instanceof ApiFailure ? error : null;
        if (failure && !renewed && nonceExpired(failure.status, failure.code)) {
          renewed = true;
          if (await this.api.renewNonce()) { continue; }
        }
        if (failure && isUncertain(failure.status, failure.code)) {
          this.attempt.set(attempt);
          this.error.set('Resultado incierto: la operación PUEDE estar'
            + ' registrada. Reintenta con la misma clave o revisa la caja'
            + ' antes de repetirla.');
        } else {
          this.attempt.set(null);
          this.error.set(failureText(error));
          if (failure && 409 === failure.status) { this.sessionChange.emit(); }
        }
        this.busy.set(false);
        this.pendingChange.emit(false);
        return;
      }
    }
  }

  private after(attempt: SessionAttempt, body: unknown): void {
    if ('open' === attempt.kind) {
      this.register = '';
      this.float = '0';
      this.closed.set(null);
      this.notice.set('Sesión de caja abierta.');
      return;
    }
    const result = body as CashSessionCloseResult;
    this.counted = '';
    this.closed.set(result);
    this.notice.set('force_closed' === result.status
      ? 'La sesión quedó cerrada por un administrador.'
      : 'Sesión cerrada. Conserva el arqueo impreso si tu comercio lo exige.');
  }
}
