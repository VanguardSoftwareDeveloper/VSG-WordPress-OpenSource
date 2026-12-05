/**
 * P4 — contratos del POS V1, derivados de OpenAPI `0.13.0-draft`
 * (docs/48 §11) para R8-71…R8-83. No hay endpoints nuevos y ningún tipo
 * de este archivo concede un permiso: el servidor revalida rol, capacidad,
 * recurso, estado y versión en cada llamada.
 *
 * El navegador no decide precio, disponibilidad, redondeo ni vuelto: los
 * calcula para mostrarlos y los envía como esperados; si no coinciden con
 * los del servidor, R8-72 responde 409 y no escribe nada.
 */
import { ApiFailure } from './api';
import { checkExternalId, checkReason } from './admin-finance-contract';
import type { MoneyCents, SqlId } from './dto';

export type UnitsCount = string;
export type CashSessionStatus = 'open' | 'closed' | 'force_closed';
export type MovementKind =
  'sale_cash' | 'web_cash_in' | 'pay_in' | 'pay_out' | 'refund_cash';
export type PosDocumentKind = 'boleta' | 'factura' | 'ticket' | 'nota_credito';
export type BuyerIdType = 'dni' | 'ce' | 'ruc' | 'pasaporte' | 'otro' | 'none';
export type ReturnInspection = 'fit_for_sale' | 'not_fit' | 'warranty_external';

/**
 * R8-71. `track_stock` falso significa SIN control de existencias y
 * `available_units` NO viene: no hay cantidad que mostrar y la venta no
 * tiene tope. Con `track_stock` verdadero siempre viene, y 0 es agotado.
 * Un 0 nunca significa «sin control»: por eso se decide por `track_stock`.
 */
export interface PosCatalogItem {
  sellable_id: SqlId;
  name: string;
  sku?: string;
  variant_label?: string;
  price_cents: MoneyCents;
  track_stock: boolean;
  available_units?: UnitsCount;
}
export interface PosCatalogPage {
  items: PosCatalogItem[];
  page: number;
  per_page: number;
  has_more: boolean;
}

export interface PosSaleLine { sellable_id: SqlId; quantity: number; }
export interface PosSaleCommit {
  cash_session_id: SqlId;
  lines: PosSaleLine[];
  expected_total_cents: MoneyCents;
  expected_rounding_cents: number;
  expected_cash_due_cents: MoneyCents;
  tendered_cents: MoneyCents;
  idempotency_key: string;
}
export interface PosSaleResult {
  operation_id: string;
  order_id: SqlId;
  order_number: string;
  total_cents: MoneyCents;
  rounding_cents: number;
  cash_due_cents: MoneyCents;
  tendered_cents: MoneyCents;
  change_cents: MoneyCents;
  row_version: SqlId;
}

export interface CashSessionOpen {
  register_code: string;
  opening_float_cents: MoneyCents;
  idempotency_key: string;
}
export interface CashSession {
  id: SqlId;
  register_code: string;
  status: CashSessionStatus;
  opened_by_self?: boolean;
  opening_float_cents: MoneyCents;
  business_date: string;
  opened_at: string;
  row_version: SqlId;
  pending_documents_count?: number;
}
export interface CashMovementCreate {
  kind: 'pay_in' | 'pay_out';
  amount_cents: string;
  reason: string;
  order_id?: SqlId;
  expected_version: SqlId;
  idempotency_key: string;
}
export interface CashSessionClose {
  counted_cents: MoneyCents;
  expected_version: SqlId;
  idempotency_key: string;
}
export interface CashSessionForceClose {
  reason: string;
  counted_cents?: MoneyCents;
  expected_version: SqlId;
  idempotency_key: string;
}
/**
 * El arqueo es ciego: a O el servidor NO devuelve esperado ni diferencia,
 * así que la pantalla no los muestra cuando faltan en lugar de suponer 0.
 */
