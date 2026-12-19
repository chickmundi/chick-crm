import { useEffect, useState } from 'react';
import { ApiError, get, send } from '../api';
import { Panel, useLoad } from '../components';
import { can } from '../config';
import { navigate } from '../router';
import { BuildPrompt, Project, PromptSection, PromptSummary } from '../types';

function errorText(e: unknown, fallback: string): string {
  return e instanceof ApiError ? (Object.values(e.fields)[0] ?? e.message) : fallback;
}

function openPrompt(id: string) {
  navigate(`/prompts/${id}`);
}

function PromptLink({ p, withClient = false }: { p: PromptSummary; withClient?: boolean }) {
  return (
    <li className="ccrm-list__item">
      <a href={`/app/prompts/${p.id}`} onClick={(e) => { e.preventDefault(); openPrompt(p.id); }}>
        {withClient ? `${p.client_name ?? 'Client'} · version ${p.version}` : `Version ${p.version}`}
      </a>
      <span className="ccrm-muted ccrm-small">{p.status === 'final' ? 'Final' : 'Draft'} · {(p.finalized_at ?? p.updated_at).slice(0, 10)}</span>
    </li>
  );
}

/** Build prompt versions for a client, with a button to draft a new one from the latest data. */
export function PromptsPanel({ clientId }: { clientId: string }) {
  const list = useLoad(() => get<PromptSummary[]>(`prompts?client_id=${clientId}`), [clientId]);
  const projects = useLoad(() => get<Project[]>(`projects?client_id=${clientId}`), [clientId]);
  const writable = can('ccrm_projects_write');
  const [projectId, setProjectId] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function draft() {
    setBusy(true);
    setError(null);
    try {
      const p = await send<BuildPrompt>('POST', `clients/${clientId}/prompts`, projectId ? { project_id: projectId } : {});
      openPrompt(p.id);
    } catch (e) {
      setError(errorText(e, 'Could not draft the prompt.'));
      setBusy(false);
    }
  }

  return (
    <Panel
      title="WordPress build prompt"
      actions={writable ? (
        <div className="ccrm-form__row">
          {(projects.data?.length ?? 0) > 0 && (
            <select aria-label="Project" value={projectId} onChange={(e) => setProjectId(e.target.value)}>
              <option value="">No project</option>
              {projects.data?.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
            </select>
          )}
          <button className="ccrm-button" disabled={busy} onClick={() => void draft()}>{busy ? 'Drafting…' : 'Draft new version'}</button>
        </div>
      ) : undefined}
    >
      {error && <p className="ccrm-error">{error}</p>}
      {list.error && <p className="ccrm-error">{list.error}</p>}
      {list.data?.length === 0 && <p className="ccrm-muted">No prompt yet. A draft is built from verified facts, discovery answers and the website check. Anything missing is marked to confirm, never guessed.</p>}
      {list.data && list.data.length > 0 && <ul className="ccrm-list">{list.data.map((p) => <PromptLink key={p.id} p={p} />)}</ul>}
    </Panel>
  );
}

/** The Prompt generator section: every client's latest prompts. */
export function PromptsScreen() {
  const list = useLoad(() => get<PromptSummary[]>('prompts'), []);
  return (
    <section className="ccrm-screen">
      <header className="ccrm-screen__header">
        <div>
          <h1>Prompt generator</h1>
          <p className="ccrm-muted">Each prompt turns what we know about a client into instructions for building their WordPress site with Claude. Draft one from a client's page.</p>
        </div>
      </header>
      {list.error && <p className="ccrm-error">{list.error}</p>}
      {list.data?.length === 0 && <div className="ccrm-empty"><p>No prompts yet. Open a client and use "WordPress build prompt" to draft the first one.</p></div>}
      {list.data && list.data.length > 0 && <Panel title="Recent prompts"><ul className="ccrm-list">{list.data.map((p) => <PromptLink key={p.id} p={p} withClient />)}</ul></Panel>}
    </section>
  );
}

function download(name: string, text: string) {
  const url = URL.createObjectURL(new Blob([text], { type: 'text/markdown;charset=utf-8' }));
  const a = document.createElement('a');
  a.href = url;
  a.download = name;
  a.click();
  URL.revokeObjectURL(url);
}

/** The prompt editor: drafts are edited section by section; final versions are read-only. */
export function PromptScreen({ id }: { id: string }) {
  const prompt = useLoad(() => get<BuildPrompt>(`prompts/${id}`), [id]);
  const [bodies, setBodies] = useState<Record<string, string>>({});
  const [message, setMessage] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [copied, setCopied] = useState(false);
  const writable = can('ccrm_projects_write');

  const p = prompt.data;
  useEffect(() => {
    if (p) setBodies(Object.fromEntries(p.sections.map((s) => [s.key, s.body])));
  }, [p]);

  if (prompt.error) return <section className="ccrm-screen"><p className="ccrm-error">{prompt.error}</p></section>;
  if (!p) return <p className="ccrm-muted">Loading…</p>;
  const draft = p.status === 'draft';
  const editable = draft && writable;
  const dirty = editable && p.sections.some((s) => (bodies[s.key] ?? '') !== s.body);
  const staleUnedited = p.stale.filter((k) => !p.sections.find((s) => s.key === k)?.edited);

  async function act<T>(call: () => Promise<T>, done: string | ((r: T) => string), after?: (result: T) => void) {
    setBusy(true);
    setError(null);
    setMessage(null);
    try {
      const result = await call();
      setMessage(typeof done === 'string' ? done : done(result));
      if (after) after(result);
      else prompt.reload();
    } catch (e) {
      setError(errorText(e, 'That did not work.'));
    } finally {
      setBusy(false);
    }
  }

  const save = () => act(() => send<BuildPrompt>('PATCH', `prompts/${id}`, {
    sections: p.sections.filter((s) => (bodies[s.key] ?? '') !== s.body).map((s) => ({ key: s.key, body: bodies[s.key] ?? '' })),
  }), 'Saved.');

  async function rebuild(keys?: string[]) {
    if (dirty && !window.confirm('Rebuilding replaces unsaved changes in those sections. Continue?')) return;
    await act(() => send<BuildPrompt>('POST', `prompts/${id}/refresh`, keys ? { keys } : {}),
      (r) => (r.rebuilt?.length ? `Rebuilt from the latest data: ${r.rebuilt.length} section${r.rebuilt.length > 1 ? 's' : ''}.` : 'Nothing to rebuild: every section you have not edited is up to date.'));
  }

  function copyAll() {
    if (dirty) { setError('Save your changes first, so the copied prompt includes them.'); return; }
    void navigator.clipboard.writeText(p!.full_text).then(() => { setCopied(true); window.setTimeout(() => setCopied(false), 2000); });
  }

  const fileName = `build-prompt-${(p.client_name ?? 'client').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '')}-v${p.version}.md`;

  return (
    <section className="ccrm-screen ccrm-screen--wide">
      <a href={`/app/clients/${p.client_id}`} className="ccrm-back" onClick={(e) => { e.preventDefault(); navigate(`/clients/${p.client_id}`); }}>← {p.client_name ?? 'Client'}</a>
      <header className="ccrm-screen__header">
        <div>
          <h1>{p.title}</h1>
          <p className="ccrm-muted">Version {p.version} · {draft ? `draft, last saved ${p.updated_at.slice(0, 16)} UTC` : `final since ${(p.finalized_at ?? '').slice(0, 10)}`}</p>
        </div>
        <div className="ccrm-form__row">
          <span className={`ccrm-badge${draft ? '' : ' ccrm-badge--ok'}`}>{draft ? 'Draft' : 'Final'}</span>
          <button className="ccrm-button ccrm-button--primary" onClick={copyAll}>{copied ? 'Copied' : 'Copy full prompt'}</button>
          <button className="ccrm-button" disabled={dirty} title={dirty ? 'Save first' : undefined} onClick={() => download(fileName, p.full_text)}>Download .md</button>
          {editable && <button className="ccrm-button" disabled={busy || !dirty} onClick={() => void save()}>Save</button>}
          {editable && (
            <button className="ccrm-button" disabled={busy || dirty} title={dirty ? 'Save first' : undefined}
              onClick={() => { if (window.confirm('Mark this version final? It can no longer be edited, but you can copy it to a new draft.')) void act(() => send('POST', `prompts/${id}/finalize`), 'Marked final.'); }}>
              Mark final
            </button>
          )}
          {!draft && writable && (
            <button className="ccrm-button" disabled={busy} onClick={() => void act(() => send<BuildPrompt>('POST', `prompts/${id}/copy`), 'Copied to a new draft.', (n) => openPrompt(n.id))}>Copy to new draft</button>
          )}
        </div>
      </header>

      {message && <p className="ccrm-notice">{message}</p>}
      {error && <p className="ccrm-error">{error}</p>}
      {p.stale.length > 0 && (
        <div className="ccrm-notice ccrm-notice--warn">
          <span>
            {p.stale.length} section{p.stale.length > 1 ? 's are' : ' is'} out of date: the client's data changed since {p.stale.length > 1 ? 'they were' : 'it was'} built.
            {editable && p.stale.length > staleUnedited.length && ' Sections you edited by hand are only rebuilt when you ask for each one.'}
            {!draft && writable && ' Copy it to a new draft to rebuild them.'}
          </span>
          {editable && staleUnedited.length > 0 && <button className="ccrm-button" disabled={busy} onClick={() => void rebuild()}>Rebuild out-of-date sections</button>}
        </div>
      )}
      {p.facts_to_review > 0 && (
        <p className="ccrm-muted ccrm-small">
          {p.facts_to_review} facts about this client are still waiting for review. Only verified facts go into the prompt: review them, then rebuild.
        </p>
      )}

      {p.sections.map((s) => (
        <SectionCard key={s.key} section={s} stale={p.stale.includes(s.key)} editable={editable} busy={busy} value={bodies[s.key] ?? ''}
          onChange={(v) => setBodies((b) => ({ ...b, [s.key]: v }))}
          onRebuild={() => void rebuild([s.key])} />
      ))}

      {editable && can('ccrm_clients_delete') && (
        <p>
          <button className="ccrm-link" disabled={busy}
            onClick={() => { if (window.confirm('Archive this draft?')) void act(() => send('DELETE', `prompts/${id}`), 'Archived.', () => navigate(`/clients/${p.client_id}`)); }}>
            Archive this draft
          </button>
        </p>
      )}
    </section>
  );
}

function SectionCard({ section, stale, editable, busy, value, onChange, onRebuild }: {
  section: PromptSection; stale: boolean; editable: boolean; busy: boolean; value: string; onChange: (v: string) => void; onRebuild: () => void;
}) {
  return (
    <Panel
      title={section.title}
      actions={(
        <div className="ccrm-form__row">
          {stale && <span className="ccrm-badge ccrm-badge--warn">out of date</span>}
          {editable && section.edited && <span className="ccrm-badge">edited</span>}
          {editable && <button className="ccrm-link" disabled={busy} onClick={onRebuild}>Rebuild</button>}
        </div>
      )}
    >
      {editable
        ? <textarea className="ccrm-report__body ccrm-prompt__body" aria-label={section.title} rows={Math.min(22, Math.max(3, value.split('\n').length + 1))} value={value} onChange={(e) => onChange(e.target.value)} />
        : <pre className="ccrm-prompt__text">{value.trim() === '' ? '(empty)' : value}</pre>}
    </Panel>
  );
}
