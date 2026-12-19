import { FormEvent, useEffect, useState } from 'react';
import { ApiError, get, send } from '../api';
import { Field, Panel, useLoad } from '../components';
import { can } from '../config';
import { navigate } from '../router';
import { FinanceDoc, FinanceDocSummary, FinanceKind, FinanceList, FinanceMeta, FinanceSettings, Project } from '../types';

const STATUS_LABEL: Record<FinanceDocSummary['status'], string> = {
  draft: 'Draft', sent: 'Sent', accepted: 'Accepted', declined: 'Declined', issued: 'Issued', paid: 'Paid', void: 'Void',
};

const METHOD_LABEL: Record<string, string> = {
  etransfer: 'Interac e-Transfer', bank_transfer: 'Bank transfer', card: 'Card', cash: 'Cash', cheque: 'Cheque',
  mobile_money: 'Mobile Money', paypal: 'PayPal', stripe: 'Stripe', other: 'Other',
};

function errorText(e: unknown, fallback: string): string {
  return e instanceof ApiError ? (Object.values(e.fields)[0] ?? e.message) : fallback;
}

function openDoc(id: string) {
  navigate(`/finance/${id}`);
}

function kindLabel(kind: FinanceKind): string {
  return kind === 'quote' ? 'Quote' : 'Invoice';
}

function money(amount: string, currency: string): string {
  const [whole, fraction] = amount.replace('-', '').split('.');
  const grouped = (whole ?? '').replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  return `${amount.startsWith('-') ? '−' : ''}${grouped}${fraction !== undefined ? `.${fraction}` : ''} ${currency}`;
}

export function StatusBadge({ doc }: { doc: FinanceDocSummary }) {
  if (doc.overdue) return <span className="ccrm-badge ccrm-badge--warn">Overdue {doc.days_overdue} d</span>;
  if (doc.expired) return <span className="ccrm-badge ccrm-badge--warn">Expired</span>;
  const ok = doc.status === 'paid' || doc.status === 'accepted';
  return <span className={`ccrm-badge${ok ? ' ccrm-badge--ok' : ''}`}>{STATUS_LABEL[doc.status]}</span>;
}

function DocTable({ docs, withClient }: { docs: FinanceDocSummary[]; withClient: boolean }) {
  return (
    <table className="ccrm-table ccrm-table--compact">
      <thead>
        <tr>
          <th>Number</th>
          {withClient && <th>Client</th>}
          <th>Title</th>
          <th>Status</th>
          <th>Date</th>
          <th>Due / valid until</th>
          <th className="ccrm-num">Total</th>
          <th className="ccrm-num">Balance</th>
        </tr>
      </thead>
      <tbody>
        {docs.map((d) => (
          <tr key={d.id} className="ccrm-row-link" onClick={() => openDoc(d.id)}>
            <td><a href={`/app/finance/${d.id}`} onClick={(e) => { e.preventDefault(); openDoc(d.id); }}>{d.number ?? `${kindLabel(d.kind)} draft`}</a></td>
            {withClient && <td>{d.client_name ?? ''}</td>}
            <td>{d.title ?? ''}</td>
            <td><StatusBadge doc={d} /></td>
            <td>{d.issue_date ?? ''}</td>
            <td>{d.due_date ?? ''}</td>
            <td className="ccrm-num">{money(d.total, d.currency)}</td>
            <td className="ccrm-num">{d.kind === 'invoice' && d.balance_minor > 0 ? money(d.balance, d.currency) : ''}</td>
          </tr>
        ))}
      </tbody>
    </table>
  );
}