export interface CashSessionCloseResult {
  session_id: SqlId;
  status: 'closed' | 'force_closed';
  counted_cents: string | null;
  pending_documents_count: number;
  expected_cents?: MoneyCents;
  difference_cents?: string | null;
}
export interface CashSessionMovement {
  id: SqlId;
  kind: MovementKind;
  amount_cents: string;
  order_id?: SqlId;
  case_id?: SqlId;
  reason?: string;
  tendered_cents?: MoneyCents;
  change_cents?: MoneyCents;
  actor_user_id: SqlId;
  occurred_at: string;
}
export interface CashSessionSummary {
  id: SqlId;
  register_code: string;
  status: CashSessionStatus;
  opened_by_user_id: SqlId;
  business_date: string;
  opened_at: string;
  closed_at?: string | null;
  expected_cents?: MoneyCents;
  counted_cents?: string | null;
  difference_cents?: string | null;
}
export interface CashSessionPage {
  items: CashSessionSummary[];
  page: number;
  per_page: number;
  has_more: boolean;
}
export interface CashSessionDetail {
  id: SqlId;
  register_code: string;
  status: CashSessionStatus;
  opened_by_user_id: SqlId;
  opening_float_cents: MoneyCents;
  business_date: string;
  opened_at: string;
  row_version: SqlId;
  expected_cents: MoneyCents;
  counted_cents?: string | null;
  difference_cents?: string | null;
  close_reason?: string | null;
  closed_at?: string | null;
  closed_by_user_id?: string | null;
  pending_documents_count?: number;
  movements: CashSessionMovement[];
}

export interface PosDocumentPendingItem {
  order_id: SqlId;
  order_number: string;
  created_at: string;
  total_cents: MoneyCents;
  payable_cents: MoneyCents;
  pending_kind: 'sale' | 'credit_note';
  case_id?: SqlId;
}
export interface PosDocumentPendingPage {
  items: PosDocumentPendingItem[];
  page: number;
  per_page: number;
  has_more: boolean;
}
export interface PosExternalDocumentRecord {
  document_kind: PosDocumentKind;
  series: string;
  number: string;
  issued_at: string;
  total_cents: MoneyCents;
  rounding_cents?: number;
  payable_cents: MoneyCents;
  buyer_id_type: BuyerIdType;
  case_id?: SqlId;
  external_reference?: string;
  expected_version: SqlId;
  idempotency_key: string;
}
export interface C2312Response {
  operation_id: string;
  record_id: string;
  external_only?: boolean;
}

export interface PosReturnLine {
  line_id: SqlId;
  returned_units: number;
  restock_units: number;
  inspection: ReturnInspection;
  refund_cents: MoneyCents;
}
export interface PosReturnRecord {
  lines: PosReturnLine[];
  refund_cents: MoneyCents;
  cash_session_id?: SqlId;
  reason: string;
  evidence: string;
  expected_version: SqlId;
  idempotency_key: string;
}
export interface PosReturnResult {
  operation_id: string;
  order_id: SqlId;
  case_id: SqlId;
  refund_cents: MoneyCents;
  restocked_units: number;
  row_version: SqlId;
}

export interface PosReceiptLine {
  name: string;
  quantity: number;
  unit_price_cents: MoneyCents;
  line_total_cents: MoneyCents;
}
export interface PosOperationReceipt {
  order_id: SqlId;
  order_number: string;
  issued_at: string;
  register_code: string;
  lines: PosReceiptLine[];
  total_cents: MoneyCents;
  rounding_cents: number;
  cash_due_cents: MoneyCents;
  tendered_cents: MoneyCents;
  change_cents: MoneyCents;
  legend: string;
  reminder: string;
}

export const POS_DOCUMENT_KINDS: {value: PosDocumentKind; label: string}[] = [
  {value: 'boleta', label: 'Boleta emitida externamente'},
  {value: 'factura', label: 'Factura emitida externamente'},
  {value: 'ticket', label: 'Ticket emitido externamente'},
  {value: 'nota_credito', label: 'Nota de crédito externa'},
];
export const BUYER_ID_TYPES: {value: BuyerIdType; label: string}[] = [
  {value: 'none', label: 'Sin identificación del comprador'},
  {value: 'dni', label: 'DNI'},
  {value: 'ce', label: 'Carné de extranjería'},
  {value: 'ruc', label: 'RUC'},
  {value: 'pasaporte', label: 'Pasaporte'},
  {value: 'otro', label: 'Otro documento'},
];
/**
 * `CashSessionMovement.kind`. Solo `pay_in` y `pay_out` se registran a
 * mano (R8-75); los demás los escribe el servidor al cobrar, al recibir un
 * pedido web en caja o al reembolsar, y nunca se editan.
 */
