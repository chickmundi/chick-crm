import { useEffect, useState } from 'react';
import { ApiError, get, send } from '../api';
import { Panel, useLoad } from '../components';
import { can } from '../config';
import { navigate } from '../router';
import { Report, ReportSection, ReportSummary, safeHref } from '../types';

function errorText(e: unknown, fallback: string): string {
  return e instanceof ApiError ? (Object.values(e.fields)[0] ?? e.message) : fallback;
}

function openReport(id: string) {
  navigate(`/research/reports/${id}`);
}

/** Report versions for a client, with a button to draft a new one from the latest data. */
export function ReportsPanel({ clientId, runId, tick = 0 }: { clientId: string; runId?: string; tick?: number }) {
  const list = useLoad(() => get<ReportSummary[]>(`clients/${clientId}/reports`), [clientId, tick]);
  const writable = can('ccrm_clients_write');
  const [language, setLanguage] = useState<'en' | 'fr'>('fr');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function draft() {
    setBusy(true);
    setError(null);
    try {
      const r = await send<Report>('POST', `clients/${clientId}/reports`, { language, ...(runId ? { run_id: runId } : {}) });
      openReport(r.id);
    } catch (e) {
      setError(errorText(e, 'Could not draft the report.'));
      setBusy(false);
    }
  }

  return (
    <Panel
      title="Research report"
      actions={writable ? (
        <div className="ccrm-form__row">
          <select aria-label="Report language" value={language} onChange={(e) => setLanguage(e.target.value as 'en' | 'fr')}>
            <option value="fr">Français</option>
            <option value="en">English</option>
          </select>
          <button className="ccrm-button" disabled={busy} onClick={() => void draft()}>{busy ? 'Drafting…' : 'Draft new version'}</button>
        </div>
      ) : undefined}
    >
      {error && <p className="ccrm-error">{error}</p>}
      {list.error && <p className="ccrm-error">{list.error}</p>}
      {list.data?.length === 0 && <p className="ccrm-muted">No report yet. A draft is built from the verified facts, the website check, speed scores and confirmed competitors.</p>}
      {list.data && list.data.length > 0 && (
        <ul className="ccrm-list">
          {list.data.map((r) => (
            <li key={r.id} className="ccrm-list__item">
              <a href={`/app/research/reports/${r.id}`} onClick={(e) => { e.preventDefault(); openReport(r.id); }}>Version {r.version}</a>
              <span className="ccrm-muted ccrm-small">
                {r.status === 'final' ? 'Final' : 'Draft'} · {r.language.toUpperCase()} · {(r.finalized_at ?? r.updated_at).slice(0, 10)}
                {r.shared && ' · shared'}
              </span>
            </li>
          ))}
        </ul>
      )}
    </Panel>
  );
}