/** Quotes & invoices: everything still owed, per currency, and every document. */
export function FinanceScreen() {
  const [kind, setKind] = useState<FinanceKind>('invoice');
  const [filter, setFilter] = useState<string>('all');
  const list = useLoad(() => get<FinanceList>(`finance/documents?kind=${kind}`), [kind]);
  const docs = (list.data?.documents ?? []).filter((d) => filter === 'all' || (filter === 'overdue' ? d.overdue : filter === 'expired' ? d.expired : d.status === filter));
  const filters = kind === 'invoice' ? ['all', 'draft', 'issued', 'overdue', 'paid', 'void'] : ['all', 'draft', 'sent', 'expired', 'accepted', 'declined', 'void'];

  return (
    <section className="ccrm-screen ccrm-screen--wide">
      <header className="ccrm-screen__header">
        <div>
          <h1>Quotes & invoices</h1>
          <p className="ccrm-muted">Create a quote or an invoice from a client's page. Nothing is sent by the CRM: you send the PDF yourself.</p>
        </div>
      </header>
      {list.data && list.data.outstanding.length > 0 && (
        <div className="ccrm-stats">
          {list.data.outstanding.map((o) => (
            <div key={o.currency} className="ccrm-stat">
              <span className="ccrm-muted ccrm-small">Owed in {o.currency} ({o.invoices} invoice{o.invoices > 1 ? 's' : ''})</span>
              <strong>{money(o.balance, o.currency)}</strong>
              {o.overdue_invoices > 0 && <span className="ccrm-small ccrm-overdue">{money(o.overdue, o.currency)} overdue ({o.overdue_invoices})</span>}
            </div>
          ))}
        </div>
      )}
      <div className="ccrm-form__row">
        <div className="ccrm-tabs">
          {(['invoice', 'quote'] as const).map((k) => (
            <button key={k} className={`ccrm-tab${kind === k ? ' is-active' : ''}`} onClick={() => { setKind(k); setFilter('all'); }}>{k === 'invoice' ? 'Invoices' : 'Quotes'}</button>
          ))}
        </div>
        <select aria-label="Show" value={filter} onChange={(e) => setFilter(e.target.value)}>
          {filters.map((f) => <option key={f} value={f}>{f === 'all' ? 'All' : f === 'overdue' ? 'Overdue' : f === 'expired' ? 'Expired' : STATUS_LABEL[f as FinanceDocSummary['status']]}</option>)}
        </select>
      </div>
      {list.error && <p className="ccrm-error">{list.error}</p>}
      {list.data && docs.length === 0 && <div className="ccrm-empty"><p>Nothing here yet.</p></div>}
      {docs.length > 0 && <DocTable docs={docs} withClient />}
    </section>
  );
}

/** The client page panel: this client's quotes and invoices, and buttons to start new ones. */
export function FinancePanel({ clientId }: { clientId: string }) {
  const list = useLoad(() => get<FinanceList>(`finance/documents?client_id=${clientId}`), [clientId]);
  const writable = can('ccrm_finance_write');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function create(kind: FinanceKind) {
    setBusy(true);
    setError(null);
    try {
      const d = await send<FinanceDoc>('POST', `clients/${clientId}/finance`, { kind });
      openDoc(d.id);
    } catch (e) {
      setError(errorText(e, 'Could not create it.'));
      setBusy(false);
    }
  }

  return (
    <Panel
      title="Quotes & invoices"
      actions={writable ? (
        <div className="ccrm-form__row">
          <button className="ccrm-button" disabled={busy} onClick={() => void create('quote')}>New quote</button>
          <button className="ccrm-button" disabled={busy} onClick={() => void create('invoice')}>New invoice</button>
        </div>
      ) : undefined}
    >
      {error && <p className="ccrm-error">{error}</p>}
      {list.error && <p className="ccrm-error">{list.error}</p>}
      {list.data?.outstanding.map((o) => (
        <p key={o.currency} className="ccrm-small">Owed: <strong>{money(o.balance, o.currency)}</strong>{o.overdue_invoices > 0 && <span className="ccrm-overdue"> ({money(o.overdue, o.currency)} overdue)</span>}</p>
      ))}
      {list.data?.documents.length === 0 && <p className="ccrm-muted">No quotes or invoices yet.</p>}
      {list.data && list.data.documents.length > 0 && (
        <ul className="ccrm-list">
          {list.data.documents.map((d) => (
            <li key={d.id} className="ccrm-list__item">
              <a href={`/app/finance/${d.id}`} onClick={(e) => { e.preventDefault(); openDoc(d.id); }}>{d.number ?? `${kindLabel(d.kind)} draft`}</a>
              <span className="ccrm-small">{money(d.total, d.currency)} <StatusBadge doc={d} /></span>
            </li>
          ))}
        </ul>
      )}
    </Panel>
  );
}

interface LineDraft { description: string; quantity: string; unit_price: string; taxable: boolean }