export function movementLabel(kind: MovementKind): string {
  switch (kind) {
    case 'sale_cash': return 'Venta en efectivo';
    case 'web_cash_in': return 'Cobro en caja de un pedido web';
    case 'pay_in': return 'Ingreso de efectivo';
    case 'pay_out': return 'Retiro de efectivo';
    case 'refund_cash': return 'Reembolso en efectivo';
  }
}

export const RETURN_INSPECTIONS: {value: ReturnInspection; label: string}[] = [
  {value: 'fit_for_sale', label: 'Apta para la venta (reingresa al stock)'},
  {value: 'not_fit', label: 'No apta (no reingresa)'},
  {value: 'warranty_external', label: 'Garantía externa (no reingresa)'},
];

/** Límite del DTO, no del catálogo: la caja no vende más de 9999 por línea. */
export const MAX_UNITS = 9999;
export const MAX_LINES = 100;
/** docs/48 §13: aviso persistente antes de cobrar por encima de S/700. */
export const HIGH_AMOUNT_CENTS = 70000n;
/** docs/48 §13: aviso persistente con la sesión abierta más de 24 horas. */
export const LONG_SESSION_MS = 24 * 60 * 60 * 1000;

const UNITS = /^(0|[1-9][0-9]{0,18})$/;
/** `reason` de los movimientos y del cierre forzado: 1..500. */
export const SESSION_REASON_MAX = 500;

/** `track_stock` manda; `available_units` solo acota la cantidad. */
export function unitsAvailable(item: PosCatalogItem): bigint | null {
  if (!item.track_stock) { return null; }
  const raw = item.available_units;
  if (typeof raw !== 'string' || !UNITS.test(raw)) { return 0n; }
  return BigInt(raw);
}

/** Los tres estados del ítem, sin confundir «sin control» con «agotado». */
export function availabilityLabel(item: PosCatalogItem): string {
  const units = unitsAvailable(item);
  if (units === null) { return 'Sin control de existencias'; }
  if (units === 0n) { return 'Agotado'; }
  return units === 1n ? '1 disponible' : units.toString() + ' disponibles';
}

/**
 * Tope de la cantidad que la caja permite pedir. Es informativo: R8-72
 * revalida bajo la fila bloqueada y puede responder 409 si cambió.
 */
export function unitsCeiling(item: PosCatalogItem): number {
  const units = unitsAvailable(item);
  if (units === null) { return MAX_UNITS; }
  return units > BigInt(MAX_UNITS) ? MAX_UNITS : Number(units);
}

/**
 * Importe manual exacto en céntimos PEN, sin flotantes. `allowZero` es
 * para el fondo inicial y el conteo del arqueo, que sí pueden ser 0;
 * `pay_in` y `pay_out` son de al menos 1 céntimo (D-213).
 */
export function posCents(display: string, allowZero: boolean): string {
  const match = /^(0|[1-9][0-9]{0,14})(?:[.,]([0-9]{1,2}))?$/.exec(display.trim());
  if (!match) {
    throw new Error('Escribe un importe en soles con hasta dos decimales.');
  }
  const value = (match[1] + (match[2] ?? '').padEnd(2, '0'))
    .replace(/^0+(?=[0-9])/, '');
  if (!allowZero && value === '0') {
    throw new Error('El importe debe ser mayor que cero.');
  }
  return value;
}

/**
 * Redondeo a favor del consumidor (D-207): `R = T − (T mod 10)`. El ajuste
 * es de 0 a 9 céntimos y se informa aparte; nunca se reembolsa. El cálculo
 * va en BigInt porque el total es un entero de 64 bits en string.
 */
export function cashRounding(totalCents: MoneyCents):
    {rounding: number; cashDue: MoneyCents} {
  if (!UNITS.test(totalCents)) {
    throw new Error('El total de la venta no es un importe válido.');
  }
  const total = BigInt(totalCents);
  const rounding = Number(total % 10n);
  return {rounding, cashDue: (total - BigInt(rounding)).toString()};
}

