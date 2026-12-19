import { FormEvent, useState } from 'react';
import { ApiError, get, send } from '../api';
import { Field, Panel, useLoad } from '../components';
import { can } from '../config';
import { navigate } from '../router';
import {
  BusinessCandidate,
  Competitor,
  Fact,
  FACT_STATUS_LABELS,
  FactField,
  hostOf,
  ImportSummary,
  label,
  ResearchRun as Run,
  safeHref,
} from '../types';
import { RUN_STATUS } from './Research';
import { WebsitePanel } from './WebsiteCheck';
import { ReportsPanel } from './Report';

const STEP_LABELS: Record<string, string> = {
  identify: 'Find the business',
  website: 'Official website',
  crawl: 'Read the website',
  extract: 'Business facts',
  social: 'Social profiles',
  audit: 'Website check',
  competitors: 'Competitors',
  report: 'Report',
  review: 'Your review',
};

export function ResearchRunPage({ id }: { id: string }) {
  const run = useLoad(() => get<Run>(`research/runs/${id}`), [id]);
  const [tick, setTick] = useState(0);
  const refresh = () => { run.reload(); setTick((t) => t + 1); };
  const canRun = can('ccrm_research_run') && can('ccrm_clients_write');
  const [lookupError, setLookupError] = useState<string | null>(null);

  if (run.error) return <section className="ccrm-screen"><BackLink /><p className="ccrm-error">{run.error}</p></section>;
  if (!run.data) return <p className="ccrm-muted">Loading…</p>;
  const r = run.data;
  const closed = r.status === 'completed' || r.status === 'cancelled';

  async function lookUp() {
    setLookupError(null);
    try {
      await send('POST', `research/runs/${id}/google`);
      refresh();
    } catch (e) {
      setLookupError(e instanceof ApiError ? (Object.values(e.fields)[0] ?? e.message) : 'Could not look it up.');
    }
  }

  async function setStatus(status: string) {
    await send('PATCH', `research/runs/${id}`, { status });
    refresh();
  }

  return (
    <section className="ccrm-screen ccrm-screen--wide">
      <BackLink />
      <header className="ccrm-screen__header">
        <div>
          <h1>{r.query_name}</h1>
          <p className="ccrm-muted">
            {r.query_location && <>{r.query_location} · </>}
            Client: <a href={`/app/clients/${r.client_id}`} onClick={(e) => { e.preventDefault(); navigate(`/clients/${r.client_id}`); }}>{r.client_name ?? 'open'}</a>
            {r.website_url && <> · <ExternalLink url={r.website_url} /></>}
          </p>
        </div>
        <div className="ccrm-form__row">
          <span className={`ccrm-badge ccrm-run--${r.status}`}>{RUN_STATUS[r.status] ?? label(r.status)}</span>
          {canRun && !closed && r.google_available && r.status !== 'needs_pick' && <button className="ccrm-button" onClick={() => void lookUp()}>Look up on Google</button>}
          {canRun && !closed && r.status === 'review' && <button className="ccrm-button" onClick={() => void setStatus('completed')}>Mark research done</button>}
          {canRun && closed && <button className="ccrm-button" onClick={() => void setStatus('researching')}>Reopen</button>}
        </div>
      </header>

      <ol className="ccrm-stages" aria-label="Research steps">
        {r.steps?.map((s) => (
          <li key={s.step_key} className={s.status === 'done' ? 'is-done' : s.status === 'waiting' || s.status === 'running' ? 'is-current' : ''} title={s.message ?? undefined}>
            {STEP_LABELS[s.step_key] ?? s.step_key}
          </li>
        ))}
      </ol>

      {lookupError && <p className="ccrm-error">{lookupError}</p>}
      {identifyNote(r) && <p className="ccrm-muted ccrm-small">{identifyNote(r)}</p>}
      {r.status === 'needs_pick' && canRun && <CandidatePicker run={r} onPicked={refresh} />}
      {!closed && canRun && r.status !== 'needs_pick' && <ManualMode run={r} onImported={refresh} />}
      <WebsitePanel runId={r.id} canRun={canRun} closed={closed} onFinished={refresh} />
      <FactReview clientId={r.client_id} runId={r.id} tick={tick} />
      <CompetitorsPanel clientId={r.client_id} tick={tick} />
      <ReportsPanel clientId={r.client_id} runId={r.id} tick={tick} />
    </section>
  );
}

function identifyNote(r: Run): string | null {
  const step = r.steps?.find((s) => s.step_key === 'identify');
  return step?.message ?? null;
}

function BackLink() {
  return <a href="/app/research" className="ccrm-back" onClick={(e) => { e.preventDefault(); navigate('/research'); }}>← Research</a>;
}

