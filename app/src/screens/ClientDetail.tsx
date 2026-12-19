import { FormEvent, useState } from 'react';
import { ApiError, get, send } from '../api';
import { compact, Field, Panel, useLoad } from '../components';
import { can } from '../config';
import { navigate } from '../router';
import { ProjectsPanel } from './Projects';
import { ClientResearchPanel } from './Research';
import { ReportsPanel } from './Report';
import { DiscoveryPanel } from './Discovery';
import { PromptsPanel } from './Prompts';
import { FinancePanel } from './Finance';
import {
  Activity,
  Client,
  Contact,
  contactName,
  CURRENCIES,
  Deal,
  formatDateTime,
  formatMoney,
  LIFECYCLE_STAGES,
  Pipeline,
  stageLabel,
} from '../types';

export function ClientDetail({ id }: { id: string }) {
  const client = useLoad(() => get<Client>(`clients/${id}`), [id]);
  const [timelineTick, setTimelineTick] = useState(0);
  const refreshTimeline = () => setTimelineTick((t) => t + 1);

  if (client.error) {
    return (
      <section className="ccrm-screen">
        <BackLink />
        <p className="ccrm-error" role="alert">{client.error}</p>
      </section>
    );
  }
  if (!client.data) return <p className="ccrm-muted">Loading…</p>;
  const c = client.data;
  const writable = can('ccrm_clients_write') && !c.archived_at;

  async function setStage(stage: string) {
    await send('PATCH', `clients/${id}`, { lifecycle_stage: stage });
    client.reload();
    refreshTimeline();
  }

  return (
    <section className="ccrm-screen">
      <BackLink />
      <header className="ccrm-screen__header">
        <div>
          <h1>{c.display_name}</h1>
          <p className="ccrm-muted">
            {[c.industry, [c.city, c.region, c.country].filter(Boolean).join(', ')].filter(Boolean).join(' · ') || 'No details yet'}
            {c.website_url && (
              <> · <a href={c.website_url} target="_blank" rel="noopener noreferrer">{c.website_url.replace(/^https?:\/\//, '')}</a></>
            )}
          </p>
        </div>
        <label className="ccrm-stage-picker">
          <span className="ccrm-muted">Stage{c.lifecycle_override ? ' (set by hand)' : ''}</span>
          <select value={c.lifecycle_stage} disabled={!writable} onChange={(e) => void setStage(e.target.value)}>
            {LIFECYCLE_STAGES.map((s) => <option key={s} value={s}>{stageLabel(s)}</option>)}
          </select>
        </label>
      </header>
      {c.archived_at && <p className="ccrm-error">This client is archived.</p>}

      <div className="ccrm-columns">
        <div className="ccrm-columns__main">
          <DealsPanel client={c} writable={writable} onChange={() => { client.reload(); refreshTimeline(); }} />
          <ContactsPanel clientId={id} writable={writable} onChange={refreshTimeline} />
          <ProjectsPanel client={c} onChange={() => { client.reload(); refreshTimeline(); }} />
          <DiscoveryPanel clientId={id} />
          <TimelinePanel subjectPath={`clients/${id}`} writable={writable} tick={timelineTick} />
        </div>
        <div className="ccrm-columns__side">
          <ClientResearchPanel clientId={id} clientName={c.display_name} />
          {can('ccrm_finance_read') && <FinancePanel clientId={id} />}
          <ReportsPanel clientId={id} />
          {can('ccrm_projects_read') && <PromptsPanel clientId={id} />}
          <DetailsPanel client={c as unknown as Record<string, unknown>} writable={writable} onSaved={() => { client.reload(); refreshTimeline(); }} />
        </div>
      </div>
    </section>
  );
}

function BackLink() {
  return (
    <a href="/app/clients" className="ccrm-back" onClick={(e) => { e.preventDefault(); navigate('/clients'); }}>
      ← Clients
    </a>
  );
}

const DETAIL_FIELDS: [string, string][] = [
  ['display_name', 'Business name'],
  ['legal_name', 'Legal name'],
  ['industry', 'Industry'],
  ['website_url', 'Website'],
  ['email', 'Email'],
  ['phone', 'Phone'],
  ['address_line', 'Address'],
  ['city', 'City'],
  ['region', 'Province / region'],
  ['country', 'Country (2 letters)'],
  ['lead_source', 'Lead source'],
];

function DetailsPanel({ client, writable, onSaved }: { client: Record<string, unknown>; writable: boolean; onSaved: () => void }) {
  const initial = () =>
    Object.fromEntries(
      [...DETAIL_FIELDS.map(([k]) => k), 'preferred_language', 'default_currency', 'description'].map((k) => [k, (client[k] as string | null) ?? ''])
    );
  const [values, setValues] = useState<Record<string, string>>(initial);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [status, setStatus] = useState<string | null>(null);

  const set = (k: string) => (e: { target: { value: string } }) => setValues((v) => ({ ...v, [k]: e.target.value }));

  async function save(e: FormEvent) {
    e.preventDefault();
    setErrors({});
    setStatus(null);
    try {
      // Send every field so clearing one actually clears it.
      await send('PATCH', `clients/${client.id as string}`, values);
      setStatus('Saved.');
      onSaved();
    } catch (err) {
      if (err instanceof ApiError) {
        setErrors(err.fields);
        setStatus(err.message);
      }
    }
  }

  return (
    <Panel title="Details">
      <form className="ccrm-form ccrm-form--stacked" onSubmit={save}>
        {DETAIL_FIELDS.map(([k, label]) => (
          <Field key={k} label={label} error={errors[k]}>
            <input value={values[k]} onChange={set(k)} disabled={!writable} />
          </Field>
        ))}
        <Field label="Language" error={errors.preferred_language}>
          <select value={values.preferred_language} onChange={set('preferred_language')} disabled={!writable}>
            <option value="en">English</option>
            <option value="fr">Français</option>
          </select>
        </Field>
        <Field label="Currency" error={errors.default_currency}>
          <select value={values.default_currency} onChange={set('default_currency')} disabled={!writable}>
            {CURRENCIES.map((cur) => <option key={cur}>{cur}</option>)}
          </select>
        </Field>
        <Field label="Notes" error={errors.description}>
          <textarea rows={4} value={values.description} onChange={set('description')} disabled={!writable} />
        </Field>
        {writable && (
          <div className="ccrm-form__actions">
            {status && <span className="ccrm-muted">{status}</span>}
            <button className="ccrm-button ccrm-button--primary" type="submit">Save details</button>
          </div>
        )}
      </form>
    </Panel>
  );
}

function DealsPanel({ client, writable, onChange }: { client: Client; writable: boolean; onChange: () => void }) {
  const deals = useLoad(() => get<Deal[]>(`deals?client_id=${client.id}`), [client.id]);
  const pipelines = useLoad(() => get<Pipeline[]>('pipelines'), []);
  const [adding, setAdding] = useState(false);
  const stages = pipelines.data?.flatMap((p) => p.stages) ?? [];
  const stageName = (id: string) => stages.find((s) => s.id === id)?.name ?? '';

  return (
    <Panel
      title="Deals"
      actions={writable && !adding ? <button className="ccrm-button" onClick={() => setAdding(true)}>New deal</button> : undefined}
    >
      {adding && (
        <NewDealForm
          client={client}
          pipelines={pipelines.data ?? []}
          onCancel={() => setAdding(false)}
          onCreated={() => { setAdding(false); deals.reload(); onChange(); }}
        />
      )}
      {deals.error && <p className="ccrm-error">{deals.error}</p>}
      {deals.data?.length === 0 && !adding && <p className="ccrm-muted">No deals yet.</p>}
      {deals.data && deals.data.length > 0 && (
        <table className="ccrm-table ccrm-table--compact">
          <thead><tr><th>Deal</th><th>Stage</th><th>Value</th><th>Expected close</th></tr></thead>
          <tbody>
            {deals.data.map((d) => (
              <tr key={d.id}>
                <td>{d.title}</td>
                <td>{stageName(d.stage_id)}{d.lost_reason ? ` (${d.lost_reason})` : ''}</td>
                <td>{formatMoney(d.value)}</td>
                <td>{d.expected_close ?? '—'}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </Panel>
  );
}

export function NewDealForm({
  client,
  pipelines,
  onCancel,
  onCreated,
  clients,
}: {
  client?: Client;
  clients?: Client[];
  pipelines: Pipeline[];
  onCancel: () => void;
  onCreated: () => void;
}) {
  const stages = pipelines[0]?.stages ?? [];
  const [values, setValues] = useState({
    client_id: client?.id ?? '',
    title: client ? `Website for ${client.display_name}` : '',
    value: '',
    currency: client?.default_currency ?? 'CAD',
    stage_id: stages[0]?.id ?? '',
    expected_close: '',
  });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [message, setMessage] = useState<string | null>(null);
  const set = (k: keyof typeof values) => (e: { target: { value: string } }) => setValues((v) => ({ ...v, [k]: e.target.value }));

  async function submit(e: FormEvent) {
    e.preventDefault();
    setErrors({});
    setMessage(null);
    try {
      await send('POST', 'deals', compact(values));
      onCreated();
    } catch (err) {
      if (err instanceof ApiError) {
        setErrors(err.fields);
        setMessage(err.message);
      }
    }
  }

  return (
    <form className="ccrm-form ccrm-subform" onSubmit={submit}>
      {message && <p className="ccrm-error" role="alert">{message}</p>}
      <div className="ccrm-form__grid">
        {clients && (
          <Field label="Client" error={errors.client_id}>
            <select
              value={values.client_id}
              onChange={(e) => {
                const picked = clients.find((c) => c.id === e.target.value);
                setValues((v) => ({ ...v, client_id: e.target.value, currency: picked?.default_currency ?? v.currency }));
              }}
            >
              <option value="">Choose a client</option>
              {clients.map((c) => <option key={c.id} value={c.id}>{c.display_name}</option>)}
            </select>
          </Field>
        )}
        <Field label="Title" error={errors.title} wide><input value={values.title} onChange={set('title')} /></Field>
        <Field label="Value" error={errors.value}><input inputMode="decimal" placeholder="4500.00" value={values.value} onChange={set('value')} /></Field>
        <Field label="Currency" error={errors.currency}>
          <select value={values.currency} onChange={set('currency')}>{CURRENCIES.map((c) => <option key={c}>{c}</option>)}</select>
        </Field>
        <Field label="Stage" error={errors.stage_id}>
          <select value={values.stage_id} onChange={set('stage_id')}>{stages.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>
        </Field>
        <Field label="Expected close" error={errors.expected_close}><input type="date" value={values.expected_close} onChange={set('expected_close')} /></Field>
      </div>
      <div className="ccrm-form__actions">
        <button type="button" className="ccrm-button" onClick={onCancel}>Cancel</button>
        <button type="submit" className="ccrm-button ccrm-button--primary">Create deal</button>
      </div>
    </form>
  );
}

function ContactsPanel({ clientId, writable, onChange }: { clientId: string; writable: boolean; onChange: () => void }) {
  const contacts = useLoad(() => get<Contact[]>(`clients/${clientId}/contacts`), [clientId]);
  const [adding, setAdding] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function act(run: () => Promise<unknown>) {
    setError(null);
    try {
      await run();
      contacts.reload();
      onChange();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Something went wrong.');
    }
  }

  return (
    <Panel
      title="Contacts"
      actions={writable && !adding ? <button className="ccrm-button" onClick={() => setAdding(true)}>Add contact</button> : undefined}
    >
      {adding && (
        <NewContactForm
          clientId={clientId}
          onCancel={() => setAdding(false)}
          onCreated={() => { setAdding(false); contacts.reload(); onChange(); }}
        />
      )}
      {(error ?? contacts.error) && <p className="ccrm-error">{error ?? contacts.error}</p>}
      {contacts.data?.length === 0 && !adding && <p className="ccrm-muted">No contacts yet.</p>}
      <ul className="ccrm-list">
        {contacts.data?.map((ct) => (
          <li key={ct.id} className="ccrm-list__item">
            <div>
              <strong>{contactName(ct)}</strong>
              {ct.link?.is_primary && <span className="ccrm-badge">Primary</span>}
              <div className="ccrm-muted">
                {[ct.link?.role ?? ct.job_title, ct.email, ct.phone].filter(Boolean).join(' · ')}
              </div>
              <div className="ccrm-muted ccrm-small">
                {ct.consent_email ? `Email consent: ${ct.consent_source ?? 'yes'}` : 'No email consent recorded'}
              </div>
            </div>
            {writable && (
              <div className="ccrm-list__actions">
                {!ct.link?.is_primary && (
                  <button className="ccrm-link" onClick={() => void act(() => send('PATCH', `clients/${clientId}/contacts/${ct.id}`, { is_primary: true }))}>
                    Make primary
                  </button>
                )}
                <button className="ccrm-link" onClick={() => void act(() => send('DELETE', `clients/${clientId}/contacts/${ct.id}`))}>
                  Remove
                </button>
              </div>
            )}
          </li>
        ))}
      </ul>
    </Panel>
  );
}

function NewContactForm({ clientId, onCancel, onCreated }: { clientId: string; onCancel: () => void; onCreated: () => void }) {
  const [values, setValues] = useState({ first_name: '', last_name: '', email: '', phone: '', job_title: '', role: '', consent_source: '' });
  const [primary, setPrimary] = useState(false);
  const [consent, setConsent] = useState(false);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [message, setMessage] = useState<string | null>(null);
  const set = (k: keyof typeof values) => (e: { target: { value: string } }) => setValues((v) => ({ ...v, [k]: e.target.value }));

  async function submit(e: FormEvent) {
    e.preventDefault();
    setErrors({});
    setMessage(null);
    const { consent_source, ...rest } = values;
    try {
      await send('POST', 'contacts', {
        ...compact(rest),
        client_id: clientId,
        is_primary: primary,
        consent_email: consent,
        ...(consent ? { consent_source } : {}),
      });
      onCreated();
    } catch (err) {
      if (err instanceof ApiError) {
        setErrors(err.fields);
        setMessage(err.message);
      }
    }
  }

  return (
    <form className="ccrm-form ccrm-subform" onSubmit={submit}>
      {message && <p className="ccrm-error" role="alert">{message}</p>}
      <div className="ccrm-form__grid">
        <Field label="First name" error={errors.first_name}><input value={values.first_name} onChange={set('first_name')} /></Field>
        <Field label="Last name" error={errors.last_name}><input value={values.last_name} onChange={set('last_name')} /></Field>
        <Field label="Email" error={errors.email}><input type="email" value={values.email} onChange={set('email')} /></Field>
        <Field label="Phone" error={errors.phone}><input type="tel" value={values.phone} onChange={set('phone')} /></Field>
        <Field label="Job title" error={errors.job_title}><input value={values.job_title} onChange={set('job_title')} /></Field>
        <Field label="Role for this client" error={errors.role}><input placeholder="Decision maker" value={values.role} onChange={set('role')} /></Field>
      </div>
      <label className="ccrm-check"><input type="checkbox" checked={primary} onChange={(e) => setPrimary(e.target.checked)} /> Primary contact</label>
      <label className="ccrm-check"><input type="checkbox" checked={consent} onChange={(e) => setConsent(e.target.checked)} /> Agreed to receive email</label>
      {consent && (
        <Field label="How and when they agreed" error={errors.consent_source} wide>
          <input placeholder="Asked by phone on Dec 18, 2026" value={values.consent_source} onChange={set('consent_source')} />
        </Field>
      )}
      <div className="ccrm-form__actions">
        <button type="button" className="ccrm-button" onClick={onCancel}>Cancel</button>
        <button type="submit" className="ccrm-button ccrm-button--primary">Add contact</button>
      </div>
    </form>
  );
}

const KIND_LABELS: Record<string, string> = { note: 'Note', call: 'Call', meeting: 'Meeting' };

export function TimelinePanel({ subjectPath, writable, tick }: { subjectPath: string; writable: boolean; tick: number }) {
  const [older, setOlder] = useState<Activity[]>([]);
  const [hasMore, setHasMore] = useState(true);
  const timeline = useLoad(async () => {
    const items = await get<Activity[]>(`${subjectPath}/timeline?limit=30`);
    setOlder([]);
    setHasMore(items.length === 30);
    return items;
  }, [subjectPath, tick]);
  const items = [...(timeline.data ?? []), ...older];

  async function loadOlder() {
    const last = items[items.length - 1];
    if (!last) return;
    const more = await get<Activity[]>(`${subjectPath}/timeline?limit=30&before=${encodeURIComponent(last.occurred_at)}`);
    setOlder((o) => [...o, ...more]);
    setHasMore(more.length === 30);
  }

  return (
    <Panel title="Timeline">
      {writable && <LogActivityForm subjectPath={subjectPath} onLogged={timeline.reload} />}
      {timeline.error && <p className="ccrm-error">{timeline.error}</p>}
      {items.length === 0 && timeline.data && <p className="ccrm-muted">Nothing here yet.</p>}
      <ol className="ccrm-timeline">
        {items.map((a) => (
          <li key={a.id} className={`ccrm-timeline__item ccrm-timeline__item--${a.source === 'system' ? 'system' : 'manual'}`}>
            <div className="ccrm-timeline__meta">
              <span className="ccrm-badge">{KIND_LABELS[a.kind] ?? (a.source === 'system' ? 'Update' : a.kind)}</span>
              <time className="ccrm-muted">{formatDateTime(a.occurred_at)}</time>
              {a.subject_type !== 'client' && !subjectPath.startsWith(a.subject_type) && <span className="ccrm-muted">· {a.subject_type}</span>}
            </div>
            <div>{a.summary}</div>
            {a.body && <p className="ccrm-timeline__body">{a.body}</p>}
          </li>
        ))}
      </ol>
      {hasMore && items.length > 0 && <button className="ccrm-link" onClick={() => void loadOlder()}>Show older</button>}
    </Panel>
  );
}

function nowLocal(): string {
  const d = new Date();
  d.setMinutes(d.getMinutes() - d.getTimezoneOffset());
  return d.toISOString().slice(0, 16);
}

function LogActivityForm({ subjectPath, onLogged }: { subjectPath: string; onLogged: () => void }) {
  const [kind, setKind] = useState('note');
  const [summary, setSummary] = useState('');
  const [body, setBody] = useState('');
  const [when, setWhen] = useState(nowLocal);
  const [errors, setErrors] = useState<Record<string, string>>({});

  async function submit(e: FormEvent) {
    e.preventDefault();
    setErrors({});
    try {
      await send('POST', `${subjectPath}/timeline`, {
        kind,
        summary,
        body,
        occurred_at: new Date(when).toISOString(),
      });
      setSummary('');
      setBody('');
      setWhen(nowLocal());
      onLogged();
    } catch (err) {
      if (err instanceof ApiError) setErrors({ ...err.fields, _: err.message });
    }
  }

  return (
    <form className="ccrm-form ccrm-subform" onSubmit={submit}>
      <div className="ccrm-form__row">
        <select value={kind} onChange={(e) => setKind(e.target.value)} aria-label="Type">
          <option value="note">Note</option>
          <option value="call">Call</option>
          <option value="meeting">Meeting</option>
        </select>
        <input className="ccrm-grow" placeholder="What happened?" value={summary} onChange={(e) => setSummary(e.target.value)} aria-label="Summary" />
        <input type="datetime-local" value={when} onChange={(e) => setWhen(e.target.value)} aria-label="When" />
      </div>
      {summary && <textarea rows={3} placeholder="Details (optional)" value={body} onChange={(e) => setBody(e.target.value)} />}
      {Object.keys(errors).length > 0 && <p className="ccrm-error">{errors.summary ?? errors.occurred_at ?? errors._}</p>}
      <div className="ccrm-form__actions">
        <button className="ccrm-button ccrm-button--primary" type="submit" disabled={!summary.trim()}>Add to timeline</button>
      </div>
    </form>
  );
}