/** Suma exacta de subtotales; el servidor recalcula el total al cobrar. */
export function addCents(a: MoneyCents, b: MoneyCents): MoneyCents {
  if (!UNITS.test(a) || !UNITS.test(b)) {
    throw new Error('Importe no válido en el carrito.');
  }
  const sum = BigInt(a) + BigInt(b);
  if (sum > 9223372036854775807n) {
    throw new Error('El total del carrito supera el límite admitido.');
  }
  return sum.toString();
}
export function multiplyCents(unit: MoneyCents, quantity: number): MoneyCents {
  if (!UNITS.test(unit) || !Number.isSafeInteger(quantity)
    || quantity < 1 || quantity > MAX_UNITS) {
    throw new Error('Cantidad o precio no válidos en el carrito.');
  }
  return (BigInt(unit) * BigInt(quantity)).toString();
}
export function subtractCents(a: MoneyCents, b: MoneyCents): MoneyCents {
  if (!UNITS.test(a) || !UNITS.test(b) || BigInt(b) > BigInt(a)) {
    throw new Error('El importe entregado no cubre el efectivo a cobrar.');
  }
  return (BigInt(a) - BigInt(b)).toString();
}
export function atLeast(a: MoneyCents, b: MoneyCents): boolean {
  return UNITS.test(a) && UNITS.test(b) && BigInt(a) >= BigInt(b);
}
export function aboveHighAmount(cents: MoneyCents): boolean {
  return UNITS.test(cents) && BigInt(cents) >= HIGH_AMOUNT_CENTS;
}

/** `^[a-z0-9_-]{1,32}$` del contrato; el servidor valida contra los ajustes. */
export function registerCode(raw: string): string {
  const value = raw.trim().toLowerCase();
  if (!/^[a-z0-9_-]{1,32}$/.test(value)) {
    throw new Error('El código de caja usa de 1 a 32 caracteres: letras sin'
      + ' tilde, números, guion y guion bajo.');
  }
  return value;
}

/**
 * Motivo con el límite de SU campo: `CashMovementCreate.reason` y
 * `CashSessionForceClose.reason` admiten 1..500, mientras `TextReason` de
 * R8-83 llega a 1..1000. `checkReason` ya rechaza los caracteres de
 * control; aquí solo se acota la longitud declarada.
 */
export function boundedReason(raw: string, max: number): string {
  const value = checkReason(raw);
  if (value.length > max) {
    throw new Error('El motivo admite hasta ' + max + ' caracteres.');
  }
  return value;
}

/**
 * Texto del comprobante tal como se emitió: serie (30), número (64) y
 * referencia externa (200). El servidor solo recorta espacios y rechaza
 * caracteres de control, así que la pantalla NO cambia mayúsculas ni
 * minúsculas: lo registrado debe coincidir con el papel.
 */
export function documentText(raw: string, max: number): string {
  const value = raw.trim();
  if (!value || value.length > max || /[\u0000-\u001f\u007f]/.test(value)) {
    throw new Error('Escribe el dato del comprobante (hasta ' + max
      + ' caracteres, sin saltos de línea).');
  }
  return value;
}

/**
 * R8-83 exige una constancia opaca de 8 a 500 caracteres del juego
 * `[A-Za-z0-9._:-]`, no una URL ni un relato libre. Es exactamente la regla
 * de `checkExternalId`, que ya usa el panel para R8-27: se reutiliza.
 */
export function returnEvidence(raw: string): string {
  return checkExternalId(raw, 500);
}

/**
 * `issued_at` del comprobante. El panel ya ingresa los instantes en UTC
 * explícito (ver la agenda), así que el POS conserva esa única convención
 * en lugar de introducir una segunda: el campo trae la hora UTC actual y
 * la pantalla muestra al lado su lectura en Lima con `labelLocal`, para
 * que nadie haga la resta a mano. Se envía con segundos y desplazamiento,
 * la única forma que acepta `Business_Time::fromApi`; el instante futuro lo
 * rechaza después `External_Documents::posInput`, y la pantalla lo evita
 * antes para no gastar una petición.
 */