export function ExternalLink({ url, text }: { url: string | null; text?: string }) {
  const href = safeHref(url);
  if (!href) return <>{text ?? url}</>;
  return <a href={href} target="_blank" rel="noopener noreferrer nofollow">{text ?? hostOf(url)}</a>;
}

function CandidatePicker({ run, onPicked }: { run: Run; onPicked: () => void }) {
  const [website, setWebsite] = useState('');
  const [error, setError] = useState<string | null>(null);

  async function pick(body: Record<string, string>) {
    setError(null);
    try {
      await send('POST', `research/runs/${run.id}/pick`, body);
      onPicked();
    } catch (e) {
      setError(e instanceof ApiError ? (Object.values(e.fields)[0] ?? e.message) : 'Could not save.');
    }
  }

  return (
    <Panel title="Which business is it?">
      <p className="ccrm-muted">Several businesses match "{run.query_name}". Pick the right one. Research continues only for the business you choose.</p>
      <div className="ccrm-candidates">
        {run.candidates?.map((c: BusinessCandidate) => (
          <article key={c.id} className="ccrm-candidate">
            <strong>{c.name}</strong>
            {c.address && <div>{c.address}</div>}
            {c.phone && <div>{c.phone}</div>}
            <div className="ccrm-small">
              {c.website_url && <ExternalLink url={c.website_url} />}
              {c.maps_url && <> · <ExternalLink url={c.maps_url} text="Map" /></>}
              {c.source_url && <> · <ExternalLink url={c.source_url} text="Source" /></>}
            </div>
            {c.note && <p className="ccrm-muted ccrm-small">{c.note}</p>}
            <button className="ccrm-button ccrm-button--primary" onClick={() => void pick({ candidate_id: c.id })}>This one</button>
          </article>
        ))}
      </div>
      <form className="ccrm-form__row" onSubmit={(e) => { e.preventDefault(); void pick({ website_url: website }); }}>
        <span className="ccrm-muted">None of these? Type its website:</span>
        <input className="ccrm-grow" value={website} onChange={(e) => setWebsite(e.target.value)} placeholder="https://…" aria-label="Website" />
        <button className="ccrm-button" type="submit" disabled={!website.trim()}>Use this website</button>
      </form>
      {error && <p className="ccrm-error">{error}</p>}
    </Panel>
  );
}

