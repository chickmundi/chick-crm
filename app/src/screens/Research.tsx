import { FormEvent, useState } from 'react';
import { ApiError, get, send } from '../api';
import { Field, Panel, useLoad } from '../components';
import { can } from '../config';
import { navigate } from '../router';
import { Fact, formatDateTime, hostOf, label, ResearchRun } from '../types';

/** All research runs, and the "New website project" starting point. */
export function Research() {
  const runs = useLoad(() => get<ResearchRun[]>('research/runs'), []);
  const [adding, setAdding] = useState(false);
  const canRun = can('ccrm_research_run') && can('ccrm_clients_write');

  return (
    <section className="ccrm-screen ccrm-screen--wide">
      <header className="ccrm-screen__header">
        <div>
          <h1>Research</h1>
          <p className="ccrm-muted">Find out about a business before you build its website. Every fact keeps its source, and nothing is saved to the client until you accept it.</p>
        </div>
        {canRun && !adding && <button className="ccrm-button ccrm-button--primary" onClick={() => setAdding(true)}>New website project</button>}
      </header>
      {adding && <div className="ccrm-card"><NewResearchForm onCancel={() => setAdding(false)} /></div>}
      {runs.error && <p className="ccrm-error">{runs.error}</p>}
      {runs.data?.length === 0 && !adding && (
        <div className="ccrm-empty"><p>No research yet. Start with "New website project" and a business name.</p></div>
      )}
      {runs.data && runs.data.length > 0 && (
        <table className="ccrm-table">
          <thead><tr><th>Business</th><th>Client</th><th>Status</th><th>Facts to review</th><th>Verified</th><th>Started</th></tr></thead>
          <tbody>
            {runs.data.map((r) => (
              <tr key={r.id} className="ccrm-row-link" onClick={() => navigate(`/research/${r.id}`)}>
                <td>
                  <a href={`/app/research/${r.id}`} onClick={(e) => { e.preventDefault(); navigate(`/research/${r.id}`); }}>{r.query_name}</a>
                  {r.query_location && <span className="ccrm-muted"> · {r.query_location}</span>}
                </td>
                <td>{r.client_name ?? '—'}</td>
                <td><span className={`ccrm-badge ccrm-run--${r.status}`}>{RUN_STATUS[r.status] ?? label(r.status)}</span></td>
                <td>{r.facts_to_review ?? 0}</td>
                <td>{r.facts_verified ?? 0}</td>
                <td className="ccrm-muted">{formatDateTime(r.created_at)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </section>
  );
}

export const RUN_STATUS: Record<string, string> = {
  identifying: 'Finding the business',
  needs_pick: 'Pick the right business',
  researching: 'Researching',
  review: 'Facts to review',
  completed: 'Done',
  cancelled: 'Cancelled',
};

export function NewResearchForm({ clientId, clientName, onCancel }: { clientId?: string; clientName?: string; onCancel: () => void }) {
  const [values, setValues] = useState({ business_name: clientName ?? '', location: '', website_url: '' });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [message, setMessage] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const set = (k: keyof typeof values) => (e: { target: { value: string } }) => setValues((v) => ({ ...v, [k]: e.target.value }));

  async function submit(e: FormEvent) {
    e.preventDefault();
    setErrors({});
    setMessage(null);
    setBusy(true);
    try {
      const run = await send<ResearchRun>('POST', 'research/runs', { ...values, ...(clientId ? { client_id: clientId } : {}) });
      navigate(`/research/${run.id}`);
    } catch (err) {
      if (err instanceof ApiError) {
        setErrors(err.fields);
        setMessage(err.message);
      }
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="ccrm-form ccrm-subform" onSubmit={submit}>
      {message && <p className="ccrm-error" role="alert">{message}</p>}
      <div className="ccrm-form__grid">
        <Field label="Business name" error={errors.business_name} wide>
          <input value={values.business_name} onChange={set('business_name')} placeholder="ABC Construction" autoFocus />
        </Field>
        <Field label="City, province or country (optional)" error={errors.location}>
          <input value={values.location} onChange={set('location')} placeholder="Montreal, QC" />
        </Field>
        <Field label="Website, if you know it (optional)" error={errors.website_url}>
          <input value={values.website_url} onChange={set('website_url')} placeholder="abcconstruction.ca" />
        </Field>
      </div>
      <p className="ccrm-muted ccrm-small">{clientId ? 'The research will be added to this client.' : 'This creates the client at the "Researching" stage.'}
        {' '}When a Google Places key is set in Settings, the CRM finds the business on Google Maps and fills in the client for you; you can edit everything afterwards.</p>
      <div className="ccrm-form__actions">
        <button type="button" className="ccrm-button" onClick={onCancel}>Cancel</button>
        <button type="submit" className="ccrm-button ccrm-button--primary" disabled={busy}>{busy ? 'Looking it up…' : 'Start research'}</button>
      </div>
    </form>
  );
}

/** On the client page: research runs, what is verified so far, and a way to start research. */
export function ClientResearchPanel({ clientId, clientName }: { clientId: string; clientName: string }) {
  const runs = useLoad(() => get<ResearchRun[]>(`research/runs?client_id=${clientId}`), [clientId]);
  const facts = useLoad(() => get<Fact[]>(`clients/${clientId}/facts?status=verified`), [clientId]);
  const [adding, setAdding] = useState(false);
  const canRun = can('ccrm_research_run') && can('ccrm_clients_write');

  return (
    <Panel title="Research" actions={canRun && !adding ? <button className="ccrm-button" onClick={() => setAdding(true)}>Research this business</button> : undefined}>
      {adding && <NewResearchForm clientId={clientId} clientName={clientName} onCancel={() => setAdding(false)} />}
      {runs.data && runs.data.length > 0 && (
        <ul className="ccrm-list">
          {runs.data.map((r) => (
            <li key={r.id} className="ccrm-list__item">
              <a href={`/app/research/${r.id}`} onClick={(e) => { e.preventDefault(); navigate(`/research/${r.id}`); }}>{r.query_name}</a>
              <span className="ccrm-muted ccrm-small">{RUN_STATUS[r.status]}{r.facts_to_review ? ` · ${r.facts_to_review} to review` : ''}</span>
            </li>
          ))}
        </ul>
      )}
      {facts.data && facts.data.length > 0 && (
        <dl className="ccrm-facts">
          {facts.data.map((f) => (
            <div key={f.id}>
              <dt>{f.label}</dt>
              <dd title={f.evidence_quote ?? undefined}>
                {f.value}{' '}
                <span className="ccrm-muted ccrm-small">({f.source_type === 'user' ? 'you' : hostOf(f.source_url) || 'research'})</span>
              </dd>
            </div>
          ))}
        </dl>
      )}
      {runs.data?.length === 0 && !adding && <p className="ccrm-muted">No research yet.</p>}
    </Panel>
  );
}