export function utcInstant(utcMinute: string): string {
  const value = utcMinute.trim();
  if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(value)) {
    throw new Error('Indica la fecha y hora de emisión en UTC.');
  }
  const parsed = new Date(value + ':00Z');
  if (Number.isNaN(parsed.getTime())) {
    throw new Error('La fecha y hora de emisión no son válidas.');
  }
  if (parsed.getTime() > Date.now()) {
    throw new Error('La emisión del comprobante no puede ser futura.');
  }
  return parsed.toISOString().replace(/\.\d{3}Z$/, 'Z');
}

/** Céntimos a «12.34» para prellenar un campo, sin símbolo ni separador. */
export function centsToInput(cents: MoneyCents): string {
  if (!UNITS.test(cents)) { return ''; }
  const digits = cents.padStart(3, '0');
  return digits.slice(0, -2) + '.' + digits.slice(-2);
}

/** Minuto UTC actual para prellenar `issued_at`, como hace la agenda. */
export function utcNowMinute(): string {
  return new Date().toISOString().slice(0, 16);
}

/**
 * Un resultado incierto NO es un fracaso: la venta puede estar escrita. No
 * se repite con otra clave ni se descarta el carrito; se comprueba con
 * R8-82, R8-74, R8-77 o R8-78 antes de reintentar con la MISMA clave.
 */
export function isUncertain(status: number, code: string): boolean {
  return status === 0 || status >= 500 || code === 'pc_operation_uncertain';
}

/** El nonce caducó en un turno largo; se renueva y se reintenta una vez. */
export function nonceExpired(status: number, code: string): boolean {
  return status === 403 && code === 'rest_cookie_invalid_nonce';
}

/**
 * `details.reason` del contrato, para explicar sin inventar causas. No se
 * llama `reasonText` porque ese nombre, en el panel, VALIDA un motivo
 * escrito por el usuario; esto traduce una causa devuelta por el servidor.
 */
export function reasonMessage(reason: string): string {
  switch (reason) {
    case 'pos_disabled':
      return 'El POS está desactivado o la caja no está configurada en los ajustes.';
    case 'pos_session_not_open':
      return 'No hay una sesión de caja abierta para esta operación.';
    case 'pos_session_closed':
      return 'La sesión de caja se cerró: vuelve a abrirla antes de cobrar.';
    case 'pos_session_already_open':
      return 'Ya tienes una sesión de caja abierta.';
    case 'pos_register_busy':
      return 'Esa caja ya tiene una sesión abierta con otro usuario.';
    case 'pos_sessions_open':
      return 'Hay sesiones de caja abiertas.';
    case 'cash_total_below_minimum':
      return 'El efectivo a cobrar quedaría en cero: el total debe llegar a S/ 0.10.';
    case 'pos_channel_required':
      return 'Esta operación es solo para pedidos de caja.';
    case 'web_channel_required':
      return 'Este pedido es de caja: usa la devolución presencial.';
    case 'refund_exceeds_cash':
      return 'El reembolso supera el efectivo realmente recibido por el pedido.';
    case 'refund_cash_not_applicable':
      return 'Ese reembolso en efectivo no corresponde a este pedido.';
    case 'return_units_exceeded':
      return 'Las unidades superan lo que queda por devolver en la línea.';
    case 'document_already_recorded':
      return 'Ya se registró un documento para este pedido.';
    case 'document_amount_mismatch':
      return 'El total, el redondeo y el importe pagadero del documento no cuadran.';
    case 'credit_note_not_required':
      return 'Este pedido no necesita una nota de crédito.';
    default:
      return '';
  }
}

/**
 * Mensaje para la persona que atiende la caja: la causa declarada por el
 * contrato cuando el servidor la envía y, si no, el texto del estatus.
 * Nunca inventa una causa ni expone `request_id` ni detalles internos.
 */
export function failureText(error: unknown): string {
  if (error instanceof ApiFailure) {
    return reasonMessage(error.reason) || error.message;
  }
  return error instanceof Error
    ? error.message : 'No fue posible confirmar la operación.';
}