const emptyLine = (): LineDraft => ({ description: '', quantity: '1', unit_price: '', taxable: true });

/** One quote or invoice: drafts are edited here; sent or issued documents are read-only. */
export function FinanceDocScreen({ id }: { id: string }) {
  const doc = useLoad(() => get<FinanceDoc>(`finance/documents/${id}`), [id]);
  const meta = useLoad(() => get<FinanceMeta>('finance/meta'), []);
  const writable = can('ccrm_finance_write');
  const [message, setMessage] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  const d = doc.data;
  if (doc.error) return <section className="ccrm-screen"><p className="ccrm-error">{doc.error}</p></section>;
  if (!d) return <p className="ccrm-muted">Loading…</p>;
  const draft = d.status === 'draft';
  const editable = draft && writable;
  const quote = d.kind === 'quote';

  async function act<T>(call: () => Promise<T>, done: string, after?: (r: T) => void) {
    setBusy(true);
    setError(null);
    setMessage(null);
    setFieldErrors({});
    try {
      const r = await call();
      setMessage(done);
      if (after) after(r);
      else doc.reload();
    } catch (e) {
      if (e instanceof ApiError) setFieldErrors(e.fields);
      setError(errorText(e, 'That did not work.'));
    } finally {
      setBusy(false);
    }
  }

  function issue() {
    const what = quote
      ? 'Mark this quote as sent? It gets its number and can no longer be edited. The CRM does not email it: send the PDF yourself.'
      : `Issue this invoice for ${money(d!.total, d!.currency)}? It gets its number and can never be edited again (only voided). The CRM does not email it: send the PDF yourself.`;
    if (window.confirm(what)) void act(() => send('POST', `finance/documents/${id}/issue`, { confirm: true }), quote ? 'Marked as sent.' : 'Invoice issued.');
  }

  function voidDoc() {
    const reason = window.prompt(`Why are you voiding this ${quote ? 'quote' : 'invoice'}? Its number stays used and it stays on record.`);
    if (reason && reason.trim()) void act(() => send('POST', `finance/documents/${id}/void`, { reason: reason.trim(), confirm: true }), 'Voided.');
  }

  const activePayments = d.payments.filter((p) => !p.voided_at);

  return (
    <section className="ccrm-screen ccrm-screen--wide">
      <a href={`/app/clients/${d.client_id}`} className="ccrm-back" onClick={(e) => { e.preventDefault(); navigate(`/clients/${d.client_id}`); }}>← {d.client_name ?? 'Client'}</a>
      <header className="ccrm-screen__header">
        <div>
          <h1>{kindLabel(d.kind)} {d.number ?? '(draft)'}</h1>
          <p className="ccrm-muted">
            {d.issue_date ? `${quote ? 'Sent' : 'Issued'} ${d.issue_date}` : 'Not sent yet'}
            {d.due_date && ` · ${quote ? 'valid until' : 'due'} ${d.due_date}`}
            {d.quote_number && <> · from quote {d.quote_id ? <a href={`/app/finance/${d.quote_id}`} onClick={(e) => { e.preventDefault(); openDoc(d.quote_id!); }}>{d.quote_number}</a> : d.quote_number}</>}
          </p>
        </div>
        <div className="ccrm-form__row">
          <StatusBadge doc={d} />
          <a className="ccrm-button" href={`${d.print_url}?print=1`} target="_blank" rel="noopener">Print or PDF</a>
          {editable && <button className="ccrm-button ccrm-button--primary" disabled={busy} onClick={issue}>{quote ? 'Mark as sent' : 'Issue invoice'}</button>}
          {writable && quote && d.status === 'sent' && (
            <>
              <button className="ccrm-button" disabled={busy} onClick={() => void act(() => send('POST', `finance/documents/${id}/accept`), 'Marked accepted.')}>Client accepted</button>
              <button className="ccrm-button" disabled={busy} onClick={() => { if (window.confirm('Mark this quote as declined by the client?')) void act(() => send('POST', `finance/documents/${id}/decline`), 'Marked declined.'); }}>Client declined</button>
            </>
          )}
          {writable && quote && d.status === 'accepted' && !d.invoice_id && (
            <button className="ccrm-button ccrm-button--primary" disabled={busy} onClick={() => void act(() => send<FinanceDoc>('POST', `finance/documents/${id}/invoice`), 'Draft invoice created.', (n) => openDoc(n.id))}>Create invoice</button>
          )}
          {quote && d.invoice_id && <button className="ccrm-button" onClick={() => openDoc(d.invoice_id!)}>Open its invoice</button>}
          {writable && <button className="ccrm-button" disabled={busy} onClick={() => void act(() => send<FinanceDoc>('POST', `finance/documents/${id}/duplicate`), 'Copied to a new draft.', (n) => openDoc(n.id))}>Duplicate</button>}
        </div>
      </header>

      {message && <p className="ccrm-notice">{message}</p>}
      {error && <p className="ccrm-error">{error}</p>}
      {d.status === 'void' && <p className="ccrm-notice ccrm-notice--warn">Void: {d.void_reason}</p>}
      {editable && meta.data && !meta.data.ready && (
        <p className="ccrm-notice ccrm-notice--warn">Add your business details in Settings & security (Quotes and invoices) before sending or issuing.</p>
      )}

      {editable && meta.data ? (
        <DraftEditor doc={d} meta={meta.data} busy={busy} fieldErrors={fieldErrors}
          onSave={(body) => void act(() => send('PATCH', `finance/documents/${id}`, body), 'Saved.')} />
      ) : (
        <Panel title={d.title ?? 'Lines'}>
          <table className="ccrm-table ccrm-table--compact">
            <thead><tr><th>Description</th><th className="ccrm-num">Qty</th><th className="ccrm-num">Unit price</th><th className="ccrm-num">Amount</th></tr></thead>
            <tbody>
              {d.lines.map((l, i) => (
                <tr key={i}>
                  <td className="ccrm-prewrap">{l.description}{!l.taxable && d.taxes.length > 0 && <span className="ccrm-muted ccrm-small"> (not taxable)</span>}</td>
                  <td className="ccrm-num">{l.quantity}</td>
                  <td className="ccrm-num">{money(l.unit_price, d.currency)}</td>
                  <td className="ccrm-num">{money(l.total, d.currency)}</td>
                </tr>
              ))}
            </tbody>
          </table>
          <Totals doc={d} />
          {d.notes && <><h3 className="ccrm-subhead">Notes</h3><p className="ccrm-prewrap">{d.notes}</p></>}
          {d.terms && <><h3 className="ccrm-subhead">Terms</h3><p className="ccrm-prewrap">{d.terms}</p></>}
        </Panel>
      )}

      {d.kind === 'invoice' && (d.status === 'issued' || d.status === 'paid') && (
        <Panel title="Payments">
          {d.payments.length === 0 && <p className="ccrm-muted">No payment recorded yet.</p>}
          {d.payments.length > 0 && (
            <ul className="ccrm-list">
              {d.payments.map((p) => (
                <li key={p.id} className={`ccrm-list__item${p.voided_at ? ' ccrm-struck' : ''}`}>
                  <span>{p.paid_on} · {METHOD_LABEL[p.method] ?? p.method}{p.reference ? ` · ${p.reference}` : ''}{p.note ? ` · ${p.note}` : ''}{p.voided_at ? ' (cancelled)' : ''}</span>
                  <span>
                    <strong>{money(p.amount, p.currency)}</strong>
                    {writable && !p.voided_at && (
                      <button className="ccrm-link ccrm-gap-left" disabled={busy} onClick={() => { if (window.confirm('Cancel this payment? Use this only for a payment recorded by mistake.')) void act(() => send('POST', `finance/payments/${p.id}/void`), 'Payment cancelled.'); }}>Cancel</button>
                    )}
                  </span>
                </li>
              ))}
            </ul>
          )}
          {writable && d.status === 'issued' && meta.data && (
            <PaymentForm doc={d} methods={meta.data.payment_methods} busy={busy} fieldErrors={fieldErrors}
              onSubmit={(body) => void act(() => send('POST', `finance/documents/${id}/payments`, body), 'Payment recorded.')} />
          )}
        </Panel>
      )}

      {writable && (
        <p className="ccrm-form__row">
          {draft && <button className="ccrm-link" disabled={busy} onClick={() => { if (window.confirm('Discard this draft?')) void act(() => send('POST', `finance/documents/${id}/discard`), 'Discarded.', () => navigate(`/clients/${d.client_id}`)); }}>Discard this draft</button>}
          {!draft && d.status !== 'void' && activePayments.length === 0 && <button className="ccrm-link" disabled={busy} onClick={voidDoc}>Void this {quote ? 'quote' : 'invoice'}</button>}
        </p>
      )}
    </section>
  );
}