/** The report editor: drafts are edited section by section; final versions are read-only. */
export function ReportScreen({ id }: { id: string }) {
  const report = useLoad(() => get<Report>(`reports/${id}`), [id]);
  const [title, setTitle] = useState('');
  const [bodies, setBodies] = useState<Record<string, string>>({});
  const [message, setMessage] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [shareUrl, setShareUrl] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const writable = can('ccrm_clients_write');

  const r = report.data;
  useEffect(() => {
    if (!r) return;
    setTitle(r.title);
    setBodies(Object.fromEntries(r.sections.map((s) => [s.key, s.body])));
  }, [r]);

  if (report.error) return <section className="ccrm-screen"><p className="ccrm-error">{report.error}</p></section>;
  if (!r) return <p className="ccrm-muted">Loading…</p>;
  const draft = r.status === 'draft';
  const editable = draft && writable;
  const dirty = editable && (title !== r.title || r.sections.some((s) => (bodies[s.key] ?? '') !== s.body));

  async function act<T>(call: () => Promise<T>, done: string, after?: (result: T) => void) {
    setBusy(true);
    setError(null);
    setMessage(null);
    try {
      const result = await call();
      setMessage(done);
      if (after) after(result);
      else report.reload();
    } catch (e) {
      setError(errorText(e, 'That did not work.'));
    } finally {
      setBusy(false);
    }
  }

  const save = () => act(() => send<Report>('PATCH', `reports/${id}`, {
    title,
    sections: r.sections.filter((s) => (bodies[s.key] ?? '') !== s.body).map((s) => ({ key: s.key, body: bodies[s.key] ?? '' })),
  }), 'Saved.');

  async function rebuild(keys?: string[]) {
    if (dirty && !window.confirm('Rebuilding replaces unsaved changes in those sections. Continue?')) return;
    await act(() => send<Report>('POST', `reports/${id}/refresh`, keys ? { keys } : {}), keys ? 'Section rebuilt from the latest data.' : 'Sections you have not edited were rebuilt from the latest data.');
  }

  return (
    <section className="ccrm-screen ccrm-screen--wide">
      <a href={`/app/clients/${r.client_id}`} className="ccrm-back" onClick={(e) => { e.preventDefault(); navigate(`/clients/${r.client_id}`); }}>← {r.client_name ?? 'Client'}</a>
      <header className="ccrm-screen__header">
        <div>
          {editable
            ? <input className="ccrm-report__title" aria-label="Report title" value={title} maxLength={200} onChange={(e) => setTitle(e.target.value)} />
            : <h1>{r.title}</h1>}
          <p className="ccrm-muted">
            Version {r.version} · {r.language === 'fr' ? 'Français' : 'English'} · {draft ? `draft, last saved ${r.updated_at.slice(0, 16)} UTC` : `final since ${(r.finalized_at ?? '').slice(0, 10)}`}
          </p>
        </div>
        <div className="ccrm-form__row">
          <span className={`ccrm-badge${draft ? '' : ' ccrm-badge--ok'}`}>{draft ? 'Draft' : 'Final'}</span>
          <a className="ccrm-button" href={`${r.print_url}?print=1`} target="_blank" rel="noopener">Print or PDF</a>
          {editable && <button className="ccrm-button" disabled={busy} onClick={() => void rebuild()}>Rebuild from latest data</button>}
          {editable && <button className="ccrm-button ccrm-button--primary" disabled={busy || !dirty} onClick={() => void save()}>Save</button>}
          {editable && (
            <button className="ccrm-button" disabled={busy || dirty} title={dirty ? 'Save first' : undefined}
              onClick={() => { if (window.confirm('Mark this version final? It can no longer be edited, but you can copy it to a new draft.')) void act(() => send('POST', `reports/${id}/finalize`), 'Marked final.'); }}>
              Mark final
            </button>
          )}
          {!draft && writable && (
            <button className="ccrm-button" disabled={busy} onClick={() => void act(() => send<Report>('POST', `reports/${id}/copy`), 'Copied to a new draft.', (n) => openReport(n.id))}>Copy to new draft</button>
          )}
        </div>
      </header>

      {message && <p className="ccrm-notice">{message}</p>}
      {error && <p className="ccrm-error">{error}</p>}
      {r.facts_to_review > 0 && (
        <p className="ccrm-muted ccrm-small">
          {r.facts_to_review} facts about this client are still waiting for review. Only verified facts go into the report: review them, then rebuild.
        </p>
      )}

      {!draft && writable && (
        <SharePanel report={r} shareUrl={shareUrl} busy={busy}
          onShare={() => void act(() => send<Report>('POST', `reports/${id}/share`), 'Private link created. Copy it now: it is shown only once.', (n) => { setShareUrl(n.share_url ?? null); report.reload(); })}
          onUnshare={() => void act(() => send<Report>('DELETE', `reports/${id}/share`), 'Link turned off.', () => { setShareUrl(null); report.reload(); })} />
      )}

      {r.sections.map((s) => (
        <SectionCard key={s.key} section={s} editable={editable} busy={busy} value={bodies[s.key] ?? ''}
          onChange={(v) => setBodies((b) => ({ ...b, [s.key]: v }))}
          onRebuild={s.key === 'notes' ? undefined : () => void rebuild([s.key])} />
      ))}

      <Panel title="Sources">
        {r.cited_sources.length === 0 ? <p className="ccrm-muted">No sources cited yet.</p> : (
          <ol className="ccrm-report__sources">
            {r.cited_sources.map((src) => (
              <li key={src.n} value={src.n}>
                {src.label}
                {src.url && <> · <a href={safeHref(src.url)} target="_blank" rel="noopener noreferrer">{src.url}</a></>}
              </li>
            ))}
          </ol>
        )}
        {editable && <p className="ccrm-muted ccrm-small">Cite a source in the text with its number in brackets, like [2]. Lines starting with "- " become bullet points.</p>}
      </Panel>

      {editable && can('ccrm_clients_delete') && (
        <p>
          <button className="ccrm-link" disabled={busy}
            onClick={() => { if (window.confirm('Archive this draft?')) void act(() => send('DELETE', `reports/${id}`), 'Archived.', () => navigate(`/clients/${r.client_id}`)); }}>
            Archive this draft
          </button>
        </p>
      )}
    </section>
  );
}