function ManualMode({ run, onImported }: { run: Run; onImported: () => void }) {
  const [answer, setAnswer] = useState('');
  const [copied, setCopied] = useState(false);
  const [summary, setSummary] = useState<ImportSummary | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    setSummary(null);
    setBusy(true);
    try {
      const result = await send<ImportSummary>('POST', `research/runs/${run.id}/import`, { answer });
      setSummary(result);
      setAnswer('');
      onImported();
    } catch (err) {
      setError(err instanceof ApiError ? (err.fields.answer ?? Object.values(err.fields)[0] ?? err.message) : 'Could not import.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <Panel title="Run the research">
      <ol className="ccrm-steps">
        <li>
          Copy this prompt and paste it into an AI chat that can search the web, such as Claude with web search turned on.
          <div className="ccrm-form__row">
            <button className="ccrm-button" type="button" onClick={() => { void navigator.clipboard?.writeText(run.prompt ?? '').then(() => setCopied(true)); }}>
              {copied ? 'Copied' : 'Copy prompt'}
            </button>
            <details className="ccrm-grow"><summary className="ccrm-muted">Show prompt</summary><pre className="ccrm-prompt">{run.prompt}</pre></details>
          </div>
        </li>
        <li>
          Paste the AI's whole answer here. The CRM checks it first: unknown fields, missing sources and guessed social profiles are left out.
          <form onSubmit={submit}>
            <textarea className="ccrm-answer" rows={6} value={answer} onChange={(e) => setAnswer(e.target.value)} placeholder='{"official_website": …, "facts": […]}' aria-label="AI answer" />
            {error && <p className="ccrm-error" role="alert">{error}</p>}
            <div className="ccrm-form__actions">
              <button className="ccrm-button ccrm-button--primary" type="submit" disabled={busy || !answer.trim()}>Import answer</button>
            </div>
          </form>
        </li>
      </ol>
      {summary && (
        <div className="ccrm-subform" role="status">
          {summary.candidates > 0 ? (
            <p><strong>{summary.candidates} possible businesses found.</strong> Pick the right one above, then copy the new prompt.</p>
          ) : (
            <p>
              <strong>{summary.facts_added} facts</strong> added for review
              {summary.duplicates > 0 && <>, {summary.duplicates} already known</>}
              {summary.competitors_added > 0 && <>, {summary.competitors_added} competitors suggested</>}.
            </p>
          )}
          {summary.skipped.length > 0 && (
            <details>
              <summary className="ccrm-muted">{summary.skipped.length} item{summary.skipped.length === 1 ? '' : 's'} left out</summary>
              <ul className="ccrm-small">{summary.skipped.map((s, i) => <li key={i}>{s}</li>)}</ul>
            </details>
          )}
        </div>
      )}
    </Panel>
  );
}

export function FactReview({ clientId, runId, tick }: { clientId: string; runId?: string; tick: number }) {
  const [show, setShow] = useState<'review' | 'all'>('review');
  const query = new URLSearchParams({ ...(show === 'review' ? { status: 'review' } : {}), ...(runId ? { run_id: runId } : {}) }).toString();
  const facts = useLoad(() => get<Fact[]>(`clients/${clientId}/facts?${query}`), [clientId, query, tick]);
  const meta = useLoad(() => get<{ fields: FactField[]; groups: Record<string, string> }>('fact-fields'), []);
  const [editing, setEditing] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const writable = can('ccrm_clients_write');

  async function act(run: () => Promise<unknown>) {
    setError(null);
    try {
      await run();
    } catch (e) {
      setError(e instanceof ApiError ? `${e.message} ${Object.values(e.fields).join(' ')}` : 'Something went wrong.');
    }
    facts.reload();
  }

  const list = facts.data ?? [];
  const high = list.filter((f) => f.confidence === 'high' && f.status === 'unverified');
  const groups = meta.data?.groups ?? {};
  const grouped = Object.keys(groups).map((g) => [g, list.filter((f) => f.group === g)] as const).filter(([, l]) => l.length > 0);

  return (
    <Panel
      title={show === 'review' ? `Facts to review (${list.length})` : `All facts (${list.length})`}
      actions={
        <div className="ccrm-tabs">
          <button className={`ccrm-tab${show === 'review' ? ' is-active' : ''}`} onClick={() => setShow('review')}>To review</button>
          <button className={`ccrm-tab${show === 'all' ? ' is-active' : ''}`} onClick={() => setShow('all')}>All</button>
          {writable && high.length > 0 && (
            <button className="ccrm-button" onClick={() => void act(async () => {
              const r = await send<{ accepted: number; failed: Record<string, string> }>('POST', 'facts/accept', { ids: high.map((f) => f.id) });
              const failed = Object.values(r.failed);
              if (failed.length) throw new Error(`${failed.length} could not be accepted: ${failed.join(' ')}`);
            })}>
              Accept {high.length} high-confidence
            </button>
          )}
        </div>
      }
    >
      {(error ?? facts.error) && <p className="ccrm-error" role="alert">{error ?? facts.error}</p>}
      {list.length === 0 && facts.data && <p className="ccrm-muted">{show === 'review' ? 'Nothing waiting for review.' : 'No facts yet.'}</p>}
      {grouped.map(([group, items]) => (
        <div key={group} className="ccrm-task-group">
          <h3>{groups[group]}</h3>
          <ul className="ccrm-list">
            {items.map((f) => (
              <li key={f.id} className="ccrm-list__item ccrm-fact">
                <div className="ccrm-grow">
                  <div className="ccrm-fact__head">
                    <span className="ccrm-muted ccrm-small">{f.label}</span>
                    <span className={`ccrm-badge ccrm-conf--${f.confidence}`}>{label(f.confidence)}</span>
                    <span className={`ccrm-badge ccrm-fact--${f.status}`}>{FACT_STATUS_LABELS[f.status]}</span>
                  </div>
                  {editing === f.id ? (
                    <CorrectForm fact={f} onCancel={() => setEditing(null)} onSaved={() => { setEditing(null); facts.reload(); }} />
                  ) : (
                    <div className="ccrm-fact__value">{/^https?:\/\//.test(f.value) ? <ExternalLink url={f.value} text={f.value} /> : f.value}</div>
                  )}
                  {f.evidence_quote && <blockquote className="ccrm-evidence">{f.evidence_quote}</blockquote>}
                  <div className="ccrm-muted ccrm-small">
                    {f.source_type === 'ai' ? 'AI conclusion, no source page' : f.source_type === 'user' ? 'Entered by you' : <>Source: <ExternalLink url={f.source_url} /></>}
                  </div>
                </div>
                {writable && editing !== f.id && (
                  <div className="ccrm-list__actions ccrm-fact__actions">
                    {f.status !== 'verified' && <button className="ccrm-button ccrm-button--primary" onClick={() => void act(() => send('POST', `facts/${f.id}/accept`))}>Accept</button>}
                    <button className="ccrm-link" onClick={() => setEditing(f.id)}>Correct</button>
                    {f.status !== 'needs_confirmation' && <button className="ccrm-link" onClick={() => void act(() => send('POST', `facts/${f.id}/needs-confirmation`))}>Ask client</button>}
                    {f.status !== 'rejected' && <button className="ccrm-link" onClick={() => void act(() => send('POST', `facts/${f.id}/reject`))}>Reject</button>}
                    {f.status === 'rejected' && <button className="ccrm-link" onClick={() => void act(() => send('POST', `facts/${f.id}/reopen`))}>Undo</button>}
                  </div>
                )}
              </li>
            ))}
          </ul>
        </div>
      ))}
    </Panel>
  );
}

function CorrectForm({ fact, onCancel, onSaved }: { fact: Fact; onCancel: () => void; onSaved: () => void }) {
  const [value, setValue] = useState(fact.value);
  const [error, setError] = useState<string | null>(null);
  async function submit(e: FormEvent) {
    e.preventDefault();
    try {
      await send('POST', `facts/${fact.id}/correct`, { value });
      onSaved();
    } catch (err) {
      setError(err instanceof ApiError ? (Object.values(err.fields)[0] ?? err.message) : 'Could not save.');
    }
  }
  return (
    <form className="ccrm-form__row" onSubmit={submit}>
      <input className="ccrm-grow" value={value} onChange={(e) => setValue(e.target.value)} autoFocus aria-label="Corrected value" />
      <button className="ccrm-button ccrm-button--primary" type="submit">Save and accept</button>
      <button className="ccrm-button" type="button" onClick={onCancel}>Cancel</button>
      {error && <span className="ccrm-error">{error}</span>}
    </form>
  );
}

export function CompetitorsPanel({ clientId, tick }: { clientId: string; tick: number }) {
  const list = useLoad(() => get<Competitor[]>(`clients/${clientId}/competitors`), [clientId, tick]);
  const [adding, setAdding] = useState(false);
  const [values, setValues] = useState({ name: '', website_url: '', reason: '' });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const writable = can('ccrm_clients_write');

  async function setStatus(c: Competitor, status: string) {
    await send('PATCH', `competitors/${c.id}`, { status });
    list.reload();
  }

  async function add(e: FormEvent) {
    e.preventDefault();
    setErrors({});
    try {
      await send('POST', `clients/${clientId}/competitors`, values);
      setValues({ name: '', website_url: '', reason: '' });
      setAdding(false);
      list.reload();
    } catch (err) {
      if (err instanceof ApiError) setErrors(err.fields);
    }
  }

  const visible = (list.data ?? []).filter((c) => c.status !== 'removed');
  return (
    <Panel title="Competitors" actions={writable && !adding ? <button className="ccrm-button" onClick={() => setAdding(true)}>Add competitor</button> : undefined}>
      {adding && (
        <form className="ccrm-form ccrm-subform" onSubmit={add}>
          <div className="ccrm-form__grid">
            <Field label="Name" error={errors.name}><input value={values.name} onChange={(e) => setValues((v) => ({ ...v, name: e.target.value }))} /></Field>
            <Field label="Website" error={errors.website_url}><input value={values.website_url} onChange={(e) => setValues((v) => ({ ...v, website_url: e.target.value }))} placeholder="https://…" /></Field>
            <Field label="Why it competes" error={errors.reason} wide><input value={values.reason} onChange={(e) => setValues((v) => ({ ...v, reason: e.target.value }))} /></Field>
          </div>
          <div className="ccrm-form__actions">
            <button type="button" className="ccrm-button" onClick={() => setAdding(false)}>Cancel</button>
            <button type="submit" className="ccrm-button ccrm-button--primary">Add</button>
          </div>
        </form>
      )}
      {visible.length === 0 && !adding && <p className="ccrm-muted">No competitors yet. Research suggests 3 to 5; you choose which to keep.</p>}
      <ul className="ccrm-list">
        {visible.map((c) => (
          <li key={c.id} className="ccrm-list__item">
            <div>
              <strong>{c.name}</strong> {c.status === 'suggested' && <span className="ccrm-badge">Suggested</span>}
              <div className="ccrm-muted ccrm-small">
                {c.website_url && <ExternalLink url={c.website_url} />}
                {c.reason && <> · {c.reason}</>}
              </div>
            </div>
            {writable && (
              <div className="ccrm-list__actions">
                {c.status === 'suggested' && <button className="ccrm-link" onClick={() => void setStatus(c, 'accepted')}>Keep</button>}
                <button className="ccrm-link" onClick={() => void setStatus(c, 'removed')}>Remove</button>
              </div>
            )}
          </li>
        ))}
      </ul>
    </Panel>
  );
}