function Totals({ doc }: { doc: FinanceDoc }) {
  return (
    <table className="ccrm-totals">
      <tbody>
        <tr><th>Subtotal</th><td>{money(doc.subtotal, doc.currency)}</td></tr>
        {doc.taxes.map((t) => <tr key={t.key}><th>{t.name} {t.rate_text}%</th><td>{money(centsToString(t.amount_minor, doc.currency), doc.currency)}</td></tr>)}
        <tr className="is-total"><th>Total</th><td>{money(doc.total, doc.currency)}</td></tr>
        {doc.kind === 'invoice' && doc.balance_minor !== doc.total_minor && doc.status !== 'draft' && (
          <>
            <tr><th>Paid</th><td>{money(doc.paid, doc.currency)}</td></tr>
            <tr className="is-total"><th>Balance due</th><td>{money(doc.balance, doc.currency)}</td></tr>
          </>
        )}
      </tbody>
    </table>
  );
}

function centsToString(minor: number, currency: string): string {
  if (currency === 'XAF') return String(minor);
  const abs = Math.abs(minor);
  return `${minor < 0 ? '-' : ''}${Math.floor(abs / 100)}.${String(abs % 100).padStart(2, '0')}`;
}

function DraftEditor({ doc, meta, busy, fieldErrors, onSave }: {
  doc: FinanceDoc; meta: FinanceMeta; busy: boolean; fieldErrors: Record<string, string>; onSave: (body: Record<string, unknown>) => void;
}) {
  const projects = useLoad(() => get<Project[]>(`projects?client_id=${doc.client_id}`), [doc.client_id]);
  const [form, setForm] = useState({
    currency: doc.currency, tax_code: doc.tax_code, language: doc.language, title: doc.title ?? '', due_date: doc.due_date ?? '',
    notes: doc.notes ?? '', terms: doc.terms ?? '', project_id: doc.project_id ?? '',
  });
  const [lines, setLines] = useState<LineDraft[]>([]);
  useEffect(() => {
    setLines(doc.lines.length > 0 ? doc.lines.map((l) => ({ description: l.description, quantity: l.quantity, unit_price: l.unit_price, taxable: l.taxable })) : [emptyLine()]);
  }, [doc]);
  const set = (k: keyof typeof form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [k]: e.target.value }));
  const setLine = (i: number, patch: Partial<LineDraft>) => setLines((ls) => ls.map((l, j) => (j === i ? { ...l, ...patch } : l)));
  const quote = doc.kind === 'quote';

  function submit(e: FormEvent) {
    e.preventDefault();
    onSave({
      ...form,
      tax_code: form.currency === 'XAF' ? 'none' : form.tax_code,
      due_date: form.due_date || null,
      project_id: form.project_id || null,
      lines: lines.filter((l) => l.description.trim() !== '' || l.unit_price.trim() !== ''),
    });
  }

  const lineError = (i: number) => fieldErrors[`line_${i + 1}`];

  return (
    <form onSubmit={submit}>
      <Panel title="Details">
        <div className="ccrm-form__grid">
          <Field label="Title (what it is for)" error={fieldErrors.title}><input value={form.title} maxLength={200} onChange={set('title')} placeholder="Website redesign" /></Field>
          <Field label="Currency" error={fieldErrors.currency}>
            <select value={form.currency} onChange={set('currency')}>{['CAD', 'USD', 'XAF'].map((c) => <option key={c}>{c}</option>)}</select>
          </Field>
          <Field label="Sales tax" error={fieldErrors.tax_code}>
            <select value={form.currency === 'XAF' ? 'none' : form.tax_code} disabled={form.currency === 'XAF'} onChange={set('tax_code')}>
              {meta.tax_codes.map((t) => <option key={t.code} value={t.code}>{t.label}</option>)}
            </select>
          </Field>
          <Field label="Document language" error={fieldErrors.language}>
            <select value={form.language} onChange={set('language')}><option value="fr">Français</option><option value="en">English</option></select>
          </Field>
          <Field label={quote ? 'Valid until (empty: set when sent)' : 'Due date (empty: set from your payment terms)'} error={fieldErrors.due_date}>
            <input type="date" value={form.due_date} onChange={set('due_date')} />
          </Field>
          {(projects.data?.length ?? 0) > 0 && (
            <Field label="Project" error={fieldErrors.project_id}>
              <select value={form.project_id} onChange={set('project_id')}>
                <option value="">None</option>
                {projects.data?.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
              </select>
            </Field>
          )}
        </div>
      </Panel>

      <Panel title="Lines">
        {fieldErrors.lines && <p className="ccrm-error">{fieldErrors.lines}</p>}
        <table className="ccrm-table ccrm-table--compact ccrm-lines">
          <thead><tr><th>Description</th><th>Qty</th><th>Unit price ({form.currency})</th><th>Taxable</th><th /></tr></thead>
          <tbody>
            {lines.map((l, i) => (
              <tr key={i}>
                <td>
                  <textarea aria-label={`Line ${i + 1} description`} rows={Math.max(1, l.description.split('\n').length)} value={l.description} onChange={(e) => setLine(i, { description: e.target.value })} />
                  {lineError(i) && <small className="ccrm-error">{lineError(i)}</small>}
                </td>
                <td><input aria-label={`Line ${i + 1} quantity`} inputMode="decimal" value={l.quantity} onChange={(e) => setLine(i, { quantity: e.target.value })} /></td>
                <td><input aria-label={`Line ${i + 1} unit price`} inputMode="decimal" value={l.unit_price} onChange={(e) => setLine(i, { unit_price: e.target.value })} placeholder={form.currency === 'XAF' ? '0' : '0.00'} /></td>
                <td><input type="checkbox" aria-label={`Line ${i + 1} taxable`} checked={l.taxable} onChange={(e) => setLine(i, { taxable: e.target.checked })} /></td>
                <td><button type="button" className="ccrm-link" onClick={() => setLines((ls) => ls.filter((_, j) => j !== i))}>Remove</button></td>
              </tr>
            ))}
          </tbody>
        </table>
        <p><button type="button" className="ccrm-button" onClick={() => setLines((ls) => [...ls, emptyLine()])}>Add a line</button></p>
        <Totals doc={doc} />
        <p className="ccrm-muted ccrm-small">Totals and taxes are recalculated when you save.</p>
      </Panel>

      <Panel title="Notes and terms">
        <div className="ccrm-form__grid">
          <Field label="Notes for the client" wide error={fieldErrors.notes}><textarea rows={3} value={form.notes} onChange={set('notes')} /></Field>
          <Field label="Terms" wide error={fieldErrors.terms}><textarea rows={3} value={form.terms} onChange={set('terms')} /></Field>
        </div>
      </Panel>
      <p><button type="submit" className="ccrm-button ccrm-button--primary" disabled={busy}>Save draft</button></p>
    </form>
  );
}