function SectionCard({ section, editable, busy, value, onChange, onRebuild }: {
  section: ReportSection; editable: boolean; busy: boolean; value: string; onChange: (v: string) => void; onRebuild?: () => void;
}) {
  return (
    <Panel
      title={section.title}
      actions={editable ? (
        <div className="ccrm-form__row">
          {section.edited && <span className="ccrm-badge">edited</span>}
          {onRebuild && <button className="ccrm-link" disabled={busy} onClick={onRebuild}>Rebuild</button>}
        </div>
      ) : undefined}
    >
      {editable
        ? <textarea className="ccrm-report__body" aria-label={section.title} rows={Math.min(18, Math.max(3, value.split('\n').length + 1))} value={value} onChange={(e) => onChange(e.target.value)} />
        : value.trim() === '' ? <p className="ccrm-muted">Empty: left out of the report.</p> : <ReportBody text={value} />}
    </Panel>
  );
}

/** Read-only view of a section body: paragraphs, bullets and [n] citations, all as text. */
export function ReportBody({ text }: { text: string }) {
  return (
    <div className="ccrm-report__text">
      {text.split(/\n{2,}/).flatMap((block, i) => {
        // Consecutive "- " lines become a list, other lines a paragraph (same as the printed page).
        const groups: { list: boolean; lines: string[] }[] = [];
        for (const raw of block.split('\n')) {
          const line = raw.trim();
          if (!line) continue;
          const list = line.startsWith('- ');
          const last = groups[groups.length - 1];
          if (last && last.list === list) last.lines.push(list ? line.slice(2) : line);
          else groups.push({ list, lines: [list ? line.slice(2) : line] });
        }
        return groups.map((g, k) => g.list
          ? <ul key={`${i}-${k}`}>{g.lines.map((l, j) => <li key={j}>{l}</li>)}</ul>
          : <p key={`${i}-${k}`}>{g.lines.map((l, j) => <span key={j}>{j > 0 && <br />}{l}</span>)}</p>);
      })}
    </div>
  );
}

function SharePanel({ report, shareUrl, busy, onShare, onUnshare }: {
  report: Report; shareUrl: string | null; busy: boolean; onShare: () => void; onUnshare: () => void;
}) {
  const [copied, setCopied] = useState(false);
  return (
    <Panel title="Share with the client">
      {shareUrl ? (
        <>
          <p>Private link (valid until {report.share_expires_at?.slice(0, 10)}):</p>
          <div className="ccrm-form__row">
            <code className="ccrm-code">{shareUrl}</code>
            <button className="ccrm-button" onClick={() => { void navigator.clipboard.writeText(shareUrl).then(() => setCopied(true)); }}>{copied ? 'Copied' : 'Copy'}</button>
          </div>
          <p className="ccrm-muted ccrm-small">Nothing is sent automatically. Anyone with the link can read the report until it expires or you turn it off.</p>
        </>
      ) : report.shared ? (
        <p>A private link is active until {report.share_expires_at?.slice(0, 10)}. Creating a new link turns the old one off.</p>
      ) : (
        <p className="ccrm-muted">Create a private link to send the client yourself. It expires after 30 days.</p>
      )}
      <div className="ccrm-form__row">
        <button className="ccrm-button" disabled={busy} onClick={onShare}>{report.shared ? 'Create a new link' : 'Create private link'}</button>
        {report.shared && <button className="ccrm-link" disabled={busy} onClick={onUnshare}>Turn off link</button>}
      </div>
    </Panel>
  );
}