function PaymentForm({ doc, methods, busy, fieldErrors, onSubmit }: {
  doc: FinanceDoc; methods: string[]; busy: boolean; fieldErrors: Record<string, string>; onSubmit: (body: Record<string, unknown>) => void;
}) {
  const now = new Date();
  const today = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
  const [form, setForm] = useState({ amount: doc.balance, paid_on: today, method: 'etransfer', reference: '', note: '' });
  useEffect(() => { setForm((f) => ({ ...f, amount: doc.balance })); }, [doc.balance]);
  const set = (k: keyof typeof form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [k]: e.target.value }));
  return (
    <form className="ccrm-subform" onSubmit={(e) => { e.preventDefault(); onSubmit({ ...form, reference: form.reference || null, note: form.note || null }); }}>
      <h3 className="ccrm-subhead">Record a payment</h3>
      <div className="ccrm-form__grid">
        <Field label={`Amount (${doc.currency})`} error={fieldErrors.amount}><input inputMode="decimal" value={form.amount} onChange={set('amount')} /></Field>
        <Field label="Received on" error={fieldErrors.paid_on}><input type="date" value={form.paid_on} max={today} onChange={set('paid_on')} /></Field>
        <Field label="Method" error={fieldErrors.method}>
          <select value={form.method} onChange={set('method')}>{methods.map((m) => <option key={m} value={m}>{METHOD_LABEL[m] ?? m}</option>)}</select>
        </Field>
        <Field label="Reference (optional)" error={fieldErrors.reference}><input value={form.reference} maxLength={200} onChange={set('reference')} /></Field>
      </div>
      <button type="submit" className="ccrm-button ccrm-button--primary" disabled={busy}>Record payment</button>
    </form>
  );
}

/** Settings: the agency's details printed on documents, numbering and defaults. */
export function FinanceSettingsPanel() {
  const settings = useLoad(() => get<FinanceSettings>('settings/finance'), []);
  const meta = useLoad(() => get<FinanceMeta>('finance/meta'), []);
  const [form, setForm] = useState<FinanceSettings | null>(null);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [saved, setSaved] = useState(false);
  useEffect(() => { if (settings.data) setForm(settings.data); }, [settings.data]);
  if (!form) return null;
  const set = (k: keyof FinanceSettings) => (e: { target: { value: string } }) => setForm((f) => (f ? { ...f, [k]: e.target.value } : f));

  async function save(e: FormEvent) {
    e.preventDefault();
    setErrors({});
    setSaved(false);
    try {
      await send('PATCH', 'settings/finance', form);
      setSaved(true);
      settings.reload();
    } catch (err) {
      setErrors(err instanceof ApiError ? err.fields : { business_name: 'Could not save.' });
    }
  }

  return (
    <Panel title="Quotes and invoices">
      <p className="ccrm-muted ccrm-small">Printed on every quote and invoice. A sent or issued document keeps the details it was issued with.</p>
      <form onSubmit={(e) => void save(e)}>
        <div className="ccrm-form__grid">
          <Field label="Business name" error={errors.business_name}><input value={form.business_name} onChange={set('business_name')} /></Field>
          <Field label="Email" error={errors.email}><input type="email" value={form.email} onChange={set('email')} /></Field>
          <Field label="Phone" error={errors.phone}><input value={form.phone} onChange={set('phone')} /></Field>
          <Field label="Website" error={errors.website}><input value={form.website} onChange={set('website')} /></Field>
          <Field label="Address" wide error={errors.address}><textarea rows={3} value={form.address} onChange={set('address')} /></Field>
          <Field label="GST/HST number (needed to charge GST or HST)" error={errors.gst_number}><input value={form.gst_number} onChange={set('gst_number')} placeholder="123456789RT0001" /></Field>
          <Field label="QST number (needed to charge QST)" error={errors.qst_number}><input value={form.qst_number} onChange={set('qst_number')} placeholder="1234567890TQ0001" /></Field>
          <Field label="Default sales tax" error={errors.default_tax_code}>
            <select value={form.default_tax_code} onChange={set('default_tax_code')}>{meta.data?.tax_codes.map((t) => <option key={t.code} value={t.code}>{t.label}</option>)}</select>
          </Field>
          <Field label="Payment terms (days)" error={errors.payment_terms_days}><input type="number" min={0} max={365} value={form.payment_terms_days} onChange={set('payment_terms_days')} /></Field>
          <Field label="Quotes valid for (days)" error={errors.quote_valid_days}><input type="number" min={1} max={365} value={form.quote_valid_days} onChange={set('quote_valid_days')} /></Field>
          <Field label="Quote number prefix" error={errors.quote_prefix}><input value={form.quote_prefix} onChange={set('quote_prefix')} /></Field>
          <Field label="Invoice number prefix" error={errors.invoice_prefix}><input value={form.invoice_prefix} onChange={set('invoice_prefix')} /></Field>
          <Field label="How to pay (printed on invoices)" wide error={errors.payment_instructions}><textarea rows={3} value={form.payment_instructions} onChange={set('payment_instructions')} placeholder="Interac e-Transfer to …" /></Field>
          <Field label="Default terms" wide error={errors.terms}><textarea rows={3} value={form.terms} onChange={set('terms')} /></Field>
        </div>
        <button type="submit" className="ccrm-button ccrm-button--primary">Save</button>
        {saved && <span className="ccrm-small" role="status"> Saved.</span>}
      </form>
    </Panel>
  );
}
